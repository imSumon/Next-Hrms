<?php

namespace Tests\Feature;

use App\Employees\EmploymentAssignmentRegistry;
use App\Models\AttendancePayrollActionGrant;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeSalaryAssignment;
use App\Models\EmploymentEpisode;
use App\Models\PayComponent;
use App\Models\User;
use App\Payroll\SalaryAssignmentRegistry;
use App\Payroll\SalaryAssignmentStatusReport;
use App\Payroll\SalaryStructureRegistry;
use App\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\EmployeeDatabaseTestCase;

/**
 * PAY-M1c-3B: company-wide Salary Assignment Status report
 * (GET /api/payroll/salary-assignments/status). Synthetic companies only;
 * every test runs in a rolled-back transaction.
 *
 * Covers population and date semantics, the three statuses, latest versus
 * valid version, rehire, overlapping episodes, filters, summary, paging,
 * validation, access, sensitive-data exclusion, the generic salary 500 and
 * that the report is one SQL statement. Real concurrent snapshot behaviour is
 * not tested here; the single statement is what provides it.
 *
 * NOT VERIFIED: authored at Gate PAY-M1c-3B-S and not run.
 */
class SalaryAssignmentStatusReportTest extends EmployeeDatabaseTestCase
{
    private const URI = '/api/payroll/salary-assignments/status';

    private const ROW_KEYS = [
        'employee_id', 'employee_code', 'employee_name', 'employment_episode_id', 'joining_date', 'last_working_date', 'episode_status',
        'employment_episode_conflict', 'current_department_id', 'current_department_name', 'salary_status', 'latest_version', 'latest_state',
        'valid_version', 'valid_effective_from',
    ];

    public function test_unauthenticated_and_ungranted_requests_are_refused(): void
    {
        $this->getJson(self::URI)->assertUnauthorized();

        $company = Company::query()->create(['company_name' => 'Synthetic Status No Grant', 'status' => 'Active']);
        $this->signInFor($company, true);
        $this->getJson(self::URI)->assertForbidden()->assertJsonPath('action', AttendancePayrollActionGrant::MANAGE_SALARY_STRUCTURE);
    }

    public function test_reporting_date_defaults_to_company_local_today_and_reports_its_basis(): void
    {
        $f = $this->reportCompany('Synthetic Status Date');
        [$today] = app(EmploymentAssignmentRegistry::class)->today($f['company']->id);

        $this->statusReport()->assertOk()->assertJsonPath('as_of', $today)->assertJsonPath('as_of_basis', 'company_local_default')
            ->assertJsonPath('population', SalaryAssignmentStatusReport::POPULATION);
        $this->statusReport(['as_of' => '2026-06-15'])->assertOk()->assertJsonPath('as_of', '2026-06-15')->assertJsonPath('as_of_basis', 'requested');
    }

    public function test_population_uses_inclusive_episode_boundaries_and_excludes_gaps_and_other_companies(): void
    {
        $f = $this->reportCompany('Synthetic Status Population');
        $g = $this->reportCompany('Synthetic Status Population Other');
        $this->actingAs($f['user']);
        $this->withSession([CompanyContext::SESSION_KEY => $f['company']->id]);

        $startsOnDate = $this->staffMember($f, 'P1');
        $this->employmentSpell($f, $startsOnDate, '2026-06-15', null);
        $endsOnDate = $this->staffMember($f, 'P2');
        $this->employmentSpell($f, $endsOnDate, '2025-01-01', '2026-06-15');
        $startsLater = $this->staffMember($f, 'P3');
        $this->employmentSpell($f, $startsLater, '2026-06-16', null);
        $endedBefore = $this->staffMember($f, 'P4');
        $this->employmentSpell($f, $endedBefore, '2025-01-01', '2026-06-14');
        $inGap = $this->staffMember($f, 'P5');
        $this->employmentSpell($f, $inGap, '2025-01-01', '2025-12-31');
        $this->employmentSpell($f, $inGap, '2026-07-01', null);
        $foreign = $this->staffMember($g, 'P6');
        $this->employmentSpell($g, $foreign, '2026-01-01', null);

        $this->assertSame([$startsOnDate->id, $endsOnDate->id], $this->employeeIds($this->statusReport(['as_of' => '2026-06-15'])));
        // A historical date reports historical (closed) episodes.
        $this->assertSame([$endsOnDate->id, $endedBefore->id, $inGap->id], $this->employeeIds($this->statusReport(['as_of' => '2025-06-01'])));
        $this->statusReport(['as_of' => '2025-06-01'])->assertJsonMissing(['employee_id' => $foreign->id]);
    }

