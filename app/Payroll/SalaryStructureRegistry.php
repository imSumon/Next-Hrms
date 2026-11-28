<?php

namespace App\Payroll;

use App\Audit\EmployeeAuditTrail;
use App\Models\AuditEvent;
use App\Models\PayComponent;
use App\Models\PaySubcategory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PDOException;

/**
 * PAY-M1b-2A: company-scoped salary subcategories (Level 2) and salary heads
 * (Level 3). Decision document section 18: main category is the system-defined
 * kind; a head's purpose is chosen from the system list, and its kind and
 * payroll usage are derived from it here and enforced again by the database.
 *
 * The caller supplies the company from the authorized company context; the
 * input can never carry company, creator, kind, payroll usage, activation or
 * timestamps. Every write and its audit event run in one transaction, and any
 * database failure (including at commit) is translated by SalaryDatabaseErrors
 * without exposing the original message (D6). Nothing is ever deleted or
 * reactivated, and deactivating a subcategory never deactivates its heads.
 */
class SalaryStructureRegistry
{
    private const CODE_PATTERN = '/^[A-Z][A-Z0-9_]{1,29}$/';

    public function __construct(private SalaryDatabaseErrors $errors) {}

    /**
     * @return Collection<int, PaySubcategory>
     */
    public function subcategories(string $companyId): Collection
    {
        return PaySubcategory::query()
            ->where('company_id', $companyId)
            ->orderBy('kind')
            ->orderBy('display_order')
            ->orderBy('code')
            ->get();
    }

    /**
     * @param  array<string, mixed>  $input  kind, code, name, display_order
     */
    public function createSubcategory(string $companyId, array $input): PaySubcategory
    {
        $this->allowOnly($input, ['kind', 'code', 'name', 'display_order']);
        $kind = $this->kind($input['kind'] ?? null);
        $code = $this->code($input['code'] ?? null);
        $name = $this->name($input['name'] ?? null);
        $order = $this->displayOrder($input['display_order'] ?? 0);
        $actorId = $this->actorId();

        return $this->guarded(function () use ($companyId, $kind, $code, $name, $order, $actorId): PaySubcategory {
            $subcategory = PaySubcategory::query()->create([
                'company_id' => $companyId,
                'kind' => $kind,
                'code' => $code,
                'name' => $name,
                'display_order' => $order,
                'created_by_user_id' => $actorId,
            ]);
            $this->audit($companyId, AuditEvent::SUBJECT_PAY_SUBCATEGORY, (string) $subcategory->id, AuditEvent::ACTION_PAY_SUBCATEGORY_CREATED, null, [
                'kind' => $kind, 'code' => $code, 'name' => $name, 'display_order' => $order,
            ]);

            return $subcategory->refresh();
        });
    }

    /**
     * One-way. Existing heads stay as they are (no cascade); new heads can no
     * longer be created under an inactive subcategory.
     */
    /**
     * PAY-M1c-3A (D-M1c-01): correct a subcategory's name or display order, also
     * when it is inactive (it stays inactive). Company, kind, code, state and
     * deactivation details are frozen (refused here, by the Form Request and by
     * the database trigger). Salary heads keep their link by ID and are not touched.
     * A no-op writes nothing and records no audit event.
     *
     * @param  array<string, mixed>  $input  name, display_order
     */
    public function updateSubcategory(string $companyId, string $subcategoryId, array $input): PaySubcategory
    {
        $this->allowOnly($input, ['name', 'display_order']);
        if ($input === []) {
            throw ValidationException::withMessages(['request' => 'Provide a name or a display order to change.']);
        }
        $changes = [];
        if (array_key_exists('name', $input)) {
            $changes['name'] = $this->name($input['name']);
        }
        if (array_key_exists('display_order', $input)) {
            $changes['display_order'] = $this->displayOrder($input['display_order']);
        }
        $this->actorId();

        return $this->guarded(function () use ($companyId, $subcategoryId, $changes): PaySubcategory {
            $subcategory = PaySubcategory::query()->where('company_id', $companyId)->where('id', $subcategoryId)->lockForUpdate()->first();
            if (! $subcategory instanceof PaySubcategory) {
                throw ValidationException::withMessages(['subcategory_id' => 'The subcategory is not in this company.']);
            }
            $previous = [];
            $new = [];
            foreach ($changes as $field => $value) {
                if ($subcategory->getAttribute($field) !== $value) {
                    $previous[$field] = $subcategory->getAttribute($field);
                    $new[$field] = $value;
                }
            }
            if ($new === []) {
                return $subcategory;
            }
            $subcategory->forceFill($new)->save();
            $this->audit($companyId, AuditEvent::SUBJECT_PAY_SUBCATEGORY, (string) $subcategory->id, AuditEvent::ACTION_PAY_SUBCATEGORY_UPDATED, $previous, $new);

            return $subcategory->refresh();
        });
    }

