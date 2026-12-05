<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Select company — {{ config('release.product') }}</title>
    <link rel="stylesheet" href="{{ asset('css/hrms.css') }}">
    @include('partials.brand-head')
    {{-- M2 (D-LOCAL-03): compact company selection in the common Crystal Blue sign-in layout. --}}
    <style>
        .nree-company-form { position: relative; }
        .nree-combo-field { position: relative; margin-bottom: 0 !important; }
        .nree-combo input[type="text"] { padding-right: 2.2rem !important; cursor: pointer; }
        .nree-combo-toggle {
            position: absolute; right: .35rem; top: 50%; transform: translateY(-50%);
            border: 0; background: transparent; color: #285E96; padding: .25rem .4rem; cursor: pointer; font: inherit; line-height: 1;
        }
        .nree-combo-list {
            position: absolute; z-index: 10; left: 0; right: 0; top: calc(100% + .25rem);
            margin: 0; padding: .3rem; list-style: none; max-height: 15rem; overflow-y: auto;
            background: #fff; border: 1px solid #9ABDE2; border-radius: 8px;
            box-shadow: 0 12px 32px rgba(23,62,109,0.16);
        }
        .nree-combo-list[hidden], .nree-combo-list li[hidden] { display: none; }
        .nree-combo-list li {
            display: flex; align-items: center; justify-content: space-between; gap: .5rem;
            padding: .5rem .6rem; border-radius: 6px; color: #173E6D; cursor: pointer; margin: 0 !important;
        }
        .nree-combo-list li[aria-selected="true"] { font-weight: 700; }
        .nree-combo-list li.is-active, .nree-combo-list li:hover { background: #E8F2FF; }
        .nree-combo-list li small { font-size: .7rem; font-weight: 700; color: #fff; background: #2879D1; border-radius: 999px; padding: .1rem .5rem; }
        .nree-combo-list .nree-combo-empty { color: #64788b; cursor: default; background: transparent !important; }
        .nree-company-form button[type="submit"]:disabled { background: #9ABDE2 !important; cursor: not-allowed !important; }
        .nree-company-footer { margin-top: 1rem; display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .75rem; font-size: .85rem; color: #52677c; }
        .nree-company-footer form { margin: 0; }
        .nree-signout { background: transparent; color: #285E96; border: 1px solid #c6daee; border-radius: 8px; padding: .4rem .9rem; font: inherit; cursor: pointer; }
        .nree-signout:hover { background: #e8f2ff; }
        .nree-signout:focus-visible, .nree-combo-toggle:focus-visible { outline: 3px solid #2879D1; outline-offset: 2px; }
    </style>
</head>
<body class="auth-body">
    <main class="auth-page">
      <div class="auth-shell">
        <section class="auth-brand" aria-label="{{ config('release.product') }}">
            <img src="{{ config('release.assets.product_logo') }}" alt="NREE" class="auth-product-logo">
            <p class="auth-product">{{ config('release.product') }}</p>
            <p class="auth-release">{{ config('release.version') ? 'v'.config('release.version') : 'Version not assigned' }} · {{ config('release.maturity') }}</p>
        </section>
        <section class="auth-panel">
            <h1>Select a company</h1>
            <p class="muted">Signed in as <strong>{{ auth()->user()->name }}</strong>. Choose the company you want to work in.</p>
            @include('employees.partials.errors')

            <form class="card grid nree-company-form" method="post" action="{{ route('company.switch', [], false) }}" data-company-select>
                @csrf
                <input type="hidden" name="company_id" value="" data-company-id>
                <div class="nree-combo">
                    <label for="company-search" id="company-label">Company</label>
                    <div class="nree-combo-field">
                    <input id="company-search" type="text" role="combobox" autocomplete="off"
                           aria-autocomplete="list" aria-expanded="false" aria-controls="company-options"
                           aria-describedby="company-hint" placeholder="Search or select a company" data-company-search>
                    <button type="button" class="nree-combo-toggle" aria-label="Show companies" tabindex="-1" data-company-toggle>&#9662;</button>
                    <ul id="company-options" class="nree-combo-list" role="listbox" aria-labelledby="company-label" hidden data-company-options>
                        @foreach ($memberships as $membership)
                            @php($current = $selectedCompanyId === $membership->company_id)
                            <li role="option" id="company-option-{{ $loop->index }}" aria-selected="false"
                                data-id="{{ $membership->company_id }}" data-name="{{ $membership->company->company_name }}">
                                <span>{{ $membership->company->company_name }}</span>
                                @if ($current)<small>Current</small>@endif
                            </li>
                        @endforeach
                        <li class="nree-combo-empty" role="presentation" hidden data-company-empty>No matching company</li>
                    </ul>
                    </div>
                    <p id="company-hint" class="muted" style="font-size:.78rem;margin:.3rem 0 0;">Only companies where your account has an active membership are listed.</p>
                </div>
                <div>
                    <button type="submit" disabled data-company-continue>Continue</button>
                </div>
            </form>
            <noscript>
                <form class="card grid" method="post" action="{{ route('company.switch', [], false) }}">
                    @csrf
                    <div>
                        <label for="company-plain">Company</label>
                        <select id="company-plain" name="company_id" required>
                            @foreach ($memberships as $membership)
                                <option value="{{ $membership->company_id }}">{{ $membership->company->company_name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div><button type="submit">Continue</button></div>
                </form>
            </noscript>

            <div class="nree-company-footer">
                <span>{{ $memberships->count() === 1 ? '1 authorized company' : $memberships->count().' authorized companies' }}</span>
                <form method="post" action="{{ route('logout', [], false) }}">
                    @csrf
                    <button type="submit" class="nree-signout">Sign out</button>
                </form>
            </div>
        </section>
      </div>
      @include('partials.brand-footer')
    </main>
    <script>
    (function () {
        var form = document.querySelector('[data-company-select]');
        if (!form) { return; }
        var input = form.querySelector('[data-company-search]');
        var hidden = form.querySelector('[data-company-id]');
        var list = form.querySelector('[data-company-options]');
        var empty = form.querySelector('[data-company-empty]');
        var toggle = form.querySelector('[data-company-toggle]');
        var submit = form.querySelector('[data-company-continue]');
        var options = Array.prototype.slice.call(list.querySelectorAll('[role="option"]'));
        var active = -1;

        function visible() { return options.filter(function (o) { return !o.hidden; }); }
        function setActive(index) {
            var shown = visible();
            options.forEach(function (o) { o.classList.remove('is-active'); });
            active = shown.length ? (index + shown.length) % shown.length : -1;
            if (active >= 0) {
                shown[active].classList.add('is-active');
                shown[active].scrollIntoView({ block: 'nearest' });
                input.setAttribute('aria-activedescendant', shown[active].id);
            } else {
                input.removeAttribute('aria-activedescendant');
            }
        }
        function filter(term) {
            var q = term.trim().toLowerCase();
            options.forEach(function (o) { o.hidden = q !== '' && o.getAttribute('data-name').toLowerCase().indexOf(q) === -1; });
            empty.hidden = visible().length !== 0;
        }
        function open() {
            list.hidden = false;
            input.setAttribute('aria-expanded', 'true');
            setActive(Math.max(0, visible().findIndex(function (o) { return o.getAttribute('aria-selected') === 'true'; })));
        }
        function close() {
            list.hidden = true;
            input.setAttribute('aria-expanded', 'false');
            input.removeAttribute('aria-activedescendant');
        }
        function choose(option) {
            options.forEach(function (o) { o.setAttribute('aria-selected', o === option ? 'true' : 'false'); });
            hidden.value = option.getAttribute('data-id');
            input.value = option.getAttribute('data-name');
            submit.disabled = false;
            filter('');
            close();
        }
        function clearChoice() {
            hidden.value = '';
            submit.disabled = true;
            options.forEach(function (o) { o.setAttribute('aria-selected', 'false'); });
        }

        input.addEventListener('click', function () { list.hidden ? open() : close(); });
        toggle.addEventListener('click', function () { if (list.hidden) { input.focus(); open(); } else { close(); } });
        input.addEventListener('input', function () { clearChoice(); filter(input.value); open(); });
        input.addEventListener('keydown', function (event) {
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                if (list.hidden) { open(); return; }
                setActive(active + (event.key === 'ArrowDown' ? 1 : -1));
            } else if (event.key === 'Enter') {
                if (!list.hidden) {
                    event.preventDefault();
                    var shown = visible();
                    if (active >= 0 && shown[active]) { choose(shown[active]); }
                } else if (hidden.value === '') {
                    event.preventDefault();
                }
            } else if (event.key === 'Escape') {
                close();
            }
        });
        options.forEach(function (o) {
            o.addEventListener('mousedown', function (event) { event.preventDefault(); choose(o); });
        });
        document.addEventListener('click', function (event) { if (!form.contains(event.target)) { close(); } });
        form.addEventListener('submit', function (event) { if (hidden.value === '') { event.preventDefault(); } });
    })();
    </script>
</body>
</html>
