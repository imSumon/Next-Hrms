<?php

namespace App\Http\Controllers;

use App\Models\AuditEvent;
use App\Tenancy\CompanyContext;
use App\Uat\UatDemoLogin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * UAT-LOGIN-01: local test-database-only sign-in for Phase 1 UAT accounts.
 * Responds 404 whenever the gate is closed. The account and company are
 * re-verified on every request; nothing is authenticated before every check
 * has passed.
 */
class UatDemoLoginController extends Controller
{
    private const ULID = 'regex:/^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$/';

    public function __construct(private UatDemoLogin $demo) {}

    public function store(Request $request): RedirectResponse
    {
        abort_unless($this->demo->enabled(), 404);

        $input = $request->validate([
            'user_id' => ['required', 'string', self::ULID],
            'company_id' => ['required', 'string', self::ULID],
            'email' => ['prohibited'],
            'password' => ['prohibited'],
        ]);

        $account = $this->demo->eligibleAccount($input['user_id'], $input['company_id']);
        if ($account === null) {
            throw ValidationException::withMessages([
                'user_id' => 'That demo account is not available for that company.',
            ]);
        }

        Auth::login($account['user']);
        $request->session()->regenerate();
        $request->session()->put(CompanyContext::SESSION_KEY, (string) $account['company']->id);

        AuditEvent::query()->create([
            'company_id' => $account['company']->id,
            'subject_kind' => 'user',
            'subject_id' => (string) $account['user']->id,
            'action_kind' => AuditEvent::ACTION_UAT_DEMO_LOGIN,
            'acting_user_id' => (string) $account['user']->id,
            'acted_at' => now(),
            'previous_value' => null,
            'new_value' => [
                'user_id' => (string) $account['user']->id,
                'company_id' => (string) $account['company']->id,
                'company_code' => $account['company']->getAttribute('company_code'),
                'workspace' => $account['workspace'],
                'ip' => $request->ip(),
                'database' => \App\Console\LocalTestDatabaseGuard::DATABASE,
            ],
            'reason' => 'Local UAT demo sign-in (test database only)',
        ]);

        return redirect()->to($account['workspace']);
    }
}
