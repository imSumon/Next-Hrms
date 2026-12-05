<?php

namespace App\Models;

use App\Models\Concerns\HasCanonicalUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

class AuditEvent extends Model
{
    use HasCanonicalUlid;

    public const UPDATED_AT = null;

    public const SUBJECT_EMPLOYEE = 'employee';

    public const SUBJECT_EPISODE = 'employment_episode';

    public const ACTION_EMPLOYEE_CREATED = 'employee_created';

    public const ACTION_DISPLAY_NAME_UPDATED = 'display_name_updated';

    public const ACTION_EPISODE_CREATED = 'episode_created';

    public const ACTION_EPISODE_UPDATED = 'episode_updated';

    public const SUBJECT_DEPARTMENT = 'department';

    public const SUBJECT_DESIGNATION = 'designation';

    public const ACTION_DEPARTMENT_CREATED = 'department_created';

    public const ACTION_DESIGNATION_CREATED = 'designation_created';

    public const SUBJECT_BRANCH = 'branch';

    public const SUBJECT_LOCATION_NODE = 'location_node';

    public const ACTION_BRANCH_CREATED = 'branch_created';

    public const ACTION_LOCATION_NODE_CREATED = 'location_node_created';

    public const ACTION_EMPLOYMENT_ASSIGNMENT_STARTED = 'employment_assignment_started';

    public const ACTION_EMPLOYMENT_ASSIGNMENT_ENDED = 'employment_assignment_ended';

    public const SUBJECT_INITIAL_DEPARTMENT_APPROVAL = 'initial_department_approval';

    public const ACTION_INITIAL_DEPARTMENT_APPROVAL_RECORDED = 'initial_department_approval_recorded';

    public const ACTION_INITIAL_DEPARTMENT_APPROVAL_REVOKED = 'initial_department_approval_revoked';

    public const ACTION_INITIAL_DEPARTMENT_IMPORT_APPLIED = 'initial_department_import_applied';

    public const ACTION_MEMBERSHIP_PROVISIONED = 'membership_provisioned';

    /** UAT-LOGIN-01: a local test-database-only demo sign-in of a Phase 1 UAT account. */
    public const ACTION_UAT_DEMO_LOGIN = 'uat_demo_login';

    public const ACTION_UAT_QUICK_LOGIN = 'uat_quick_login';

    public const ACTION_MEMBERSHIP_DEACTIVATED = 'membership_deactivated';

    /**
     * PAY-M1c-T1D-1S: a guarded reset of a user's password, recorded once per
     * affected company membership. Built only by App\Audit\UserPasswordResetAudit;
     * never carries a password, hash or remember token.
     */
    public const ACTION_USER_PASSWORD_RESET = 'user_password_reset';

    public const SUBJECT_ATTENDANCE_PAYROLL_ACTION_GRANT = 'attendance_payroll_action_grant';

    public const ACTION_ATTENDANCE_PAYROLL_ACTION_GRANTED = 'attendance_payroll_action_granted';

    public const ACTION_ATTENDANCE_PAYROLL_ACTION_REVOKED = 'attendance_payroll_action_revoked';

    public const ACTION_NAME_UPDATED = 'name_updated';

    public const ACTION_STATUS_UPDATED = 'status_updated';

    public const SUBJECT_LEAVE_TYPE = 'leave_type';

    public const ACTION_LEAVE_TYPE_CREATED = 'leave_type_created';

    public const SUBJECT_LEAVE_POSITION = 'leave_position';

    public const SUBJECT_LEAVE_POSITION_MOVEMENT = 'leave_position_movement';

    public const ACTION_LEAVE_POSITION_CREATED = 'leave_position_created';

    public const ACTION_LEAVE_POSITION_UPDATED = 'leave_position_updated';

    public const ACTION_LEAVE_MOVEMENT_RECORDED = 'leave_movement_recorded';

    public const ACTION_LEAVE_POSITION_CONFIRMED = 'leave_position_confirmed';

    public const SUBJECT_LEAVE_BALANCE_CONFIRMER = 'leave_balance_confirmer';

    public const ACTION_LEAVE_BALANCE_CONFIRMER_GRANTED = 'leave_balance_confirmer_granted';

    public const ACTION_LEAVE_BALANCE_CONFIRMER_REVOKED = 'leave_balance_confirmer_revoked';

    public const SUBJECT_LEAVE_REQUEST = 'leave_request';

    public const ACTION_LEAVE_REQUEST_SUBMITTED = 'leave_request_submitted';

    public const ACTION_LEAVE_REQUEST_STEP_APPROVED = 'leave_request_step_approved';

