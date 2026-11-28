@extends('twill::layouts.free')
@push('extra_css')
<link rel="stylesheet" href="{{ asset('css/commerce.css') }}?v=6">
@endpush
@section('customPageContent')
@php
    $orderStatuses = ['AWAITING_PAYMENT'=>'Chờ thanh toán','PAID'=>'Đã nhận tiền','PAYMENT_RECEIVED'=>'Đã nhận tiền','PREPARING'=>'Đang chuẩn bị hàng','DELIVERED'=>'Đã giao hàng','CANCELLED'=>'Đã hủy'];
    $depositStatuses = ['AWAITING_PAYMENT'=>'Chờ thanh toán','CREDITED'=>'Đã nhận tiền','PAYMENT_RECEIVED'=>'Đã nhận tiền','PREPARING'=>'Đang chuẩn bị tiền','COMPLETED'=>'Đã gửi tiền thành công','CANCELLED'=>'Đã hủy'];
    $vnd = fn ($n) => number_format((int) $n, 0, ',', '.');
    $time = fn ($d) => $d?->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i');
    $range = trim(($from ? 'từ '.\Illuminate\Support\Carbon::parse($from)->format('d/m/Y') : '').' '.($to ? 'đến '.\Illuminate\Support\Carbon::parse($to)->format('d/m/Y') : ''));
@endphp
<div class="commerce-page">
<span class="commerce-eyebrow">QUẢN LÝ GIAO DỊCH</span>
<h1>Tra cứu đơn hàng / tiền lưu ký</h1><p class="commerce-subtitle">Tìm theo tên, số giam và/hoặc khoảng ngày tạo (giờ Việt Nam). Có thể chỉ chọn ngày.</p>
<nav class="commerce-tabs" aria-label="Quản lý đơn hàng và lưu ký">
@foreach($sections as $key=>$label)
<a href="{{ route('admin.commerce.index', ['section'=>$key]) }}" @if($key === 'lookup') aria-current="page" @endif>{{ $label }}</a>
@endforeach
</nav>
@foreach($errors->all() as $error)<p class="commerce-alert" role="alert">{{ $error }}</p>@endforeach

<div class="commerce-panel"><form class="commerce-form" method="GET" action="{{ route('admin.commerce.index') }}">
<input type="hidden" name="section" value="lookup">
<label>Tên hoặc số giam <input name="q" value="{{ $keyword }}" maxlength="100" placeholder="Bỏ trống để xem tất cả"></label>
<label>Từ ngày <input name="from" type="date" value="{{ $from }}"></label>
<label>Đến ngày <input name="to" type="date" value="{{ $to }}"></label>
<button type="submit">Tra cứu</button>
@if($searched)<a class="commerce-reset" href="{{ route('admin.commerce.index',['section'=>'lookup']) }}">Xóa lọc</a>@endif
</form></div>

@if(! $searched)
<p class="commerce-note">Nhập tên / số giam hoặc chọn khoảng ngày để tra cứu.</p>
@else
<div class="commerce-lookup-card">
<h3>Tổng hợp{{ $keyword !== '' ? ' cho “'.$keyword.'”' : '' }}{{ $range ? ' · '.$range : '' }}</h3>
<div class="commerce-lookup-stats">
<div>Lưu ký đã nhận tiền<strong>{{ $vnd($totals['deposit_received']) }} đ</strong>{{ $totals['deposit_received_count'] }} yêu cầu</div>
<div>Lưu ký đã gửi xong<strong>{{ $vnd($totals['deposit_completed']) }} đ</strong></div>
<div>Lưu ký đang xử lý<strong>{{ $totals['deposit_processing'] }} yêu cầu</strong></div>
<div>Đơn hàng đã thanh toán<strong>{{ $vnd($totals['order_paid']) }} đ</strong>{{ $totals['order_paid_count'] }} đơn</div>
<div>Đơn đã giao<strong>{{ $totals['order_delivered_count'] }} đơn</strong></div>
</div>
<p class="commerce-note">{{ number_format($prisoners->total(), 0, ',', '.') }} phạm nhân phù hợp.</p>
</div>

@if($prisoners->isEmpty())
<p class="commerce-empty">Không có phạm nhân / giao dịch nào phù hợp.</p>
@endif

@foreach($prisoners as $prisoner)
@php
    $pDeposits = $deposits->get($prisoner->id, collect());
    $pOrders = $orders->get($prisoner->id, collect());
    $receivedDeposits = $pDeposits->whereIn('status', $received);
    $receivedOrders = $pOrders->whereIn('status', $received);
