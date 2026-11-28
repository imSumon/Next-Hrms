<?php

namespace App\Payroll;

use App\Employees\EmploymentAssignmentRegistry;
use App\Models\Department;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PAY-M1c-3B (D-3B-01 to D-3B-12): company-wide Salary Assignment Status.
 *
 * Read-only. One row per employee with an employment episode covering the
 * reporting date (both episode boundaries inclusive). If several episodes cover
 * the date, the latest joining date wins, then the larger episode ID, and the
 * row is flagged employment_episode_conflict (records are never repaired).
 *
 * Status, exactly one per employee:
 * - valid_assignment: a non-voided version of the same company, employee and
 *   selected episode with effective_from <= as_of < effective_to (open end allowed);
 * - no_salary_history: the employee has no salary version at all;
 * - history_without_valid_assignment: anything else (future-only, expired,
 *   voided-only, or salary that belongs to an earlier episode).
 * This differs on purpose from SalaryAssignmentRegistry::activeOn(), which
 * ignores episodes (D-2B-4); the report establishes salary configuration
 * coverage only, not employment, attendance or payroll eligibility.
 *
 * Department is the employee's current department (employees.department_id),
 * not the department on the reporting date.
 *
 * One SQL statement returns the summary (date, search and department filters),
 * the filtered total (all filters) and the requested page, so all three come
 * from the same snapshot (D-3B-12). No salary amounts, lines, reasons or audit
 * data are read. No locks, no isolation change.
 */
class SalaryAssignmentStatusReport
{
    public const STATUSES = ['valid_assignment', 'no_salary_history', 'history_without_valid_assignment'];

    public const PER_PAGE_OPTIONS = [15, 25, 50, 100];

    public const POPULATION = 'employees with an employment episode covering as_of (joining_date <= as_of and last_working_date is null or >= as_of)';

    private const SQL = <<<'SQL'
WITH params AS (
    SELECT CAST(? AS text) AS company_id, CAST(? AS date) AS as_of, CAST(? AS text) AS search_pattern,
           CAST(? AS text) AS department_id, CAST(? AS text) AS status_filter,
           CAST(? AS integer) AS page_size, CAST(? AS bigint) AS page_offset
),
covering AS (
    SELECT ep.employee_id, ep.id AS episode_id, ep.joining_date, ep.last_working_date, ep.episode_status,
           count(*) OVER (PARTITION BY ep.employee_id) AS covering_count,
           row_number() OVER (PARTITION BY ep.employee_id ORDER BY ep.joining_date DESC, ep.id DESC) AS pick
    FROM employment_episodes ep
    CROSS JOIN params p
    WHERE ep.company_id = p.company_id
      AND ep.joining_date <= p.as_of
      AND (ep.last_working_date IS NULL OR ep.last_working_date >= p.as_of)
),
selected AS (
    SELECT * FROM covering WHERE pick = 1
),
latest AS (
    SELECT DISTINCT ON (a.employee_id) a.employee_id, a.version,
           CASE WHEN a.voided_at IS NOT NULL THEN 'voided' WHEN a.effective_to IS NOT NULL THEN 'closed' ELSE 'current' END AS state
    FROM employee_salary_assignments a
    CROSS JOIN params p
    JOIN selected s ON s.employee_id = a.employee_id
    WHERE a.company_id = p.company_id
    ORDER BY a.employee_id, a.version DESC
),
valid AS (
    SELECT DISTINCT ON (a.employee_id) a.employee_id, a.version, a.effective_from
    FROM employee_salary_assignments a
    CROSS JOIN params p
    JOIN selected s ON s.employee_id = a.employee_id AND a.employment_episode_id = s.episode_id
    WHERE a.company_id = p.company_id
      AND a.voided_at IS NULL
      AND a.effective_from <= p.as_of
      AND (a.effective_to IS NULL OR p.as_of < a.effective_to)
    ORDER BY a.employee_id, a.version DESC
),
classified AS (
    SELECT e.id AS employee_id, e.employee_code, e.display_name AS employee_name,
           s.episode_id AS employment_episode_id, s.joining_date, s.last_working_date, s.episode_status,
           s.covering_count > 1 AS employment_episode_conflict,
           e.department_id AS current_department_id, d.name AS current_department_name,
           l.version AS latest_version, l.state AS latest_state,
           v.version AS valid_version, v.effective_from AS valid_effective_from,
           CASE WHEN v.version IS NOT NULL THEN 'valid_assignment'
                WHEN l.version IS NULL THEN 'no_salary_history'
                ELSE 'history_without_valid_assignment' END AS salary_status
    FROM selected s
    CROSS JOIN params p
    JOIN employees e ON e.company_id = p.company_id AND e.id = s.employee_id
    LEFT JOIN departments d ON d.company_id = e.company_id AND d.id = e.department_id
    LEFT JOIN latest l ON l.employee_id = e.id
    LEFT JOIN valid v ON v.employee_id = e.id
    WHERE (p.search_pattern IS NULL OR e.employee_code ILIKE p.search_pattern OR e.display_name ILIKE p.search_pattern)
      AND (p.department_id IS NULL OR e.department_id = p.department_id)
),
summary AS (
    SELECT count(*) AS summary_total,
           count(*) FILTER (WHERE salary_status = 'valid_assignment') AS summary_valid,
           count(*) FILTER (WHERE salary_status = 'no_salary_history') AS summary_none,
           count(*) FILTER (WHERE salary_status = 'history_without_valid_assignment') AS summary_without
    FROM classified
),
filtered AS (
    SELECT c.* FROM classified c CROSS JOIN params p
    WHERE p.status_filter IS NULL OR c.salary_status = p.status_filter
),
filtered_total AS (
    SELECT count(*) AS filtered_total FROM filtered
),
page AS (
    SELECT f.* FROM filtered f
    ORDER BY f.employee_code, f.employee_id
    LIMIT (SELECT page_size FROM params) OFFSET (SELECT page_offset FROM params)
)
SELECT summary.*, filtered_total.filtered_total, page.*
FROM summary
CROSS JOIN filtered_total
LEFT JOIN page ON true
ORDER BY page.employee_code, page.employee_id
SQL;

