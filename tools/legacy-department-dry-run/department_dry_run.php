<?php

/**
 * Step 19B M4-B2: read-only Pro-edge legacy department mapping dry run.
 *
 * Separate from tools/employee-classification (Step 20J identity import is not
 * touched). Reads ONLY:
 *   - the approved local dump legacy-data/companies/proedgea_newproedgehrm.sql,
 *     after checking its manifest size and SHA-256;
 *       employees:   id, emp_id_no, emp_department, emp_unit
 *       departments: id, department_name, department_code, active, company_id
 *   - proedge_new_hrms_test, inside a READ ONLY transaction that is rolled back.
 * Writes nothing to any database. Prints a JSON report; emp_id_no is used only
 * for an in-memory cross-check and is never written to the report.
 *
 * Run (test database only):
 *   $env:DB_DATABASE='proedge_new_hrms_test'; php artisan tinker --execute="require 'tools/legacy-department-dry-run/department_dry_run.php';"
 */

use Illuminate\Support\Facades\DB;

(function (): void {
    $projectRoot = dirname(base_path());
    $relative = 'legacy-data/companies/proedgea_newproedgehrm.sql';
    $manifest = ['bytes' => 10534148, 'sha256' => 'DC5A92065E291F981689A06423615B555C52CDF73BDC1A976344A5531E9B9534'];
    $companyUlid = '01M4KG2364VXPYVZCM7HZTGPB1';
    $legacyCompanyId = '5';
    $sourceSystem = 'legacy_proedge';

    $path = $projectRoot.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
    $bytes = filesize($path);
    $hash = strtoupper(hash_file('sha256', $path));
    if ($bytes !== $manifest['bytes'] || $hash !== $manifest['sha256']) {
        throw new RuntimeException('Source dump does not match its approved manifest.');
    }

    // Column order from CREATE TABLE, values from the single extended INSERT of each table.
    $columns = [];
    $inserts = [];
    $current = null;
    $handle = fopen($path, 'rb');
    while (($line = fgets($handle)) !== false) {
        foreach (['employees', 'departments'] as $table) {
            if (str_starts_with($line, 'CREATE TABLE `'.$table.'`')) {
                $current = $table;
                $columns[$table] = [];
                continue 2;
            }
            if (str_starts_with($line, 'INSERT INTO `'.$table.'` VALUES ')) {
                $inserts[$table][] = substr(rtrim($line, "\r\n"), strlen('INSERT INTO `'.$table.'` VALUES '));
                continue 2;
            }
        }
        if ($current !== null) {
            if (preg_match('/^\s+`([^`]+)`\s/', $line, $m)) {
                $columns[$current][] = $m[1];
            } elseif (str_starts_with($line, ')')) {
                $current = null;
            }
        }
    }
    fclose($handle);

    $parse = function (string $values, array $cols, array $keep): array {
        $rows = [];
        $len = strlen($values);
        $i = 0;
        $tuple = [];
        $field = '';
        $quoted = false;
        $inString = false;
        $depth = 0;
        $flush = function () use (&$tuple, &$field, &$quoted): void {
            $tuple[] = $quoted ? $field : (strtoupper($field) === 'NULL' ? null : $field);
            $field = '';
            $quoted = false;
        };
        while ($i < $len) {
            $c = $values[$i];
            if ($inString) {
                if ($c === '\\' && $i + 1 < $len) {
                    $next = $values[$i + 1];
                    $field .= match ($next) { 'n' => "\n", 'r' => "\r", 't' => "\t", '0' => "\0", default => $next };
                    $i += 2;
                    continue;
                }
                if ($c === "'") {
                    if ($i + 1 < $len && $values[$i + 1] === "'") {
                        $field .= "'";
                        $i += 2;
                        continue;
                    }
                    $inString = false;
                } else {
                    $field .= $c;
                }
                $i++;
                continue;
            }
            if ($c === "'") {
                $inString = true;
                $quoted = true;
            } elseif ($c === '(' && $depth === 0) {
                $depth = 1;
                $tuple = [];
                $field = '';
            } elseif ($c === ',' && $depth === 1) {
                $flush();
            } elseif ($c === ')' && $depth === 1) {
                $flush();
                if (count($tuple) !== count($cols)) {
                    throw new RuntimeException('Tuple width does not match the table columns.');
                }
                $row = [];
                foreach ($keep as $name) {
                    $row[$name] = $tuple[array_search($name, $cols, true)];
                }
                $rows[] = $row;
                $depth = 0;
            } elseif ($depth === 1 && $c !== ' ') {
                $field .= $c;
            }
            $i++;
        }

        return $rows;
    };

    $employeeKeep = ['id', 'emp_id_no', 'emp_department', 'emp_unit'];
    $departmentKeep = ['id', 'department_name', 'department_code', 'active', 'company_id'];
    foreach (['employees' => $employeeKeep, 'departments' => $departmentKeep] as $table => $keep) {
        if (array_diff($keep, $columns[$table] ?? []) !== []) {
            throw new RuntimeException('Required columns are missing from '.$table.'.');
        }
    }
    $legacyEmployees = [];
    foreach ($inserts['employees'] ?? [] as $values) {
        $legacyEmployees = array_merge($legacyEmployees, $parse($values, $columns['employees'], $employeeKeep));
    }
    $legacyDepartments = [];
    foreach ($inserts['departments'] ?? [] as $values) {
        $legacyDepartments = array_merge($legacyDepartments, $parse($values, $columns['departments'], $departmentKeep));
    }
    $departmentsById = [];
    foreach ($legacyDepartments as $d) {
        $departmentsById[(string) $d['id']] = $d;
    }

    // Target test database, read-only.
    DB::beginTransaction();
    DB::statement('SET TRANSACTION READ ONLY');
    try {
        $database = DB::selectOne('select current_database() as d')->d;
        if ($database !== 'proedge_new_hrms_test') {
            throw new RuntimeException('This dry run reads only proedge_new_hrms_test.');
        }
        $targets = collect(DB::select(
            "select e.id, e.source_key, e.employee_code,
                    (select ep.episode_status from employment_episodes ep where ep.employee_id = e.id order by (ep.episode_status = 'Open') desc, ep.joining_date desc limit 1) as status,
                    (select ep.joining_date::text from employment_episodes ep where ep.employee_id = e.id and ep.episode_status = 'Open' limit 1) as open_joining,
                    (select count(*) from employment_episodes ep where ep.employee_id = e.id) as episodes
             from employees e where e.company_id = ? and e.source_system = ?", [$companyUlid, $sourceSystem]))->keyBy('source_key');
        $targetDepartments = (int) DB::selectOne('select count(*) as c from departments where company_id = ?', [$companyUlid])->c;
        $targetFacts = (int) DB::selectOne("select count(*) as c from employment_assignments where company_id = ?", [$companyUlid])->c;
    } finally {
        DB::rollBack();
    }

    // Department checks.
    $departmentCompanies = [];
    $codes = [];
    $names = [];
    foreach ($legacyDepartments as $d) {
        $departmentCompanies[(string) $d['company_id']] = ($departmentCompanies[(string) $d['company_id']] ?? 0) + 1;
        $code = trim((string) $d['department_code']);
        if ($code !== '') {
            $codes[$d['company_id'].'|'.mb_strtolower($code)][] = $d['id'];
        }
        $names[$d['company_id'].'|'.mb_strtolower(trim((string) $d['department_name']))][] = $d['id'];
    }
    $duplicateCodes = array_values(array_filter($codes, fn (array $ids): bool => count($ids) > 1));
    $duplicateNames = array_values(array_filter($names, fn (array $ids): bool => count($ids) > 1));

    $categories = [];
    $byDepartment = [];
    $openByDepartment = [];
    $matched = 0;
    $codeMismatch = 0;
    $readiness = ['eligible_after_department_mapping' => [], 'blocked_no_episode' => [], 'excluded_closed_episode' => [], 'needs_hr_department_verification' => []];
    foreach ($legacyEmployees as $e) {
        $key = (string) $e['id'];
        $target = $targets[$key] ?? null;
        if ($target !== null) {
            $matched++;
            if ((string) $target->employee_code !== trim((string) $e['emp_id_no'])) {
                $codeMismatch++;
            }
        }
        $raw = $e['emp_department'];
        $dept = ($raw === null || $raw === '' || $raw === '0') ? null : ($departmentsById[(string) $raw] ?? false);
        $category = match (true) {
            $raw === null || $raw === '' => 'missing_department',
            $raw === '0' => 'zero_department',
            $dept === false => 'unknown_department',
            (string) $dept['company_id'] !== $legacyCompanyId => 'cross_company_department',
            (string) $dept['active'] !== '1' => 'inactive_department',
            default => 'valid_department',
        };
        $ref = ['source_key' => $key, 'employee_ulid' => $target?->id];
        $categories[$category][] = $ref;
        if ($category === 'valid_department' || $category === 'inactive_department' || $category === 'cross_company_department') {
            $byDepartment[(string) $raw] = ($byDepartment[(string) $raw] ?? 0) + 1;
        }
        $status = $target?->status;
        if ($target === null || (int) $target->episodes === 0) {
            $readiness['blocked_no_episode'][] = $ref;
        } elseif ($status !== 'Open') {
            $readiness['excluded_closed_episode'][] = $ref;
        } else {
            $openByDepartment[$category] = ($openByDepartment[$category] ?? 0) + 1;
            if ($category === 'valid_department') {
                $readiness['eligible_after_department_mapping'][] = $ref + ['legacy_department_id' => (string) $raw, 'verified_joining_date' => $target->open_joining];
            } else {
                $readiness['needs_hr_department_verification'][] = $ref + ['reason' => $category];
            }
        }
    }

    $masterMapping = array_map(fn (array $d): array => [
        'source_system' => $sourceSystem,
        'source_key' => (string) $d['id'],
        'name' => trim((string) $d['department_name']),
        'code' => trim((string) $d['department_code']) === '' ? null : trim((string) $d['department_code']),
        'status' => (string) $d['active'] === '1' ? 'Active' : 'withdrawn',
        'legacy_company_id' => (string) $d['company_id'],
        'in_scope' => (string) $d['company_id'] === $legacyCompanyId,
        'employees_referencing' => $byDepartment[(string) $d['id']] ?? 0,
    ], $legacyDepartments);

    $report = [
        'report' => 'Step 19B M4-B2 Pro-edge legacy department mapping dry run',
        'generated_at_utc' => gmdate('Y-m-d\TH:i:s\Z'),
        'mode' => 'read_only',
        'source' => ['relative_path' => $relative, 'bytes' => $bytes, 'sha256' => $hash, 'manifest_match' => true,
            'tables_read' => ['employees' => $employeeKeep, 'departments' => $departmentKeep],
            'note' => 'emp_id_no was read only for an in-memory code cross-check and is not included in this report.'],
        'target' => ['database' => $database, 'company_ulid' => $companyUlid, 'source_system' => $sourceSystem,
            'target_departments_for_company' => $targetDepartments, 'target_employment_assignments_for_company' => $targetFacts],
        'crosswalk' => ['catalog_company_id' => 24, 'legacy_company_id' => $legacyCompanyId],
        'counts' => [
            'legacy_employees' => count($legacyEmployees),
            'legacy_departments' => count($legacyDepartments),
            'legacy_departments_by_company_id' => $departmentCompanies,
            'target_employees_matched_by_source_key' => $matched,
            'target_employees_not_in_legacy' => $targets->keys()->diff(array_map(fn ($e) => (string) $e['id'], $legacyEmployees))->count(),
            'matched_with_different_employee_code' => $codeMismatch,
            'duplicate_department_codes' => $duplicateCodes,
            'duplicate_department_names' => $duplicateNames,
            'employees_by_department_category' => array_map('count', $categories),
            'open_episode_employees_by_department_category' => $openByDepartment,
            'readiness' => array_map('count', $readiness),
        ],
        'department_master_mapping' => $masterMapping,
        'exceptions' => array_diff_key($categories, ['valid_department' => true]),
        'readiness' => $readiness,
    ];
    echo json_encode($report, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), PHP_EOL;
})();
