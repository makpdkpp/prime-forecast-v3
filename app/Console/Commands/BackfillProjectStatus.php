<?php

namespace App\Console\Commands;

use App\Services\ProjectStatusService as Status;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class BackfillProjectStatus extends Command
{
    protected $signature = 'p1:backfill-current-step {--dry-run} {--apply} {--verify} {--rollback=} {--chunk=200}';

    protected $description = 'Preview, apply, verify or roll back project status derivation';

    public function handle(): int
    {
        if (count(array_filter([$this->option('dry-run'), $this->option('apply'), $this->option('verify'), $this->option('rollback')])) > 1) {
            $this->error('Select one mode.');

            return 1;
        }
        if ($run = $this->option('rollback')) {
            return $this->rollbackRun($run);
        }
        $apply = $this->option('apply');
        $run = $apply ? (string) Str::uuid() : null;
        if ($run) {
            $this->line("run=$run");
        }
        $changed = 0;
        $total = 0;
        $chunk = max(1, min(1000, (int) $this->option('chunk')));
        DB::table('transactional')->whereNull('deleted_at')->chunkById($chunk, function ($projects) use ($apply, $run, &$total, &$changed) {
            foreach ($projects as $p) {
                $total++;
                if ($apply) {
                    $changed += DB::transaction(fn () => Status::sync($p->transac_id, $run), 3);
                } else {
                    [$next,$estimated] = Status::derive($p, ! $this->option('verify'));
                    if (Status::snapshot($p) != $next || $estimated) {
                        $changed++;
                        $this->line(json_encode(['id' => $p->transac_id, 'before' => Status::snapshot($p), 'after' => $next, 'estimated_step' => $estimated]));
                    }
                }
            }
        }, 'transac_id');
        $this->info("projects=$total changed=$changed");

        return $this->option('verify') && $changed ? 1 : 0;
    }

    private function rollbackRun(string $run): int
    {
        $records = DB::table('project_status_audits')->where('run_id', $run)->whereNull('reverted_at')->orderByDesc('id')->get();
        if ($records->isEmpty()) {
            $this->error('No unreverted records for run.');

            return 1;
        }
        $conflicts = 0;
        foreach ($records as $audit) {
            $ok = DB::transaction(function () use ($audit) {
                $p = DB::table('transactional')->where('transac_id', $audit->transac_id)->lockForUpdate()->first();
                $later = DB::table('project_status_audits')->where('transac_id', $audit->transac_id)->where('id', '>', $audit->id)->whereNull('reverted_at')->exists();
                $expected = json_decode($audit->after_state, true, 512, JSON_THROW_ON_ERROR);
                if (! $p || $p->deleted_at || $later || Status::snapshot($p) != $expected || Status::derive($p)[0] != $expected) {
                    return false;
                }
                if ($audit->estimated_step_id) {
                    $removed = DB::table('transactional_step')->where('transac_id', $p->transac_id)->where('transacstep_id', $audit->estimated_step_id)->where('is_estimated', 1)->delete();
                    if (! $removed) {
                        return false;
                    }
                }
                DB::table('transactional')->where('transac_id', $p->transac_id)->update(
                    json_decode($audit->before_state, true, 512, JSON_THROW_ON_ERROR) + ['timestamp' => DB::raw('timestamp')]
                );
                DB::table('project_status_audits')->where('id', $audit->id)->update(['reverted_at' => now()]);

                return true;
            }, 3);
            if (! $ok) {
                $conflicts++;
                $this->warn("Changed since backfill: {$audit->transac_id}");
            }
        }
        $this->line('restored='.($records->count() - $conflicts)." conflicts=$conflicts");

        return $conflicts ? 1 : 0;
    }
}