    public function test_each_employee_gets_exactly_one_salary_status_and_latest_is_separate_from_valid(): void
    {
        $f = $this->reportCompany('Synthetic Status Kinds');
        $none = $this->staffMember($f, 'K1');
        $noneEpisode = $this->employmentSpell($f, $none, '2026-01-01', null);
        $valid = $this->staffMember($f, 'K2');
        $this->grantSalary($f, $valid, $this->employmentSpell($f, $valid, '2026-01-01', null), '2026-01-01', null, null);
        $future = $this->staffMember($f, 'K3');
        $this->grantSalary($f, $future, $this->employmentSpell($f, $future, '2026-01-01', null), '2026-09-01', null, null);
        $voidedOnly = $this->staffMember($f, 'K4');
        $v = $this->grantSalary($f, $voidedOnly, $this->employmentSpell($f, $voidedOnly, '2026-01-01', null), '2026-01-01', null, null);
        $this->salaryRegistry()->void($f['company']->id, $v->id, ['reason' => 'Synthetic entry error', 'expected_latest_version' => 1, 'expected_latest_state' => 'current']);
        $boundary = $this->staffMember($f, 'K5');
        $boundaryEpisode = $this->employmentSpell($f, $boundary, '2026-01-01', null);
        $this->grantSalary($f, $boundary, $boundaryEpisode, '2026-01-01', null, null);
        $this->grantSalary($f, $boundary, $boundaryEpisode, '2026-06-15', 1, 'current');
        $voidedLatest = $this->staffMember($f, 'K6');
        $voidedLatestEpisode = $this->employmentSpell($f, $voidedLatest, '2026-01-01', null);
        $this->grantSalary($f, $voidedLatest, $voidedLatestEpisode, '2026-01-01', null, null);
        $v2 = $this->grantSalary($f, $voidedLatest, $voidedLatestEpisode, '2026-06-01', 1, 'current');
        $this->salaryRegistry()->void($f['company']->id, $v2->id, ['reason' => 'Synthetic entry error', 'expected_latest_version' => 2, 'expected_latest_state' => 'current']);

        $onDate = $this->statusReport(['as_of' => '2026-06-15'])->assertOk();
        $this->assertSame(['no_salary_history', null, null, null, null], $this->pick($onDate, $none, ['salary_status', 'latest_version', 'latest_state', 'valid_version', 'valid_effective_from']));
        $this->assertSame($noneEpisode->id, $this->rowFor($onDate, $none)['employment_episode_id']);
        $this->assertSame(['valid_assignment', 1, 'current', 1, '2026-01-01'], $this->pick($onDate, $valid, ['salary_status', 'latest_version', 'latest_state', 'valid_version', 'valid_effective_from']));
        $this->assertSame(['history_without_valid_assignment', 1, 'current', null], $this->pick($onDate, $future, ['salary_status', 'latest_version', 'latest_state', 'valid_version']));
        $this->assertSame(['history_without_valid_assignment', 1, 'voided', null], $this->pick($onDate, $voidedOnly, ['salary_status', 'latest_version', 'latest_state', 'valid_version']));
        // effective_to is exclusive: on 2026-06-15 version 2 is valid, the day before version 1.
        $this->assertSame(['valid_assignment', 2, 2, '2026-06-15'], $this->pick($onDate, $boundary, ['salary_status', 'latest_version', 'valid_version', 'valid_effective_from']));
        $dayBefore = $this->statusReport(['as_of' => '2026-06-14'])->assertOk();
        $this->assertSame(['valid_assignment', 2, 'current', 1], $this->pick($dayBefore, $boundary, ['salary_status', 'latest_version', 'latest_state', 'valid_version']));
        // A voided latest version does not hide an earlier valid version; after it, the earlier version has expired.
        $march = $this->statusReport(['as_of' => '2026-03-01'])->assertOk();
        $this->assertSame(['valid_assignment', 2, 'voided', 1], $this->pick($march, $voidedLatest, ['salary_status', 'latest_version', 'latest_state', 'valid_version']));
        $this->assertSame(['history_without_valid_assignment', 2, 'voided', null], $this->pick($onDate, $voidedLatest, ['salary_status', 'latest_version', 'latest_state', 'valid_version']));
    }

