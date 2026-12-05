<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class LoginController extends Controller
{
    /** UX-NAV-01A: the authenticated React application; its landing page picks the first permitted workspace. */
    public const APPLICATION_HOME = '/session';

    /** M2 (D-LOCAL-03): every company-scoped sign-in continues to company selection. */
    public const COMPANY_SELECTION = '/company';

    /** M3-B (D-PLAT-02): active platform administrators open the platform workspace; no company is selected. */
    public const PLATFORM_HOME = '/platform';

    public function create(): View
    {
        return view('auth.login');
    }

    public function store(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $authenticated = Auth::attempt([
            'email' => strtolower($input['email']),
            'password' => $input['password'],
        ]);

        if (! $authenticated) {
            throw ValidationException::withMessages([
                'email' => 'Those credentials are not valid.',
            ]);
        }

        $request->session()->regenerate();
        // M2 (D-LOCAL-03): a new sign-in never inherits a company selection.
        $request->session()->forget(\App\Tenancy\CompanyContext::SESSION_KEY);

        // UX-NAV-01A / M2: the user first selects an authorized company; the React landing
        // page then opens the workspace their own grants allow. A remembered deep link is
        // still honoured (company routes send it through selection first), except the legacy
        // directory and the site root, which would bypass that landing page.
        $intended = $request->session()->pull('url.intended');
        $path = is_string($intended) ? parse_url($intended, PHP_URL_PATH) : null;

        // M3-B: an active platform administrator goes to the platform workspace (a remembered
        // platform deep link is kept). Company access still needs explicit memberships (D-PLAT-02).
        if (app(\App\Platform\PlatformAuthority::class)->administrator($request->user()) !== null) {
            return redirect()->to(is_string($path) && str_starts_with($path, self::PLATFORM_HOME) ? $intended : self::PLATFORM_HOME);
        }
        if (! is_string($path) || in_array(rtrim($path, '/'), ['', '/employees'], true)) {
            return redirect()->to(self::COMPANY_SELECTION);
        }

        return redirect()->to($intended);
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('status', 'You have signed out.');
    }
}
