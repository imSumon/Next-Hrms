<?php

namespace App\Http\Middleware;

use App\Attendance\AttendancePayrollActionGrantCheck;
use App\Models\AttendancePayrollActionGrant;
use App\Models\CompanyMembership;
use App\Punch\PunchRecordingWriterGrant;
use App\Tenancy\CompanyContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * One action grant in the active company, or any one of several when the
 * route lists more (read-only period and handoff views). The listed value
 * punch_recording_writer accepts the punch-recording writer grant instead.
 */
class RequireAttendancePayrollAction
{
    public const PUNCH_RECORDING_WRITER = 'punch_recording_writer';

    public function handle(Request $request, Closure $next, string ...$actions): Response
    {
        foreach ($actions as $action) {
            if ($action !== self::PUNCH_RECORDING_WRITER && ! in_array($action, AttendancePayrollActionGrant::ACTIONS, true)) {
                throw new \InvalidArgumentException('Unknown attendance or payroll action.');
            }
        }
        if ($actions === []) {
            throw new \InvalidArgumentException('An attendance or payroll action is required.');
        }
        $user = $request->user();
        $companyId = app(CompanyContext::class)->companyId;
        $allowed = $user !== null && is_string($companyId) && $this->allowsAny((string) $user->id, $companyId, $actions);

        if (! $allowed) {
            return response()->json(['message' => 'This action is not authorized for the active company.'] + (count($actions) === 1 ? ['action' => $actions[0]] : ['actions' => $actions]), 403);
        }

        return $next($request);
    }

    /**
     * @param  list<string>  $actions
     */
    private function allowsAny(string $userId, string $companyId, array $actions): bool
    {
        foreach ($actions as $action) {
            if ($action === self::PUNCH_RECORDING_WRITER) {
                $member = CompanyMembership::query()->where('user_id', $userId)->where('company_id', $companyId)->where('status', 'active')->exists();
                if ($member && app(PunchRecordingWriterGrant::class)->allows($userId, $companyId)) {
                    return true;
                }

                continue;
            }
            if (app(AttendancePayrollActionGrantCheck::class)->allows($userId, $companyId, $action)) {
                return true;
            }
        }

        return false;
    }
}
