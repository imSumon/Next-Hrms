<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Log in — Universal HRMS</title>
    <link rel="stylesheet" href="{{ asset('css/hrms.css') }}">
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
</head>
<body>
    <main class="wrap">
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
        <form class="card grid" method="post" action="{{ route('login.store') }}">
            @csrf
            <div>
                <label for="email">Email</label>
                <input id="email" name="email" type="email" value="{{ old('email') }}" autocomplete="username" required>
            </div>
            <div>
                <label for="password">Password</label>
                <input id="password" name="password" type="password" autocomplete="current-password" required>
            </div>
            <div>
                <button type="submit">Log in</button>
            </div>
        </form>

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
    </main>
</body>
</html>
