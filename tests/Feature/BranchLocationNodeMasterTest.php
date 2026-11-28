<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\Branch;
use App\Models\Company;
use App\Models\LocationNode;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\EmployeeDatabaseTestCase;

/**
 * Step 19B-1R: Company -> Branch / Site -> location node (Unit) masters over `location_nodes`.
 * The retired `units` table must stay untouched by every test here.
 */
class BranchLocationNodeMasterTest extends EmployeeDatabaseTestCase
{
    private ?int $unitsBefore = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->unitsBefore = DB::table('units')->count();
    }

    protected function tearDown(): void
    {
        // Checked before DatabaseTransactions rolls back, so writes from the test itself would be seen.
        $this->assertSame($this->unitsBefore, DB::table('units')->count(), 'The units table must not be written.');
        parent::tearDown();
    }

    public function test_branches_and_units_are_created_listed_and_audited_and_a_unit_keeps_its_branch(): void
    {
        $company = $this->company('Synthetic Garments North');
        $this->signInFor($company, false, 'active', true);

        $gazipur = $this->postJson('/api/branches', ['name' => 'Gazipur Site', 'code' => 'GZP', 'status' => 'Active'])
            ->assertCreated()
            ->assertJsonPath('name', 'Gazipur Site')
            ->assertJsonPath('code', 'GZP')
            ->json('id');
        $ashulia = $this->postJson('/api/branches', ['name' => 'Ashulia Site', 'status' => 'Active'])->assertCreated()->json('id');

        $knit = $this->postJson('/api/location-nodes', ['name' => 'Knit-1', 'code' => 'K1', 'status' => 'Active', 'branch_id' => $gazipur])
            ->assertCreated()
            ->assertJsonPath('branch_id', $gazipur)
            ->assertJsonPath('branch_name', 'Gazipur Site')
            ->assertJsonPath('company_name', 'Synthetic Garments North')
            ->json('id');

        // Unit codes are unique per company, across branches.
        $this->postJson('/api/location-nodes', ['name' => 'Woven-1', 'code' => 'K1', 'status' => 'Active', 'branch_id' => $ashulia])
            ->assertUnprocessable()
            ->assertJsonPath('errors.code.0', 'This code is already used in this company.');
        $this->postJson('/api/location-nodes', ['name' => 'Woven-1', 'status' => 'Active'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.branch_id.0', 'Choose an active branch of the active company.');

        $this->getJson('/api/location-nodes')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Knit-1')
            ->assertJsonPath('data.0.branch_name', 'Gazipur Site');

        // A unit cannot be moved; name and status updates keep the branch.
        $this->putJson('/api/location-nodes/'.$knit, ['name' => 'Knit-1', 'status' => 'Active', 'branch_id' => $ashulia])
            ->assertUnprocessable()
            ->assertJsonPath('errors.branch_id.0', 'A unit cannot be moved to another branch.');
        $this->putJson('/api/location-nodes/'.$knit, ['name' => 'Knit Unit 1', 'status' => 'withdrawn'])
            ->assertOk()
            ->assertJsonPath('branch_id', $gazipur)
            ->assertJsonPath('status', 'withdrawn')
            ->assertJsonCount(2, 'changes');
        $this->assertSame($gazipur, LocationNode::query()->find($knit)->branch_id);

        $branchEvent = AuditEvent::query()->where('subject_kind', AuditEvent::SUBJECT_BRANCH)->where('subject_id', $gazipur)->sole();
        $this->assertSame(AuditEvent::ACTION_BRANCH_CREATED, $branchEvent->action_kind);
        $unitEvent = AuditEvent::query()->where('subject_kind', AuditEvent::SUBJECT_LOCATION_NODE)->where('subject_id', $knit)->where('action_kind', AuditEvent::ACTION_LOCATION_NODE_CREATED)->sole();
        $this->assertEquals(['branch_id' => $gazipur, 'code' => 'K1', 'name' => 'Knit-1', 'status' => 'Active'], $unitEvent->new_value);
    }

    public function test_units_are_isolated_by_company_and_need_an_active_branch_and_the_master_grant(): void
    {
        $north = $this->company('Synthetic Garments North');
        $south = $this->company('Synthetic Garments South');
        $southBranch = Branch::query()->create(['company_id' => $south->id, 'name' => 'South Site', 'status' => 'Active']);
        $southUnit = LocationNode::query()->create(['company_id' => $south->id, 'branch_id' => $southBranch->id, 'name' => 'South Unit', 'status' => 'Active']);
        $closed = Branch::query()->create(['company_id' => $north->id, 'name' => 'Closed Site', 'status' => 'withdrawn']);

        // Without the organization master grant: read only.
        $this->signInFor($north, true, 'active', false);
        $this->postJson('/api/branches', ['name' => 'North Site', 'status' => 'Active'])->assertForbidden();
        $this->postJson('/api/location-nodes', ['name' => 'North Unit', 'status' => 'Active', 'branch_id' => $closed->id])->assertForbidden();

        $this->signInFor($north, false, 'active', true);
        $this->postJson('/api/location-nodes', ['name' => 'Borrowed', 'status' => 'Active', 'branch_id' => $southBranch->id])
            ->assertUnprocessable()
            ->assertJsonPath('errors.branch_id.0', 'Choose an active branch of the active company.');
        $this->postJson('/api/location-nodes', ['name' => 'Late', 'status' => 'Active', 'branch_id' => $closed->id])
            ->assertUnprocessable()
            ->assertJsonPath('errors.branch_id.0', 'Choose an active branch of the active company.');
        $this->assertSame(0, LocationNode::query()->where('company_id', $north->id)->count());

        $this->getJson('/api/location-nodes/'.$southUnit->id)->assertNotFound();
        $this->getJson('/api/branches/'.$southBranch->id)->assertNotFound();
        $this->getJson('/api/location-nodes?company_id='.$south->id)->assertOk()->assertJsonMissing(['name' => 'South Unit']);
        $this->putJson('/api/location-nodes/'.$southUnit->id, ['name' => 'Taken Over', 'status' => 'Active'])->assertNotFound();
        $this->assertSame('South Unit', $southUnit->fresh()->name);

        // The database itself refuses a unit whose branch belongs to another company.
        $refused = false;
        try {
            DB::transaction(fn () => LocationNode::query()->create(['company_id' => $north->id, 'branch_id' => $southBranch->id, 'name' => 'Cross Company', 'status' => 'Active']));
        } catch (QueryException $exception) {
            $refused = ($exception->errorInfo[0] ?? null) === '23503';
        }
        $this->assertTrue($refused, 'A unit under another company\'s branch must violate the composite foreign key.');
    }

    public function test_a_branch_with_active_units_cannot_be_withdrawn_until_its_units_are_withdrawn(): void
    {
        $north = $this->company('Synthetic Garments North');
        $south = $this->company('Synthetic Garments South');
        $branch = Branch::query()->create(['company_id' => $north->id, 'name' => 'Gazipur Site', 'status' => 'Active']);
        $unit = LocationNode::query()->create(['company_id' => $north->id, 'branch_id' => $branch->id, 'name' => 'Knit-1', 'status' => 'Active']);
        $southBranch = Branch::query()->create(['company_id' => $south->id, 'name' => 'South Site', 'status' => 'Active']);
        LocationNode::query()->create(['company_id' => $south->id, 'branch_id' => $southBranch->id, 'name' => 'South Unit', 'status' => 'Active']);
        $emptyBranch = Branch::query()->create(['company_id' => $north->id, 'name' => 'Empty Site', 'status' => 'Active']);
        $this->signInFor($north, false, 'active', true);

        $this->putJson('/api/branches/'.$branch->id, ['name' => 'Gazipur Site', 'status' => 'withdrawn'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.status.0', 'This branch still has active units. Withdraw the active units first.');
        $this->assertSame('Active', $branch->fresh()->status);
        $this->assertSame(0, AuditEvent::query()->where('subject_kind', AuditEvent::SUBJECT_BRANCH)->where('subject_id', $branch->id)->count());

        // Renaming an Active branch with active units is still allowed.
        $this->putJson('/api/branches/'.$branch->id, ['name' => 'Gazipur Site 1', 'status' => 'Active'])
            ->assertOk()
            ->assertJsonPath('name', 'Gazipur Site 1');

        // Another company's active unit does not block a branch without units.
        $this->putJson('/api/branches/'.$emptyBranch->id, ['name' => 'Empty Site', 'status' => 'withdrawn'])
            ->assertOk()
            ->assertJsonPath('status', 'withdrawn');

        $this->putJson('/api/location-nodes/'.$unit->id, ['name' => 'Knit-1', 'status' => 'withdrawn'])->assertOk();
        $this->putJson('/api/branches/'.$branch->id, ['name' => 'Gazipur Site 1', 'status' => 'withdrawn'])
            ->assertOk()
            ->assertJsonPath('status', 'withdrawn');
        $this->assertSame('Active', $southBranch->fresh()->status);
    }

    public function test_a_unit_cannot_be_reactivated_while_its_branch_is_withdrawn(): void
    {
        $company = $this->company('Synthetic Garments North');
        $branch = Branch::query()->create(['company_id' => $company->id, 'name' => 'Ashulia Site', 'status' => 'withdrawn']);
        $unit = LocationNode::query()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'name' => 'Woven-1', 'status' => 'withdrawn']);
        $this->signInFor($company, false, 'active', true);

        $this->putJson('/api/location-nodes/'.$unit->id, ['name' => 'Woven-1', 'status' => 'Active'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.status.0', 'This unit\'s branch is withdrawn. Reactivate the branch first.');
        $this->assertSame('withdrawn', $unit->fresh()->status);
        $this->assertSame(0, AuditEvent::query()->where('subject_kind', AuditEvent::SUBJECT_LOCATION_NODE)->where('subject_id', $unit->id)->count());

        // A withdrawn unit under a withdrawn branch can still be renamed.
        $this->putJson('/api/location-nodes/'.$unit->id, ['name' => 'Woven Unit 1', 'status' => 'withdrawn'])->assertOk();

        $this->putJson('/api/branches/'.$branch->id, ['name' => 'Ashulia Site', 'status' => 'Active'])->assertOk();
        $this->putJson('/api/location-nodes/'.$unit->id, ['name' => 'Woven Unit 1', 'status' => 'Active'])
            ->assertOk()
            ->assertJsonPath('status', 'Active')
            ->assertJsonPath('branch_name', 'Ashulia Site');
    }

    private function company(string $name): Company
    {
        return Company::query()->create(['company_name' => $name, 'status' => 'Active']);
    }
}
