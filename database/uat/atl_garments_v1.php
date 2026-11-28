<?php

/**
 * UAT-01C garments-industry fixture for the Phase 1 UAT company UAT-ATL.
 * Applied only by `php artisan hrms:uat-seed-data` (preview by default).
 *
 * Synthetic data only: names, codes and cards are invented; no real employee
 * information, no credentials. Every record has a stable natural key, every
 * punch a deterministic source event id; nothing depends on the current time
 * or on randomness. Dates are Asia/Dhaka wall times.
 *
 * Supported through existing services: branch (master list), departments,
 * designations (master list only: employees cannot carry a designation while
 * employment assignments are disabled), employees with one Open episode and a
 * department, account links for E01-E05, the attendance policy (hybrid shift
 * rule), the company Attendance Punch Time Range, shifts with Shift-Specific
 * Punch Time, default shifts, the company calendar, punch cards, electronic
 * punch events (punch recording service, synthetic device source), October
 * published and December draft roster entries, one open attendance period,
 * leave types with attendance status codes.
 *
 * Not created (unsupported): units (no service), designation/branch/unit on
 * employees, leave positions and requests (UAT-01D). Not done (left to
 * role-based UAT): calculation, missing-punch and correction decisions,
 * outage-recovery import, period finalization and payroll handoff.
 */

$timezone = 'Asia/Dhaka';

$employees = [
    // code, name, department, designation label, default shift, joining date, card, linked UAT account
    ['ATL-1001', 'Rahim Uddin', 'CUT', 'Cutting Supervisor', 'G', '2024-01-15', 'ATL-C1001', null],
    ['ATL-1002', 'Karima Begum', 'CUT', 'Operator', 'A', '2024-03-01', 'ATL-C1002', null],
    ['ATL-1003', 'Jamal Hossain', 'CUT', 'Helper', 'A', '2025-02-10', 'ATL-C1003', null],
    ['ATL-1004', 'Nasrin Akter', 'SEW', 'Line Supervisor', 'G', '2023-11-20', 'ATL-C1004', null],
    ['ATL-1005', 'Shirin Akter', 'SEW', 'Operator', 'G', '2024-06-01', 'ATL-C1005', 'uat.e01@example.test'],
    ['ATL-1006', 'Rubina Khatun', 'SEW', 'Operator', 'G', '2024-08-12', 'ATL-C1006', 'uat.e02@example.test'],
    ['ATL-1007', 'Selina Parvin', 'SEW', 'Operator', 'G', '2025-01-05', 'ATL-C1007', 'uat.e03@example.test'],
    ['ATL-1008', 'Mitu Rani', 'SEW', 'Operator', 'G', '2025-04-14', 'ATL-C1008', 'uat.e04@example.test'],
    ['ATL-1009', 'Abdul Karim', 'SEW', 'Helper', 'G', '2025-07-01', 'ATL-C1009', null],
    ['ATL-1010', 'Fatema Khatun', 'FIN', 'Finishing Supervisor', 'G', '2023-09-01', 'ATL-C1010', null],
    ['ATL-1011', 'Sumi Akter', 'FIN', 'Operator', 'B', '2024-10-01', 'ATL-C1011', 'uat.e05@example.test'],
    ['ATL-1012', 'Monir Hossain', 'FIN', 'Helper', 'G', '2025-03-03', 'ATL-C1012', null],
    ['ATL-1013', 'Tania Sultana', 'QC', 'QC Inspector', 'G', '2024-02-19', 'ATL-C1013', null],
    ['ATL-1014', 'Habib Rahman', 'QC', 'QC Inspector', 'B', '2024-05-06', 'ATL-C1014', null],
    ['ATL-1015', 'Farhana Islam', 'HRA', 'HR Executive', 'O', '2023-06-01', 'ATL-C1015', null],
    ['ATL-1016', 'Sohel Rana', 'HRA', 'Attendance Clerk', 'O', '2024-09-15', 'ATL-C1016', null],
    ['ATL-1017', 'Mahbub Alam', 'ACC', 'Accountant', 'O', '2023-04-10', 'ATL-C1017', null],
    ['ATL-1018', 'Ruma Das', 'ACC', 'Accounts Officer', 'O', '2025-05-20', 'ATL-C1018', null],
    ['ATL-1019', 'Kamal Mia', 'SEC', 'Security Guard', 'SD', '2024-01-02', 'ATL-C1019', null],
    ['ATL-1020', 'Babul Mia', 'SEC', 'Security Guard', 'SN', '2024-01-02', 'ATL-C1020', null],
];

