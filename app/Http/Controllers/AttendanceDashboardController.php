<?php

namespace App\Http\Controllers;

use App\Attendance\AttendanceDashboard;
use App\Attendance\DeviceLogPreview;
use App\Attendance\DeviceLogSource;
use App\Attendance\DeviceSourceAuthorization;
use App\Attendance\DeviceSyncHistory;
use App\Models\AttendancePolicy;
use App\Punch\PunchRecordingRegistry;
use Illuminate\Auth\Access\AuthorizationException;
use App\Http\Requests\AttendanceDashboardRequest;
use App\Http\Requests\DeviceLogPreviewRequest;
use App\Http\Requests\ImportDeviceLogBatchRequest;
use App\Models\Company;
use App\Punch\DevicePunchBatchImport;
use App\Tenancy\CompanyContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

class AttendanceDashboardController extends Controller
{
    public function jsonDashboard(AttendanceDashboardRequest $request, CompanyContext $context, AttendanceDashboard $dashboard): JsonResponse
    {
        $company = $this->company($context);

        return response()->json(['company_name' => $company->company_name] + $dashboard->build($company->id, $request->validated('date')));
    }

    public function jsonDeviceLogPreview(DeviceLogPreviewRequest $request, CompanyContext $context, DeviceLogSource $source, DeviceLogPreview $preview): JsonResponse
    {
        $company = $this->company($context);
        if (! $source->isConfigured()) {
            return response()->json([
                'company_name' => $company->company_name,
                'source' => $source->describe(),
                'writes_enabled' => false,
                'blocking_decisions' => DeviceLogPreview::BLOCKING_DECISIONS,
            ]);
        }

        try {
            $result = $preview->build($company->id, $request->validated('from'), $request->validated('to'));
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (\Throwable) {
            return response()->json([
                'message' => 'The device log source could not be read. This is a connection failure, not a relay delay.',
                'connectivity' => 'failed',
                'source' => $source->describe(),
                'writes_enabled' => false,
            ], 503);
        }

        return response()->json(['company_name' => $company->company_name] + $result);
    }

    public function jsonDeviceLogImport(ImportDeviceLogBatchRequest $request, CompanyContext $context, DeviceLogSource $source, DevicePunchBatchImport $batch, DeviceSyncHistory $history): JsonResponse
    {
        $company = $this->company($context);
        if (! $source->isConfigured()) {
            return response()->json([
                'company_name' => $company->company_name,
                'source' => $source->describe(),
                'writes_enabled' => false,
                'import_confirmed' => false,
                'durable_exception_storage' => false,
                'blocking_decisions' => DevicePunchBatchImport::BLOCKING_DECISIONS,
            ]);
        }

        $validated = $request->validated();
        $confirm = $request->boolean('confirm');

        try {
            $result = $batch->run(
                $company->id,
                $validated['from'],
                $validated['to'],
                $confirm,
                $validated['fingerprint'] ?? null,
                $validated['source_event_ids'] ?? null,
            );
        } catch (ValidationException|AuthorizationException $exception) {
            throw $exception;
        } catch (\Throwable) {
            // ATT-SYNC-02: a connection failure is recorded apart from relay delays.
            if ($confirm) {
                $history->recordFailed($company->id, $validated['from'], $validated['to'], 'source_unreachable');
            }

            return response()->json([
                'message' => 'The device log source could not be read. This is a connection failure, not a relay delay.',
                'connectivity' => 'failed',
                'source' => $source->describe(),
                'writes_enabled' => false,
                'import_confirmed' => false,
            ], 503);
        }
        if ($confirm && ($result['import_confirmed'] ?? false) === true) {
            $history->recordCompleted($company->id, $result);
        }

        return response()->json(['company_name' => $company->company_name] + $result + ['summary' => DeviceSyncHistory::summary($result['counts'] ?? [])]);
    }

    /**
     * ATT-SYNC-02: read-only synchronization status for the Attendance Dashboard.
     */
    public function jsonDeviceSyncStatus(CompanyContext $context, DeviceLogSource $source, DeviceLogPreview $preview, DeviceSyncHistory $history, PunchRecordingRegistry $punches, DeviceSourceAuthorization $authorization): JsonResponse
    {
        $company = $this->company($context);
        $freshness = null;
        if ($source->isConfigured()) {
            try {
                $freshness = $preview->sourceFreshness($company->id);
            } catch (ValidationException $exception) {
                throw $exception;
            } catch (\Throwable) {
                $freshness = ['connectivity' => 'failed', 'message' => 'The device log source could not be read. This is a connection failure, not a relay delay.'];
            }
        }
        $policy = AttendancePolicy::query()->where('company_id', $company->id)->first();
        $today = now()->setTimezone($policy?->timezone ?: config('app.timezone'))->toDateString();
        try {
            $punches->authorizedDeviceWriter();
            $canImport = true;
        } catch (AuthorizationException) {
            $canImport = false;
        }
        // ATT-SYNC-03: time bases are approved per source kind; Sync now has its own switch.
        $bases = $authorization->bases();
        $basisApproved = $authorization->anyApproved();
        $blocked = match (true) {
            ! $source->isConfigured() => 'No device log source is configured.',
            ! $basisApproved => 'Import is disabled until a source time basis is approved (GEO: D-SYNC-03-GEO, biometric: D-SYNC-03).',
            ! $authorization->manualSyncEnabled() => 'Manual synchronization is not enabled yet. The first import is a controlled, separately approved run.',
            ! $canImport => 'Your account does not hold the punch-recording writer grant for this company.',
            default => null,
        };

        return response()->json([
            'company_name' => $company->company_name,
            'source' => $source->describe(),
            'freshness' => $freshness,
            'time_basis_approved' => $basisApproved,
            'time_bases' => $bases,
            'manual_sync_enabled' => $authorization->manualSyncEnabled(),
            'can_import' => $canImport,
            'sync_enabled' => $blocked === null,
            'sync_blocked_reason' => $blocked,
            'last_successful_sync' => $history->lastCompleted($company->id),
            'last_attempt' => $history->lastAttempt($company->id),
            'suggested_range' => $history->suggestedRange($company->id, $today),
            'automatic_sync' => ['enabled' => false, 'note' => 'Manual only. Automatic synchronization is a later milestone.'],
            'upstream_refresh' => 'The legacy VLOG relay (biometric on request, GEO at scheduled times) is refreshed outside NREE. NREE never triggers it.',
        ]);
    }

    private function company(CompanyContext $context): Company
    {
        $company = Company::query()->find($context->companyId);
        abort_if($company === null, 404);

        return $company;
    }
}
