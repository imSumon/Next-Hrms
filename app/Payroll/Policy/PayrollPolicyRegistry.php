<?php

namespace App\Payroll\Policy;

use App\Audit\EmployeeAuditTrail;
use App\Models\AuditEvent;
use App\Models\PayrollPolicyVersion;
use App\Payroll\Calculation\CalculationBasis;
use App\Payroll\SalaryLockTimeout;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PDOException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * PAY-M2A-S2: company-wise payroll policy versions (decision document sections
 * 28.2, 28.4 and 28.8).
 *
 * - A draft is created with Actual Calendar Days and no net rounding unless
 *   the caller chooses otherwise; at most one draft exists per company.
 * - Only a draft can be edited; every change needs the version's current
 *   revision (expected_revision), so a stale request gets a 409 and nothing is retried.
 * - Publishing freezes the configuration. The effective month must be the 1st
 *   of a month, later than the start of every period with a calculated or
 *   finalized run, and not already taken by another published version.
 * - Withdrawal needs a reason, and only a published version whose effective
 *   month is still in the future (company-local) and which no calculated or
 *   finalized run may have used can be withdrawn. Nothing is ever deleted.
 *
 * Every lifecycle action runs in one transaction with the five-second lock
 * timeout, holds the company's exclusive policy lock, locks the version row,
 * writes its audit event in the same transaction, and translates database
 * failures without exposing the driver message.
 */
class PayrollPolicyRegistry
{
    public const STALE_MESSAGE = 'The payroll policy changed since it was loaded. Reload and try again.';

    private const SETTINGS = ['effective_from', 'calculation_basis', 'round_net_to_whole_taka'];

    public function __construct(private PayrollPolicyDatabaseErrors $errors) {}

    /**
     * @return Collection<int, PayrollPolicyVersion>
     */
    public function versions(string $companyId): Collection
    {
        return PayrollPolicyVersion::query()->where('company_id', $companyId)->orderByDesc('version_number')->get();
    }

    public function find(string $companyId, string $versionId): PayrollPolicyVersion
    {
        $version = PayrollPolicyVersion::query()->where('company_id', $companyId)->where('id', $versionId)->first();
        if (! $version instanceof PayrollPolicyVersion) {
            throw new NotFoundHttpException('The payroll policy version was not found.');
        }

        return $version;
    }

