<?php

namespace Tests\Feature;

use App\Exports\BiddingReportExport;
use App\Exports\ContractReportExport;
use App\Exports\TeamAdmin\BiddingTeamExport;
use App\Exports\WindateReportExport;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\Concerns\CreatesForecastFixtures;
use Tests\TestCase;

/**
 * P1 · E — report filters.
 *
 * Expected state before the P1 fix: deleted_at tests fail because the
 * bidding/contract screen queries and exports do not filter soft-deleted
 * projects. Parity tests compare the screen payload with the export query
 * so that fixing only one side is detected.
 */
class ReportFilterParityTest extends TestCase
{
    use DatabaseTransactions;
    use CreatesForecastFixtures;

    private const DATE_FROM = '2031-02-01';
    private const DATE_TO = '2031-02-28';

    public function test_bidding_screen_excludes_soft_deleted_projects(): void
    {
        $admin = $this->createQaUser(1);
        $owner = $this->createQaUser(3, [$this->createQaTeam('QA A')]);
        $teamId = (int) \Illuminate\Support\Facades\DB::table('transactional_team')
            ->where('user_id', $owner->user_id)->value('team_id');

        $active = $this->createQaProject($owner, $teamId, [
            'Product_detail' => 'QA-ACTIVE-BID',
            'date_of_closing_of_sale' => '2031-02-10',
        ]);
        $deleted = $this->createQaProject($owner, $teamId, [
            'Product_detail' => 'QA-DELETED-BID',
            'date_of_closing_of_sale' => '2031-02-12',
        ]);
        $this->softDeleteProject($deleted);

        $response = $this->actingAs($admin)->postJson(route('admin.reports.bidding.data'), [
            'user_id' => $owner->user_id,
            'date_from' => self::DATE_FROM,
            'date_to' => self::DATE_TO,
        ]);

        $response->assertOk();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.project_name', 'QA-ACTIVE-BID');
        $this->assertStringNotContainsString('QA-DELETED-BID', $response->getContent());

        $this->assertGreaterThan(0, $active);
    }

    public function test_contract_screen_excludes_soft_deleted_projects(): void
    {
        $admin = $this->createQaUser(1);
        $owner = $this->createQaUser(3, [$this->createQaTeam('QA A')]);
        $teamId = (int) \Illuminate\Support\Facades\DB::table('transactional_team')
            ->where('user_id', $owner->user_id)->value('team_id');

        $this->createQaProject($owner, $teamId, [
            'Product_detail' => 'QA-ACTIVE-CONTRACT',
            'sales_can_be_close' => '2031-02-20',
        ]);
        $deleted = $this->createQaProject($owner, $teamId, [
            'Product_detail' => 'QA-DELETED-CONTRACT',
            'sales_can_be_close' => '2031-02-21',
        ]);
        $this->softDeleteProject($deleted);

        $response = $this->actingAs($admin)->postJson(route('admin.reports.contract.data'), [
            'user_id' => $owner->user_id,
            'date_from' => self::DATE_FROM,
            'date_to' => self::DATE_TO,
        ]);

        $response->assertOk();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.project_name', 'QA-ACTIVE-CONTRACT');
        $this->assertStringNotContainsString('QA-DELETED-CONTRACT', $response->getContent());
    }

    public function test_bidding_screen_and_export_return_the_same_rows(): void
    {
        $admin = $this->createQaUser(1);
        $owner = $this->createQaUser(3, [$this->createQaTeam('QA A')]);
        $teamId = (int) \Illuminate\Support\Facades\DB::table('transactional_team')
            ->where('user_id', $owner->user_id)->value('team_id');

        $this->createQaProject($owner, $teamId, [
            'Product_detail' => 'QA-BID-A',
            'date_of_closing_of_sale' => '2031-02-05',
        ]);
        $this->createQaProject($owner, $teamId, [
            'Product_detail' => 'QA-BID-B',
            'date_of_closing_of_sale' => '2031-02-15',
        ]);
        $deleted = $this->createQaProject($owner, $teamId, [
            'Product_detail' => 'QA-BID-C',
            'date_of_closing_of_sale' => '2031-02-25',
        ]);
        $this->softDeleteProject($deleted);

        $screen = $this->actingAs($admin)->postJson(route('admin.reports.bidding.data'), [
            'user_id' => $owner->user_id,
            'date_from' => self::DATE_FROM,
            'date_to' => self::DATE_TO,
        ])->assertOk()->json('data');

        $exportRows = (new BiddingReportExport($owner->user_id, self::DATE_FROM, self::DATE_TO))
            ->query()
            ->get();

        $this->assertSame(
            $this->sortedNames($exportRows->pluck('project_name')->all()),
            $this->sortedNames(array_column($screen, 'project_name')),
            'Screen and Excel export must apply the same filters.'
        );
        $this->assertCount(2, $screen, 'Soft-deleted project must not be reported.');
        $this->assertCount(2, $exportRows, 'Soft-deleted project must not be exported.');
    }

