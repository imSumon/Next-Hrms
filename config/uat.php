<?php

return [
    /*
    | UAT-LOGIN-01: local, password-free sign-in for the Phase 1 UAT accounts.
    | Disabled by default. It is never set in .env: the guarded test server
    | (`php artisan hrms:serve-test-database --uat-demo-login`) sets
    | HRMS_UAT_DEMO_LOGIN=1 for its own process only. Even when enabled here,
    | App\Uat\UatDemoLogin also requires APP_ENV local/testing, the process
    | flags, and a live connection to the local test database.
    */
    'quick_login' => getenv('HRMS_UAT_QUICK_LOGIN') === '1',
    // M1-COMMON-ACCESS (D-LOCAL-01): extra HTTPS local-development origins for the UAT quick-login
    // panel, set only by the guarded UAT launcher. Empty elsewhere; App\Uat\UatQuickLogin validates
    // each value and accepts it only while its hostname resolves to 127.0.0.1.
    'local_origins' => (string) (getenv('HRMS_UAT_LOCAL_ORIGINS') ?: ''),
    'demo_login' => filter_var(env('HRMS_UAT_DEMO_LOGIN', false), FILTER_VALIDATE_BOOLEAN),
];