    public const ACTION_LEAVE_REQUEST_APPROVED = 'leave_request_approved';

    public const ACTION_LEAVE_REQUEST_REJECTED = 'leave_request_rejected';

    public const ACTION_LEAVE_REQUEST_WITHDRAWN = 'leave_request_withdrawn';

    public const SUBJECT_LEAVE_GRANT = 'leave_grant';

    public const ACTION_LEAVE_APPROVER_GRANTED = 'leave_approver_granted';

    public const ACTION_LEAVE_APPROVER_REVOKED = 'leave_approver_revoked';

    public const ACTION_LEAVE_REQUEST_SUBMITTER_GRANTED = 'leave_request_submitter_granted';

    public const ACTION_LEAVE_REQUEST_SUBMITTER_REVOKED = 'leave_request_submitter_revoked';

    public const SUBJECT_LEAVE_APPROVAL_SETTING = 'leave_approval_setting';

    public const ACTION_LEAVE_APPROVAL_LEVELS_SET = 'leave_approval_levels_set';

    public const SUBJECT_LEAVE_CANCELLATION = 'leave_cancellation_request';

    public const ACTION_LEAVE_CANCELLATION_REQUESTED = 'leave_cancellation_requested';

    public const ACTION_LEAVE_CANCELLATION_WITHDRAWN = 'leave_cancellation_withdrawn';

    public const ACTION_LEAVE_CANCELLATION_APPROVED = 'leave_cancellation_approved';

    public const ACTION_LEAVE_CANCELLATION_REJECTED = 'leave_cancellation_rejected';

    public const ACTION_LEAVE_REQUEST_CANCELLED = 'leave_request_cancelled';

    public const ACTION_LEAVE_CANCELLATION_REVIEWER_GRANTED = 'leave_cancellation_reviewer_granted';

    public const ACTION_LEAVE_CANCELLATION_REVIEWER_REVOKED = 'leave_cancellation_reviewer_revoked';

    public const SUBJECT_ATTENDANCE_LEAVE_IMPACT = 'attendance_leave_impact';

    public const ACTION_LEAVE_IMPACT_CORRECTION_KEPT = 'leave_impact_correction_kept';

    public const ACTION_LEAVE_IMPACT_CORRECTION_SUPERSEDED = 'leave_impact_correction_superseded';

    public const SUBJECT_ATTENDANCE_LEAVE_STATUS_CODE = 'attendance_leave_status_code';

    public const ACTION_ATTENDANCE_LEAVE_STATUS_CODE_SAVED = 'attendance_leave_status_code_saved';

    public const ACTION_ATTENDANCE_COMBINED_LEAVE_STATUS_SAVED = 'attendance_combined_leave_status_saved';

    public const SUBJECT_PUNCH_EVENT = 'punch_event';

    public const SUBJECT_PUNCH_IDENTITY = 'punch_identity';

    public const ACTION_PUNCH_EVENT_RECORDED = 'punch_event_recorded';

    public const ACTION_PUNCH_IDENTITY_RECORDED = 'punch_identity_recorded';

    public const ACTION_PUNCH_IDENTITY_EFFECTIVE_FROM_MOVED_EARLIER = 'punch_identity_effective_from_moved_earlier';

    public const ACTION_PUNCH_IDENTITY_REGISTERED = 'punch_identity_registered';

    public const ACTION_PUNCH_IDENTITY_ENDED = 'punch_identity_ended';

    public const SUBJECT_ATTENDANCE_POLICY = 'attendance_policy';

    public const SUBJECT_SHIFT = 'shift';

    public const SUBJECT_SHIFT_VERSION = 'shift_version';

    public const SUBJECT_SHIFT_ASSIGNMENT = 'shift_assignment';

    public const ACTION_ATTENDANCE_POLICY_CREATED = 'attendance_policy_created';

    public const ACTION_ATTENDANCE_POLICY_UPDATED = 'attendance_policy_updated';

    public const ACTION_SHIFT_CREATED = 'shift_created';

    public const ACTION_SHIFT_VERSION_ADDED = 'shift_version_added';

    public const ACTION_SHIFT_VERSION_CLOSED = 'shift_version_closed';

    public const ACTION_DEFAULT_SHIFT_ASSIGNED = 'default_shift_assigned';

    public const ACTION_SCHEDULE_RULE_UPDATED = 'schedule_rule_updated';

    public const ACTION_DEPARTMENT_ASSIGNED = 'department_assigned';

    public const SUBJECT_COMPANY_MEMBERSHIP = 'company_membership';