    public function test_contract_screen_and_export_return_the_same_rows(): void
    {
        $admin = $this->createQaUser(1);
        $owner = $this->createQaUser(3, [$this->createQaTeam('QA A')]);
        $teamId = (int) \Illuminate\Support\Facades\DB::table('transactional_team')
            ->where('user_id', $owner->user_id)->value('team_id');

        $this->createQaProject($owner, $teamId, [
            'Product_detail' => 'QA-CONTRACT-A',
            'sales_can_be_close' => '2031-02-06',
        ]);
        $deleted = $this->createQaProject($owner, $teamId, [
            'Product_detail' => 'QA-CONTRACT-B',
            'sales_can_be_close' => '2031-02-16',
        ]);
        $this->softDeleteProject($deleted);

        $screen = $this->actingAs($admin)->postJson(route('admin.reports.contract.data'), [
            'user_id' => $owner->user_id,
            'date_from' => self::DATE_FROM,
            'date_to' => self::DATE_TO,
        ])->assertOk()->json('data');

        $exportRows = (new ContractReportExport($owner->user_id, self::DATE_FROM, self::DATE_TO))
            ->query()
            ->get();

        $this->assertSame(
            $this->sortedNames($exportRows->pluck('project_name')->all()),
            $this->sortedNames(array_column($screen, 'project_name'))
        );
        $this->assertCount(1, $screen);
    }

    public function test_team_admin_bidding_report_is_team_scoped_and_excludes_deleted(): void
    {
        $teamA = $this->createQaTeam('QA Alpha');
        $teamB = $this->createQaTeam('QA Beta');

        $teamAdmin = $this->createQaUser(2, [$teamA]);
        $ownerA = $this->createQaUser(3, [$teamA]);
        $ownerB = $this->createQaUser(3, [$teamB]);

        $this->createQaProject($ownerA, $teamA, [
            'Product_detail' => 'QA-TEAM-A-ACTIVE',
            'date_of_closing_of_sale' => '2031-02-07',
        ]);
        $deletedA = $this->createQaProject($ownerA, $teamA, [
            'Product_detail' => 'QA-TEAM-A-DELETED',
            'date_of_closing_of_sale' => '2031-02-08',
        ]);
        $this->softDeleteProject($deletedA);
        $this->createQaProject($ownerB, $teamB, [
            'Product_detail' => 'QA-TEAM-B-ACTIVE',
            'date_of_closing_of_sale' => '2031-02-09',
        ]);

        $response = $this->actingAs($teamAdmin)->postJson(route('teamadmin.reports.bidding.data'), [
            'date_from' => self::DATE_FROM,
            'date_to' => self::DATE_TO,
        ]);

        $response->assertOk();
        $content = $response->getContent();
        $this->assertStringContainsString('QA-TEAM-A-ACTIVE', $content);
        $this->assertStringNotContainsString('QA-TEAM-A-DELETED', $content);
        $this->assertStringNotContainsString('QA-TEAM-B-ACTIVE', $content);

        $exportRows = (new BiddingTeamExport([$teamA], null, self::DATE_FROM, self::DATE_TO))
            ->query()
            ->get();

        $this->assertSame(
            ['QA-TEAM-A-ACTIVE'],
            $exportRows->pluck('project_name')->all()
        );
    }

