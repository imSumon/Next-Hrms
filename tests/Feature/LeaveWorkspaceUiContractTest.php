<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * LEAVE-CORE-03: the React leave workspace routes, grant-based menu and the
 * existing leave endpoints it calls.
 */
class LeaveWorkspaceUiContractTest extends TestCase
{
    public function test_the_leave_workspace_routes_menu_and_endpoints_follow_the_existing_grants(): void
    {
        $app = $this->source('src/App.tsx');
        $links = $this->source('src/components/RealSessionLinks.tsx');
        $layout = $this->source('src/components/LeaveLayout.tsx');
        $client = $this->source('src/lib/leaveApi.ts');
        $myLeave = $this->source('src/pages/RealSessionMyLeavePage.tsx');
        $approvals = $this->source('src/pages/RealSessionLeaveApprovalsPage.tsx');
        $hr = $this->source('src/pages/RealSessionLeaveHrPage.tsx');

        foreach (['path="/session/leave"', 'path="/session/leave/approvals"', 'path="/session/leave/hr"'] as $route) {
            $this->assertStringContainsString($route, $app);
        }
        $this->assertStringContainsString('to="/session/leave"', $links);

        $this->assertStringContainsString("grants.employee ? [{ key: '/session/leave'", $layout);
        $this->assertStringContainsString("grants.approver_levels.length > 0 ? [{ key: '/session/leave/approvals'", $layout);
        $this->assertStringContainsString("grants.writer || grants.confirmer || grants.submitter || grants.cancellation_reviewer ? [{ key: '/session/leave/hr'", $layout);
        $this->assertStringContainsString('/cancellation`', $client);
        $this->assertStringContainsString('/api/leave-cancellations', $client);
        $this->assertStringContainsString('access.cancellation_reviewer ?', $hr);
        $this->assertStringContainsString('LeaveCancellationActions', $myLeave);
        $this->assertStringContainsString('grants.writer ? [', $layout);

        foreach ([
            "'/api/leave-access'", '/api/my-leave-balances', '/api/employee-leave-balances', "'/api/leave-requests'", "'/api/leave-requests/assisted'",
            "'/api/my-leave-requests'", '/withdraw', '/api/leave-approvals', '/decision', '/confirm', "'/api/leave-positions'", '/api/employees?q=',
        ] as $endpoint) {
            $this->assertStringContainsString($endpoint, $client);
        }

        $this->assertStringContainsString('Available to request', $myLeave);
        $this->assertStringContainsString('Reserved', $myLeave);
        $this->assertStringContainsString('Withdraw pending application', $myLeave);
        $this->assertStringContainsString('resultMessage(result)', $myLeave);
        $this->assertStringContainsString('A note is required', $approvals);
        $this->assertStringContainsString('access.approver_levels.includes(detail.approved_levels + 1)', $approvals);
        $this->assertStringContainsString('canConfirm={access.confirmer}', $hr);
        $this->assertStringContainsString('access.submitter ?', $hr);

        $all = $client.$myLeave.$approvals.$hr.$layout;
        $this->assertStringNotContainsString('company_id', $all);
        $this->assertStringNotContainsString('can_manage_employees', $all);
        $this->assertStringNotContainsString('payroll', strtolower($all));
    }

    private function source(string $path): string
    {
        $file = base_path('frontend/'.$path);
        $this->assertFileExists($file);

        return (string) file_get_contents($file);
    }
}
