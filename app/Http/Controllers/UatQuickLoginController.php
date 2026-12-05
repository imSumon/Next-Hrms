<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AuditEvent;
use App\Models\PlatformAuditEvent;
use App\Tenancy\CompanyContext;
use App\Uat\UatQuickLogin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class UatQuickLoginController extends Controller
{
    public function __construct(
        private UatQuickLogin $quickLogin
    ) {}

    public function store(Request $request): RedirectResponse
    {
        abort_unless($this->quickLogin->registersRoute(), 404);

        abort_if(Auth::check(), 403);

        // Accept only the canonical HTML form submission.
        $contentType = strtolower(trim(explode(
            ';',
            (string) $request->headers->get('content-type'),
            2
        )[0]));

        abort_unless(
            $request->isMethod('POST')
                && $contentType === 'application/x-www-form-urlencoded'
                && $request->query->all() === []
                && $request->files->all() === [],
            404
        );

        $body = $request->request->all();

        $unexpected = array_diff(
            array_keys($body),
            ['persona', '_token']
        );

        abort_if($unexpected !== [], 404);

        $persona = $body['persona'] ?? null;

        abort_unless(
            is_string($persona)
                && in_array($persona, UatQuickLogin::PERSONAS, true),
            404
        );

        // Includes request, runtime, company, membership
        // and exact permission eligibility checks.
        $account = $this->quickLogin->resolve(
            $persona,
            $request
        );

        abort_if($account === null, 404);

        // Authentication must not proceed if mandatory
        // audit recording fails.
        // M2 (D-LOCAL-03): one audit row per authorized company, all or none.
        // No company is selected here; the user chooses one next.
        $platform = UatQuickLogin::isPlatformPersona($persona);

        try {
            DB::transaction(function () use ($account, $persona, $platform): void {
                if ($platform) {
                    // M3-B: platform accounts have no company, so the audit row goes to the
                    // append-only platform audit (company audit_events require a company).
                    $administrator = $account['platform_administrator'] ?? null;
                    if ($administrator === null || $account['companies'] !== []) {
                        throw new \RuntimeException('Platform quick-login eligibility is incomplete.');
                    }
                    $event = PlatformAuditEvent::query()->create([
                        'acting_user_id' => (string) $account['user']->id,
                        'action_kind' => PlatformAuditEvent::ACTION_UAT_QUICK_LOGIN,
                        'subject_kind' => PlatformAuditEvent::SUBJECT_PLATFORM_ADMINISTRATOR,
                        'subject_id' => (string) $administrator->id,
                        'company_id' => null,
                        'previous_value' => null,
                        'new_value' => [
                            'persona' => $persona,
                            'user_id' => (string) $account['user']->id,
                            'tier' => (string) $administrator->tier,
                            'workspace' => LoginController::PLATFORM_HOME,
                            'company_selection' => 'not_applicable',
                            'database' => 'proedge_new_hrms_uat',
                            'outcome' => 'authentication_authorized',
                        ],
                        'reason' => 'Guarded operational UAT quick-login authorization',
                        'source' => 'web',
                        'acted_at' => now(),
                    ]);
                    if (! $event->exists) {
                        throw new \RuntimeException('Quick-login audit was not recorded.');
                    }

                    return;
                }

                foreach ($account['companies'] as $company) {
                    $event = AuditEvent::query()->create([
                        'company_id' => $company->id,
                        'subject_kind' => 'user',
                        'subject_id' => (string) $account['user']->id,
                        'action_kind' => AuditEvent::ACTION_UAT_QUICK_LOGIN,
                        'acting_user_id' => (string) $account['user']->id,
                        'acted_at' => now(),
                        'previous_value' => null,
                        'new_value' => [
                            'persona' => $persona,
                            'user_id' => (string) $account['user']->id,
                            'company_id' => (string) $company->id,
                            'company_code' => $company->getAttribute('company_code'),
                            'authorized_company_count' => count($account['companies']),
                            'workspace' => '/company',
                            'company_selection' => 'required',
                            'database' => 'proedge_new_hrms_uat',
                            'outcome' => 'authentication_authorized',
                        ],
                        'reason' => 'Guarded operational UAT quick-login authorization',
                    ]);

                    if (! $event->exists) {
                        throw new \RuntimeException('Quick-login audit was not recorded.');
                    }
                }
            });
        } catch (\Throwable) {
            abort(503);
        }

        try {
            Auth::login($account['user'], false);

            if (! $request->session()->regenerate(true)) {
                throw new \RuntimeException(
                    'Quick-login session regeneration failed.'
                );
            }

            $request->session()->forget('url.intended');

            // M2 (D-LOCAL-03): company-scoped users always select a company.
            $request->session()->forget(CompanyContext::SESSION_KEY);
        } catch (\Throwable) {
            // Attempt each cleanup independently. A failed
            // operation must not skip the remaining cleanup.
            try {
                Auth::logout();
            } catch (\Throwable) {
                // Continue with session cleanup.
            }

            try {
                $request->session()->flush();
            } catch (\Throwable) {
                // Continue with session invalidation.
            }

            try {
                $request->session()->invalidate();
            } catch (\Throwable) {
                // Continue with token regeneration.
            }

            try {
                $request->session()->regenerateToken();
            } catch (\Throwable) {
                // Authentication must still fail.
            }

            abort(503, '', ['Cache-Control' => 'no-store']);
        }

        // M3-B: platform accounts open the platform workspace without company selection.
        return ($platform ? redirect()->to(LoginController::PLATFORM_HOME) : redirect()->route('company.choose'))
            ->header('Cache-Control', 'no-store');
    }
}