    public function test_windate_report_keeps_excluding_soft_deleted_projects(): void
    {
        $admin = $this->createQaUser(1);
        $owner = $this->createQaUser(3, [$this->createQaTeam('QA A')]);
        $teamId = (int) \Illuminate\Support\Facades\DB::table('transactional_team')
            ->where('user_id', $owner->user_id)->value('team_id');

        $winLevel = $this->stepLevelId(5);

        $active = $this->createQaProject($owner, $teamId, ['Product_detail' => 'QA-WIN-ACTIVE']);
        $this->createQaStep($active, $winLevel, '2031-02-11');

        $estimated = $this->createQaProject($owner, $teamId, ['Product_detail' => 'QA-WIN-ESTIMATED']);
        $this->createQaStep($estimated, $winLevel, '2031-02-12');
        \Illuminate\Support\Facades\DB::table('transactional_step')
            ->where('transac_id', $estimated)
            ->update(['is_estimated' => true]);

        $deleted = $this->createQaProject($owner, $teamId, ['Product_detail' => 'QA-WIN-DELETED']);
        $this->createQaStep($deleted, $winLevel, '2031-02-12');
        $this->softDeleteProject($deleted);

        $screen = $this->actingAs($admin)->postJson(route('admin.reports.windate.data'), [
            'user_id' => $owner->user_id,
            'date_from' => self::DATE_FROM,
            'date_to' => self::DATE_TO,
        ])->assertOk()->json('data');

        $exportRows = (new WindateReportExport($owner->user_id, self::DATE_FROM, self::DATE_TO))
            ->query()
            ->get();

        $this->assertSame(['QA-WIN-ACTIVE'], array_column($screen, 'project_name'));
        $this->assertSame(['QA-WIN-ACTIVE'], $exportRows->pluck('project_name')->all());
    }

    private function sortedNames(array $names): array
    {
        sort($names);

        return array_values($names);
    }

    public function test_team_reports_reject_outside_owner_filters_for_screen_and_export(): void
    {
        $managedTeam = $this->createQaTeam('QA managed');
        $otherTeam = $this->createQaTeam('QA outside');
        $manager = $this->createQaUser(2, [$managedTeam]);
        $outsider = $this->createQaUser(3, [$otherTeam]);

        foreach (['bidding', 'contract', 'windate'] as $type) {
            foreach ([null, 'excel'] as $output) {
                $this->actingAs($manager)->postJson(route("teamadmin.reports.{$type}.data"), [
                    'user_id' => $outsider->user_id,
                    'export_type' => $output,
                ])->assertForbidden();
            }
        }
    }



    public function test_dashboard_exports_include_review_flags_and_respect_role_scope(): void
    {
        $teamId = $this->createQaTeam('QA export team');
        $otherTeamId = $this->createQaTeam('QA export other');
        $admin = $this->createQaUser(1);
        $manager = $this->createQaUser(2, [$teamId]);
        $owner = $this->createQaUser(3, [$teamId]);
        $otherOwner = $this->createQaUser(3, [$otherTeamId]);

        $pending = $this->createQaProject($owner, $teamId, [
            'Product_detail' => '=1+1 QA export',
            'needs_review' => true,
        ]);
        $this->createQaProject($owner, $teamId, ['Product_detail' => 'QA export verified']);
        $this->createQaProject($otherOwner, $otherTeamId, ['Product_detail' => 'QA export outside']);
        $deleted = $this->createQaProject($owner, $teamId, ['Product_detail' => 'QA export deleted']);
        $this->softDeleteProject($deleted);

        foreach (['admin' => $admin, 'teamadmin' => $manager, 'user' => $owner] as $role => $actor) {
            $response = $this->actingAs($actor)->get(route("{$role}.dashboard.table.data", [
                'export' => 'excel',
                'start' => 1,
                'length' => 1,
                'search' => ['value' => 'QA export'],
            ]))->assertDownload('projects-draft.xlsx');

            $xlsx = \PhpOffice\PhpSpreadsheet\IOFactory::load($response->baseResponse->getFile()->getPathname());
            $sheet = $xlsx->getActiveSheet();
            $data = array_slice($sheet->toArray(), 1);
            $flags = array_column($data, 13, 0);
            $this->assertSame('รอตรวจ', $flags['=1+1 QA export']);
            $this->assertSame('ยืนยันแล้ว', $flags['QA export verified']);
            $this->assertArrayNotHasKey('QA export deleted', $flags);
            $this->assertSame($role === 'admin', array_key_exists('QA export outside', $flags));
            foreach ($data as $index => $row) {
                if ($row[0] === '=1+1 QA export') {
                    $this->assertSame('s', $sheet->getCell('A'.($index + 2))->getDataType());
                }
            }
            $xlsx->disconnectWorksheets();
        }

        $this->assertDatabaseHas('transactional', ['transac_id' => $pending, 'needs_review' => true]);
    }

}
