<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttendancePayrollActionGrant extends Model
{
    public const FINALIZE_PERIOD = 'finalize_attendance_period';

    public const REOPEN_PERIOD = 'reopen_attendance_period';

    public const HANDOFF_PERIOD = 'handoff_attendance_period';

    public const REVIEW_MISSING_PUNCH = 'review_missing_punch';

    public const CONSUME_HANDOFF = 'consume_attendance_handoff';

    public const MANAGE_ATTENDANCE_SETUP = 'manage_attendance_setup';

    public const MANAGE_ROSTER = 'manage_roster';

    public const RESOLVE_LEAVE_CONFLICT = 'resolve_attendance_leave_conflict';

    /** Step 19B M4-B4C: approve an HR decision artifact for initial employment facts. */
    public const APPROVE_INITIAL_EMPLOYMENT_FACTS = 'approve_initial_employment_facts';

    /** ATT-CALC-UAT-09 (P2): independently approve or reject a punch attribution. Never granted automatically. */
    public const REVIEW_PUNCH_ATTRIBUTION = 'review_punch_attribution';

    /** PAY-M1a (PAY-Q8, DQ-4): read and write company salary structure. Never granted automatically. */
    public const MANAGE_SALARY_STRUCTURE = 'manage_salary_structure';

    /** PAY-M2A (U1): maintain the company payroll policy. Never granted automatically. */
    public const MANAGE_PAYROLL_POLICY = 'manage_payroll_policy';

    /** ATT-FIX-01C (H9): independently approve or reject an attendance status correction. Never granted automatically. */
    public const DECIDE_ATTENDANCE_CORRECTION = 'decide_attendance_correction';

    /**
     * @var list<string>
     */
    public const ACTIONS = [
        self::FINALIZE_PERIOD,
        self::REOPEN_PERIOD,
        self::HANDOFF_PERIOD,
        self::REVIEW_MISSING_PUNCH,
        self::CONSUME_HANDOFF,
        self::MANAGE_ATTENDANCE_SETUP,
        self::MANAGE_ROSTER,
        self::RESOLVE_LEAVE_CONFLICT,
        self::APPROVE_INITIAL_EMPLOYMENT_FACTS,
        self::REVIEW_PUNCH_ATTRIBUTION,
        self::MANAGE_SALARY_STRUCTURE,
        self::MANAGE_PAYROLL_POLICY,
        self::DECIDE_ATTENDANCE_CORRECTION,
    ];

    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = null;

    protected $fillable = [
        'company_id',
        'user_id',
        'action_key',
        'authorized_at',
    ];

    protected function casts(): array
    {
        return [
            'authorized_at' => 'datetime',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
