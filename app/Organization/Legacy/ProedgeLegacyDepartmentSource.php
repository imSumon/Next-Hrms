<?php

namespace App\Organization\Legacy;

use RuntimeException;

/**
 * Read-only reader for the Pro-edge legacy department master in the approved
 * local dump (Step 19B M4-B3). Separate from the Step 20J identity classifier.
 *
 * Reads only:
 *   departments: id, department_name, department_code, active, company_id
 *   employees:   id, emp_department   (reference counts only)
 * The file must match its approved manifest size and SHA-256.
 */
final class ProedgeLegacyDepartmentSource
{
    public const RELATIVE_PATH = 'legacy-data/companies/proedgea_newproedgehrm.sql';

    public const BYTES = 10534148;

    public const SHA256 = 'DC5A92065E291F981689A06423615B555C52CDF73BDC1A976344A5531E9B9534';

    /** Legacy companies.id of Pro-edge inside its own database (Step 20J crosswalk: catalog 24). */
    public const LEGACY_COMPANY_ID = '5';

    private const DEPARTMENT_COLUMNS = ['id', 'department_name', 'department_code', 'active', 'company_id'];

    private const EMPLOYEE_COLUMNS = ['id', 'emp_department'];

    public function __construct(private string $projectRoot) {}

    /**
     * @return array{path: string, bytes: int, sha256: string}
     */
    public function verify(): array
    {
        $path = $this->path();
        if (! is_file($path)) {
            throw new RuntimeException('The approved Pro-edge legacy dump is not present.');
        }
        $bytes = (int) filesize($path);
        $hash = strtoupper((string) hash_file('sha256', $path));
        if ($bytes !== self::BYTES || $hash !== self::SHA256) {
            throw new RuntimeException('The Pro-edge legacy dump does not match its approved manifest size and SHA-256.');
        }

        return ['path' => self::RELATIVE_PATH, 'bytes' => $bytes, 'sha256' => $hash];
    }

    /**
     * @return array{departments: list<array<string, ?string>>, references: array<string, int>, employees: int, employee_departments: array<string, ?string>}
     */
    public function read(): array
    {
        $this->verify();
        $columns = [];
        $inserts = [];
        $current = null;
        $handle = fopen($this->path(), 'rb');
        if ($handle === false) {
            throw new RuntimeException('The Pro-edge legacy dump cannot be opened.');
        }
        try {
            while (($line = fgets($handle)) !== false) {
                foreach (['departments', 'employees'] as $table) {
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
                    if (preg_match('/^\s+`([^`]+)`\s/', $line, $match) === 1) {
                        $columns[$current][] = $match[1];
                    } elseif (str_starts_with($line, ')')) {
                        $current = null;
                    }
                }
            }
        } finally {
            fclose($handle);
        }

        foreach (['departments' => self::DEPARTMENT_COLUMNS, 'employees' => self::EMPLOYEE_COLUMNS] as $table => $keep) {
            if (array_diff($keep, $columns[$table] ?? []) !== []) {
                throw new RuntimeException('The legacy '.$table.' table does not have the expected columns.');
            }
        }
        $departments = [];
        foreach ($inserts['departments'] ?? [] as $values) {
            array_push($departments, ...$this->tuples($values, $columns['departments'], self::DEPARTMENT_COLUMNS));
        }
        $references = [];
        $employees = 0;
        $employeeDepartments = [];
        foreach ($inserts['employees'] ?? [] as $values) {
            foreach ($this->tuples($values, $columns['employees'], self::EMPLOYEE_COLUMNS) as $employee) {
                $employees++;
                $key = $employee['emp_department'];
                // Legacy employees.id => current legacy department id (null, '' or '0' kept as-is; never guessed).
                $employeeDepartments[(string) $employee['id']] = $key;
                if ($key !== null && $key !== '' && $key !== '0') {
                    $references[$key] = ($references[$key] ?? 0) + 1;
                }
            }
        }

        return ['departments' => $departments, 'references' => $references, 'employees' => $employees, 'employee_departments' => $employeeDepartments];
    }

    private function path(): string
    {
        return $this->projectRoot.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, self::RELATIVE_PATH);
    }

    /**
     * Parses one mysqldump extended INSERT value list, keeping only $keep columns.
     *
     * @param  list<string>  $columns
     * @param  list<string>  $keep
     * @return list<array<string, ?string>>
     */
    private function tuples(string $values, array $columns, array $keep): array
    {
        $rows = [];
        $length = strlen($values);
        $tuple = [];
        $field = '';
        $quoted = false;
        $inString = false;
        $open = false;
        for ($i = 0; $i < $length; $i++) {
            $char = $values[$i];
            if ($inString) {
                if ($char === '\\' && $i + 1 < $length) {
                    $next = $values[++$i];
                    $field .= match ($next) { 'n' => "\n", 'r' => "\r", 't' => "\t", '0' => "\0", default => $next };
                } elseif ($char === "'" && $i + 1 < $length && $values[$i + 1] === "'") {
                    $field .= "'";
                    $i++;
                } elseif ($char === "'") {
                    $inString = false;
                } else {
                    $field .= $char;
                }

                continue;
            }
            if ($char === "'") {
                $inString = true;
                $quoted = true;
            } elseif ($char === '(' && ! $open) {
                $open = true;
                $tuple = [];
                $field = '';
            } elseif (($char === ',' || $char === ')') && $open) {
                $tuple[] = $quoted ? $field : (strtoupper($field) === 'NULL' ? null : $field);
                $field = '';
                $quoted = false;
                if ($char === ')') {
                    if (count($tuple) !== count($columns)) {
                        throw new RuntimeException('A legacy row does not match its table columns.');
                    }
                    $row = [];
                    foreach ($keep as $name) {
                        $row[$name] = $tuple[array_search($name, $columns, true)];
                    }
                    $rows[] = $row;
                    $open = false;
                }
            } elseif ($open && $char !== ' ') {
                $field .= $char;
            }
        }

        return $rows;
    }
}
