<?php

namespace App\Models;

use App\Models\Concerns\HasCanonicalUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * PAY-M1a: one component amount within a salary version. Write-once: the
 * database locks the parent assignment, refuses lines beyond its declared
 * line_count, and refuses every update and delete. monthly_amount is
 * numeric(14,2) and is cast to a two-decimal string, never a float (PAY-Q5).
 */
class EmployeeSalaryAssignmentLine extends Model
{
    use HasCanonicalUlid;

    public $incrementing = false;

    public $timestamps = false;

    protected $table = 'employee_salary_assignment_lines';

    protected $keyType = 'string';

    protected $fillable = [
        'company_id',
        'salary_assignment_id',
        'pay_component_id',
        'monthly_amount',
    ];

    protected function casts(): array
    {
        return [
            'monthly_amount' => 'decimal:2',
            'created_at' => 'datetime',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Company consistency is enforced by the composite foreign key (company_id, salary_assignment_id).
     */
    public function assignment(): BelongsTo
    {
        return $this->belongsTo(EmployeeSalaryAssignment::class, 'salary_assignment_id');
    }

    /**
     * Company consistency is enforced by the composite foreign key (company_id, pay_component_id).
     */
    public function component(): BelongsTo
    {
        return $this->belongsTo(PayComponent::class, 'pay_component_id');
    }
}