    public function deactivateSubcategory(string $companyId, string $subcategoryId, string $reason): PaySubcategory
    {
        $reason = $this->reason($reason);
        $actorId = $this->actorId();

        return $this->guarded(function () use ($companyId, $subcategoryId, $reason, $actorId): PaySubcategory {
            $subcategory = PaySubcategory::query()->where('company_id', $companyId)->where('id', $subcategoryId)->lockForUpdate()->first();
            if (! $subcategory instanceof PaySubcategory) {
                throw ValidationException::withMessages(['subcategory_id' => 'The subcategory is not in this company.']);
            }
            if (! $subcategory->active) {
                throw ValidationException::withMessages(['subcategory_id' => 'The subcategory is already inactive. Deactivation cannot be undone.']);
            }
            $activeHeads = PayComponent::query()->where('company_id', $companyId)->where('subcategory_id', $subcategory->id)->where('active', true)->count();
            $subcategory->forceFill(['active' => false, 'deactivated_at' => now(), 'deactivated_by_user_id' => $actorId])->save();
            $this->audit($companyId, AuditEvent::SUBJECT_PAY_SUBCATEGORY, (string) $subcategory->id, AuditEvent::ACTION_PAY_SUBCATEGORY_DEACTIVATED, ['active' => true], [
                'active' => false, 'active_heads_left_unchanged' => $activeHeads,
            ], $reason);

            return $subcategory->refresh();
        });
    }

    /**
     * @return Collection<int, PayComponent>
     */
    public function heads(string $companyId): Collection
    {
        return PayComponent::query()
            ->where('company_id', $companyId)
            ->with('subcategory')
            ->orderBy('kind')
            ->orderBy('display_order')
            ->orderBy('code')
            ->get();
    }