    public function test_a_rehired_employee_is_not_valid_on_an_earlier_episodes_salary(): void
    {
        $f = $this->reportCompany('Synthetic Status Rehire');
        $person = $this->staffMember($f, 'R1');
        $first = $this->employmentSpell($f, $person, '2025-01-01', '2025-12-31');
        $this->grantSalary($f, $person, $first, '2025-01-01', null, null);
        $second = $this->employmentSpell($f, $person, '2026-02-01', null);

        $report = $this->statusReport(['as_of' => '2026-03-01'])->assertOk();
        $this->assertSame([$second->id, 'history_without_valid_assignment', 1, null], $this->pick($report, $person, ['employment_episode_id', 'salary_status', 'latest_version', 'valid_version']));
        // The validity lookup ignores episodes (D-2B-4) and still returns the earlier version; the report does not.
        $this->assertNotNull($this->salaryRegistry()->activeOn($f['company']->id, $person->id, '2026-03-01'));

        $this->grantSalary($f, $person, $second, '2026-03-01', 1, 'current');
        $this->assertSame(['valid_assignment', 2], $this->pick($this->statusReport(['as_of' => '2026-03-01']), $person, ['salary_status', 'valid_version']));
    }

    public function test_overlapping_episodes_return_one_row_with_a_deterministic_choice_and_a_conflict_flag(): void
    {
        $f = $this->reportCompany('Synthetic Status Overlap');
        $later = $this->staffMember($f, 'O1');
        $older = $this->employmentSpell($f, $later, '2025-01-01', '2026-12-31');
        $newer = $this->employmentSpell($f, $later, '2026-06-01', null);
        $this->grantSalary($f, $later, $older, '2025-01-01', null, null);
        $tie = $this->staffMember($f, 'O2');
        $a = $this->employmentSpell($f, $tie, '2026-01-01', '2026-12-31');
        $b = $this->employmentSpell($f, $tie, '2026-01-01', '2026-12-31');
        $single = $this->staffMember($f, 'O3');
        $this->employmentSpell($f, $single, '2026-01-01', null);

        $report = $this->statusReport(['as_of' => '2026-07-01'])->assertOk();
        $this->assertSame([$later->id, $tie->id, $single->id], $this->employeeIds($report));
        // Latest joining date wins; salary of the other covering episode is not valid for this row.
        $this->assertSame([$newer->id, true, 'history_without_valid_assignment'], $this->pick($report, $later, ['employment_episode_id', 'employment_episode_conflict', 'salary_status']));
        // Same joining date: the larger episode ID wins.
        $this->assertSame([strcmp($a->id, $b->id) > 0 ? $a->id : $b->id, true], $this->pick($report, $tie, ['employment_episode_id', 'employment_episode_conflict']));
        $this->assertFalse($this->rowFor($report, $single)['employment_episode_conflict']);
        $this->assertSame(2, EmploymentEpisode::query()->where('employee_id', $later->id)->count());
    }

    public function test_search_is_case_insensitive_and_treats_like_wildcards_literally(): void
    {
        $f = $this->reportCompany('Synthetic Status Search');
        $alpha = $this->staffMember($f, 'ALPHA', 'Alpha Synthetic');
        $underscore = $this->staffMember($f, 'S1', 'Under_score Person');
        $plain = $this->staffMember($f, 'S2', 'UnderXscore Person');
        $percent = $this->staffMember($f, 'S3', '100% Person');
        $hundred = $this->staffMember($f, 'S4', '100X Person');
        foreach ([$alpha, $underscore, $plain, $percent, $hundred] as $person) {
            $this->employmentSpell($f, $person, '2026-01-01', null);
        }

        $this->assertSame([$alpha->id], $this->employeeIds($this->statusReport(['as_of' => '2026-06-15', 'search' => 'aLpHa'])));
        $this->assertSame([$alpha->id], $this->employeeIds($this->statusReport(['as_of' => '2026-06-15', 'search' => 'syn-alpha'])));
        $this->assertSame([$underscore->id], $this->employeeIds($this->statusReport(['as_of' => '2026-06-15', 'search' => 'r_s'])));
        $this->assertSame([$percent->id], $this->employeeIds($this->statusReport(['as_of' => '2026-06-15', 'search' => '100%'])));
        $this->assertSame([], $this->employeeIds($this->statusReport(['as_of' => '2026-06-15', 'search' => 'no such person'])));
    }