// Shift key => name, start, end, crosses midnight, minutes before start, minutes after end (null = company range).
$shifts = [
    'G' => ['UAT General', '08:00', '17:00', false, null, null],
    'O' => ['UAT Office', '09:00', '18:00', false, null, null],
    'A' => ['UAT Morning A (early)', '06:00', '14:00', false, 60, 120],
    'B' => ['UAT Evening B', '14:00', '22:00', false, null, null],
    'N' => ['UAT Night', '19:00', '03:00', true, null, null],
    'SD' => ['UAT Security Day', '07:00', '19:00', false, 30, 120],
    'SN' => ['UAT Security Night', '19:00', '07:00', true, 30, 120],
];

// Typical punch times per shift: in, out, out falls on the next calendar day.
$punchTimes = [
    'G' => ['07:55', '17:05', false],
    'O' => ['08:50', '18:05', false],
    'A' => ['05:50', '14:10', false],
    'B' => ['13:55', '22:05', false],
    'N' => ['18:55', '02:55', true],
    'SD' => ['06:50', '19:05', false],
    'SN' => ['18:50', '07:05', true],
];

// 2026-10-02 and 2026-10-09 are Fridays (weekly off); 10-09 is a working-day exception; 10-08 is a holiday.
$workingDates = ['2026-10-01', '2026-10-03', '2026-10-04', '2026-10-05', '2026-10-06', '2026-10-07', '2026-10-09', '2026-10-10', '2026-10-11', '2026-10-12', '2026-10-13', '2026-10-14'];

// Published October roster: [employee, shift] for every working date, plus single-date entries.
$publishedRoster = [];
foreach ($workingDates as $date) {
    $publishedRoster[] = ['ATL-1007', $date, 'B'];
    $publishedRoster[] = ['ATL-1008', $date, 'N'];
}
// S8: the night guard is rostered on the day shift right after a night shift (security handover).
$publishedRoster[] = ['ATL-1020', '2026-10-06', 'SD'];

// December draft roster (never published by the fixture). 2026-12-04 is a Friday: day off.
$draftRoster = [];
foreach (['ATL-1007' => 'B', 'ATL-1008' => 'N', 'ATL-1009' => 'G'] as $code => $shift) {
    foreach (range(1, 10) as $day) {
        $date = sprintf('2026-12-%02d', $day);
        $draftRoster[] = [$code, $date, $date === '2026-12-04' ? null : $shift];
    }
}

$rosterShift = [];
foreach ($publishedRoster as [$code, $date, $shift]) {
    $rosterShift[$code.'|'.$date] = $shift;
}

$at = fn (string $date, string $time, bool $nextDay = false): string => (new DateTimeImmutable($date.' '.$time.':00', new DateTimeZone($timezone)))->modify($nextDay ? '+1 day' : '+0 day')->format('Y-m-d\TH:i:sP');
$shiftMinutes = fn (string $time, int $delta): string => (new DateTimeImmutable('2000-01-01 '.$time.':00'))->modify(($delta >= 0 ? '+' : '').$delta.' minutes')->format('H:i');

// Scenario overrides: [code|date] => ['in' => time|null (null = no punch), 'out' => ...].
$overrides = [
    'ATL-1005|2026-10-04' => ['in' => '08:20'],              // S2 late arrival
    'ATL-1006|2026-10-05' => ['out' => null],                 // S3 missing punch-out
    'ATL-1009|2026-10-07' => ['in' => null],                  // S9 device outage 07:00-10:00
    'ATL-1010|2026-10-07' => ['in' => null],
    'ATL-1012|2026-10-07' => ['in' => null],                  // (evening shifts arrive after the outage and punch normally)
    'ATL-1020|2026-10-06' => ['in' => null],                  // S8: the 07:0x punch-out of the night is the only morning punch
];

