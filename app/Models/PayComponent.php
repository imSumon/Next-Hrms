<?php

namespace App\Models;

use App\Models\Concerns\HasCanonicalUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * PAY-M1a: one company pay component (PAY-Q7). The database freezes code,
 * kind and calculation, makes deactivation one-way, and refuses deletes.
 * created_at and updated_at are set by the database (audit metadata only).
 */
class PayComponent extends Model
{
    use HasCanonicalUlid;

    public const KIND_EARNING = 'earning';

    public const KIND_DEDUCTION = 'deduction';

    public const CALCULATION_FIXED_MONTHLY = 'fixed_monthly';

    public const CALCULATION_PRORATED = 'prorated_by_payable_days';

    /** PAY-M1b-1 payroll usage, derived from purpose by the database (decision document section 18). */
    public const USAGE_RECURRING_SALARY = 'recurring_salary';

    public const USAGE_APPROVED_FLAT_INPUT = 'approved_flat_input';

    public const USAGE_CLASSIFICATION_ONLY = 'classification_only';

    /**
     * PAY-M1b-1 system-defined purposes: purpose => [kind, payroll_usage]. The
     * database CHECK pay_components_purpose_mapping_chk is authoritative; this
     * mirror only lets callers supply the matching kind and usage.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const PURPOSES = [
        'fixed_pay' => [self::KIND_EARNING, self::USAGE_RECURRING_SALARY],
        'allowance' => [self::KIND_EARNING, self::USAGE_RECURRING_SALARY],
        'other_earning' => [self::KIND_EARNING, self::USAGE_RECURRING_SALARY],
        'fixed_deduction' => [self::KIND_DEDUCTION, self::USAGE_RECURRING_SALARY],
        'overtime' => [self::KIND_EARNING, self::USAGE_APPROVED_FLAT_INPUT],
        'bonus' => [self::KIND_EARNING, self::USAGE_CLASSIFICATION_ONLY],
        'loan_recovery' => [self::KIND_DEDUCTION, self::USAGE_CLASSIFICATION_ONLY],
        'statutory_deduction' => [self::KIND_DEDUCTION, self::USAGE_CLASSIFICATION_ONLY],
    ];

    public $incrementing = false;

    public $timestamps = false;

    protected $table = 'pay_components';

    protected $keyType = 'string';

    /**
     * Activation and deactivation fields are deliberately not mass assignable.
     */
    protected $fillable = [
        'company_id',
        'code',
        'name',
        'kind',
        'calculation',
        'display_order',
        'created_by_user_id',
        'subcategory_id',
        'purpose',
        'payroll_usage',
    ];

    protected function casts(): array
    {
        return [
            'display_order' => 'integer',
            'active' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'deactivated_at' => 'datetime',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Company and kind consistency is enforced by the composite foreign key (company_id, subcategory_id, kind).
     */
    public function subcategory(): BelongsTo
    {
        return $this->belongsTo(PaySubcategory::class, 'subcategory_id');
    }

    /**
     * Company consistency is enforced by the composite foreign key (company_id, pay_component_id).
     */
    public function lines(): HasMany
    {
        return $this->hasMany(EmployeeSalaryAssignmentLine::class, 'pay_component_id');
    }
}
