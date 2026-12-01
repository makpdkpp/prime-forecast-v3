<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\CreatesForecastFixtures;
use Tests\TestCase;

/**
 * P1 · C — transaction boundary and ownership transfer.
 *
 * Failure injection uses a step level id that does not exist in the step
 * table: request validation does not check the key of step[], so the insert
 * reaches the foreign key and fails. That is exactly the half-written state
 * the P1 fix must prevent.
 *
 * Concurrency note: a true two-session row lock is exercised by the MCP UAT
 * on MySQL; these tests cover the deterministic parts — no partial write,
 * no merged/double step set, and no duplicate history on repeat.
 */
class SalesTransactionIntegrityTest extends TestCase
{
    use DatabaseTransactions;
    use CreatesForecastFixtures;

    public function test_admin_update_keeps_existing_steps_when_step_insert_fails(): void
    {
        $admin = $this->createQaUser(1);
        $teamId = $this->createQaTeam('QA A');
        $owner = $this->createQaUser(3, [$teamId]);

        $present = $this->stepLevelId(1);
        $budgeted = $this->stepLevelId(2);

        $projectId = $this->createQaProject($owner, $teamId, ['Product_detail' => 'QA-ORIGINAL']);
        $this->createQaStep($projectId, $present, '2031-01-06');
        $this->createQaStep($projectId, $budgeted, '2031-01-07');

        $invalidLevel = (int) DB::table('step')->max('level_id') + 500;

        $response = $this->actingAs($admin)->put(route('admin.sales.update', $projectId), $this->salesUpdatePayload(
            $owner,
            $teamId,
            [
                'Product_detail' => 'QA-SHOULD-NOT-PERSIST',
                'step' => [$invalidLevel => 1],
                'step_date' => [$invalidLevel => '2031-02-10'],
            ]
        ));

        $response->assertRedirect();

        $steps = DB::table('transactional_step')->where('transac_id', $projectId)->get();
        $this->assertCount(2, $steps, 'A failed step insert must not delete the existing step history.');
        $this->assertSame(
            ['2031-01-06', '2031-01-07'],
            $steps->pluck('date')->sort()->values()->all()
        );

        $project = DB::table('transactional')->where('transac_id', $projectId)->first();
        $this->assertSame('QA-ORIGINAL', $project->Product_detail, 'The project update must roll back with the step insert.');
        $this->assertSame($present, (int) $project->Step_id);
    }

    public function test_user_store_does_not_persist_a_project_when_step_insert_fails(): void
    {
        $teamId = $this->createQaTeam('QA A');
        $owner = $this->createQaUser(3, [$teamId]);
        $invalidLevel = (int) DB::table('step')->max('level_id') + 500;

        $before = DB::table('transactional')->where('user_id', $owner->user_id)->count();

        $this->withoutExceptionHandling();

        try {
            $this->actingAs($owner)->post(route('user.sales.store'), [
                'Product_detail' => 'QA-PARTIAL-CREATE',
                'company_id' => $this->catalogId('company_catalog', 'company_id'),
                'product_value' => '99999',
                'Source_budget_id' => $this->catalogId('source_of_the_budget', 'Source_budget_id'),
                'fiscalyear' => 2031,
                'Product_id' => $this->catalogId('product_group', 'product_id'),
                'team_id' => $teamId,
                'priority_id' => $this->catalogId('priority_level', 'priority_id'),
                'contact_start_date' => '2031-01-05',
                'date_of_closing_of_sale' => '2031-02-10',
                'step' => [$invalidLevel => 1],
                'step_date' => [$invalidLevel => '2031-02-10'],
            ]);
            $this->fail('The invalid step must reach the database and fail.');
        } catch (QueryException $exception) {
            $this->assertSame(1452, (int) $exception->errorInfo[1]);
            $this->assertStringContainsString('insert into `transactional_step`', $exception->getSql());
        }

        $after = DB::table('transactional')->where('user_id', $owner->user_id)->count();
        $this->assertSame($before, $after, 'A project must not be created when its steps cannot be written.');
    }

    public function test_repeated_update_does_not_duplicate_steps(): void
    {
        $admin = $this->createQaUser(1);
        $teamId = $this->createQaTeam('QA A');
        $owner = $this->createQaUser(3, [$teamId]);
        $projectId = $this->createQaProject($owner, $teamId);

        $payload = $this->salesUpdatePayload($owner, $teamId, [
            'step' => [$this->stepLevelId(1) => 1, $this->stepLevelId(2) => 1],
            'step_date' => [
                $this->stepLevelId(1) => '2031-01-10',
                $this->stepLevelId(2) => '2031-01-20',
            ],
        ]);

        $this->actingAs($admin)->put(route('admin.sales.update', $projectId), $payload)->assertRedirect();
        $this->actingAs($admin)->put(route('admin.sales.update', $projectId), $payload)->assertRedirect();

        $steps = DB::table('transactional_step')->where('transac_id', $projectId)->get();
        $this->assertCount(2, $steps, 'Saving the same form twice must not duplicate step rows.');
        $this->assertCount(2, $steps->pluck('level_id')->unique(), 'Duplicate (transac_id, level_id) rows are invalid.');
    }

