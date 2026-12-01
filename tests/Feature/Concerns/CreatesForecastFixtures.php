<?php

namespace Tests\Feature\Concerns;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Fixtures for P1 data-correctness regression tests.
 *
 * All rows are created inside the test transaction (DatabaseTransactions)
 * and reference the deterministic catalogs seeded into prime_forecast_v3_test,
 * so the tests never depend on production or business data.
 */
trait CreatesForecastFixtures
{
    protected function createQaUser(int $roleId, array $teamIds = [], bool $active = true): User
    {
        $seq = bin2hex(random_bytes(4));

        $userId = DB::table('user')->insertGetId([
            'email' => 'qa-' . $seq . '@example.test',
            'password' => Hash::make('Password!12345'),
            'role_id' => $roleId,
            'nname' => 'QA-' . $seq,
            'surename' => 'Tester',
            'avatar_path' => null,
            'position_id' => null,
            'is_active' => $active,
            'reset_token' => '',
            'two_factor_enabled' => 0,
        ]);

        foreach ($teamIds as $teamId) {
            DB::table('transactional_team')->insert([
                'user_id' => $userId,
                'team_id' => $teamId,
            ]);
        }

        return User::query()->findOrFail($userId);
    }

    protected function createQaTeam(string $label = 'QA Team'): int
    {
        return (int) DB::table('team_catalog')->insertGetId([
            'team' => $label . ' ' . bin2hex(random_bytes(3)),
        ]);
    }

    protected function catalogId(string $table, string $key): int
    {
        $id = DB::table($table)->value($key);

        if ($id === null) {
            throw new \RuntimeException("Test database is missing seed data for {$table}.{$key}");
        }

        return (int) $id;
    }

    protected function stepLevelId(int $orderlv): int
    {
        $id = DB::table('step')->where('orderlv', $orderlv)->value('level_id');

        if ($id === null) {
            throw new \RuntimeException("Test database is missing step orderlv {$orderlv}");
        }

        return (int) $id;
    }

    protected function createQaProject(User $owner, int $teamId, array $overrides = []): int
    {
        $attributes = array_merge([
            'user_id' => $owner->user_id,
            'company_id' => $this->catalogId('company_catalog', 'company_id'),
            'Product_id' => $this->catalogId('product_group', 'product_id'),
            'Product_detail' => 'QA Project ' . bin2hex(random_bytes(4)),
            'Step_id' => $this->stepLevelId(1),
            'Source_budget_id' => $this->catalogId('source_of_the_budget', 'Source_budget_id'),
            'fiscalyear' => 2031,
            'present' => 0,
            'budgeted' => 0,
            'tor' => 0,
            'bidding' => 0,
            'win' => 0,
            'lost' => 0,
            'team_id' => $teamId,
            'priority_id' => $this->catalogId('priority_level', 'priority_id'),
            'product_value' => 100000,
            'remark' => 'QA fixture',
            'timestamp' => now(),
            'contact_start_date' => '2031-01-05',
            'date_of_closing_of_sale' => null,
            'sales_can_be_close' => null,
        ], $overrides);

        return (int) DB::table('transactional')->insertGetId($attributes);
    }

    protected function createQaStep(int $transacId, int $levelId, string $date): void
    {
        DB::table('transactional_step')->insert([
            'transac_id' => $transacId,
            'level_id' => $levelId,
            'date' => $date,
        ]);
    }

    protected function softDeleteProject(int $transacId): void
    {
        DB::table('transactional')->where('transac_id', $transacId)->update([
            'deleted_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Payload shaped like the shared sales edit form (Admin and User routes).
     */
    protected function salesUpdatePayload(User $owner, int $teamId, array $overrides = []): array
    {
        return array_merge([
            'Product_detail' => 'QA Updated Project',
            'company_id' => $this->catalogId('company_catalog', 'company_id'),
            'product_value' => '250000',
            'Source_budget_id' => $this->catalogId('source_of_the_budget', 'Source_budget_id'),
            'fiscalyear' => 2031,
            'Product_id' => $this->catalogId('product_group', 'product_id'),
            'team_id' => $teamId,
            'user_id' => $owner->user_id,
            'priority_id' => $this->catalogId('priority_level', 'priority_id'),
            'contact_start_date' => '2031-01-05',
            'date_of_closing_of_sale' => '2031-02-10',
            'sales_can_be_close' => '2031-03-10',
            'remark' => 'QA update',
        ], $overrides);
    }
}
