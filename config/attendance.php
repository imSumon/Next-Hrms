<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Device log source
    |--------------------------------------------------------------------------
    |
    | The legacy shared punch table (`all_att_log` in the legacy master
    | database). It is read only, through a connection defined in
    | config/database.php and named here. Nothing is configured by default, so
    | the preview reports the source as not configured.
    |
    */

    'device_log' => [
        'connection' => env('ATTENDANCE_DEVICE_LOG_CONNECTION'),
        'table' => env('ATTENDANCE_DEVICE_LOG_TABLE', 'all_att_log'),
        'source_name' => 'legacy all_att_log',
        'source_event_prefix' => 'all_att_log:',
        'max_rows' => (int) env('ATTENDANCE_DEVICE_LOG_MAX_ROWS', 2000),
        // ATT-SYNC-03: one approved time basis per source kind (IANA zone of the stored wall
        // time). Unset = that kind is blocked. The former single source_timezone is retired so
        // one switch can never open every source. GEO: D-SYNC-03-GEO; biometric: D-SYNC-03.
        'time_basis' => [
            'geo' => env('ATTENDANCE_GEO_TIME_BASIS'),
            'biometric' => env('ATTENDANCE_BIOMETRIC_TIME_BASIS'),
        ],
        // ATT-SYNC-03: legacy GEO company alias -> NREE company id ("alias=id,alias=id"). A GEO
        // row whose alias does not map to the company holding the card is blocked.
        'geo_company_aliases' => env('ATTENDANCE_GEO_COMPANY_ALIASES', ''),
        // ATT-SYNC-03: the dashboard "Sync now" stays off until the PO enables manual sync.
        'manual_sync_enabled' => (bool) env('ATTENDANCE_MANUAL_SYNC_ENABLED', false),
        // ATT-SYNC-01 rule 8: relay lag above this is shown as delayed.
        'delay_threshold_minutes' => (int) env('ATTENDANCE_DEVICE_LOG_DELAY_THRESHOLD_MINUTES', 60),
        // ATT-SYNC-02: the legacy GEO relay runs only at these wall-clock times (company
        // timezone), so GEO check-ins since the last run are an expected delay, not a failure.
        'geo_relay_times' => env('ATTENDANCE_GEO_RELAY_TIMES', '10:00,18:00'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Employment assignments (Step 19B M3)
    |--------------------------------------------------------------------------
    |
    | Effective-dated department, designation, branch and location facts. The
    | endpoints answer 404 until this is enabled. It stays OFF until separation
    | integration, legacy department migration and roster reporting (M4/M5)
    | are complete and approved.
    |
    */

    'employment_assignments' => [
        'enabled' => (bool) env('ATTENDANCE_EMPLOYMENT_ASSIGNMENTS_ENABLED', false),
    ],

];
