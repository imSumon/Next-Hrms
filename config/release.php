<?php

/*
 * BRAND-BLADE: product branding and release information for server-rendered
 * pages. The release version has one authoritative source, the repository's
 * root VERSION file; the React build reads the same file (frontend/vite.config.ts).
 * Brand assets are byte-identical copies of the official files in /logo.
 */

$versionFile = base_path('VERSION');
$version = is_file($versionFile) ? trim((string) file_get_contents($versionFile)) : '';

return [
    'product' => 'NREE HRMS',
    'corporate' => 'Pro-edge',
    'product_by' => 'A product by',
    'version' => $version !== '' ? $version : null,
    'maturity' => 'Development/UAT',
    'assets' => [
        'product_logo' => '/branding/nree-logo.png',
        'corporate_logo' => '/branding/proedge-logo.png',
        'favicon' => '/branding/nree-favicon.png',
    ],
];