    public function test_update_replaces_the_step_set_instead_of_merging_stale_rows(): void
    {
        $admin = $this->createQaUser(1);
        $teamId = $this->createQaTeam('QA A');
        $owner = $this->createQaUser(3, [$teamId]);
        $projectId = $this->createQaProject($owner, $teamId);

        $present = $this->stepLevelId(1);
        $budgeted = $this->stepLevelId(2);

        $this->actingAs($admin)->put(route('admin.sales.update', $projectId), $this->salesUpdatePayload(
            $owner,
            $teamId,
            [
                'step' => [$present => 1, $budgeted => 1],
                'step_date' => [$present => '2031-01-10', $budgeted => '2031-01-20'],
            ]
        ))->assertRedirect();

        $this->actingAs($admin)->put(route('admin.sales.update', $projectId), $this->salesUpdatePayload(
            $owner,
            $teamId,
            [
                'step' => [$present => 1],
                'step_date' => [$present => '2031-01-10'],
            ]
        ))->assertRedirect();

        $levels = DB::table('transactional_step')->where('transac_id', $projectId)->pluck('level_id')->all();
        $this->assertSame([$present], $levels, 'A stale form must replace the step set, not merge it.');
    }

    public function test_transfer_moves_the_project_to_the_receivers_team(): void
    {
        $admin = $this->createQaUser(1);
        $teamA = $this->createQaTeam('QA Alpha');
        $teamB = $this->createQaTeam('QA Beta');
        $owner = $this->createQaUser(3, [$teamA]);
        $receiver = $this->createQaUser(3, [$teamA, $teamB]);

        $projectId = $this->createQaProject($owner, $teamA);

        $this->actingAs($admin)->post(route('admin.sales.transfer.process', $projectId), [
            'to_user_id' => $receiver->user_id,
            'to_team_id' => $teamB,
            'transfer_reason' => 'QA transfer regression',
        ]);

        $project = DB::table('transactional')->where('transac_id', $projectId)->first();
        $this->assertSame((int) $receiver->user_id, (int) $project->user_id);
        $this->assertSame($teamB, (int) $project->team_id, 'The project team must follow the receiver team.');

        $history = DB::table('transactional_transfer_history')->where('transac_id', $projectId)->first();
        $this->assertNotNull($history);
        $this->assertSame($teamA, (int) $history->old_team_id);
        $this->assertSame($teamB, (int) $history->new_team_id);
    }

    public function test_transfer_is_rejected_when_receiver_is_not_in_the_target_team(): void
    {
        $admin = $this->createQaUser(1);
        $teamA = $this->createQaTeam('QA Alpha');
        $teamB = $this->createQaTeam('QA Beta');
        $teamC = $this->createQaTeam('QA Gamma');
        $owner = $this->createQaUser(3, [$teamA]);
        $outsider = $this->createQaUser(3, [$teamC]);

        $projectId = $this->createQaProject($owner, $teamA);

        $this->actingAs($admin)->post(route('admin.sales.transfer.process', $projectId), [
            'to_user_id' => $outsider->user_id,
            'to_team_id' => $teamB,
            'transfer_reason' => 'QA invalid transfer',
        ]);

        $project = DB::table('transactional')->where('transac_id', $projectId)->first();
        $this->assertSame((int) $owner->user_id, (int) $project->user_id, 'A receiver outside the target team must be rejected.');
        $this->assertSame($teamA, (int) $project->team_id);
        $this->assertSame(
            0,
            DB::table('transactional_transfer_history')->where('transac_id', $projectId)->count(),
            'A rejected transfer must not write history.'
        );
    }

    public function test_deleting_a_project_preserves_step_history(): void
    {
        $admin = $this->createQaUser(1);
        $teamId = $this->createQaTeam('QA Alpha');
        $owner = $this->createQaUser(3, [$teamId]);
        $projectId = $this->createQaProject($owner, $teamId);
        $levelId = $this->stepLevelId(1);
        $this->createQaStep($projectId, $levelId, '2031-01-06');

        $this->actingAs($admin)->delete(route('admin.sales.delete', $projectId))
            ->assertRedirect(route('admin.dashboard.table'));

        $this->assertSoftDeleted('transactional', ['transac_id' => $projectId]);
        $this->assertDatabaseHas('transactional_step', [
            'transac_id' => $projectId,
            'level_id' => $levelId,
            'date' => '2031-01-06',
        ]);
    }

}