    public function test_department_and_status_filters_and_summary_reconciliation(): void
    {
        $f = $this->reportCompany('Synthetic Status Filters');
        $department = Department::query()->create(['company_id' => $f['company']->id, 'code' => 'D1', 'name' => 'Synthetic Sewing', 'status' => 'Active']);
        $valid = $this->staffMember($f, 'F1', null, $department->id);
        $this->grantSalary($f, $valid, $this->employmentSpell($f, $valid, '2026-01-01', null), '2026-01-01', null, null);
        $none = $this->staffMember($f, 'F2', null, $department->id);
        $this->employmentSpell($f, $none, '2026-01-01', null);
        $withoutDepartment = $this->staffMember($f, 'F3');
        $this->grantSalary($f, $withoutDepartment, $this->employmentSpell($f, $withoutDepartment, '2026-01-01', null), '2026-09-01', null, null);

        $all = $this->statusReport(['as_of' => '2026-06-15'])->assertOk()
            ->assertJsonPath('summary', ['scope' => 'search_and_department', 'total' => 3, 'valid_assignment' => 1, 'no_salary_history' => 1, 'history_without_valid_assignment' => 1])
            ->assertJsonPath('total', 3);
        $this->assertSame([$department->id, 'Synthetic Sewing'], $this->pick($all, $valid, ['current_department_id', 'current_department_name']));
        $this->assertSame([null, null], $this->pick($all, $withoutDepartment, ['current_department_id', 'current_department_name']));

        $this->statusReport(['as_of' => '2026-06-15', 'department_id' => $department->id])->assertOk()
            ->assertJsonPath('summary.total', 2)->assertJsonPath('summary.valid_assignment', 1)->assertJsonPath('summary.no_salary_history', 1)
            ->assertJsonPath('summary.history_without_valid_assignment', 0)->assertJsonPath('total', 2);

        foreach (['valid_assignment' => $valid, 'no_salary_history' => $none, 'history_without_valid_assignment' => $withoutDepartment] as $status => $person) {
            $filtered = $this->statusReport(['as_of' => '2026-06-15', 'status' => $status])->assertOk()
                // The summary ignores the status filter; the table total follows it.
                ->assertJsonPath('summary.total', 3)->assertJsonPath('total', 1);
            $this->assertSame([$person->id], $this->employeeIds($filtered));
        }
    }

    public function test_pagination_is_stable_and_empty_or_unreachable_pages_keep_the_totals(): void
    {
        $f = $this->reportCompany('Synthetic Status Paging');
        for ($i = 1; $i <= 17; $i++) {
            $this->employmentSpell($f, $this->staffMember($f, sprintf('PG%02d', $i)), '2026-01-01', null);
        }

        $first = $this->statusReport(['as_of' => '2026-06-15'])->assertOk()
            ->assertJsonPath('current_page', 1)->assertJsonPath('per_page', 15)->assertJsonPath('total', 17)->assertJsonPath('last_page', 2)
            ->assertJsonPath('from', 1)->assertJsonPath('to', 15);
        $second = $this->statusReport(['as_of' => '2026-06-15', 'page' => 2])->assertOk()->assertJsonPath('from', 16)->assertJsonPath('to', 17);
        $codes = array_merge(array_column($first->json('data'), 'employee_code'), array_column($second->json('data'), 'employee_code'));
        $sorted = $codes;
        sort($sorted);
        $this->assertSame($sorted, $codes);
        $this->assertCount(17, array_unique($codes));

        $this->statusReport(['as_of' => '2026-06-15', 'per_page' => 25])->assertOk()->assertJsonCount(17, 'data')->assertJsonPath('last_page', 1);
        foreach ([3, PHP_INT_MAX] as $page) {
            $this->statusReport(['as_of' => '2026-06-15', 'page' => $page])->assertOk()
                ->assertJsonPath('data', [])->assertJsonPath('from', null)->assertJsonPath('to', null)
                ->assertJsonPath('total', 17)->assertJsonPath('summary.total', 17)->assertJsonPath('current_page', $page);
        }
        // A company with no covered employees: empty data, zero counts.
        $this->statusReport(['as_of' => '2020-01-01'])->assertOk()->assertJsonPath('data', [])->assertJsonPath('total', 0)
            ->assertJsonPath('summary.total', 0)->assertJsonPath('last_page', 1)->assertJsonPath('from', null);
    }