$punches = [];
$sequence = 0;
$codes = array_column($employees, 0);
$defaults = array_combine($codes, array_column($employees, 4));
$cards = array_combine($codes, array_column($employees, 6));
$add = function (string $code, string $eventAt, string $scenario) use (&$punches, &$sequence, $cards): void {
    $sequence++;
    $punches[] = ['source_event_id' => sprintf('uat-atl-v1:evt:%04d', $sequence), 'employee' => $code, 'card' => $cards[$code], 'event_at' => $eventAt, 'scenario' => $scenario];
};
foreach ($workingDates as $date) {
    foreach ($codes as $index => $code) {
        $shift = $rosterShift[$code.'|'.$date] ?? $defaults[$code];
        [$in, $out, $outNextDay] = $punchTimes[$shift];
        $in = $shiftMinutes($in, -($index % 3));
        $out = $shiftMinutes($out, $index % 4);
        $override = $overrides[$code.'|'.$date] ?? [];
        $in = array_key_exists('in', $override) ? $override['in'] : $in;
        $out = array_key_exists('out', $override) ? $override['out'] : $out;
        $scenario = match (true) {
            $code === 'ATL-1005' && $date === '2026-10-04' => 'S2 late arrival',
            $code === 'ATL-1006' && $date === '2026-10-05' => 'S3 missing punch-out',
            in_array($code, ['ATL-1009', 'ATL-1010', 'ATL-1012'], true) && $date === '2026-10-07' => 'S9 device outage (arrival missing)',
            $code === 'ATL-1020' && $date === '2026-10-05' => 'S8 handover: night shift before a rostered day shift',
            $code === 'ATL-1020' && $date === '2026-10-06' => 'S8 handover: rostered day shift',
            $shift === 'A' => 'S5 early shift',
            $shift === 'N' || $shift === 'SN' => 'S6 overnight',
            $date === '2026-10-09' => 'S11 Friday working-day exception',
            default => 'S1 normal day',
        };
        if ($in !== null) {
            $add($code, $at($date, $in), $scenario);
        }
        if ($out !== null) {
            $add($code, $at($date, $out, $outNextDay), $scenario);
        }
    }
}
// S10: holiday worked by the day guard.
$add('ATL-1019', $at('2026-10-08', '06:50'), 'S10 holiday worked');
$add('ATL-1019', $at('2026-10-08', '19:05'), 'S10 holiday worked');

$firstOf = fn (string $code, string $date): array => array_values(array_filter($punches, fn (array $punch): bool => $punch['employee'] === $code && str_starts_with($punch['event_at'], $date)))[0];

