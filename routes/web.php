<?php

use App\Http\Controllers\AttendanceBatchController;
use App\Http\Controllers\AttendanceDashboardController;
use App\Http\Controllers\AttendanceDayResultController;
use App\Http\Controllers\AttendanceLeaveImpactController;
use App\Http\Controllers\AttendancePeriodController;
use App\Http\Controllers\AttendanceRecalculationController;
use App\Http\Controllers\AttendanceSetupController;
use App\Http\Controllers\CompanyCalendarController;
use App\Http\Controllers\EmployeeWeeklyOffController;
use App\Http\Controllers\CompanyContextController;
use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\EmployeeLinkController;
use App\Http\Controllers\EmploymentAssignmentController;
use App\Http\Controllers\EmploymentEpisodeController;
use App\Http\Controllers\InitialDepartmentApprovalController;
use App\Http\Controllers\LeaveCancellationController;
use App\Http\Controllers\LeavePositionController;
use App\Http\Controllers\LeaveRequestController;
use App\Http\Controllers\LeaveTypeController;
use App\Http\Controllers\LocalTestDatabaseProbeController;
use App\Http\Controllers\LoginController;
use App\Http\Controllers\MyRosterController;
use App\Http\Controllers\OrganizationMasterController;
use App\Http\Controllers\PayrollIntakeController;
use App\Http\Controllers\PayrollPolicyController;
use App\Http\Controllers\PunchAttributionController;
use App\Http\Controllers\PunchEventController;
use App\Http\Controllers\PunchIdentityController;
use App\Http\Controllers\RosterController;
use App\Http\Controllers\SalaryAssignmentController;
use App\Http\Controllers\SalaryStructureController;
use App\Http\Middleware\ProtectSalaryResponses;
use App\Http\Middleware\RequireAttendancePayrollAction;
use App\Http\Middleware\RequireCompanyContext;
use App\Http\Middleware\RequireEmployeeManagement;
use App\Http\Middleware\RequireEmploymentAssignmentsEnabled;
use App\Http\Middleware\RequireLeaveApprover;
use App\Http\Middleware\RequireLeaveBalanceConfirmer;
use App\Http\Middleware\RequireLeaveCancellationReviewer;
use App\Http\Middleware\RequireLeaveHrReader;
use App\Http\Middleware\RequireLeavePositionReader;
use App\Http\Middleware\RequireLeavePositionWriter;
use App\Http\Middleware\RequireLeaveRequestSubmitter;
use App\Http\Middleware\RequireOrganizationMasters;
use App\Http\Middleware\RequirePunchRecordingWriter;
use App\Http\Requests\StoreLocationNodeRequest;
use App\Http\Requests\StoreOrganizationMasterRequest;
use App\Http\Requests\UpdateOrganizationMasterRequest;
use App\Models\AttendancePayrollActionGrant;
use App\Tenancy\CompanyContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/api/local-test-database', LocalTestDatabaseProbeController::class)->name('api.local-test-database');

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])
        ->middleware('throttle:5,1')
        ->name('login.store');
    // UAT-LOGIN-01: registered only for a local server started with --uat-demo-login
    // (or under unit tests); the controller still answers 404 unless the full gate is open.
    if (app()->environment('uat')
        && config('uat.quick_login') === true
        && app(\App\Uat\UatQuickLogin::class)->registersRoute()) {
        Route::post(
            '/uat-quick-login',
            [\App\Http\Controllers\UatQuickLoginController::class, 'store']
        )->middleware('throttle:5,1')
            ->name('uat-quick-login.store');
    }

    if (\App\Uat\UatDemoLogin::registersRoute()) {
        Route::post('/uat-demo-login', [\App\Http\Controllers\UatDemoLoginController::class, 'store'])
            ->middleware('throttle:5,1')
            ->name('uat-demo-login.store');
    }
});