    public const ACTION_MEMBER_EMPLOYEE_LINKED = 'member_employee_linked';

    public const ACTION_SHIFT_ASSIGNMENT_CREATED = 'shift_assignment_created';

    public const ACTION_SHIFT_ASSIGNMENT_ENDED = 'shift_assignment_ended';

    public const SUBJECT_ROSTER_ENTRY = 'roster_entry';

    public const ACTION_ROSTER_ENTRY_SAVED = 'roster_entry_saved';

    public const ACTION_ROSTER_ENTRY_DISCARDED = 'roster_entry_discarded';

    public const ACTION_ROSTER_ENTRY_PUBLISHED = 'roster_entry_published';

    public const SUBJECT_ROSTER_MONTH = 'roster_month';

    public const ACTION_ROSTER_MONTH_LOCKED = 'roster_month_locked';

    public const ACTION_ROSTER_MONTH_REOPENED = 'roster_month_reopened';

    public const SUBJECT_CALENDAR_DAY = 'attendance_calendar_day';

    public const SUBJECT_WEEKLY_OFF_RULE = 'attendance_weekly_off_rule';

    public const ACTION_CALENDAR_DAY_SAVED = 'calendar_day_saved';

    public const ACTION_CALENDAR_DAY_REMOVED = 'calendar_day_removed';

    public const ACTION_WEEKLY_OFF_RULE_ADDED = 'weekly_off_rule_added';

    public const ACTION_WEEKLY_OFF_RULE_ENDED = 'weekly_off_rule_ended';

    public const ACTION_WEEKLY_OFF_RULE_REMOVED = 'weekly_off_rule_removed';

    public const SUBJECT_PUNCH_WINDOW_DEFAULT = 'attendance_punch_window_default';

    public const ACTION_PUNCH_WINDOW_DEFAULT_ADDED = 'punch_window_default_added';

    public const ACTION_PUNCH_WINDOW_DEFAULT_ENDED = 'punch_window_default_ended';

    public const ACTION_EMPLOYEE_MANAGEMENT_GRANTED = 'employee_management_granted';

    public const ACTION_EMPLOYEE_MANAGEMENT_REVOKED = 'employee_management_revoked';

    public const SUBJECT_ATTENDANCE_RECALCULATION = 'attendance_recalculation';

    public const ACTION_ATTENDANCE_RECALCULATION_COMPLETED = 'attendance_recalculation_completed';

    public const SUBJECT_ATTENDANCE_BATCH = 'attendance_batch';

    public const ACTION_ATTENDANCE_BATCH_PROCESSED = 'attendance_batch_processed';

    public const SUBJECT_PAYROLL_PERIOD = 'payroll_period';

    public const SUBJECT_PAYROLL_RUN = 'payroll_run';

    public const ACTION_PAYROLL_PERIOD_CREATED = 'payroll_period_created';

    public const ACTION_PAYROLL_RUN_CREATED = 'payroll_run_created';

    /** ATT-CALC-UAT-09: audited punch attribution (P1-P3). */
    public const SUBJECT_PUNCH_ATTRIBUTION = 'attendance_punch_attribution';

    public const ACTION_PUNCH_ATTRIBUTION_SUBMITTED = 'attendance_punch_attribution_submitted';

    public const ACTION_PUNCH_ATTRIBUTION_APPROVED = 'attendance_punch_attribution_approved';

    public const ACTION_PUNCH_ATTRIBUTION_REJECTED = 'attendance_punch_attribution_rejected';

    public const ACTION_PUNCH_ATTRIBUTION_SELF_REVIEW_REFUSED = 'attendance_punch_attribution_self_review_refused';

    /** PAY-M1b-2A: salary structure subcategories and salary heads (decision document section 18). */
    public const SUBJECT_PAY_SUBCATEGORY = 'pay_subcategory';

    public const ACTION_PAY_SUBCATEGORY_CREATED = 'pay_subcategory_created';

    public const ACTION_PAY_SUBCATEGORY_DEACTIVATED = 'pay_subcategory_deactivated';

    /** PAY-M1c-3A (D-M1c-01): audited name or display-order correction of a subcategory. */
    public const ACTION_PAY_SUBCATEGORY_UPDATED = 'pay_subcategory_updated';

    public const SUBJECT_PAY_COMPONENT = 'pay_component';

    public const ACTION_PAY_COMPONENT_CREATED = 'pay_component_created';

    public const ACTION_PAY_COMPONENT_UPDATED = 'pay_component_updated';

    public const ACTION_PAY_COMPONENT_DEACTIVATED = 'pay_component_deactivated';