    /**
     * @param  array<string, mixed>  $input  optional effective_from, calculation_basis, round_net_to_whole_taka
     */
    public function createDraft(string $companyId, array $input): PayrollPolicyVersion
    {
        $this->allowOnly($input, self::SETTINGS);
        $settings = [
            'effective_from' => array_key_exists('effective_from', $input) ? $this->effectiveFrom($input['effective_from'], true) : null,
            'calculation_basis' => array_key_exists('calculation_basis', $input) ? $this->basis($input['calculation_basis']) : CalculationBasis::CalendarDays->value,
            'round_net_to_whole_taka' => array_key_exists('round_net_to_whole_taka', $input) ? $this->flag($input['round_net_to_whole_taka']) : false,
        ];
        $actorId = $this->actorId();

        return $this->guarded($companyId, function () use ($companyId, $settings, $actorId): PayrollPolicyVersion {
            if (PayrollPolicyVersion::query()->where('company_id', $companyId)->where('state', PayrollPolicyVersion::STATE_DRAFT)->exists()) {
                throw ValidationException::withMessages(['request' => 'This company already has a draft payroll policy. Edit or publish it first.']);
            }
            $next = (int) PayrollPolicyVersion::query()->where('company_id', $companyId)->max('version_number') + 1;
            $version = PayrollPolicyVersion::query()->create($settings + [
                'company_id' => $companyId,
                'version_number' => $next,
                'created_by_user_id' => $actorId,
                'updated_by_user_id' => $actorId,
            ]);
            $this->audit($companyId, $version, AuditEvent::ACTION_PAYROLL_POLICY_DRAFT_CREATED, null, $settings);

            return $version->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $input  expected_revision plus any of effective_from, calculation_basis, round_net_to_whole_taka
     */
    public function updateDraft(string $companyId, string $versionId, array $input): PayrollPolicyVersion
    {
        $this->allowOnly($input, [...self::SETTINGS, 'expected_revision']);
        $expected = $this->expectedRevision($input);
        $changes = [];
        if (array_key_exists('effective_from', $input)) {
            $changes['effective_from'] = $this->effectiveFrom($input['effective_from'], true);
        }
        if (array_key_exists('calculation_basis', $input)) {
            $changes['calculation_basis'] = $this->basis($input['calculation_basis']);
        }
        if (array_key_exists('round_net_to_whole_taka', $input)) {
            $changes['round_net_to_whole_taka'] = $this->flag($input['round_net_to_whole_taka']);
        }
        if ($changes === []) {
            throw ValidationException::withMessages(['request' => 'Provide at least one policy setting to change.']);
        }
        $actorId = $this->actorId();

        return $this->guarded($companyId, function () use ($companyId, $versionId, $expected, $changes, $actorId): PayrollPolicyVersion {
            $version = $this->lockVersion($companyId, $versionId, $expected);
            if ($version->state !== PayrollPolicyVersion::STATE_DRAFT) {
                throw ValidationException::withMessages(['request' => 'Only a draft payroll policy can be edited. Published configuration never changes.']);
            }
            $current = $this->settings($version);
            $previous = [];
            $new = [];
            foreach ($changes as $field => $value) {
                if ($current[$field] !== $value) {
                    $previous[$field] = $current[$field];
                    $new[$field] = $value;
                }
            }
            if ($new === []) {
                return $version;
            }
            $version->forceFill($new + ['updated_by_user_id' => $actorId, 'updated_at' => now(), 'revision' => $version->revision + 1])->save();
            $this->audit($companyId, $version, AuditEvent::ACTION_PAYROLL_POLICY_DRAFT_UPDATED, $previous, $new);

            return $version->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $input  expected_revision
     */
    public function publish(string $companyId, string $versionId, array $input): PayrollPolicyVersion
    {
        $this->allowOnly($input, ['expected_revision']);
        $expected = $this->expectedRevision($input);
        $actorId = $this->actorId();

        return $this->guarded($companyId, function () use ($companyId, $versionId, $expected, $actorId): PayrollPolicyVersion {
            $version = $this->lockVersion($companyId, $versionId, $expected);
            if ($version->state !== PayrollPolicyVersion::STATE_DRAFT) {
                throw ValidationException::withMessages(['request' => 'Only a draft payroll policy can be published.']);
            }
            $settings = $this->settings($version);
            if ($settings['effective_from'] === null) {
                throw ValidationException::withMessages(['effective_from' => 'Choose the effective month before publishing.']);
            }
            $this->effectiveFrom($settings['effective_from'], false);
            $this->basis($settings['calculation_basis']);
            $latestUsed = $this->latestCalculatedPeriodStart($companyId);
            if ($latestUsed !== null && $settings['effective_from'] <= $latestUsed) {
                throw ValidationException::withMessages(['effective_from' => 'The effective month must be later than '.$latestUsed.', the start of the latest payroll period with a calculated or finalized run.']);
            }
            $taken = PayrollPolicyVersion::query()->where('company_id', $companyId)->where('state', PayrollPolicyVersion::STATE_PUBLISHED)
                ->whereDate('effective_from', $settings['effective_from'])->exists();
            if ($taken) {
                throw ValidationException::withMessages(['effective_from' => 'A published payroll policy already starts in this month.']);
            }
            $version->forceFill([
                'state' => PayrollPolicyVersion::STATE_PUBLISHED,
                'published_by_user_id' => $actorId,
                'published_at' => now(),
                'revision' => $version->revision + 1,
            ])->save();
            $this->audit($companyId, $version, AuditEvent::ACTION_PAYROLL_POLICY_PUBLISHED, ['state' => PayrollPolicyVersion::STATE_DRAFT], ['state' => PayrollPolicyVersion::STATE_PUBLISHED] + $settings);

            return $version->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $input  expected_revision, reason
     */
    public function withdraw(string $companyId, string $versionId, array $input): PayrollPolicyVersion
    {
        $this->allowOnly($input, ['expected_revision', 'reason']);
        $expected = $this->expectedRevision($input);
        $reason = $this->reason($input['reason'] ?? null);
        $actorId = $this->actorId();

        return $this->guarded($companyId, function () use ($companyId, $versionId, $expected, $reason, $actorId): PayrollPolicyVersion {
            $version = $this->lockVersion($companyId, $versionId, $expected);
            if ($version->state !== PayrollPolicyVersion::STATE_PUBLISHED) {
                throw ValidationException::withMessages(['request' => 'Only a published payroll policy can be withdrawn.']);
            }
            $effectiveFrom = $version->effective_from->format('Y-m-d');
            if ($effectiveFrom <= $this->companyToday($companyId)) {
                throw ValidationException::withMessages(['request' => 'Only a payroll policy whose effective month has not started can be withdrawn.']);
            }
            if ($this->usedFrom($companyId, $effectiveFrom)) {
                throw ValidationException::withMessages(['request' => 'This payroll policy may already be used by a calculated or finalized payroll run, so it cannot be withdrawn.']);
            }
            $version->forceFill([
                'state' => PayrollPolicyVersion::STATE_WITHDRAWN,
                'withdrawn_by_user_id' => $actorId,
                'withdrawn_at' => now(),
                'withdrawal_reason' => $reason,
                'revision' => $version->revision + 1,
            ])->save();
            $this->audit($companyId, $version, AuditEvent::ACTION_PAYROLL_POLICY_WITHDRAWN, ['state' => PayrollPolicyVersion::STATE_PUBLISHED], ['state' => PayrollPolicyVersion::STATE_WITHDRAWN], $reason);

            return $version->refresh();
        });
    }

    /**
     * @return array{effective_from: ?string, calculation_basis: string, round_net_to_whole_taka: bool}
     */
    public function settings(PayrollPolicyVersion $version): array
    {
        return [
            'effective_from' => $version->effective_from?->format('Y-m-d'),
            'calculation_basis' => (string) $version->calculation_basis,
            'round_net_to_whole_taka' => (bool) $version->round_net_to_whole_taka,
        ];
    }

    private function lockVersion(string $companyId, string $versionId, int $expected): PayrollPolicyVersion
    {
        $version = PayrollPolicyVersion::query()->where('company_id', $companyId)->where('id', $versionId)->lockForUpdate()->first();
        if (! $version instanceof PayrollPolicyVersion) {
            throw new NotFoundHttpException('The payroll policy version was not found.');
        }
        if ((int) $version->revision !== $expected) {
            throw new ConflictHttpException(self::STALE_MESSAGE);
        }

        return $version;
    }

    /**
     * The start of the latest payroll period with a calculated or finalized run (the same rule as the database guard).
     */
    private function latestCalculatedPeriodStart(string $companyId): ?string
    {
        $start = DB::table('payroll_runs as r')
            ->join('payroll_periods as p', fn ($join) => $join->on('p.company_id', '=', 'r.company_id')->on('p.id', '=', 'r.payroll_period_id'))
            ->where('r.company_id', $companyId)
            ->where(fn ($query) => $query->whereNotNull('r.calculated_at')->orWhereIn('r.run_state', ['draft', 'finalized', 'superseded']))
            ->max('p.period_start');

        return $start === null ? null : substr((string) $start, 0, 10);
    }

    /**
     * R-S2-02 (D-S2-05): the company-local date from the same database function the guard trigger
     * uses (the attendance-policy time zone; without one, the latest date anywhere, UTC+14).
     * The server's time zone and the application time zone are never substituted.
     */
    public function companyToday(string $companyId): string
    {
        return substr((string) DB::selectOne('select payroll_policy_company_today(?) as today', [$companyId])->today, 0, 10);
    }

    private function usedFrom(string $companyId, string $effectiveFrom): bool
    {
        $latest = $this->latestCalculatedPeriodStart($companyId);

        return $latest !== null && $latest >= $effectiveFrom;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function guarded(string $companyId, callable $work): mixed
    {
        try {
            return DB::transaction(fn (): mixed => SalaryLockTimeout::within(function () use ($companyId, $work): mixed {
                PayrollPolicyLock::exclusive($companyId);

                return $work();
            }));
        } catch (QueryException|PDOException $error) {
            throw $this->errors->translate($error);
        }
    }

    /**
     * @param  array<string, mixed>|null  $previous
     * @param  array<string, mixed>  $new
     */
    private function audit(string $companyId, PayrollPolicyVersion $version, string $action, ?array $previous, array $new, ?string $reason = null): void
    {
        app(EmployeeAuditTrail::class)->record($companyId, AuditEvent::SUBJECT_PAYROLL_POLICY_VERSION, (string) $version->id, $action, $previous, $new + ['version_number' => (int) $version->version_number], $reason);
    }

    /**
     * Unknown or system-set fields are refused under the fixed key "request"; client field names are never echoed.
     *
     * @param  array<string, mixed>  $input
     * @param  list<string>  $allowed
     */
    private function allowOnly(array $input, array $allowed): void
    {
        if (array_diff(array_keys($input), $allowed) !== []) {
            throw ValidationException::withMessages(['request' => 'The request contains a field that cannot be supplied.']);
        }
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function expectedRevision(array $input): int
    {
        $value = $input['expected_revision'] ?? null;
        if (! is_int($value) || $value < 1) {
            throw ValidationException::withMessages(['expected_revision' => 'The current revision (a positive whole number) is required.']);
        }

        return $value;
    }

    private function effectiveFrom(mixed $value, bool $nullable): ?string
    {
        if ($value === null && $nullable) {
            return null;
        }
        $date = is_string($value) && preg_match('/^\d{4}-\d{2}-01$/', $value) === 1 ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw ValidationException::withMessages(['effective_from' => 'The effective date must be the first day of a month (YYYY-MM-01).']);
        }

        return $value;
    }

    private function basis(mixed $value): string
    {
        $basis = is_string($value) ? CalculationBasis::tryFrom($value) : null;
        if ($basis === null) {
            throw ValidationException::withMessages(['calculation_basis' => 'The calculation basis must be calendar_days or fixed_30.']);
        }

        return $basis->value;
    }

    private function flag(mixed $value): bool
    {
        if (! is_bool($value)) {
            throw ValidationException::withMessages(['round_net_to_whole_taka' => 'Whole-taka net rounding must be true or false.']);
        }

        return $value;
    }

    private function reason(mixed $value): string
    {
        $reason = is_string($value) ? trim($value) : '';
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'A reason of up to 500 characters is required.']);
        }

        return $reason;
    }

    private function actorId(): string
    {
        $actorId = Auth::id();
        if (! is_string($actorId) || $actorId === '') {
            throw ValidationException::withMessages(['acting_user_id' => 'Payroll policy changes require the acting user.']);
        }

        return $actorId;
    }
}
