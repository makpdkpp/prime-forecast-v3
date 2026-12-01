<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;

class ProjectStatusService
{
    public const FIELDS = ['Step_id', 'current_step_id', 'current_step_order', 'current_step_date', 'status_source', 'needs_review', 'review_reason', 'review_state', 'review_fingerprint'];

    public static function base(): Builder
    {
        $ranked = DB::table('transactional_step as h')
            ->join('step as s', 's.level_id', '=', 'h.level_id')
            ->whereRaw('YEAR(h.date) > 0')
            ->selectRaw('h.*, ROW_NUMBER() OVER (PARTITION BY h.transac_id ORDER BY s.orderlv DESC, h.date DESC, h.transacstep_id DESC) AS position_in_project');

        return DB::table('transactional as t')->whereNull('t.deleted_at')
            ->leftJoinSub($ranked, 'latest_step', function ($join) {
                $join->on('latest_step.transac_id', '=', 't.transac_id')->where('latest_step.position_in_project', 1);
            })
            ->leftJoin('step as current_step', 'current_step.level_id', '=', 'latest_step.level_id');
    }

    public static function dateSql(): string
    {
        return 'COALESCE(latest_step.date, CASE WHEN YEAR(t.contact_start_date) = t.fiscalyear THEN t.contact_start_date END)';
    }

    public static function filterPeriod(Builder $query, $year, $quarter): Builder
    {
        if (! $year || $year === 'all') {
            return $query;
        }
        $query->where('t.fiscalyear', (int) $year);
        $date = self::dateSql();
        if ((string) $quarter === '5') {
            return $query->whereRaw("YEAR($date) < t.fiscalyear");
        }
        if ((string) $quarter === '6') {
            return $query->whereRaw("($date IS NULL OR YEAR($date) > t.fiscalyear)");
        }
        if (in_array((string) $quarter, ['1', '2', '3', '4'], true)) {
            $query->whereRaw("YEAR($date) = t.fiscalyear AND QUARTER($date) = ?", [(int) $quarter]);
        }

        return $query;
    }

    public static function snapshot(object $project): array
    {
        return array_intersect_key((array) $project, array_flip(self::FIELDS));
    }

    private static function validDate(?string $date): bool
    {
        return $date !== null && $date > '0000-00-00';
    }

    public static function derive(object $project, bool $backfill = false): array
    {
        $rows = DB::table('transactional_step as h')->leftJoin('step as s', 's.level_id', '=', 'h.level_id')
            ->where('h.transac_id', $project->transac_id)->orderByDesc('s.orderlv')->orderByDesc('h.date')
            ->orderByDesc('h.transacstep_id')->get(['h.transacstep_id', 'h.level_id', 'h.date', 'h.is_estimated', 's.orderlv']);
        $winner = $rows->first(fn ($row) => $row->orderlv !== null && self::validDate($row->date));
        $estimate = null;
        $reasons = [];
        if (! $winner && $rows->isEmpty() && $backfill && ! $project->status_source && $project->Step_id > 0 && self::validDate($project->contact_start_date)) {
            $legacy = DB::table('step')->where('level_id', $project->Step_id)->first();
            if ($legacy) {
                $estimate = ['transac_id' => $project->transac_id, 'level_id' => $legacy->level_id, 'date' => $project->contact_start_date, 'is_estimated' => 1];
                $winner = (object) ($estimate + ['orderlv' => $legacy->orderlv]);
            }
        }
        if (! $winner && $rows->isEmpty()) {
            $reasons[] = 'no_step_history';
        }
        if ($winner && $winner->is_estimated) {
            $reasons[] = 'estimated';
        }
        foreach ($rows as $row) {
            if (! self::validDate($row->date)) {
                $reasons[] = 'step_without_date';
            } elseif ($row->date < $project->contact_start_date) {
                $reasons[] = 'step_before_start';
            }
            if ($row->orderlv === null) {
                $reasons[] = 'unmapped_step';
            }
        }
        foreach (['date_of_closing_of_sale' => 'bidding_before_start', 'sales_can_be_close' => 'closing_before_start'] as $field => $reason) {
            if (self::validDate($project->$field) && $project->contact_start_date > $project->$field) {
                $reasons[] = $reason;
            }
        }
        $reasons = array_values(array_unique($reasons));
        $fingerprint = hash('sha256', json_encode([$project->user_id, $project->contact_start_date, $project->date_of_closing_of_sale, $project->sales_can_be_close,
            $rows->map(fn ($r) => [$r->level_id, $r->date, $r->is_estimated])->all()]));
        $confirmed = $reasons && $project->review_state === 'confirmed' && $project->review_fingerprint === $fingerprint;
        $state = [
            'Step_id' => $winner->level_id ?? 0, 'current_step_id' => $winner->level_id ?? null, 'current_step_order' => $winner->orderlv ?? null,
            'current_step_date' => $winner->date ?? null, 'status_source' => $winner ? ($winner->is_estimated ? 'estimated' : 'history') : 'unknown',
            'needs_review' => (int) ($reasons && ! $confirmed), 'review_reason' => $reasons ? implode(',', $reasons) : null,
            'review_state' => $confirmed ? 'confirmed' : ($reasons ? 'pending' : 'clear'), 'review_fingerprint' => $fingerprint,
        ];
        if (! $reasons && $project->review_reason) {
            $state['review_reason'] = $project->review_reason;
            $state['review_state'] = 'resolved';
        }

        return [$state, $estimate];
    }

    public static function sync(int $id, ?string $run = null): bool
    {
        if (! DB::transactionLevel()) {
            throw new LogicException('Project status sync requires the project write transaction.');
        }
        $p = DB::table('transactional')->where('transac_id', $id)->lockForUpdate()->firstOrFail();
        // A form save may replace all history rows. Preserve the origin of an
        // unchanged estimated milestone until the owner confirms its date.
        if ($p->status_source === 'estimated' && $p->current_step_id && $p->current_step_date) {
            DB::table('transactional_step')->where('transac_id', $id)->where('level_id', $p->current_step_id)
                ->where('date', $p->current_step_date)->update(['is_estimated' => 1]);
        }
        [$state,$estimate] = self::derive($p, $run !== null);
        $step = null;
        if ($estimate) {
            $step = DB::table('transactional_step')->insertGetId($estimate, 'transacstep_id');
            [$state] = self::derive($p);
        }
        $before = self::snapshot($p);
        if ($before == $state && ! $step) {
            return false;
        }
        DB::table('transactional')->where('transac_id', $id)->update($state + ['timestamp' => DB::raw('timestamp')]);
        self::audit($id, $run ? 'backfill' : 'sync', $before, $state, $run, $step);

        return true;
    }

    public static function audit(int $id, string $action, array $before, array $after, ?string $run = null, ?int $step = null): void
    {
        DB::table('project_status_audits')->insert(['transac_id' => $id, 'run_id' => $run, 'action' => $action, 'actor_id' => auth()->id(),
            'before_state' => json_encode($before, JSON_THROW_ON_ERROR), 'after_state' => json_encode($after,JSON_THROW_ON_ERROR), 'estimated_step_id' => $step]);
    }
}