    /**
     * @param  array<string, mixed>  $input  subcategory_id, code, name, purpose, calculation, display_order
     */
    public function createHead(string $companyId, array $input): PayComponent
    {
        $this->allowOnly($input, ['subcategory_id', 'code', 'name', 'purpose', 'calculation', 'display_order']);
        $subcategoryId = $this->identifier($input['subcategory_id'] ?? null, 'subcategory_id');
        $code = $this->code($input['code'] ?? null);
        $name = $this->name($input['name'] ?? null);
        $purpose = $input['purpose'] ?? null;
        if (! is_string($purpose) || ! array_key_exists($purpose, PayComponent::PURPOSES)) {
            throw ValidationException::withMessages(['purpose' => 'The purpose must be one of the system-defined purposes.']);
        }
        [$kind, $usage] = PayComponent::PURPOSES[$purpose];
        $calculation = $input['calculation'] ?? PayComponent::CALCULATION_FIXED_MONTHLY;
        if (! in_array($calculation, [PayComponent::CALCULATION_FIXED_MONTHLY, PayComponent::CALCULATION_PRORATED], true)) {
            throw ValidationException::withMessages(['calculation' => 'The calculation must be fixed monthly or prorated by payable days.']);
        }
        if ($calculation !== PayComponent::CALCULATION_FIXED_MONTHLY && ($kind === PayComponent::KIND_DEDUCTION || $usage !== PayComponent::USAGE_RECURRING_SALARY)) {
            throw ValidationException::withMessages(['calculation' => 'This purpose must use the fixed monthly calculation.']);
        }
        $order = $this->displayOrder($input['display_order'] ?? 0);
        $actorId = $this->actorId();

        return $this->guarded(function () use ($companyId, $subcategoryId, $code, $name, $purpose, $kind, $usage, $calculation, $order, $actorId): PayComponent {
            // FOR SHARE: a concurrent deactivation (FOR UPDATE) waits for this creation, or this creation sees it.
            $subcategory = PaySubcategory::query()->where('company_id', $companyId)->where('id', $subcategoryId)->sharedLock()->first();
            if (! $subcategory instanceof PaySubcategory) {
                throw ValidationException::withMessages(['subcategory_id' => 'The subcategory is not in this company.']);
            }
            if (! $subcategory->active) {
                throw ValidationException::withMessages(['subcategory_id' => 'The subcategory is inactive. New salary heads cannot be added to it.']);
            }
            if ($subcategory->kind !== $kind) {
                throw ValidationException::withMessages(['subcategory_id' => 'The subcategory belongs to a different main category than this purpose.']);
            }
            $head = PayComponent::query()->create([
                'company_id' => $companyId,
                'subcategory_id' => $subcategory->id,
                'code' => $code,
                'name' => $name,
                'kind' => $kind,
                'purpose' => $purpose,
                'payroll_usage' => $usage,
                'calculation' => $calculation,
                'display_order' => $order,
                'created_by_user_id' => $actorId,
            ]);
            $this->audit($companyId, AuditEvent::SUBJECT_PAY_COMPONENT, (string) $head->id, AuditEvent::ACTION_PAY_COMPONENT_CREATED, null, [
                'subcategory_id' => $subcategory->id, 'code' => $code, 'name' => $name, 'kind' => $kind, 'purpose' => $purpose,
                'payroll_usage' => $usage, 'calculation' => $calculation, 'display_order' => $order,
            ]);

            return $head->refresh();
        });
    }

    /**
     * Only name and display order can change (the database freezes everything else).
     *
     * @param  array<string, mixed>  $input  name, display_order
     */
    public function updateHead(string $companyId, string $headId, array $input): PayComponent
    {
        $this->allowOnly($input, ['name', 'display_order']);
        if ($input === []) {
            throw ValidationException::withMessages(['request' => 'Provide a name or a display order to change.']);
        }
        $changes = [];
        if (array_key_exists('name', $input)) {
            $changes['name'] = $this->name($input['name']);
        }
        if (array_key_exists('display_order', $input)) {
            $changes['display_order'] = $this->displayOrder($input['display_order']);
        }
        $this->actorId();

        return $this->guarded(function () use ($companyId, $headId, $changes): PayComponent {
            $head = $this->lockedHead($companyId, $headId);
            $previous = [];
            $new = [];
            foreach ($changes as $field => $value) {
                if ($head->getAttribute($field) !== $value) {
                    $previous[$field] = $head->getAttribute($field);
                    $new[$field] = $value;
                }
            }
            if ($new === []) {
                return $head;
            }
            $head->forceFill($new)->save();
            $this->audit($companyId, AuditEvent::SUBJECT_PAY_COMPONENT, (string) $head->id, AuditEvent::ACTION_PAY_COMPONENT_UPDATED, $previous, $new);

            return $head->refresh();
        });
    }