    /** PAY-M1b-2B: employee salary assignment versions (decision document sections 18 and 20). */
    public const SUBJECT_SALARY_ASSIGNMENT = 'salary_assignment';

    public const ACTION_SALARY_ASSIGNMENT_CREATED = 'salary_assignment_created';

    public const ACTION_SALARY_ASSIGNMENT_SUPERSEDED = 'salary_assignment_superseded';

    public const ACTION_SALARY_ASSIGNMENT_VOIDED = 'salary_assignment_voided';

    public const ACTION_SALARY_ASSIGNMENT_REACTIVATED = 'salary_assignment_reactivated';

    /** PAY-M2A-S2: company payroll policy versions (decision document sections 28.4 and 28.8). */
    public const SUBJECT_PAYROLL_POLICY_VERSION = 'payroll_policy_version';

    public const ACTION_PAYROLL_POLICY_DRAFT_CREATED = 'payroll_policy_draft_created';

    public const ACTION_PAYROLL_POLICY_DRAFT_UPDATED = 'payroll_policy_draft_updated';

    public const ACTION_PAYROLL_POLICY_PUBLISHED = 'payroll_policy_published';

    public const ACTION_PAYROLL_POLICY_WITHDRAWN = 'payroll_policy_withdrawn';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'company_id',
        'subject_kind',
        'subject_id',
        'action_kind',
        'acting_user_id',
        'acted_at',
        'previous_value',
        'new_value',
        'reason',
    ];

    protected function casts(): array
    {
        return [
            'acted_at' => 'datetime',
            'previous_value' => 'array',
            'new_value' => 'array',
        ];
    }

    public function actingUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acting_user_id');
    }

    public function actionLabel(): string
    {
        return match ($this->action_kind) {
            self::ACTION_EMPLOYEE_CREATED => 'Employee created',
            self::ACTION_DISPLAY_NAME_UPDATED => 'Display name updated',
            self::ACTION_EPISODE_CREATED => 'Employment episode created',
            self::ACTION_EPISODE_UPDATED => 'Employment episode updated',
            self::ACTION_USER_PASSWORD_RESET => 'User password reset',
            default => $this->action_kind,
        };
    }

    /**
     * @param  array<string, mixed>|null  $values
     * @return list<string>
     */
    public function valueLines(?array $values): array
    {
        if ($values === null) {
            return [];
        }

        $labels = [
            'employee_code' => 'Employee code',
            'display_name' => 'Display name',
            'joining_date' => 'Joining date',
            'last_working_date' => 'Last working date',
            'episode_status' => 'Status',
        ];
        $lines = [];

        foreach ($labels as $key => $label) {
            if (! array_key_exists($key, $values)) {
                continue;
            }

            $value = $values[$key];
            $lines[] = $label.': '.($value === null || $value === '' ? '—' : $value);
        }

        return $lines;
    }

    /**
     * @return Collection<int, self>
     */
    public static function forEmployee(Employee $employee): Collection
    {
        $episodeIds = $employee->episodes->pluck('id');

        return self::query()
            ->where('company_id', $employee->company_id)
            ->where(function ($query) use ($employee, $episodeIds) {
                $query->where(function ($employeeEvents) use ($employee) {
                    $employeeEvents->where('subject_kind', self::SUBJECT_EMPLOYEE)
                        ->where('subject_id', $employee->id);
                })->orWhere(function ($episodeEvents) use ($episodeIds) {
                    $episodeEvents->where('subject_kind', self::SUBJECT_EPISODE)
                        ->whereIn('subject_id', $episodeIds);
                });
            })
            ->with('actingUser')
            ->orderBy('acted_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * @return Collection<int, self>
     */
    public static function displayNameChangesFor(string $companyId, string $employeeId): Collection
    {
        return self::query()
            ->where('company_id', $companyId)
            ->where('subject_kind', self::SUBJECT_EMPLOYEE)
            ->where('subject_id', $employeeId)
            ->where('action_kind', self::ACTION_DISPLAY_NAME_UPDATED)
            ->with('actingUser')
            ->orderBy('acted_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * @return Collection<int, self>
     */
    public static function masterChangesFor(string $companyId, string $subjectKind, string $subjectId): Collection
    {
        return self::query()
            ->where('company_id', $companyId)
            ->where('subject_kind', $subjectKind)
            ->where('subject_id', $subjectId)
            ->whereIn('action_kind', [self::ACTION_NAME_UPDATED, self::ACTION_STATUS_UPDATED])
            ->with('actingUser')
            ->orderBy('acted_at')
            ->orderBy('id')
            ->get();
    }
}
