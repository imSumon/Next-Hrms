<?php

namespace Tests\Feature;

use App\Models\AttendancePayrollActionGrant;
use App\Models\AttendancePolicy;
use App\Models\AttendancePunchWindowDefault;
use App\Models\AuditEvent;
use App\Models\Company;
use Tests\EmployeeDatabaseTestCase;

/**
 * ATT-WINDOW-02B-3C-2: the API contracts behind the Attendance Punch Time
 * Range tab, the Shifts punch-time column and the four read-only policy
 * fields. Synthetic companies only; every write is rolled back.
 */
class PunchTimeRangeSetupUiTest extends EmployeeDatabaseTestCase
{
    /** 1-3: the stored next-day range and its effective date are shown as stored. */
    public function test_setup_shows_the_stored_next_day_range_with_its_applicable_from_date(): void
    {
        $this->setupCompany('Synthetic Range Display');
        $this->getJson('/api/attendance/setup')->assertOk()->assertJsonPath('punch_window_defaults', []);
        $this->addRange()->assertCreated();

        $row = $this->getJson('/api/attendance/setup')->assertOk()->assertJsonCount(1, 'punch_window_defaults')->json('punch_window_defaults.0');
        $this->assertSame(['07:30:00', '04:00:00', true, '2026-10-01', null], [$row['opens_at'], $row['closes_at'], $row['closes_next_day'], $row['effective_from'], $row['effective_to']]);
        $this->assertSame('Synthetic Clerk', $row['created_by_name']);
    }

    /** 4: the authorized save adds a successor, closes the open range, keeps history, and refuses invalid input. */
    public function test_the_authorized_update_contract_adds_a_dated_successor_and_validates(): void
    {
        $company = $this->setupCompany('Synthetic Range Update');
        $first = $this->addRange()->assertCreated()->json('punch_window_default.id');

        $saved = $this->addRange(['opens_at' => '07:00', 'closes_at' => '05:00', 'effective_from' => '2026-12-01'])->assertCreated();
        // The page replaces its setup with the response, so it must carry the full history.
        $saved->assertJsonPath('company_name', 'Synthetic Range Update')->assertJsonCount(2, 'punch_window_defaults')
            ->assertJsonPath('punch_window_defaults.0.effective_to', '2026-11-30')
            ->assertJsonPath('punch_window_defaults.1.effective_from', '2026-12-01')
            ->assertJsonPath('punch_window_default.opens_at', '07:00:00')
            ->assertJsonPath('impact', [])->assertJsonPath('warnings', []);
        $this->assertSame('07:30:00', substr((string) AttendancePunchWindowDefault::query()->find($first)->opens_at, 0, 8));

        $this->addRange(['effective_from' => '2026-12-01'])->assertUnprocessable()->assertJsonValidationErrors(['effective_from']);
        $this->addRange(['effective_from' => '2027-01-01', 'closes_at' => '08:00'])->assertUnprocessable()->assertJsonValidationErrors(['closes_at']);
        $this->addRange(['effective_from' => '2027-01-01', 'closes_next_day' => false])->assertUnprocessable()->assertJsonValidationErrors(['closes_at']);
        $this->addRange(['effective_from' => '2027-01-01', 'effective_to' => '2026-12-31'])->assertUnprocessable()->assertJsonValidationErrors(['effective_to']);
        $this->addRange(['effective_from' => ''])->assertUnprocessable()->assertJsonValidationErrors(['effective_from']);
        $this->assertSame(2, AttendancePunchWindowDefault::query()->where('company_id', $company->id)->count());
        $this->assertSame(2, AuditEvent::query()->where('company_id', $company->id)->where('action_kind', AuditEvent::ACTION_PUNCH_WINDOW_DEFAULT_ADDED)->count());
    }

    /** 5: without the setup grant the range is neither shown nor saved. */
    public function test_a_member_without_the_setup_grant_can_neither_read_nor_save_the_range(): void
    {
        $company = $this->setupCompany('Synthetic Range Grant');
        $this->addRange()->assertCreated();

        $this->signInFor($company, false);
        $this->getJson('/api/attendance/setup')->assertForbidden()->assertJsonPath('action', AttendancePayrollActionGrant::MANAGE_ATTENDANCE_SETUP);
        $this->addRange(['effective_from' => '2026-12-01'])->assertForbidden();
        $this->assertSame(1, AttendancePunchWindowDefault::query()->where('company_id', $company->id)->count());
    }

    /** 6: each company sees and changes only its own ranges; company_id from the form is refused. */
    public function test_ranges_stay_inside_the_active_company(): void
    {
        $first = $this->setupCompany('Synthetic Range Isolation A');
        $this->addRange()->assertCreated();
        $second = $this->setupCompany('Synthetic Range Isolation B');

        $this->getJson('/api/attendance/setup')->assertOk()->assertJsonPath('company_name', 'Synthetic Range Isolation B')->assertJsonPath('punch_window_defaults', []);
        $this->addRange(['company_id' => $first->id, 'effective_from' => '2026-12-01'])->assertUnprocessable()->assertJsonValidationErrors(['company_id']);
        $this->addRange(['opens_at' => '06:00', 'closes_at' => '23:00', 'closes_next_day' => false])->assertCreated();

        $this->assertSame(1, AttendancePunchWindowDefault::query()->where('company_id', $first->id)->count());
        $this->assertSame('04:00:00', substr((string) AttendancePunchWindowDefault::query()->where('company_id', $first->id)->value('closes_at'), 0, 8));
        $this->assertSame(1, AttendancePunchWindowDefault::query()->where('company_id', $second->id)->count());
    }

