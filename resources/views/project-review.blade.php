@extends('adminlte::page')
@section('title','ตรวจสอบข้อมูลโครงการ')
@section('content')
<h1>ตรวจสอบข้อมูลโครงการ</h1>
@if(request()->boolean('timeline') || request()->filled('year'))
<a href="{{ route('project-review.index') }}">ดูคิวตรวจสอบทั้งหมด</a>
@endif
<a href="{{ route('project-review.index',request()->only(['year','quarter','timeline']) + ['export'=>1]) }}">ดาวน์โหลดรายการ CSV</a>
<table class="table"><thead><tr><th>โครงการ</th><th>เจ้าของ</th><th>ปี</th><th>มูลค่า (บาท)</th><th>เหตุผล</th><th>สถานะการตรวจ</th></tr></thead><tbody>
@forelse($projects as $p)
<tr><td>{{ $p->Product_detail }}</td><td>{{ $p->nname ?? $p->user_id }}</td><td>{{ $p->fiscalyear }}</td><td>{{ number_format($p->product_value,2) }}</td>
<td>{{ \App\Http\Controllers\ProjectReviewController::reasonLabels($p->review_reason) }}</td>
<td>{{ __('project-review.states.'.$p->review_state, [], 'th') }}
@if($p->review_state === 'pending' && $p->user_id == auth()->id())
<a href="{{ route('user.sales.edit',$p->transac_id) }}">แก้ไขข้อมูลตามหลักฐาน</a>
@if(!array_intersect(explode(',',$p->review_reason),['no_step_history','step_without_date','unmapped_step']))
<form method="POST" action="{{ route('project-review.confirm',$p->transac_id) }}">@csrf
@if(str_contains($p->review_reason,'estimated'))<label>วันที่จริงตามหลักฐาน <input type="date" name="actual_date" required></label>@endif
<input type="hidden" name="fingerprint" value="{{ $p->review_fingerprint }}"><input name="note" required maxlength="500" aria-label="หลักฐานการยืนยัน"><button>ยืนยันวันที่เดิม</button></form>
@endif
@endif</td></tr>
@empty<tr><td colspan="6">ไม่มีรายการที่ต้องตรวจ</td></tr>@endforelse
</tbody></table>{{ $projects->withQueryString()->links() }}
@stop