    public function __construct(private EmploymentAssignmentRegistry $assignments) {}

    /**
     * @param  array{as_of?: ?string, search?: ?string, department_id?: ?string, status?: ?string, page?: int|string|null, per_page?: int|string|null}  $filters
     * @return array<string, mixed>
     */
    public function run(string $companyId, array $filters): array
    {
        $requested = isset($filters['as_of']) && $filters['as_of'] !== '';
        $asOf = $requested ? (string) $filters['as_of'] : $this->assignments->today($companyId)[0];
        $search = trim((string) ($filters['search'] ?? ''));
        $department = isset($filters['department_id']) && $filters['department_id'] !== '' ? (string) $filters['department_id'] : null;
        $status = isset($filters['status']) && $filters['status'] !== '' ? (string) $filters['status'] : null;
        $page = isset($filters['page']) ? (int) $filters['page'] : 1;
        $perPage = isset($filters['per_page']) ? (int) $filters['per_page'] : self::PER_PAGE_OPTIONS[0];

        if ($department !== null && ! Department::query()->where('company_id', $companyId)->where('id', $department)->exists()) {
            throw ValidationException::withMessages(['department_id' => 'The department is not in this company.']);
        }

        // A page whose offset cannot be represented is beyond any possible result: it is served as an empty
        // page (summary and filtered total still come back), never as an overflowing offset.
        $reachable = $page >= 1 && ($page - 1) <= intdiv(PHP_INT_MAX, $perPage);
        $offset = $reachable ? ($page - 1) * $perPage : 0;
        $limit = $reachable ? $perPage : 0;

        $rows = DB::select(self::SQL, [
            $companyId,
            $asOf,
            $search === '' ? null : '%'.addcslashes($search, '\\%_').'%',
            $department,
            $status,
            $limit,
            $offset,
        ]);

        $first = $rows[0] ?? null;
        $summary = [
            'scope' => 'search_and_department',
            'total' => (int) ($first->summary_total ?? 0),
            'valid_assignment' => (int) ($first->summary_valid ?? 0),
            'no_salary_history' => (int) ($first->summary_none ?? 0),
            'history_without_valid_assignment' => (int) ($first->summary_without ?? 0),
        ];
        $total = (int) ($first->filtered_total ?? 0);
        $data = [];
        foreach ($rows as $row) {
            if ($row->employee_id === null) {
                continue; // empty page: one summary-only row
            }
            $valid = $row->salary_status === 'valid_assignment';
            $data[] = [
                'employee_id' => (string) $row->employee_id,
                'employee_code' => (string) $row->employee_code,
                'employee_name' => (string) $row->employee_name,
                'employment_episode_id' => (string) $row->employment_episode_id,
                'joining_date' => self::date($row->joining_date),
                'last_working_date' => self::date($row->last_working_date),
                'episode_status' => (string) $row->episode_status,
                'employment_episode_conflict' => in_array($row->employment_episode_conflict, [true, 't', 'true', 1, '1'], true),
                'current_department_id' => $row->current_department_id === null ? null : (string) $row->current_department_id,
                'current_department_name' => $row->current_department_name === null ? null : (string) $row->current_department_name,
                'salary_status' => (string) $row->salary_status,
                'latest_version' => $row->latest_version === null ? null : (int) $row->latest_version,
                'latest_state' => $row->latest_state === null ? null : (string) $row->latest_state,
                'valid_version' => $valid && $row->valid_version !== null ? (int) $row->valid_version : null,
                'valid_effective_from' => $valid ? self::date($row->valid_effective_from) : null,
            ];
        }
        $from = $data === [] ? null : $offset + 1;

        return [
            'as_of' => $asOf,
            'as_of_basis' => $requested ? 'requested' : 'company_local_default',
            'population' => self::POPULATION,
            'summary' => $summary,
            'data' => $data,
            'current_page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'last_page' => max(1, (int) ceil($total / $perPage)),
            'from' => $from,
            'to' => $from === null ? null : $offset + count($data),
        ];
    }

    private static function date(mixed $value): ?string
    {
        return $value === null ? null : substr((string) $value, 0, 10);
    }
}