    /** 7: shift versions report their stored margins; null margins mean the company range applies. */
    public function test_shift_versions_report_their_stored_punch_margins(): void
    {
        $this->setupCompany('Synthetic Range Margins');
        $this->shift('Early', '06:00', '14:00', false, 60, 120);
        $this->shift('Security Day', '07:00', '19:00', false, 30, 120);
        $this->shift('Security Night', '19:00', '07:00', true, 30, 120);
        $this->shift('General', '08:00', '17:00', false, null, null);

        $versions = collect($this->getJson('/api/attendance/setup')->assertOk()->json('shifts'))
            ->mapWithKeys(fn (array $shift): array => [$shift['name'] => [$shift['versions'][0]['punch_before_start_minutes'], $shift['versions'][0]['punch_after_end_minutes'], $shift['versions'][0]['crosses_midnight']]])
            ->all();
        $this->assertSame(['Early' => [60, 120, false], 'General' => [null, null, false], 'Security Day' => [30, 120, false], 'Security Night' => [30, 120, true]], $versions);
    }

    /** 8: the four stored policy fields are visible, and a policy save that omits them leaves them and its audit payload unchanged (ATT-FIX-01A: the weekly-off codes are now writable when sent). */
    public function test_four_policy_fields_are_visible_and_not_changed_by_the_policy_save(): void
    {
        $company = $this->setupCompany('Synthetic Range Policy Fields');
        $this->getJson('/api/attendance/setup')->assertOk()
            ->assertJsonPath('policy.non_working_status_code', null)->assertJsonPath('policy.non_working_attended_status_code', null)
            ->assertJsonPath('policy.correction_fields', '')->assertJsonPath('policy.missing_punch_requests', false);

        AttendancePolicy::query()->where('company_id', $company->id)->update(['non_working_status_code' => 'O', 'non_working_attended_status_code' => 'OW', 'correction_fields' => 'status_code', 'missing_punch_requests' => true]);
        $this->getJson('/api/attendance/setup')->assertOk()
            ->assertJsonPath('policy.non_working_status_code', 'O')->assertJsonPath('policy.non_working_attended_status_code', 'OW')
            ->assertJsonPath('policy.correction_fields', 'status_code')->assertJsonPath('policy.missing_punch_requests', true);

        $this->putJson('/api/attendance/setup/policy', [
            'timezone' => 'Asia/Dhaka', 'grace_seconds' => 300, 'late_measured_from' => 'shift_start', 'early_threshold_seconds' => 0,
            'present_status_code' => 'P', 'incomplete_status_code' => 'A',
        ])->assertOk()->assertJsonPath('policy.non_working_status_code', 'O')->assertJsonPath('policy.missing_punch_requests', true);
        $policy = AttendancePolicy::query()->where('company_id', $company->id)->sole();
        $this->assertSame(['O', 'OW', 'status_code', true, 300], [$policy->non_working_status_code, $policy->non_working_attended_status_code, $policy->correction_fields, $policy->missing_punch_requests, $policy->grace_seconds]);
        $audit = AuditEvent::query()->where('company_id', $company->id)->where('action_kind', AuditEvent::ACTION_ATTENDANCE_POLICY_UPDATED)->latest('acted_at')->firstOrFail();
        $this->assertSame(['grace_seconds' => 300], $audit->new_value);
    }

    private function setupCompany(string $name): Company
    {
        $company = Company::query()->create(['company_name' => $name, 'status' => 'Active']);
        $user = $this->signInFor($company, false);
        AttendancePayrollActionGrant::query()->insert(['user_id' => $user->id, 'company_id' => $company->id, 'action_key' => AttendancePayrollActionGrant::MANAGE_ATTENDANCE_SETUP, 'authorized_at' => now()]);
        AttendancePolicy::query()->create([
            'company_id' => $company->id,
            'timezone' => 'Asia/Dhaka',
            'shift_winner' => 'default',
            'punch_selection' => 'first_and_last',
            'grace_seconds' => 0,
            'late_measured_from' => 'shift_start',
            'early_threshold_seconds' => 0,
            'present_status_code' => 'P',
            'incomplete_status_code' => 'A',
            'correction_fields' => '',
        ]);

        return $company;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function addRange(array $overrides = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/attendance/setup/punch-window-defaults', $overrides + [
            'opens_at' => '07:30',
            'closes_at' => '04:00',
            'closes_next_day' => true,
            'effective_from' => '2026-10-01',
        ]);
    }

    private function shift(string $name, string $start, string $end, bool $crosses, ?int $before, ?int $after): void
    {
        $shiftId = collect($this->postJson('/api/attendance/setup/shifts', ['name' => $name])->assertCreated()->json('shifts'))->firstWhere('name', $name)['id'];
        $this->postJson('/api/attendance/setup/shifts/'.$shiftId.'/versions', [
            'start_time' => $start, 'end_time' => $end, 'crosses_midnight' => $crosses, 'effective_from' => '2026-01-01',
            'punch_before_start_minutes' => $before, 'punch_after_end_minutes' => $after,
        ])->assertCreated();
    }
}