@endphp
<section class="commerce-lookup-card">
<h3>{{ $prisoner->title ?: 'Phạm nhân #'.$prisoner->id }}</h3>
<p>Số giam: <strong>{{ $prisoner->prisoner_code ?? '—' }}</strong> · Mã hệ thống #{{ $prisoner->id }}@if($prisoner->prisoner_birthday) · sinh {{ $prisoner->prisoner_birthday }}@endif</p>
<div class="commerce-lookup-stats">
<div>Lưu ký đã nhận tiền<strong>{{ $vnd($receivedDeposits->sum('amount')) }} đ</strong></div>
<div>Lưu ký đã gửi xong<strong>{{ $vnd($pDeposits->where('status', 'COMPLETED')->sum('amount')) }} đ</strong></div>
<div>Lưu ký đang xử lý<strong>{{ $pDeposits->whereIn('status', ['PAYMENT_RECEIVED','CREDITED','PREPARING'])->count() }} yêu cầu</strong></div>
<div>Đơn hàng đã thanh toán<strong>{{ $receivedOrders->count() }} đơn · {{ $vnd($receivedOrders->sum('total')) }} đ</strong></div>
<div>Đơn đã giao<strong>{{ $pOrders->where('status', 'DELIVERED')->count() }} đơn</strong></div>
</div>

<h4>Tiền lưu ký ({{ $pDeposits->count() }})</h4>
@if($pDeposits->isEmpty())<p class="commerce-empty">Không có yêu cầu lưu ký{{ $range ? ' trong khoảng này' : '' }}.</p>@else
<div class="commerce-table"><table>
<thead><tr><th>Mã</th><th>Thời gian</th><th>Người gửi</th><th>Số tiền (VNĐ)</th><th>Trạng thái</th></tr></thead>
<tbody>@foreach($pDeposits as $d)
<tr><td>#{{ $d->id }}</td><td class="commerce-date">Tạo: {{ $time($d->created_at) }}@if($d->payment?->paid_at)<br>Nhận tiền: {{ $time($d->payment->paid_at) }}@endif</td>
<td>{{ $d->sender_details['name'] ?? 'Thân nhân #'.$d->customer_id }}@if(!empty($d->sender_details['phone'])) · {{ $d->sender_details['phone'] }}@endif
<br>Mã CK: {{ $d->payment?->code ?? '—' }}@if($ledger->has($d->id)) · Giao dịch #{{ $ledger[$d->id]->bank_transaction_id }}@endif</td>
<td class="commerce-amount">{{ $vnd($d->amount) }}</td>
<td><span class="commerce-status commerce-status--{{ strtolower($d->status) }}">{{ $depositStatuses[$d->status] ?? $d->status }}</span>@if($d->trashed_at)<br><small>Trong thùng rác</small>@endif</td></tr>
@endforeach</tbody></table></div>
@endif

<h4>Đơn hàng ({{ $pOrders->count() }})</h4>
@if($pOrders->isEmpty())<p class="commerce-empty">Không có đơn hàng{{ $range ? ' trong khoảng này' : '' }}.</p>@else
<div class="commerce-table"><table>
<thead><tr><th>Mã</th><th>Thời gian</th><th>Mặt hàng</th><th>Tổng (VNĐ)</th><th>Trạng thái</th></tr></thead>
<tbody>@foreach($pOrders as $o)
<tr><td>#{{ $o->id }}</td><td class="commerce-date">Tạo: {{ $time($o->created_at) }}@if($o->payment?->paid_at)<br>Nhận tiền: {{ $time($o->payment->paid_at) }}@endif</td>
<td>@foreach($o->items as $item){{ $item->name }} × {{ $item->quantity }}@if(!$loop->last), @endif @endforeach
<br>Người gửi: {{ $o->sender_details['name'] ?? 'Thân nhân #'.$o->customer_id }}</td>
<td class="commerce-amount">{{ $vnd($o->total) }}</td>
<td><span class="commerce-status commerce-status--{{ strtolower($o->status) }}">{{ $orderStatuses[$o->status] ?? $o->status }}</span>@if($o->trashed_at)<br><small>Trong thùng rác</small>@endif</td></tr>
@endforeach</tbody></table></div>
@endif
</section>
@endforeach

<div class="commerce-pagination"><span>Trang {{ $prisoners->currentPage() }} / {{ $prisoners->lastPage() }}</span>@if($prisoners->previousPageUrl())<a href="{{ $prisoners->previousPageUrl() }}">← Trang trước</a>@endif @if($prisoners->nextPageUrl())<a href="{{ $prisoners->nextPageUrl() }}">Trang sau →</a>@endif</div>
@endif
</div>
@endsection
