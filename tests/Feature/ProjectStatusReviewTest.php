<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ProjectStatusService as Status;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProjectStatusReviewTest extends TestCase
{
    use DatabaseTransactions;

    public function test_owner_queue_csv_matches_scope_and_preserves_thai_and_text_cells(): void
    {
        DB::table('transactional')->where('transac_id', 1)->update([
            'Product_detail' => '=โครงการตัวอย่าง',
            'sales_can_be_close' => '2025-12-01',
        ]);
        DB::table('transactional')->where('transac_id', 18)->update(['sales_can_be_close' => '2025-12-01']);
        Status::sync(1);
        Status::sync(18);

        $this->actingAs(User::findOrFail(3));
        $filters = ['year' => 2026, 'quarter' => 1, 'timeline' => 1];
        $this->get(route('project-review.index', $filters))->assertOk()->assertSee('=โครงการตัวอย่าง')->assertDontSee('Fixture Project 18');
        $response = $this->get(route('project-review.index', $filters + ['export' => 1]));
        $response->assertOk()->assertDownload('project-review.csv');
        $csv = $response->streamedContent();
        $this->assertSame("\xEF\xBB\xBF", substr($csv, 0, 3));
        $rows = array_map(fn ($line) => str_getcsv($line, ',', '"', ''), explode("\n", trim(substr($csv, 3))));
        $this->assertCount(2, $rows);
        $rows[1][5] = (float) $rows[1][5];
        $this->assertSame(['1', "'=โครงการตัวอย่าง", '3', 'Alice Alpha', '2026', 100000.0, '2026-01-15',
            'ประวัติสถานะ', 'วันคาดปิดก่อนวันเริ่ม', 'รอข้อมูลจากเจ้าของ'], $rows[1]);
    }

    public function test_highest_business_stage_wins_even_when_lower_stage_was_inserted_later(): void
    {
        DB::table('transactional_step')->insert(['transac_id' => 4, 'level_id' => 1, 'date' => '2026-09-01']);
        Status::sync(4);
        $p = DB::table('transactional')->where('transac_id', 4)->first();
        $this->assertEquals(5, $p->Step_id);
        $this->assertEquals(5, $p->current_step_order);
        $this->assertSame('2026-03-20', $p->current_step_date);
        $this->assertEquals(5, Status::base()->where('t.transac_id', 4)->value('current_step.orderlv'));
    }

    public function test_missing_and_out_of_year_periods_partition_annual_and_all_years_ignores_quarter(): void
    {
        DB::table('transactional_step')->where('transac_id', 1)->update(['date' => '2025-12-01']);
        DB::table('transactional')->where('transac_id', 19)->update(['contact_start_date' => '2024-12-31']);
        $count = fn ($year, $q) => Status::filterPeriod(Status::base(), $year, $q)->count();
        $this->assertSame(1, $count(2026, 5));
        $this->assertSame(1, $count(2026, 6));
        $this->assertSame($count(2026, null), array_sum(array_map(fn ($q) => $count(2026, $q), range(1, 6))));
        $this->assertSame($count(null, null), $count('all', 2));
    }

    public function test_invalid_step_date_does_not_create_a_win_or_quarter_zero(): void
    {
        $mode = DB::selectOne('SELECT @@SESSION.sql_mode AS mode')->mode;
        try {
            DB::statement("SET SESSION sql_mode = ''");
            DB::table('transactional_step')->where('transac_id', 4)->update(['date' => '0000-00-00']);
        } finally {
            DB::statement('SET SESSION sql_mode = ?', [$mode]);
        }
        Status::sync(4);
        $this->assertDatabaseHas('transactional', ['transac_id' => 4, 'current_step_id' => null, 'needs_review' => 1, 'review_reason' => 'step_without_date']);
        $this->assertEquals(1, Status::filterPeriod(Status::base(), 2026, 1)->where('t.transac_id', 4)->count());
        $this->assertNull(Status::base()->where('t.transac_id', 4)->value('current_step.orderlv'));
    }

    public function test_preview_estimate_is_only_created_on_apply_and_requires_owner_evidence(): void
    {
        $p = DB::table('transactional')->where('transac_id', 19)->first();
        [$preview,$step] = Status::derive($p, true);
        $this->assertSame('estimated', $preview['status_source']);
        $this->assertSame($p->contact_start_date, $step['date']);
        $this->assertDatabaseMissing('transactional_step', ['transac_id' => 19]);
        Status::sync(19, (string) Str::uuid());
        $p = DB::table('transactional')->where('transac_id', 19)->first();
        $params = ['fingerprint' => $p->review_fingerprint, 'note' => 'Owner verified purchase record', 'actual_date' => $p->contact_start_date];
        $url = route('project-review.confirm', 19);
        $this->actingAs(User::findOrFail(3))->post($url, $params)->assertNotFound();
        $this->actingAs(User::findOrFail(6))->post($url, $params)->assertRedirect();
        $this->assertDatabaseHas('transactional', ['transac_id' => 19, 'needs_review' => 0, 'status_source' => 'history']);
        $this->assertDatabaseHas('project_status_audits', ['transac_id' => 19, 'action' => 'owner_confirm', 'actor_id' => 6]);
    }

    public function test_unknown_cache_never_creates_estimate_and_timeline_stays_pending_until_owner_confirms(): void
    {
        DB::table('transactional')->where('transac_id', 19)->update(['Step_id' => 0]);
        Status::sync(19, (string) Str::uuid());
        $this->assertDatabaseMissing('transactional_step', ['transac_id' => 19]);
        DB::table('transactional')->where('transac_id', 1)->update(['sales_can_be_close' => '2025-12-01']);
        Status::sync(1);
        $p = DB::table('transactional')->where('transac_id', 1)->first();
        $this->assertSame('closing_before_start', $p->review_reason);
        $this->actingAs(User::findOrFail(3))->get(route('project-review.index'))->assertOk()->assertSee('Fixture Project 01')->assertDontSee('Fixture Project 19');
        $this->post(route('project-review.confirm', 1), ['fingerprint' => $p->review_fingerprint, 'note' => 'Verified source document'])->assertRedirect();
        $this->assertDatabaseHas('transactional', ['transac_id' => 1, 'needs_review' => 0, 'sales_can_be_close' => '2025-12-01']);
        DB::table('transactional')->where('transac_id',1)->update(['sales_can_be_close' => '2025-11-30']);
        Status::sync(1);
        $this->assertDatabaseHas('transactional',['transac_id' => 1, 'needs_review' => 1]);
    }
}
