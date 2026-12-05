<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Employees') — {{ config('release.product') }}</title>
    <link rel="stylesheet" href="{{ asset('css/hrms.css') }}">
    @include('partials.brand-head')
</head>
<body>
    <header class="site">
        <div class="wrap">
            {{-- BRAND-BLADE: official NREE product logo (white badge, suitable for the dark header). --}}
            <span class="site-brand">
                <img src="{{ config('release.assets.product_logo') }}" alt="NREE" class="site-brand-logo">
                <strong>{{ config('release.product') }}</strong>
                <span class="site-brand-release">{{ config('release.version') ? 'v'.config('release.version') : 'Version not assigned' }} · {{ config('release.maturity') }}</span>
            </span>
            <nav>
                @auth
                    @if (($navMemberships ?? collect())->count() > 1)
                        <form method="post" action="{{ route('company.switch') }}">
                            @csrf
                            <label class="visually-hidden" for="company_id">Company</label>
                            <select id="company_id" name="company_id" onchange="this.form.submit()">
                                @foreach ($navMemberships as $membership)
                                    <option value="{{ $membership->company_id }}" @selected(session('company_context_id') === $membership->company_id)>{{ $membership->company->company_name }}</option>
                                @endforeach
                            </select>
                        </form>
                    @elseif (($navMemberships ?? collect())->count() === 1)
                        <span>{{ $navMemberships->first()->company->company_name }}</span>
                    @endif
                    @if (session('company_context_id'))
                        {{-- UX-NAV-01: every Blade page returns to the authenticated application shell. --}}
                        <a href="/session">NREE HRMS home</a>
                        @if ($canViewEmployeeDirectory ?? false)
                            <a href="{{ route('employees.index') }}">Employees</a>
                        @endif
                        @if ($canOpenAttendance ?? false)
                            <a href="/session/attendance/dashboard">Attendance</a>
                        @endif
                    @endif
                    <form method="post" action="{{ route('logout') }}">
                        @csrf
                        <button type="submit">Log out</button>
                    </form>
                    <span>{{ auth()->user()->name }}</span>
                @endauth
            </nav>
        </div>
    </header>
    <main class="wrap">
        @if (session('status'))
            <p class="ok">{{ session('status') }}</p>
        @endif
        @yield('content')
        @include('partials.brand-footer')
    </main>
</body>
</html>