return [
    'source_system' => 'uat_atl_garments_v1',
    'company_code' => 'UAT-ATL',
    'timezone' => $timezone,

    // Existing UAT-01A accounts used as the acting users of each step; their existing grants are checked, never changed.
    'actors' => [
        'hr' => 'uat.hr@example.test',
        'operator' => 'uat.operator@example.test',
        'payroll' => 'uat.payroll@example.test',
    ],

    'branches' => [
        ['code' => 'GZP', 'name' => 'Gazipur Factory'],
    ],
    'departments' => [
        ['code' => 'CUT', 'name' => 'Cutting'],
        ['code' => 'SEW', 'name' => 'Sewing'],
        ['code' => 'FIN', 'name' => 'Finishing'],
        ['code' => 'QC', 'name' => 'Quality Control'],
        ['code' => 'HRA', 'name' => 'HR and Administration'],
        ['code' => 'ACC', 'name' => 'Accounts'],
        ['code' => 'SEC', 'name' => 'Security'],
    ],
    'designations' => [
        ['code' => 'OPR', 'name' => 'Operator'],
        ['code' => 'HLP', 'name' => 'Helper'],
        ['code' => 'LSV', 'name' => 'Line Supervisor'],
        ['code' => 'QCI', 'name' => 'QC Inspector'],
        ['code' => 'HRE', 'name' => 'HR Executive'],
        ['code' => 'ATC', 'name' => 'Attendance Clerk'],
        ['code' => 'ACT', 'name' => 'Accountant'],
        ['code' => 'SCG', 'name' => 'Security Guard'],
    ],
    'employees' => array_map(fn (array $row): array => [
        'code' => $row[0],
        'name' => $row[1],
        'department' => $row[2],
        'designation_label' => $row[3],
        'default_shift' => $row[4],
        'joining_date' => $row[5],
        'card' => $row[6],
        'account' => $row[7],
    ], $employees),

    'policy' => [
        'timezone' => $timezone,
        'grace_seconds' => 300,
        'late_measured_from' => 'shift_start',
        'early_threshold_seconds' => 600,
        'present_status_code' => 'P',
        'incomplete_status_code' => 'A',
        'holiday_status_code' => 'H',
        'holiday_attended_status_code' => 'HW',
        'shift_winner' => 'hybrid',
    ],
    'punch_window_default' => ['opens_at' => '07:30', 'closes_at' => '04:00', 'closes_next_day' => true, 'effective_from' => '2026-10-01'],
    'shifts' => array_map(fn (array $row): array => [
        'name' => $row[0], 'start' => $row[1], 'end' => $row[2], 'crosses_midnight' => $row[3],
        'before' => $row[4], 'after' => $row[5], 'effective_from' => '2026-01-01',
    ], $shifts),

    'calendar' => [
        'weekly_off_rules' => [['weekday' => 5, 'effective_from' => '2026-01-01']],
        'days' => [
            ['date' => '2026-10-08', 'kind' => 'holiday', 'name' => 'Synthetic Company Holiday'],
            ['date' => '2026-10-09', 'kind' => 'working_day', 'name' => 'Synthetic Friday Working Day'],
        ],
    ],

    'card_effective_from' => '2026-09-01T00:00:00+06:00',
    'punch_source_name' => 'UAT synthetic device GZP-01',
    'punches' => $punches,

    'roster' => [
        'published' => array_map(fn (array $row): array => ['employee' => $row[0], 'date' => $row[1], 'shift' => $row[2]], $publishedRoster),
        'drafts' => array_map(fn (array $row): array => ['employee' => $row[0], 'date' => $row[1], 'shift' => $row[2]], $draftRoster),
    ],

    'attendance_period' => ['start' => '2026-10-01', 'end' => '2026-10-14'],

    'leave_types' => [
        ['name' => 'Casual Leave', 'full_day_status_code' => 'CL', 'half_day_status_code' => 'HCL'],
        ['name' => 'Sick Leave', 'full_day_status_code' => 'SL', 'half_day_status_code' => 'HSL'],
        ['name' => 'Annual Leave', 'full_day_status_code' => 'AL', 'half_day_status_code' => null],
    ],

    // Negative and exceptional scenarios: documented for role-based UAT, never applied by the fixture.
    'not_applied' => [
        'duplicate_events' => [
            // S4: a repeat of an accepted punch (same card, same time) must be refused, never stored twice.
            ['employee' => 'ATL-1009', 'event_at' => $firstOf('ATL-1009', '2026-10-06')['event_at'], 'repeats' => $firstOf('ATL-1009', '2026-10-06')['source_event_id'], 'expected' => 'refused as a duplicate'],
        ],
        'outage_recovery' => [
            // S9: device outage 2026-10-07 07:00-10:00. Recovery only through an approved, reasoned exception (CSV import or missing-punch requests).
            'reason' => 'Device GZP-01 offline 2026-10-07 07:00-10:00; arrival times confirmed by line supervisors; approved by HR.',
            'rows' => [
                ['employee' => 'ATL-1009', 'card' => 'ATL-C1009', 'event_at' => $at('2026-10-07', '07:53')],
                ['employee' => 'ATL-1010', 'card' => 'ATL-C1010', 'event_at' => $at('2026-10-07', '07:54')],
                ['employee' => 'ATL-1012', 'card' => 'ATL-C1012', 'event_at' => $at('2026-10-07', '07:55')],
            ],
        ],
        'ambiguous_windows' => [
            // S8: the 07:0x punch lies in both the 2026-10-05 night range (to 09:00) and the 2026-10-06 day range (from 06:30); calculation must refuse both dates.
            ['employee' => 'ATL-1020', 'dates' => ['2026-10-05', '2026-10-06'], 'shared_punch' => $firstOf('ATL-1020', '2026-10-06')['event_at'], 'expected' => 'both dates refused as ambiguous until the ranges are changed'],
        ],
    ],

    'expected_counts' => [
        'branches' => 1,
        'departments' => 7,
        'designations' => 8,
        'employees' => 20,
        'episodes' => 20,
        'account_links' => 5,
        'policies' => 1,
        'punch_window_defaults' => 1,
        'shifts' => 7,
        'default_assignments' => 20,
        'weekly_off_rules' => 1,
        'calendar_days' => 2,
        'cards' => 20,
        'punches' => 477,
        'published_roster' => 25,
        'draft_roster' => 30,
        'attendance_periods' => 1,
        'leave_types' => 3,
    ],
];
