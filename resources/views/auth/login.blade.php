<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Log in — {{ config('release.product') }}</title>
    <link rel="stylesheet" href="{{ asset('css/hrms.css') }}">
    @include('partials.brand-head')
    @inject('uatDemo', 'App\Uat\UatDemoLogin')
    @php
        // UAT-LOGIN-01B: the demo panel exists only while the full local test-database gate is open.
        $uatEnabled = $uatDemo->enabled();
        $uatGroups = $uatEnabled ? array_values(array_filter($uatDemo->accounts(), fn (array $group): bool => $group['accounts'] !== [])) : [];
    @endphp
    @if ($uatEnabled)
        <style>
            .uat-panel { border: 2px dashed #b45309; background: #fffbeb; }
            .uat-badge { display: inline-block; background: #b45309; color: #fff; border-radius: 999px; padding: 0.1rem 0.6rem; font-size: 0.8rem; font-weight: 600; }
            .uat-summary { margin: 0; display: grid; grid-template-columns: max-content 1fr; gap: 0.25rem 0.75rem; }
            .uat-summary dt { font-weight: 600; }
            .uat-summary dd { margin: 0; overflow-wrap: anywhere; }
        </style>
    @endif
    @inject('uatQuick', 'App\Uat\UatQuickLogin')
    @php
        $quickPanelVisible = app()->environment('uat')
            && \App\Uat\UatRuntimeGuard::flagState() === 'on'
            && \App\Uat\UatRuntimeGuard::configuredForUatDatabase()
            && app(\App\Uat\UatRuntimeGuard::class)->refusals() === [];
        $quickReady = $quickPanelVisible && $uatQuick->hrManagerReady(request()) && Route::has('uat-quick-login.store');
        // M2: existing Demo HR Administrator (two demo companies), same fixed-persona checks.
        $demoHrReady = $quickPanelVisible && $uatQuick->personaReady(\App\Uat\UatQuickLogin::DEMO_HR_ADMIN, request()) && Route::has('uat-quick-login.store');
        // M3-B: synthetic platform accounts (no company); same fixed-persona and local-only checks.
        $superAdminReady = $quickPanelVisible && $uatQuick->personaReady(\App\Uat\UatQuickLogin::SUPER_ADMIN, request()) && Route::has('uat-quick-login.store');
        $platformAdminReady = $quickPanelVisible && $uatQuick->personaReady(\App\Uat\UatQuickLogin::PLATFORM_ADMIN, request()) && Route::has('uat-quick-login.store');
    @endphp

    @if ($quickPanelVisible)
        <style>
            .nree-quick-panel {
                margin: 1rem 0 1.25rem;
                padding: 1rem;
                border: 1px solid #c6daee;
                border-radius: 12px;
                background: linear-gradient(135deg, #f4f9ff, #eaf3fc);
            }
            .nree-quick-panel h2 {
                margin: 0 0 .35rem;
                font-size: 1rem;
                color: #174c80;
            }
            .nree-quick-panel p {
                margin: 0 0 .8rem;
                font-size: .8rem;
                color: #52677c;
            }
            .nree-quick-grid {
                display: grid;
                grid-template-columns: repeat(2, minmax(0, 1fr));
                gap: .5rem;
            }
            .nree-quick-grid form {
                margin: 0;
                min-width: 0;
            }
            .nree-quick-tile {
                box-sizing: border-box;
                display: flex;
                flex-direction: column;
                align-items: center;
                justify-content: center;
                gap: .45rem;
                width: 100%;
                min-height: 112px;
                padding: .7rem .3rem;
                border: 1px solid #c6daee;
                border-radius: 10px;
                background: #fff;
                color: #174c80;
                text-align: center;
                white-space: normal;
                font: inherit;
            }
            .nree-quick-tile svg {
                width: 25px;
                height: 25px;
                flex-shrink: 0;
            }
            .nree-quick-tile strong {
                font-size: .78rem;
                line-height: 1.25;
            }
            .nree-quick-tile small {
                font-size: .68rem;
                line-height: 1.3;
                color: #64788b;
            }
            .nree-quick-tile:disabled {
                background: #f5f7fa;
                color: #718096;
                cursor: not-allowed;
                opacity: 1;
            }
            .nree-quick-tile.nree-quick-hr {
                background: #e8f2ff;
                border-color: #9abde2;
                color: #245e99;
            }
            .nree-quick-tile:not(:disabled):hover {
                background: #dcecff;
                border-color: #377ac0;
                cursor: pointer;
            }
            /* LOGIN-UX-01: a selected demo tile only fills the form; Sign in authenticates. */
            .nree-quick-tile[aria-pressed="true"] {
                background: #dcecff;
                border-color: #377ac0;
                box-shadow: inset 0 0 0 1px #377ac0;
            }
            .nree-quick-note {
                margin: .25rem 0 0;
                font-size: .8rem;
                color: #245e99;
            }
            .nree-quick-note[hidden] {
                display: none;
            }
            .nree-quick-tile:focus-visible {
                outline: 3px solid #377ac0;
                outline-offset: 2px;
            }
            @media (max-width: 380px) {
                .nree-quick-grid {
                    grid-template-columns: 1fr;
                }
                .nree-quick-tile {
                    min-height: 84px;
                }
            }
        </style>
    @endif
</head>
<body class="auth-body">
    <main class="auth-page">
      <div class="auth-shell">
        {{-- BRAND-BLADE: official NREE product logo as the primary identity (shown once on this screen). --}}
        <section class="auth-brand" aria-label="{{ config('release.product') }}">
            <img src="{{ config('release.assets.product_logo') }}" alt="NREE" class="auth-product-logo">
            <p class="auth-product">{{ config('release.product') }}</p>
            <p class="auth-release">{{ config('release.version') ? 'v'.config('release.version') : 'Version not assigned' }} · {{ config('release.maturity') }}</p>
        </section>
        <section class="auth-panel">
        <h1>Log in</h1>
        <p class="muted">Use the account issued for your company membership.</p>
        @if (session('status'))
            <p class="ok" role="status">{{ session('status') }}</p>
        @endif
        @if ($errors->any())
            <div class="errors" role="alert">
                <ul>
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif
@if ($quickPanelVisible)
        <section class="nree-quick-panel"
                 aria-labelledby="nree-quick-title"
                 data-utut-quick-login>

                <h2 id="nree-quick-title">UAT Quick Access</h2>
                <p>Administration Portal · Authorized testing roles</p>

                <div class="nree-quick-grid">
                    @if ($superAdminReady)
                        <button type="button"
                                    class="nree-quick-tile"
                                    data-quick-persona="super_admin"
                                    data-quick-email="{{ $uatQuick->personaDefinition('super_admin')['email'] }}"
                                    aria-pressed="false"
                                    aria-controls="email">
                        <svg viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="1.7"
                             aria-hidden="true">
                            <path d="M12 2l8 4v6c0 5-8 10-8 10S4 17 4 12V6z"/>
                            <path d="m8 12 3 3 5-6"/>
                        </svg>
                                <strong>Super Admin</strong>
                                <small>Select · Platform</small>
                            </button>
                    @else
                        <button type="button"
                                class="nree-quick-tile"
                                disabled>
                        <svg viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="1.7"
                             aria-hidden="true">
                            <path d="M12 2l8 4v6c0 5-8 10-8 10S4 17 4 12V6z"/>
                            <path d="m8 12 3 3 5-6"/>
                        </svg>
                            <strong>Super Admin</strong>
                            <small>Not yet available</small>
                        </button>
                    @endif

                    @if ($platformAdminReady)
                        <button type="button"
                                    class="nree-quick-tile"
                                    data-quick-persona="platform_admin"
                                    data-quick-email="{{ $uatQuick->personaDefinition('platform_admin')['email'] }}"
                                    aria-pressed="false"
                                    aria-controls="email">
                        <svg viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="1.7"
                             aria-hidden="true">
                            <circle cx="12" cy="7" r="4"/>
                            <path d="M4 21v-2a8 8 0 0 1 16 0v2"/>
                        </svg>
                                <strong>Admin</strong>
                                <small>Select · Platform</small>
                            </button>
                    @else
                        <button type="button"
                                class="nree-quick-tile"
                                disabled>
                        <svg viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="1.7"
                             aria-hidden="true">
                            <circle cx="12" cy="7" r="4"/>
                            <path d="M4 21v-2a8 8 0 0 1 16 0v2"/>
                        </svg>
                            <strong>Admin</strong>
                            <small>Not yet available</small>
                        </button>
                    @endif

                    @if ($quickReady)
                        <button type="button"
                                    class="nree-quick-tile nree-quick-hr"
                                    data-quick-persona="hr_manager"
                                    data-quick-email="{{ $uatQuick->personaDefinition('hr_manager')['email'] }}"
                                    aria-pressed="false"
                                    aria-controls="email">
                                <svg viewBox="0 0 24 24" fill="none"
                                     stroke="currentColor" stroke-width="1.7"
                                     aria-hidden="true">
                                    <circle cx="9" cy="7" r="3"/>
                                    <path d="M2 21v-3a7 7 0 0 1 14 0v3"/>
                                    <path d="M16 4a3 3 0 0 1 0 6M22 21v-3a6 6 0 0 0-4-6"/>
                                </svg>
                                <strong>HR Manager</strong>
                                <small>Select</small>
                            </button>
                    @else
                        <button type="button"
                                class="nree-quick-tile nree-quick-hr"
                                disabled>
                            <svg viewBox="0 0 24 24" fill="none"
                                 stroke="currentColor" stroke-width="1.7"
                                 aria-hidden="true">
                            <circle cx="9" cy="7" r="3"/>
                            <path d="M2 21v-3a7 7 0 0 1 14 0v3"/>
                            <path d="M16 4a3 3 0 0 1 0 6M22 21v-3a6 6 0 0 0-4-6"/>
                        </svg>
                        <strong>HR Manager</strong>
                        <small>Pending activation</small>
                        </button>
                    @endif

                    {{-- M2: Demo HR Administrator (Pro-edge Associates Ltd. and Viyellatex Group). --}}
                    @if ($demoHrReady)
                        <button type="button"
                                    class="nree-quick-tile nree-quick-hr"
                                    data-quick-persona="demo_hr_admin"
                                    data-quick-email="{{ $uatQuick->personaDefinition('demo_hr_admin')['email'] }}"
                                    aria-pressed="false"
                                    aria-controls="email">
                                <svg viewBox="0 0 24 24" fill="none"
                                     stroke="currentColor" stroke-width="1.7"
                                     aria-hidden="true">
                                    <path d="M3 21h18M5 21V7l7-4 7 4v14M9 21v-4h6v4"/>
                                    <path d="M9 9h.01M15 9h.01M9 13h.01M15 13h.01"/>
                                </svg>
                                <strong>Demo HR Administrator</strong>
                                <small>Select · 4 companies</small>
                            </button>
                    @else
                        <button type="button"
                                class="nree-quick-tile nree-quick-hr"
                                disabled>
                            <svg viewBox="0 0 24 24" fill="none"
                                 stroke="currentColor" stroke-width="1.7"
                                 aria-hidden="true">
                                <path d="M3 21h18M5 21V7l7-4 7 4v14M9 21v-4h6v4"/>
                                <path d="M9 9h.01M15 9h.01M9 13h.01M15 13h.01"/>
                            </svg>
                            <strong>Demo HR Administrator</strong>
                            <small>Pending activation</small>
                        </button>
                    @endif

                </div>
                @if (Route::has('uat-quick-login.store'))
                    <form method="post"
                          action="{{ route('uat-quick-login.store', [], false) }}"
                          hidden
                          data-quick-form>
                        @csrf
                        <input type="hidden" name="persona" value="" data-quick-form-persona>
                    </form>
                @endif
            </section>
        @endif

        <form class="card grid" method="post" action="{{ route('login.store') }}" data-login-form>
            @csrf
            <div>
                <label for="email">Email</label>
                <input id="email" name="email" type="email" value="{{ old('email') }}" autocomplete="username" required>
            </div>
            <div>
                <label for="password">Password</label>
                <input id="password" name="password" type="password" autocomplete="current-password" required>
                @if ($quickPanelVisible)
                    <p class="nree-quick-note" role="status" hidden data-quick-note>Demo credential selected (••••••••). Select Log in or press Enter to continue.</p>
                @endif
            </div>
            <div>
                <button type="submit">Log in</button>
            </div>
        </form>
        @if ($quickPanelVisible)
            <script>
                // LOGIN-UX-01: selecting a demo tile fills the email and shows a masked indicator only.
                // No password or hash ever reaches the page. Log in / Enter then submits the existing
                // guarded quick-login form (CSRF, origin, persona and audit checks unchanged).
                // Editing the email or password returns to normal credential sign-in.
                (function () {
                    var form = document.querySelector('[data-login-form]');
                    var quick = document.querySelector('[data-quick-form]');
                    var note = document.querySelector('[data-quick-note]');
                    if (!form || !quick || !note) { return; }
                    var email = form.querySelector('#email');
                    var password = form.querySelector('#password');
                    var tiles = document.querySelectorAll('[data-quick-persona]');
                    var selected = null;
                    var placeholder = password.getAttribute('placeholder');

                    function clear() {
                        selected = null;
                        note.hidden = true;
                        password.required = true;
                        if (placeholder === null) { password.removeAttribute('placeholder'); } else { password.setAttribute('placeholder', placeholder); }
                        tiles.forEach(function (tile) { tile.setAttribute('aria-pressed', 'false'); });
                    }

                    tiles.forEach(function (tile) {
                        tile.addEventListener('click', function () {
                            clear();
                            selected = tile.getAttribute('data-quick-persona');
                            tile.setAttribute('aria-pressed', 'true');
                            email.value = tile.getAttribute('data-quick-email') || '';
                            password.value = '';
                            password.required = false;
                            password.setAttribute('placeholder', '••••••••');
                            note.hidden = false;
                            form.querySelector('button[type="submit"]').focus();
                        });
                    });
                    email.addEventListener('input', clear);
                    password.addEventListener('input', clear);

                    form.addEventListener('submit', function (event) {
                        if (selected === null) { return; }
                        event.preventDefault();
                        quick.querySelector('[data-quick-form-persona]').value = selected;
                        quick.submit();
                    });
                })();
            </script>
        @endif

        @if ($uatEnabled)
            <section class="card uat-panel" aria-labelledby="uat-demo-title" data-uat-demo-login>
                <h2 id="uat-demo-title">Local UAT Demo Login <span class="uat-badge">Test database only</span></h2>
                <p class="muted">For local browser UAT against <strong>proedge_new_hrms_test</strong>. Choose a company, then an account. No password is used: the account signs in with its existing memberships and permissions only. Roles that are not implemented yet, such as Super Admin, Company Admin or Department Manager, are not offered.</p>
                @if ($uatGroups === [])
                    <p class="note">No Phase 1 UAT account is available.</p>
                @else
                    <form class="grid" method="post" action="{{ route('uat-demo-login.store') }}">
                        @csrf
                        <div class="grid two">
                            <div>
                                <label for="uat-company">Company</label>
                                <select id="uat-company" name="company_id" required>
                                    @foreach ($uatGroups as $group)
                                        <option value="{{ $group['company_id'] }}" @selected(old('company_id') === $group['company_id'])>{{ $group['company_name'] }}@if ($group['company_code']) ({{ $group['company_code'] }})@endif</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label for="uat-account">Role / account</label>
                                <select id="uat-account" name="user_id" required>
                                    @foreach ($uatGroups as $group)
                                        <optgroup label="{{ $group['company_name'] }}" data-company="{{ $group['company_id'] }}">
                                            @foreach ($group['accounts'] as $account)
                                                <option value="{{ $account['user_id'] }}" data-company="{{ $group['company_id'] }}" data-email="{{ $account['email'] }}" data-role="{{ $account['role'] }}" @selected(old('user_id') === $account['user_id'])>{{ $account['name'] }} — {{ $account['email'] }}</option>
                                            @endforeach
                                        </optgroup>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                        <dl class="uat-summary" aria-live="polite">
                            <dt>Sign-in email</dt>
                            <dd id="uat-email">—</dd>
                            <dt>Access</dt>
                            <dd id="uat-role">—</dd>
                        </dl>
                        <div>
                            <button type="submit">Log in to Workspace</button>
                        </div>
                    </form>
                    <script>
                        (function () {
                            var company = document.getElementById('uat-company');
                            var account = document.getElementById('uat-account');
                            var email = document.getElementById('uat-email');
                            var role = document.getElementById('uat-role');
                            if (!company || !account) { return; }
                            function show() {
                                var option = account.options[account.selectedIndex];
                                email.textContent = option && option.dataset.company === company.value ? option.dataset.email : '—';
                                role.textContent = option && option.dataset.company === company.value ? option.dataset.role : '—';
                            }
                            function filter() {
                                var first = null;
                                Array.prototype.forEach.call(account.querySelectorAll('optgroup'), function (group) {
                                    var match = group.dataset.company === company.value;
                                    group.hidden = !match;
                                    group.disabled = !match;
                                });
                                Array.prototype.forEach.call(account.options, function (option) {
                                    if (option.dataset.company === company.value && first === null) { first = option; }
                                });
                                var current = account.options[account.selectedIndex];
                                if (!current || current.dataset.company !== company.value) {
                                    account.value = first ? first.value : '';
                                }
                                show();
                            }
                            company.addEventListener('change', filter);
                            account.addEventListener('change', show);
                            filter();
                        })();
                    </script>
                @endif
            </section>
        @endif
      </div>
      @include('partials.brand-footer')
    </main>
</body>
</html>