Route::middleware('auth')->group(function () {
    Route::get('/company', [CompanyContextController::class, 'show'])->name('company.choose');
    Route::post('/company', [CompanyContextController::class, 'update'])->name('company.switch');
    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');

    // M3-B: read-only platform workspace API. Outside RequireCompanyContext: it never binds a
    // company and grants no company access (D-PLAT-02). Permissions are re-checked per request.
    Route::get('/api/platform/me', [\App\Http\Controllers\PlatformWorkspaceController::class, 'me'])->name('api.platform.me');
    Route::get('/api/platform/dashboard', [\App\Http\Controllers\PlatformWorkspaceController::class, 'dashboard'])->name('api.platform.dashboard');
    Route::get('/api/platform/companies', [\App\Http\Controllers\PlatformWorkspaceController::class, 'companies'])
        ->middleware(\App\Http\Middleware\RequirePlatformPermission::class.':'.\App\Platform\PlatformPermission::COMPANIES_VIEW)
        ->name('api.platform.companies.index');

    // M3-C: platform management (writes go through PlatformAuthority, which re-checks the
    // exact permission and audits in the same transaction). CSRF applies to every POST.
    Route::prefix('/api/platform')->name('api.platform.')->group(function () {
        $perm = fn (string ...$keys): string => \App\Http\Middleware\RequirePlatformPermission::class.':'.implode('|', $keys);
        $c = \App\Http\Controllers\PlatformManagementController::class;
        Route::post('/companies', [$c, 'onboardCompany'])->middleware($perm(\App\Platform\PlatformPermission::COMPANIES_ONBOARD))->name('companies.store');
        Route::post('/companies/{company}/status', [$c, 'companyStatus'])
            ->middleware($perm(\App\Platform\PlatformPermission::COMPANIES_ACTIVATE, \App\Platform\PlatformPermission::COMPANIES_SUSPEND))->name('companies.status');
        Route::get('/companies/{company}/memberships', [$c, 'memberships'])->middleware($perm(\App\Platform\PlatformPermission::SECURITY_MANAGE))->name('companies.memberships.index');
        Route::post('/companies/{company}/memberships', [$c, 'authorizeMembership'])->middleware($perm(\App\Platform\PlatformPermission::SECURITY_MANAGE))->name('companies.memberships.store');
        Route::post('/memberships/{membership}/revoke', [$c, 'revokeMembership'])->middleware($perm(\App\Platform\PlatformPermission::SECURITY_MANAGE))->name('memberships.revoke');
        Route::get('/administrators', [$c, 'administrators'])->middleware($perm(\App\Platform\PlatformPermission::ADMINS_MANAGE))->name('administrators.index');
        Route::post('/administrators', [$c, 'appoint'])->middleware($perm(\App\Platform\PlatformPermission::ADMINS_MANAGE))->name('administrators.store');
        Route::post('/administrators/{administrator}/status', [$c, 'administratorStatus'])->middleware($perm(\App\Platform\PlatformPermission::ADMINS_MANAGE))->name('administrators.status');
        Route::post('/administrators/{administrator}/grants', [$c, 'grant'])->middleware($perm(\App\Platform\PlatformPermission::ADMINS_MANAGE))->name('administrators.grants.store');
        Route::post('/administrators/{administrator}/grants/revoke', [$c, 'revoke'])->middleware($perm(\App\Platform\PlatformPermission::ADMINS_MANAGE))->name('administrators.grants.revoke');
        Route::get('/audit', [$c, 'audit'])->middleware($perm(\App\Platform\PlatformPermission::AUDIT_READ))->name('audit.index');
    });

    Route::middleware(RequireCompanyContext::class)->group(function () {
        // PAY-M1c-T2-F1 (D-T2-01): CompanyContext is bound only by RequireCompanyContext, so the context
        // endpoint must run inside this group (single membership: auto-selected; none selected: 403 JSON).
        Route::get('/api/company/context', [CompanyContextController::class, 'showJson'])->name('api.company.context');
        Route::get('/employees', [EmployeeController::class, 'index'])->name('employees.index');
        Route::get('/api/employees', [EmployeeController::class, 'jsonIndex'])->name('api.employees.index');
        Route::get('/api/employees/{employee}', [EmployeeController::class, 'jsonShow'])
            ->where('employee', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
            ->name('api.employees.show');
        foreach (['departments' => 'department', 'designations' => 'designation', 'branches' => 'branch', 'location-nodes' => 'location_node'] as $path => $master) {
            Route::get('/api/'.$path, function (Request $request, CompanyContext $context) use ($master) {
                return app(OrganizationMasterController::class)->jsonIndex($request, $context, $master);
            })->name('api.'.$path.'.index');
            Route::get('/api/'.$path.'/{record}', function (CompanyContext $context, string $record) use ($master) {
                return app(OrganizationMasterController::class)->jsonShow($context, $master, $record);
            })->where('record', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.'.$path.'.show');
        }
        Route::middleware(RequireLeavePositionWriter::class)->group(function () {
            Route::get('/api/leave-types', [LeaveTypeController::class, 'jsonIndex'])->name('api.leave-types.index');
            Route::post('/api/leave-types', [LeaveTypeController::class, 'jsonStore'])->name('api.leave-types.store');
            Route::get('/api/leave-types/{leaveType}', [LeaveTypeController::class, 'jsonShow'])
                ->where('leaveType', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.leave-types.show');
            Route::put('/api/leave-types/{leaveType}', [LeaveTypeController::class, 'jsonUpdate'])
                ->where('leaveType', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.leave-types.update');
            Route::post('/api/leave-positions', [LeavePositionController::class, 'jsonStore'])->name('api.leave-positions.store');
            Route::put('/api/leave-positions/{leavePosition}', [LeavePositionController::class, 'jsonUpdate'])
                ->where('leavePosition', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.leave-positions.update');
            Route::post('/api/leave-positions/{leavePosition}/movements', [LeavePositionController::class, 'jsonStoreMovement'])
                ->where('leavePosition', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.leave-positions.movements.store');
        });
        Route::middleware(RequireLeavePositionReader::class)->group(function () {
            Route::get('/api/leave-positions', [LeavePositionController::class, 'jsonIndex'])->name('api.leave-positions.index');
            Route::get('/api/leave-positions/{leavePosition}', [LeavePositionController::class, 'jsonShow'])
                ->where('leavePosition', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.leave-positions.show');
            Route::get('/api/leave-positions/{leavePosition}/movements', [LeavePositionController::class, 'jsonMovements'])
                ->where('leavePosition', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.leave-positions.movements.index');
            Route::get('/api/leave-balances', [LeavePositionController::class, 'jsonBalance'])->name('api.leave-balances.show');
        });
        Route::post('/api/leave-positions/{leavePosition}/confirm', [LeavePositionController::class, 'jsonConfirm'])
            ->where('leavePosition', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
            ->middleware(RequireLeaveBalanceConfirmer::class)
            ->name('api.leave-positions.confirm');
        Route::get('/api/leave-access', [LeaveRequestController::class, 'jsonAccess'])->name('api.leave-access.show');
        Route::get('/api/my-leave-balances', [LeaveRequestController::class, 'jsonMyBalances'])->name('api.my-leave-balances.index');
        Route::middleware(RequireLeaveHrReader::class)->group(function () {
            Route::get('/api/leave-requests', [LeaveRequestController::class, 'jsonIndex'])->name('api.leave-requests.index');
            Route::get('/api/employee-leave-balances', [LeaveRequestController::class, 'jsonEmployeeBalances'])->name('api.employee-leave-balances.index');
        });
        Route::post('/api/leave-requests', [LeaveRequestController::class, 'jsonSubmit'])->name('api.leave-requests.store');
        Route::get('/api/my-leave-requests', [LeaveRequestController::class, 'jsonMine'])->name('api.my-leave-requests.index');
        Route::get('/api/my-leave-balance', [LeaveRequestController::class, 'jsonMyBalance'])->name('api.my-leave-balance.show');
        Route::get('/api/leave-requests/{leaveRequest}', [LeaveRequestController::class, 'jsonShow'])
            ->where('leaveRequest', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
            ->name('api.leave-requests.show');
        Route::post('/api/leave-requests/{leaveRequest}/withdraw', [LeaveRequestController::class, 'jsonWithdraw'])
            ->where('leaveRequest', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
            ->name('api.leave-requests.withdraw');
        Route::post('/api/leave-requests/{leaveRequest}/cancellation', [LeaveCancellationController::class, 'jsonRequest'])
            ->where('leaveRequest', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
            ->name('api.leave-requests.cancellation.store');
        Route::post('/api/leave-cancellations/{cancellation}/withdraw', [LeaveCancellationController::class, 'jsonWithdraw'])
            ->where('cancellation', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
            ->name('api.leave-cancellations.withdraw');
        Route::middleware(RequireLeaveCancellationReviewer::class)->group(function () {
            Route::get('/api/leave-cancellations', [LeaveCancellationController::class, 'jsonQueue'])->name('api.leave-cancellations.index');
            Route::post('/api/leave-cancellations/{cancellation}/decision', [LeaveCancellationController::class, 'jsonDecide'])
                ->where('cancellation', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.leave-cancellations.decide');
        });
        Route::post('/api/leave-requests/assisted', [LeaveRequestController::class, 'jsonSubmitAssisted'])
            ->middleware(RequireLeaveRequestSubmitter::class)
            ->name('api.leave-requests.assisted.store');
        Route::middleware(RequireLeaveApprover::class)->group(function () {
            Route::get('/api/leave-approvals', [LeaveRequestController::class, 'jsonQueue'])->name('api.leave-approvals.index');
            Route::post('/api/leave-requests/{leaveRequest}/decision', [LeaveRequestController::class, 'jsonDecide'])
                ->where('leaveRequest', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.leave-requests.decide');
        });
        Route::middleware(RequirePunchRecordingWriter::class)->group(function () {
            Route::get('/api/punch-events', [PunchEventController::class, 'jsonIndex'])->name('api.punch-events.index');
            Route::post('/api/punch-events', [PunchEventController::class, 'jsonStore'])->name('api.punch-events.store');
            Route::post('/api/punch-events/imports', [PunchEventController::class, 'jsonImport'])->name('api.punch-events.imports.store');
            Route::get('/api/punch-identities', [PunchIdentityController::class, 'jsonIndex'])->name('api.punch-identities.index');
            Route::post('/api/punch-identities', [PunchIdentityController::class, 'jsonStore'])->name('api.punch-identities.store');
            Route::get('/api/punch-identities/conflicts', [PunchIdentityController::class, 'jsonConflicts'])->name('api.punch-identities.conflicts');
            Route::get('/api/punch-identities/{identity}', [PunchIdentityController::class, 'jsonShow'])
                ->where('identity', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.punch-identities.show');
            Route::post('/api/punch-identities/{identity}/end', [PunchIdentityController::class, 'jsonEnd'])
                ->where('identity', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.punch-identities.end');
            Route::get('/api/punch-events/{punchEvent}', [PunchEventController::class, 'jsonShow'])
                ->where('punchEvent', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.punch-events.show');
            Route::get('/api/attendance/day-results', [AttendanceDayResultController::class, 'jsonIndex'])->name('api.attendance.day-results.index');
            Route::post('/api/attendance/day-results', [AttendanceDayResultController::class, 'jsonCalculate'])->name('api.attendance.day-results.store');
            Route::get('/api/attendance/leave-impacts', [AttendanceLeaveImpactController::class, 'jsonIndex'])->name('api.attendance.leave-impacts.index');
            Route::post('/api/attendance/recalculations/preview', [AttendanceRecalculationController::class, 'jsonPreview'])->name('api.attendance.recalculations.preview');
            Route::post('/api/attendance/recalculations', [AttendanceRecalculationController::class, 'jsonExecute'])->name('api.attendance.recalculations.store');
            Route::post('/api/attendance/batches/preview', [AttendanceBatchController::class, 'jsonPreview'])->name('api.attendance.batches.preview');
            Route::post('/api/attendance/batches', [AttendanceBatchController::class, 'jsonExecute'])->name('api.attendance.batches.store');
            Route::get('/api/attendance/day-results/{employee}/{workDate}', [AttendanceDayResultController::class, 'jsonShow'])
                ->where([
                    'employee' => '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}',
                    'workDate' => '[0-9]{4}-[0-9]{2}-[0-9]{2}',
                ])
                ->name('api.attendance.day-results.show');
            // ATT-FIX-01C (H9): a punch-recording writer submits; deciding needs decide_attendance_correction (below).
            Route::post('/api/attendance/corrections', [AttendanceDayResultController::class, 'jsonStoreCorrection'])->name('api.attendance.corrections.store');
            Route::get('/api/attendance/dashboard', [AttendanceDashboardController::class, 'jsonDashboard'])->name('api.attendance.dashboard');
            Route::get('/api/attendance/device-log/preview', [AttendanceDashboardController::class, 'jsonDeviceLogPreview'])->name('api.attendance.device-log.preview');
            Route::post('/api/attendance/device-log/import', [AttendanceDashboardController::class, 'jsonDeviceLogImport'])->name('api.attendance.device-log.import');
            Route::get('/api/attendance/device-log/sync-status', [AttendanceDashboardController::class, 'jsonDeviceSyncStatus'])->name('api.attendance.device-log.sync-status');
            Route::post('/api/attendance/periods', [AttendancePeriodController::class, 'jsonStore'])->name('api.attendance.periods.store');
            Route::post('/api/attendance/missing-punch-requests', [AttendanceDayResultController::class, 'jsonStoreMissingPunch'])->name('api.attendance.missing-punch-requests.store');
            // ATT-CALC-UAT-09: attribution requests by a punch-recording writer.
            Route::post('/api/attendance/punch-attributions', [PunchAttributionController::class, 'jsonStore'])->name('api.attendance.punch-attributions.store');
        });
        // ATT-CALC-UAT-19: overlapping punches and their requests are read-only; a
        // punch-recording writer or a holder of review_punch_attribution may read them.
        Route::get('/api/attendance/punch-attributions/overlaps', [PunchAttributionController::class, 'jsonOverlaps'])
            ->middleware(RequireAttendancePayrollAction::class.':'.implode(',', [
                RequireAttendancePayrollAction::PUNCH_RECORDING_WRITER,
                AttendancePayrollActionGrant::REVIEW_PUNCH_ATTRIBUTION,
            ]))
            ->name('api.attendance.punch-attributions.overlaps');
        Route::middleware(RequireAttendancePayrollAction::class.':'.implode(',', [
            RequireAttendancePayrollAction::PUNCH_RECORDING_WRITER,
            AttendancePayrollActionGrant::FINALIZE_PERIOD,
            AttendancePayrollActionGrant::REOPEN_PERIOD,
            AttendancePayrollActionGrant::HANDOFF_PERIOD,
            AttendancePayrollActionGrant::CONSUME_HANDOFF,
        ]))->group(function () {
            Route::get('/api/attendance/report', [AttendancePeriodController::class, 'jsonReport'])->name('api.attendance.report');
            Route::get('/api/attendance/periods', [AttendancePeriodController::class, 'jsonIndex'])->name('api.attendance.periods.index');
            Route::get('/api/attendance/periods/{period}', [AttendancePeriodController::class, 'jsonShow'])
                ->where('period', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.attendance.periods.show');
            Route::get('/api/attendance/payroll-handoffs/{handoff}', [AttendancePeriodController::class, 'jsonShowHandoff'])
                ->where('handoff', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.attendance.payroll-handoffs.show');
        });
        Route::post('/api/attendance/periods/{period}/finalize', [AttendancePeriodController::class, 'jsonFinalize'])
            ->where('period', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
            ->middleware(RequireAttendancePayrollAction::class.':'.AttendancePayrollActionGrant::FINALIZE_PERIOD)
            ->name('api.attendance.periods.finalize');
        Route::post('/api/attendance/periods/{period}/reopen', [AttendancePeriodController::class, 'jsonReopen'])
            ->where('period', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
            ->middleware(RequireAttendancePayrollAction::class.':'.AttendancePayrollActionGrant::REOPEN_PERIOD)
            ->name('api.attendance.periods.reopen');
        Route::post('/api/attendance/periods/{period}/payroll-handoff', [AttendancePeriodController::class, 'jsonExport'])
            ->where('period', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
            ->middleware(RequireAttendancePayrollAction::class.':'.AttendancePayrollActionGrant::HANDOFF_PERIOD)
            ->name('api.attendance.periods.payroll-handoff');
        // ATT-FIX-04: independent missing-punch review queue.
        Route::get('/api/attendance/missing-punch-requests', [AttendanceDayResultController::class, 'jsonPendingMissingPunches'])
            ->middleware(RequireAttendancePayrollAction::class.':'.AttendancePayrollActionGrant::REVIEW_MISSING_PUNCH)
            ->name('api.attendance.missing-punch-requests.index');

        Route::post('/api/attendance/missing-punch-requests/{missingPunch}/decision', [AttendanceDayResultController::class, 'jsonDecideMissingPunch'])
            ->where('missingPunch', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
            ->middleware(RequireAttendancePayrollAction::class.':'.AttendancePayrollActionGrant::REVIEW_MISSING_PUNCH)
            ->name('api.attendance.missing-punch-requests.decide');
        // ATT-FIX-01C (H9): independent correction decisions need decide_attendance_correction, never
        // the punch-recording writer grant; the requester can never decide their own correction.
        Route::middleware(RequireAttendancePayrollAction::class.':'.AttendancePayrollActionGrant::DECIDE_ATTENDANCE_CORRECTION)->group(function () {
            Route::get('/api/attendance/corrections', [AttendanceDayResultController::class, 'jsonPendingCorrections'])->name('api.attendance.corrections.index');
            Route::post('/api/attendance/corrections/{correction}/decision', [AttendanceDayResultController::class, 'jsonDecideCorrection'])
                ->where('correction', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.attendance.corrections.decide');
        });
        // ATT-CALC-UAT-09 (P2): independent decision; needs the review_punch_attribution grant.
        Route::post('/api/attendance/punch-attributions/{attribution}/decision', [PunchAttributionController::class, 'jsonDecide'])
            ->where('attribution', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
            ->middleware(RequireAttendancePayrollAction::class.':'.AttendancePayrollActionGrant::REVIEW_PUNCH_ATTRIBUTION)
            ->name('api.attendance.punch-attributions.decide');
        Route::middleware(RequireAttendancePayrollAction::class.':'.AttendancePayrollActionGrant::MANAGE_ATTENDANCE_SETUP)->group(function () {
            Route::get('/api/attendance/setup', [AttendanceSetupController::class, 'jsonShow'])->name('api.attendance.setup.show');
            Route::put('/api/attendance/setup/policy', [AttendanceSetupController::class, 'jsonSavePolicy'])->name('api.attendance.setup.policy.save');
            Route::put('/api/attendance/setup/schedule-rule', [AttendanceSetupController::class, 'jsonSaveScheduleRule'])->name('api.attendance.setup.schedule-rule.save');
            Route::get('/api/attendance/calendar', [CompanyCalendarController::class, 'jsonShow'])->name('api.attendance.calendar.show');
            Route::put('/api/attendance/calendar/days/{date}', [CompanyCalendarController::class, 'jsonSaveDay'])
                ->where('date', '[0-9]{4}-[0-9]{2}-[0-9]{2}')
                ->name('api.attendance.calendar.days.save');
            Route::post('/api/attendance/calendar/days/{day}/remove', [CompanyCalendarController::class, 'jsonRemoveDay'])
                ->where('day', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.attendance.calendar.days.remove');
            Route::post('/api/attendance/calendar/weekly-off-rules', [CompanyCalendarController::class, 'jsonStoreRule'])->name('api.attendance.calendar.rules.store');
            Route::post('/api/attendance/calendar/weekly-off-rules/{rule}/end', [CompanyCalendarController::class, 'jsonEndRule'])
                ->where('rule', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.attendance.calendar.rules.end');
            Route::post('/api/attendance/calendar/weekly-off-rules/{rule}/remove', [CompanyCalendarController::class, 'jsonRemoveRule'])
                ->where('rule', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.attendance.calendar.rules.remove');
            // GAP-P1-WO-01: employee weekly-off assignments (individual and bulk).
            Route::get('/api/attendance/employee-weekly-offs', [EmployeeWeeklyOffController::class, 'jsonIndex'])->name('api.attendance.employee-weekly-offs.index');
            Route::post('/api/attendance/employee-weekly-offs', [EmployeeWeeklyOffController::class, 'jsonStore'])->name('api.attendance.employee-weekly-offs.store');
            Route::post('/api/attendance/employee-weekly-offs/{assignment}/end', [EmployeeWeeklyOffController::class, 'jsonEnd'])
                ->where('assignment', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.attendance.employee-weekly-offs.end');
            Route::post('/api/attendance/setup/punch-window-defaults', [AttendanceSetupController::class, 'jsonStorePunchWindowDefault'])->name('api.attendance.setup.punch-window-defaults.store');
            Route::post('/api/attendance/setup/punch-window/preview', [AttendanceSetupController::class, 'jsonPreviewPunchWindow'])->name('api.attendance.setup.punch-window.preview');
            Route::post('/api/attendance/setup/shifts', [AttendanceSetupController::class, 'jsonStoreShift'])->name('api.attendance.setup.shifts.store');
            Route::post('/api/attendance/setup/shifts/{shift}/versions', [AttendanceSetupController::class, 'jsonStoreShiftVersion'])
                ->where('shift', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.attendance.setup.shifts.versions.store');
            Route::put('/api/attendance/setup/assignments/{employee}', [AttendanceSetupController::class, 'jsonAssignDefaultShift'])
                ->where('employee', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.attendance.setup.assignments.save');
            Route::put('/api/attendance/setup/combined-leave-status-code', [AttendanceSetupController::class, 'jsonSaveCombinedLeaveStatusCode'])->name('api.attendance.setup.combined-leave-status-code.save');
            Route::put('/api/attendance/setup/leave-status-codes/{leaveType}', [AttendanceSetupController::class, 'jsonSaveLeaveStatusCode'])
                ->where('leaveType', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.attendance.setup.leave-status-codes.save');
        });
        Route::middleware(RequireAttendancePayrollAction::class.':'.AttendancePayrollActionGrant::RESOLVE_LEAVE_CONFLICT)->group(function () {
            Route::post('/api/attendance/leave-impacts/{impact}/keep-correction', [AttendanceLeaveImpactController::class, 'jsonKeepCorrection'])
                ->where('impact', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.attendance.leave-impacts.keep-correction');
            Route::post('/api/attendance/leave-impacts/{impact}/supersede-correction', [AttendanceLeaveImpactController::class, 'jsonSupersedeCorrection'])
                ->where('impact', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.attendance.leave-impacts.supersede-correction');
        });
        // Step 19B M4-B4C: authenticated HR approval of initial employment facts (session user = approver).
        Route::middleware(RequireAttendancePayrollAction::class.':'.AttendancePayrollActionGrant::APPROVE_INITIAL_EMPLOYMENT_FACTS)->group(function () {
            Route::get('/api/initial-department-approvals', [InitialDepartmentApprovalController::class, 'jsonIndex'])->name('api.initial-department-approvals.index');
            Route::post('/api/initial-department-approvals/preview', [InitialDepartmentApprovalController::class, 'jsonPreview'])->name('api.initial-department-approvals.preview');
            Route::post('/api/initial-department-approvals', [InitialDepartmentApprovalController::class, 'jsonStore'])->name('api.initial-department-approvals.store');
            Route::post('/api/initial-department-approvals/{approval}/revoke', [InitialDepartmentApprovalController::class, 'jsonRevoke'])
                ->where('approval', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.initial-department-approvals.revoke');
        });
        Route::middleware(RequireAttendancePayrollAction::class.':'.AttendancePayrollActionGrant::MANAGE_ROSTER)->group(function () {
            Route::get('/api/roster/options', [RosterController::class, 'jsonOptions'])->name('api.roster.options');
            Route::get('/api/roster/assignments', [RosterController::class, 'jsonAssignments'])->name('api.roster.assignments.index');
            Route::post('/api/roster/assignments', [RosterController::class, 'jsonStoreAssignments'])->name('api.roster.assignments.store');
            Route::post('/api/roster/assignments/{assignment}/end', [RosterController::class, 'jsonEndAssignment'])
                ->where('assignment', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.roster.assignments.end');
            Route::get('/api/roster/months/{month}', [RosterController::class, 'jsonMonth'])
                ->where('month', '[0-9]{4}-[0-9]{2}')
                ->name('api.roster.months.show');
            Route::post('/api/roster/months/{month}/lock', [RosterController::class, 'jsonLockMonth'])
                ->where('month', '[0-9]{4}-[0-9]{2}')
                ->name('api.roster.months.lock');
            Route::post('/api/roster/months/{month}/reopen', [RosterController::class, 'jsonReopenMonth'])
                ->where('month', '[0-9]{4}-[0-9]{2}')
                ->name('api.roster.months.reopen');
            Route::post('/api/roster/entries', [RosterController::class, 'jsonSaveEntries'])->name('api.roster.entries.store');
            Route::post('/api/roster/entries/publish', [RosterController::class, 'jsonPublish'])->name('api.roster.entries.publish');
            Route::post('/api/roster/entries/{entry}/discard', [RosterController::class, 'jsonDiscardEntry'])
                ->where('entry', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.roster.entries.discard');
        });
        Route::get('/api/my-roster', MyRosterController::class)->name('api.my-roster');
        Route::middleware(RequireAttendancePayrollAction::class.':'.AttendancePayrollActionGrant::CONSUME_HANDOFF)->group(function () {
            Route::get('/api/payroll/periods', [PayrollIntakeController::class, 'jsonIndex'])->name('api.payroll.periods.index');
            Route::post('/api/payroll/periods', [PayrollIntakeController::class, 'jsonStorePeriod'])->name('api.payroll.periods.store');
            Route::post('/api/payroll/periods/{payrollPeriod}/runs', [PayrollIntakeController::class, 'jsonStoreRun'])
                ->where('payrollPeriod', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.payroll.runs.store');
            Route::get('/api/payroll/runs/{payrollRun}', [PayrollIntakeController::class, 'jsonShowRun'])
                ->where('payrollRun', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.payroll.runs.show');
            Route::post('/api/payroll/runs/{payrollRun}/attendance', [PayrollIntakeController::class, 'jsonTakeAttendance'])
                ->where('payrollRun', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.payroll.runs.attendance');
        });
        // PAY-M2A-S2: company payroll policy versions. Reading and writing both need manage_payroll_policy.
        Route::middleware(RequireAttendancePayrollAction::class.':'.AttendancePayrollActionGrant::MANAGE_PAYROLL_POLICY)->group(function () {
            Route::get('/api/payroll/policies', [PayrollPolicyController::class, 'jsonIndex'])->name('api.payroll.policies.index');
            Route::post('/api/payroll/policies', [PayrollPolicyController::class, 'jsonStore'])->name('api.payroll.policies.store');
            Route::get('/api/payroll/policies/{policy}', [PayrollPolicyController::class, 'jsonShow'])
                ->where('policy', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.payroll.policies.show');
            Route::patch('/api/payroll/policies/{policy}', [PayrollPolicyController::class, 'jsonUpdate'])
                ->where('policy', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.payroll.policies.update');
            Route::post('/api/payroll/policies/{policy}/publish', [PayrollPolicyController::class, 'jsonPublish'])
                ->where('policy', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.payroll.policies.publish');
            Route::post('/api/payroll/policies/{policy}/withdraw', [PayrollPolicyController::class, 'jsonWithdraw'])
                ->where('policy', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.payroll.policies.withdraw');
        });
        // PAY-M1b-2C: salary structure and employee salary assignments. Reading and writing both need manage_salary_structure.
        // PAY-M1c-SEC: ProtectSalaryResponses is the innermost salary middleware (after the grant check).
        Route::middleware([RequireAttendancePayrollAction::class.':'.AttendancePayrollActionGrant::MANAGE_SALARY_STRUCTURE, ProtectSalaryResponses::class])->group(function () {
            Route::get('/api/payroll/subcategories', [SalaryStructureController::class, 'jsonSubcategories'])->name('api.payroll.subcategories.index');
            Route::post('/api/payroll/subcategories', [SalaryStructureController::class, 'jsonStoreSubcategory'])->name('api.payroll.subcategories.store');
            // PAY-M1c-3A (D-M1c-01): audited name and display-order correction.
            Route::patch('/api/payroll/subcategories/{subcategory}', [SalaryStructureController::class, 'jsonUpdateSubcategory'])
                ->where('subcategory', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.payroll.subcategories.update');
            Route::post('/api/payroll/subcategories/{subcategory}/deactivate', [SalaryStructureController::class, 'jsonDeactivateSubcategory'])
                ->where('subcategory', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.payroll.subcategories.deactivate');
            Route::get('/api/payroll/components', [SalaryStructureController::class, 'jsonComponents'])->name('api.payroll.components.index');
            Route::post('/api/payroll/components', [SalaryStructureController::class, 'jsonStoreComponent'])->name('api.payroll.components.store');
            Route::patch('/api/payroll/components/{component}', [SalaryStructureController::class, 'jsonUpdateComponent'])
                ->where('component', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.payroll.components.update');
            Route::post('/api/payroll/components/{component}/deactivate', [SalaryStructureController::class, 'jsonDeactivateComponent'])
                ->where('component', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.payroll.components.deactivate');
            Route::get('/api/payroll/salary-assignments', [SalaryAssignmentController::class, 'jsonHistory'])->name('api.payroll.salary-assignments.index');
            Route::get('/api/payroll/salary-assignments/valid-on', [SalaryAssignmentController::class, 'jsonValidOn'])->name('api.payroll.salary-assignments.valid-on');
            // PAY-M1c-3B (D-3B-10): company-wide Salary Assignment Status, read-only and server-paged.
            Route::get('/api/payroll/salary-assignments/status', [SalaryAssignmentController::class, 'jsonStatus'])->name('api.payroll.salary-assignments.status');
            Route::post('/api/payroll/salary-assignments', [SalaryAssignmentController::class, 'jsonStore'])->name('api.payroll.salary-assignments.store');
            Route::post('/api/payroll/salary-assignments/reactivate', [SalaryAssignmentController::class, 'jsonReactivate'])->name('api.payroll.salary-assignments.reactivate');
            Route::post('/api/payroll/salary-assignments/{assignment}/void', [SalaryAssignmentController::class, 'jsonVoid'])
                ->where('assignment', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.payroll.salary-assignments.void');
        });
        Route::middleware(RequireOrganizationMasters::class)->group(function () {
            foreach (['departments' => 'department', 'designations' => 'designation', 'branches' => 'branch'] as $path => $master) {
                Route::post('/api/'.$path, function (StoreOrganizationMasterRequest $request, CompanyContext $context) use ($master) {
                    return app(OrganizationMasterController::class)->jsonStore($request, $context, $master);
                })->name('api.'.$path.'.store');
                Route::put('/api/'.$path.'/{record}', function (UpdateOrganizationMasterRequest $request, CompanyContext $context, string $record) use ($master) {
                    return app(OrganizationMasterController::class)->jsonUpdate($request, $context, $master, $record);
                })->where('record', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                    ->name('api.'.$path.'.update');
            }
            Route::post('/api/location-nodes', function (StoreLocationNodeRequest $request, CompanyContext $context) {
                return app(OrganizationMasterController::class)->jsonStore($request, $context, 'location_node');
            })->name('api.location-nodes.store');
            Route::put('/api/location-nodes/{record}', function (UpdateOrganizationMasterRequest $request, CompanyContext $context, string $record) {
                return app(OrganizationMasterController::class)->jsonUpdate($request, $context, 'location_node', $record);
            })->where('record', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.location-nodes.update');
        });
        Route::middleware(RequireEmployeeManagement::class)->group(function () {
            Route::put('/api/employees/{employee}/department', [EmployeeLinkController::class, 'jsonSetDepartment'])
                ->where('employee', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.employees.department.update');
            Route::get('/api/company/members', [EmployeeLinkController::class, 'jsonMembers'])->name('api.company.members.index');
            Route::put('/api/company/members/{membership}/employee', [EmployeeLinkController::class, 'jsonLinkMember'])
                ->where('membership', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.company.members.employee.update');
        });
        // Step 19B M3: hidden (404) while the feature flag is off, then employee management only.
        Route::middleware([RequireEmploymentAssignmentsEnabled::class, RequireEmployeeManagement::class])->group(function () {
            Route::get('/api/employees/{employee}/employment-assignments', [EmploymentAssignmentController::class, 'jsonIndex'])
                ->where('employee', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.employees.employment-assignments.index');
            Route::post('/api/employees/{employee}/employment-assignments', [EmploymentAssignmentController::class, 'jsonStore'])
                ->where('employee', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.employees.employment-assignments.store');
        });
        Route::middleware(RequireEmployeeManagement::class)->group(function () {
            Route::get('/employees/create',[EmployeeController::class, 'create'])->name('employees.create');
            Route::post('/employees', [EmployeeController::class, 'store'])->name('employees.store');
            Route::put('/api/employees/{employee}', [EmployeeController::class, 'jsonUpdate'])
                ->where('employee', '[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}')
                ->name('api.employees.update');
        });
        Route::get('/employees/{employee}', [EmployeeController::class, 'show'])->name('employees.show');
        Route::middleware(RequireEmployeeManagement::class)->group(function () {
            Route::get('/employees/{employee}/edit', [EmployeeController::class, 'edit'])->name('employees.edit');
            Route::put('/employees/{employee}', [EmployeeController::class, 'update'])->name('employees.update');
            Route::get('/employees/{employee}/episodes/create', [EmploymentEpisodeController::class, 'create'])->name('employees.episodes.create');
            Route::post('/employees/{employee}/episodes', [EmploymentEpisodeController::class, 'store'])->name('employees.episodes.store');
            Route::get('/employees/{employee}/episodes/{episode}/edit', [EmploymentEpisodeController::class, 'edit'])->name('employees.episodes.edit');
            Route::put('/employees/{employee}/episodes/{episode}', [EmploymentEpisodeController::class, 'update'])->name('employees.episodes.update');
        });
    });
});
