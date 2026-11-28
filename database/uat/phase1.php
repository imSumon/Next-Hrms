<?php

/**
 * Phase 1 integrated attendance and leave UAT manifest. Applied only by
 * `php artisan hrms:uat-provision` and `php artisan hrms:uat-attendance-policy-fields`.
 * It names UAT companies by code, never client companies, and holds no
 * credentials: passwords are generated when a user is created.
 *
 * Grant keys: punch_recording_writer, leave_position_writer,
 * leave_balance_confirmer, leave_request_submitter, leave_cancellation_reviewer,
 * leave_approver:<level>, attendance:<action_key>.
 */
return [
    'source_system' => 'uat_phase1',

    'companies' => [
        'UAT-ATL' => ['name' => 'UAT Attendance Leave Co.', 'leave_approval_levels' => 1],
        'UAT-ISO' => ['name' => 'UAT Isolation Co.'],
    ],

    'users' => [
        ['key' => 'U1', 'name' => 'UAT HR Manager', 'email' => 'uat.hr@example.test', 'company' => 'UAT-ATL', 'flags' => ['manage_employees', 'manage_organization_masters'], 'grants' => ['attendance:manage_attendance_setup', 'attendance:manage_roster', 'leave_position_writer', 'leave_request_submitter']],
        ['key' => 'U2', 'name' => 'UAT Balance Confirmer', 'email' => 'uat.confirmer@example.test', 'company' => 'UAT-ATL', 'flags' => [], 'grants' => ['leave_balance_confirmer']],
        ['key' => 'U3', 'name' => 'UAT Leave Approver', 'email' => 'uat.approver@example.test', 'company' => 'UAT-ATL', 'flags' => [], 'grants' => ['leave_approver:1', 'leave_cancellation_reviewer']],
        ['key' => 'U4', 'name' => 'UAT Attendance Operator', 'email' => 'uat.operator@example.test', 'company' => 'UAT-ATL', 'flags' => [], 'grants' => ['punch_recording_writer']],
        ['key' => 'U5', 'name' => 'UAT Payroll Operator', 'email' => 'uat.payroll@example.test', 'company' => 'UAT-ATL', 'flags' => [], 'grants' => ['attendance:finalize_attendance_period', 'attendance:reopen_attendance_period', 'attendance:handoff_attendance_period', 'attendance:consume_attendance_handoff']],
        ['key' => 'U6', 'name' => 'UAT Attendance Reviewer', 'email' => 'uat.resolver@example.test', 'company' => 'UAT-ATL', 'flags' => [], 'grants' => ['punch_recording_writer', 'attendance:review_missing_punch', 'attendance:resolve_attendance_leave_conflict']],
        ['key' => 'U7', 'name' => 'UAT Employee E01', 'email' => 'uat.e01@example.test', 'company' => 'UAT-ATL', 'flags' => [], 'grants' => []],
        ['key' => 'U8', 'name' => 'UAT Employee E02', 'email' => 'uat.e02@example.test', 'company' => 'UAT-ATL', 'flags' => [], 'grants' => []],
        ['key' => 'U9', 'name' => 'UAT Employee E03', 'email' => 'uat.e03@example.test', 'company' => 'UAT-ATL', 'flags' => [], 'grants' => []],
        ['key' => 'U10', 'name' => 'UAT Employee E04', 'email' => 'uat.e04@example.test', 'company' => 'UAT-ATL', 'flags' => [], 'grants' => []],
        ['key' => 'U11', 'name' => 'UAT Employee E05', 'email' => 'uat.e05@example.test', 'company' => 'UAT-ATL', 'flags' => [], 'grants' => []],
        ['key' => 'U12', 'name' => 'UAT Isolation Operator', 'email' => 'uat.outsider@example.test', 'company' => 'UAT-ISO', 'flags' => [], 'grants' => ['punch_recording_writer', 'attendance:manage_attendance_setup']],
    ],

    'attendance_policy_fields' => [
        'UAT-ATL' => ['non_working_status_code' => 'O', 'non_working_attended_status_code' => 'OW', 'correction_fields' => 'status_code', 'missing_punch_requests' => true],
        'UAT-ISO' => ['non_working_status_code' => 'O', 'non_working_attended_status_code' => 'OW', 'correction_fields' => 'status_code', 'missing_punch_requests' => true],
    ],
];