    public function deactivateHead(string $companyId, string $headId, string $reason): PayComponent
    {
        $reason = $this->reason($reason);
        $actorId = $this->actorId();

        return $this->guarded(function () use ($companyId, $headId, $reason, $actorId): PayComponent {
            $head = $this->lockedHead($companyId, $headId);
            if (! $head->active) {
                throw ValidationException::withMessages(['head_id' => 'The salary head is already inactive. Deactivation cannot be undone.']);
            }
            $head->forceFill(['active' => false, 'deactivated_at' => now(), 'deactivated_by_user_id' => $actorId])->save();
            $this->audit($companyId, AuditEvent::SUBJECT_PAY_COMPONENT, (string) $head->id, AuditEvent::ACTION_PAY_COMPONENT_DEACTIVATED, ['active' => true], ['active' => false], $reason);

            return $head->refresh();
        });
    }

    private function lockedHead(string $companyId, string $headId): PayComponent
    {
        $head = PayComponent::query()->where('company_id', $companyId)->where('id', $headId)->lockForUpdate()->first();
        if (! $head instanceof PayComponent) {
            throw ValidationException::withMessages(['head_id' => 'The salary head is not in this company.']);
        }

        return $head;
    }

    /**
     * Runs the whole transaction, including its commit, and translates database failures safely (D6).
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function guarded(callable $work): mixed
    {
        try {
            return DB::transaction(fn (): mixed => SalaryLockTimeout::within($work));
        } catch (QueryException|PDOException $error) {
            throw $this->errors->translate($error);
        }
    }

    /**
     * @param  array<string, mixed>|null  $previous
     * @param  array<string, mixed>  $new
     */
    private function audit(string $companyId, string $subjectKind, string $subjectId, string $action, ?array $previous, array $new, ?string $reason = null): void
    {
        app(EmployeeAuditTrail::class)->record($companyId, $subjectKind, $subjectId, $action, $previous, $new, $reason);
    }

    /**
     * Refuses any field the caller may not supply (company, creator, kind, payroll usage, activation, timestamps, ...).
     *
     * @param  array<string, mixed>  $input
     * @param  list<string>  $allowed
     */
    private function allowOnly(array $input, array $allowed): void
    {
        $refused = array_values(array_diff(array_keys($input), $allowed));
        if ($refused !== []) {
            throw ValidationException::withMessages(array_fill_keys($refused, 'This field cannot be supplied.'));
        }
    }

    private function kind(mixed $value): string
    {
        if (! in_array($value, [PayComponent::KIND_EARNING, PayComponent::KIND_DEDUCTION], true)) {
            throw ValidationException::withMessages(['kind' => 'The main category must be earning or deduction.']);
        }

        return $value;
    }

    private function code(mixed $value): string
    {
        $code = is_string($value) ? trim($value) : '';
        if (preg_match(self::CODE_PATTERN, $code) !== 1) {
            throw ValidationException::withMessages(['code' => 'The code must start with a capital letter and use only capital letters, digits and underscores (2-30 characters).']);
        }

        return $code;
    }

    private function name(mixed $value): string
    {
        $name = is_string($value) ? trim($value) : '';
        if ($name === '' || mb_strlen($name) > 120) {
            throw ValidationException::withMessages(['name' => 'A name of up to 120 characters is required.']);
        }

        return $name;
    }

    private function displayOrder(mixed $value): int
    {
        if (is_int($value) && $value >= 0) {
            return $value;
        }
        if (is_string($value) && preg_match('/^\d{1,6}$/', $value) === 1) {
            return (int) $value;
        }
        throw ValidationException::withMessages(['display_order' => 'The display order must be a whole number of zero or more.']);
    }

    private function reason(string $reason): string
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'A reason of up to 500 characters is required.']);
        }

        return $reason;
    }

    private function identifier(mixed $value, string $field): string
    {
        if (! is_string($value) || preg_match('/^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$/', $value) !== 1) {
            throw ValidationException::withMessages([$field => 'A valid identifier is required.']);
        }

        return $value;
    }

    private function actorId(): string
    {
        $actorId = Auth::id();
        if (! is_string($actorId) || $actorId === '') {
            throw ValidationException::withMessages(['acting_user_id' => 'Salary structure changes require the acting user.']);
        }

        return $actorId;
    }
}
