<?php

namespace App\Http\Controllers;

use App\Services\ProjectStatusService as Status;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProjectReviewController extends Controller
{
    private function visible(Request $request)
    {
        $user = $request->user();
        abort_unless($user->is_active, 403);
        $query = Status::base()->whereNotNull('t.review_reason');
        switch ((int) $user->role_id) {
            case 1: return $query;
            case 2: return $query->whereIn('t.team_id', DB::table('transactional_team')->where('user_id', $user->user_id)->select('team_id'));
            default: return $query->where('t.user_id', $user->user_id);
        }
    }

    public function index(Request $request)
    {
        $query = $this->visible($request)->leftJoin('user as u', 'u.user_id', '=', 't.user_id')
            ->select('t.transac_id', 't.user_id', 'u.nname', 'u.surename', 't.Product_detail', 't.product_value', 't.fiscalyear', 't.review_reason', 't.review_state', 't.review_fingerprint', 't.status_source', 't.current_step_date')
            ->orderBy('t.user_id')->orderBy('t.transac_id');
        Status::filterPeriod($query, $request->query('year'), $request->query('quarter'));
        if ($request->boolean('timeline')) {
            $query->where('t.needs_review', 1)->whereRaw("t.review_reason LIKE '%before_start%'");
        }
        if ($request->boolean('export')) {
            return response()->streamDownload(function () use ($query) {
                $out = fopen('php://output', 'w');
                fwrite($out, "\xEF\xBB\xBF");
                fputcsv($out, ['รหัสโครงการ', 'โครงการ', 'รหัสเจ้าของ', 'เจ้าของ', 'ปีงบประมาณ', 'มูลค่า (บาท)', 'วันที่สถานะ', 'แหล่งวันที่', 'เหตุผล', 'ผลการตรวจ'], ',', '"', '');
                foreach ($query->cursor() as $p) {
                    $name = trim($p->nname.' '.$p->surename);
                    $project = self::csvText($p->Product_detail);
                    fputcsv($out, [$p->transac_id, $project, $p->user_id, self::csvText($name), $p->fiscalyear, $p->product_value,
                        $p->current_step_date, __('project-review.sources.'.$p->status_source, [], 'th'), self::reasonLabels($p->review_reason),
                        __('project-review.states.'.$p->review_state, [], 'th')], ',', '"', '');
                }
                fclose($out);
            }, 'project-review.csv', ['Content-Type' => 'text/csv; charset=utf-8']);
        }

        return view('project-review', ['projects' => $query->paginate(50)]);
    }

    private static function csvText(string $value): string
    {
        return preg_match('/^(?:[\t\r\n]|\s*[=+\-@＝＋－＠])/u', $value) ? "'".$value : $value;
    }

    public static function reasonLabels(string $reasons): string
    {
        return implode(', ', array_map(fn ($reason) => __('project-review.reasons.'.$reason, [], 'th'), explode(',', $reasons)));
    }

    public function confirm(Request $request, int $id)
    {
        $data = $request->validate(['fingerprint' => 'required|string|size:64', 'note' => 'required|string|max:500', 'actual_date' => 'nullable|date_format:Y-m-d']);
        DB::transaction(function () use ($request, $id, $data) {
            $p = DB::table('transactional')->whereNull('deleted_at')->where('transac_id', $id)->where('user_id', $request->user()->user_id)->lockForUpdate()->firstOrFail();
            $this->authorize('update', (new \App\Models\Transactional)->newFromBuilder((array) $p));
            [$state] = Status::derive($p);
            abort_unless($p->needs_review && hash_equals($state['review_fingerprint'], $data['fingerprint']), 409);
            abort_if(array_intersect(explode(',', (string) $state['review_reason']), ['no_step_history', 'step_without_date', 'unmapped_step']), 422, 'กรุณากรอกสถานะและวันที่จริงในหน้าแก้ไขโครงการ');
            if ($state['status_source'] === 'estimated') {
                abort_unless(($data['actual_date'] ?? null) === $state['current_step_date'], 422, 'กรุณายืนยันวันที่จริง หรือแก้ไขวันที่ในหน้าโครงการ');
                DB::table('transactional_step')->where('transac_id', $id)->where('level_id', $state['current_step_id'])
                    ->where('date', $data['actual_date'])->where('is_estimated', 1)->update(['is_estimated' => 0]);
                [$state] = Status::derive($p);
            }
            $after = ['needs_review' => 0, 'review_state' => $state['review_state'] === 'resolved' ? 'resolved' : 'confirmed', 'review_fingerprint' => $state['review_fingerprint']];
            DB::table('transactional')->where('transac_id', $id)->update(array_merge($state, $after));
            Status::audit($id, 'owner_confirm', Status::snapshot($p), array_merge($state, $after, ['note' => $data['note']]));
        }, 3);

        return back();
    }
}