    public function test_invalid_and_unknown_query_parameters_are_refused_without_reflection(): void
    {
        $f = $this->reportCompany('Synthetic Status Validation');
        $g = $this->reportCompany('Synthetic Status Validation Other');
        $foreignDepartment = Department::query()->create(['company_id' => $g['company']->id, 'code' => 'FX', 'name' => 'Zqforeign Department', 'status' => 'Active']);
        $this->actingAs($f['user']);
        $this->withSession([CompanyContext::SESSION_KEY => $f['company']->id]);

        foreach ([
            ['as_of' => '2026-02-30'], ['as_of' => '15-06-2026'], ['status' => 'bogus'], ['department_id' => 'not-a-ulid'],
            ['department_id' => $foreignDepartment->id], ['page' => 0], ['page' => 'abc'], ['page' => '99999999999999999999999'],
            ['per_page' => 20], ['per_page' => 1000], ['search' => str_repeat('a', 101)], ['company_id' => $g['company']->id],
        ] as $query) {
            // D-3B-13: a known report field keeps its own key; it is not folded into "request".
            $response = $this->statusReport($query)->assertUnprocessable()
                ->assertJsonValidationErrors([(string) array_key_first($query)])->assertJsonMissingValidationErrors(['request']);
            $this->assertStringNotContainsStringIgnoringCase('zqforeign', (string) $response->getContent());
        }
        $this->statusReport(['zq_marker_key' => 'zqmarkervalue'])->assertUnprocessable()->assertJsonValidationErrors(['request'])->assertDontSee('zq', false);
    }

    public function test_the_report_contains_no_salary_amounts_lines_or_reasons(): void
    {
        $f = $this->reportCompany('Synthetic Status Sensitive');
        $person = $this->staffMember($f, 'Z1');
        $episode = $this->employmentSpell($f, $person, '2026-01-01', null);
        $this->grantSalary($f, $person, $episode, '2026-01-01', null, null, '987654.32', 'zqreasonmarker one');
        $v2 = $this->grantSalary($f, $person, $episode, '2026-03-01', 1, 'current', '876543.21', 'zqreasonmarker two');
        $this->salaryRegistry()->void($f['company']->id, $v2->id, ['reason' => 'zqvoidmarker', 'expected_latest_version' => 2, 'expected_latest_state' => 'current']);

        $response = $this->statusReport(['as_of' => '2026-02-01'])->assertOk();
        $this->assertSame(['as_of', 'as_of_basis', 'population', 'summary', 'data', 'current_page', 'per_page', 'total', 'last_page', 'from', 'to'], array_keys($response->json()));
        $this->assertSame(self::ROW_KEYS, array_keys($response->json('data.0')));
        $body = (string) $response->getContent();
        foreach (['987654', '876543', 'zqreasonmarker', 'zqvoidmarker', 'monthly_amount', 'pay_component', '"lines"', 'void_reason'] as $fragment) {
            $this->assertStringNotContainsString($fragment, $body);
        }
    }

    public function test_the_report_runs_as_one_statement_whatever_the_number_of_employees(): void
    {
        $f = $this->reportCompany('Synthetic Status Statements');
        $statements = [];
        DB::listen(function ($query) use (&$statements): void {
            $statements[] = $query->sql;
        });

        $this->employmentSpell($f, $this->staffMember($f, 'Q01'), '2026-01-01', null);
        $statements = [];
        $this->statusReport(['as_of' => '2026-06-15'])->assertOk()->assertJsonPath('total', 1);
        $small = $statements;

        for ($i = 2; $i <= 12; $i++) {
            $person = $this->staffMember($f, sprintf('Q%02d', $i));
            $this->grantSalary($f, $person, $this->employmentSpell($f, $person, '2026-01-01', null), '2026-01-01', null, null);
        }
        $statements = [];
        $this->statusReport(['as_of' => '2026-06-15'])->assertOk()->assertJsonPath('total', 12);
        $large = $statements;

        foreach ([$small, $large] as $run) {
            $report = array_values(array_filter($run, fn (string $sql): bool => str_contains($sql, 'employee_salary_assignments')));
            $this->assertCount(1, $report, 'One report statement reads salary versions.');
            $this->assertStringStartsWith('WITH params AS', ltrim($report[0]));
            $this->assertSame([], array_values(array_filter($run, fn (string $sql): bool => str_contains($sql, 'employee_salary_assignment_lines'))));
        }
        $this->assertCount(count($small), $large, 'The number of statements does not grow with the number of employees.');
    }

    public function test_an_unexpected_report_failure_returns_the_generic_salary_500(): void
    {
        config(['logging.default' => 'null']);
        $this->reportCompany('Synthetic Status Failure');
        $this->mock(SalaryAssignmentStatusReport::class, function ($mock): void {
            $mock->shouldReceive('run')->once()->andThrow(new RuntimeException('Synthetic failure 987654.32 select * from employee_salary_assignments'));
        });

        $response = $this->statusReport(['as_of' => '2026-06-15'])->assertStatus(500);
        $this->assertSame(['message'], array_keys((array) $response->json()));
        $this->assertMatchesRegularExpression('/^The salary structure request could not be completed\. Reference: [0-9A-Z]{26}\.$/', (string) $response->json('message'));
        $this->assertStringNotContainsString('987654', (string) $response->getContent());
        $this->assertStringNotContainsString('select', (string) $response->getContent());
    }

    // ---------------------------------------------------------------------------------------------- Helpers

    /**
     * A synthetic company with a signed-in user holding manage_salary_structure, and one recurring earning head.
     *
     * @return array{company: Company, user: User, basic: PayComponent}
     */
    private function reportCompany(string $name): array
    {
        $company = Company::query()->create(['company_name' => $name, 'status' => 'Active']);
        $user = $this->signInFor($company, false);
        AttendancePayrollActionGrant::query()->insert([
            'user_id' => $user->id, 'company_id' => $company->id, 'action_key' => AttendancePayrollActionGrant::MANAGE_SALARY_STRUCTURE, 'authorized_at' => now(),
        ]);
        $structure = app(SalaryStructureRegistry::class);
        $subcategory = $structure->createSubcategory($company->id, ['kind' => PayComponent::KIND_EARNING, 'code' => 'FIXED', 'name' => 'Synthetic fixed']);
        $basic = $structure->createHead($company->id, ['subcategory_id' => $subcategory->id, 'code' => 'BASIC', 'name' => 'Synthetic basic', 'purpose' => 'fixed_pay']);

        return ['company' => $company, 'user' => $user, 'basic' => $basic];
    }

    /**
     * @param  array{company: Company}  $f
     */
    private function staffMember(array $f, string $code, ?string $name = null, ?string $departmentId = null): Employee
    {
        return Employee::query()->create([
            'company_id' => $f['company']->id, 'employee_code' => 'SYN-'.$code, 'display_name' => $name ?? 'Synthetic '.$code, 'department_id' => $departmentId,
        ]);
    }

    /**
     * @param  array{company: Company}  $f
     */
    private function employmentSpell(array $f, Employee $employee, string $joining, ?string $lastWorking): EmploymentEpisode
    {
        return EmploymentEpisode::query()->create([
            'company_id' => $f['company']->id, 'employee_id' => $employee->id, 'joining_date' => $joining, 'last_working_date' => $lastWorking,
            'episode_status' => $lastWorking === null ? 'Open' : 'separated',
        ]);
    }

    /**
     * @param  array{company: Company, basic: PayComponent}  $f
     */
    private function grantSalary(array $f, Employee $employee, EmploymentEpisode $episode, string $from, ?int $expectedVersion, ?string $expectedState, string $amount = '1000.00', string $reason = 'Synthetic salary'): EmployeeSalaryAssignment
    {
        return $this->salaryRegistry()->assign($f['company']->id, $employee->id, [
            'employment_episode_id' => $episode->id, 'effective_from_inclusive' => $from, 'reason' => $reason,
            'expected_latest_version' => $expectedVersion, 'expected_latest_state' => $expectedState,
            'lines' => [['pay_component_id' => $f['basic']->id, 'monthly_amount' => $amount]],
        ]);
    }

    private function salaryRegistry(): SalaryAssignmentRegistry
    {
        return app(SalaryAssignmentRegistry::class);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function statusReport(array $query = []): TestResponse
    {
        return $this->getJson(self::URI.($query === [] ? '' : '?'.http_build_query($query)));
    }

    /**
     * @return list<string>
     */
    private function employeeIds(TestResponse $response): array
    {
        $response->assertOk();

        return array_column((array) $response->json('data'), 'employee_id');
    }

    /**
     * @return array<string, mixed>
     */
    private function rowFor(TestResponse $response, Employee $employee): array
    {
        foreach ((array) $response->json('data') as $row) {
            if ($row['employee_id'] === $employee->id) {
                return $row;
            }
        }
        $this->fail('No report row for '.$employee->employee_code.'.');
    }

    /**
     * @param  list<string>  $fields
     * @return list<mixed>
     */
    private function pick(TestResponse $response, Employee $employee, array $fields): array
    {
        $row = $this->rowFor($response, $employee);

        return array_map(fn (string $field): mixed => $row[$field], $fields);
    }
}
