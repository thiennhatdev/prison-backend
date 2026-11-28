@extends('twill::layouts.free')
@push('extra_css')
<link rel="stylesheet" href="{{ asset('css/commerce.css') }}?v=5">
@endpush
@section('customPageContent')
@php
    $sections = ['orders'=>'Đơn hàng','deposits'=>'Tiền lưu ký','transactions'=>'Giao dịch ngân hàng','ledger'=>'Sổ lưu ký','categories'=>'Danh mục mặt hàng','products'=>'Mặt hàng','lookup'=>'Tra cứu phạm nhân','trash'=>'Thùng rác'];
    $orderStatuses = ['AWAITING_PAYMENT'=>'Chờ thanh toán','PAID'=>'Đã nhận tiền','PAYMENT_RECEIVED'=>'Đã nhận tiền','PREPARING'=>'Đang chuẩn bị hàng','DELIVERED'=>'Đã giao hàng','CANCELLED'=>'Đã hủy'];
    $depositStatuses = ['AWAITING_PAYMENT'=>'Chờ thanh toán','CREDITED'=>'Đã nhận tiền','PAYMENT_RECEIVED'=>'Đã nhận tiền','PREPARING'=>'Đang chuẩn bị tiền','COMPLETED'=>'Đã gửi tiền thành công','CANCELLED'=>'Đã hủy'];
    $receivedStatuses = ['PAID','CREDITED','PAYMENT_RECEIVED','PREPARING','DELIVERED','COMPLETED'];
    $vnd = fn ($n) => number_format((int) $n, 0, ',', '.');
    $time = fn ($d) => $d?->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i');
@endphp
<div class="commerce-page">
<span class="commerce-eyebrow">QUẢN LÝ GIAO DỊCH</span>
<h1>Tra cứu phạm nhân</h1><p class="commerce-subtitle">Nhập tên hoặc số giam để xem tiền lưu ký và đơn hàng của phạm nhân.</p>
<nav class="commerce-tabs" aria-label="Quản lý đơn hàng và lưu ký">
@foreach($sections as $key=>$label)
<a href="{{ route('admin.commerce.index', ['section'=>$key]) }}" @if($key === 'lookup') aria-current="page" @endif>{{ $label }}</a>
@endforeach
</nav>

<div class="commerce-panel"><form class="commerce-form" method="GET" action="{{ route('admin.commerce.index') }}">
<input type="hidden" name="section" value="lookup">
<label>Tên hoặc số giam <input name="q" value="{{ $keyword }}" minlength="2" maxlength="100" required placeholder="Nguyễn Văn A hoặc số giam"></label>
<button type="submit">Tra cứu</button>
@if($keyword !== '')<a class="commerce-reset" href="{{ route('admin.commerce.index',['section'=>'lookup']) }}">Xóa</a>@endif
</form></div>

@if($keyword !== '' && mb_strlen($keyword) < 2)
<p class="commerce-alert" role="alert">Nhập ít nhất 2 ký tự.</p>
@elseif($keyword !== '' && $prisoners->isEmpty())
<p class="commerce-empty">Không tìm thấy phạm nhân nào khớp “{{ $keyword }}”.</p>
@endif
@if($prisoners->count() === 20)<p class="commerce-note">Chỉ hiện 20 kết quả đầu, hãy nhập cụ thể hơn.</p>@endif

@foreach($prisoners as $prisoner)
@php
    $pDeposits = $deposits->get($prisoner->id, collect());
    $pOrders = $orders->get($prisoner->id, collect());
    $receivedDeposits = $pDeposits->whereIn('status', $receivedStatuses);
    $receivedOrders = $pOrders->whereIn('status', $receivedStatuses);
@endphp
<section class="commerce-lookup-card">
<h3>{{ $prisoner->title ?: 'Phạm nhân #'.$prisoner->id }}</h3>
<p>Số giam: <strong>{{ $prisoner->prisoner_code ?? '—' }}</strong> · Mã hệ thống #{{ $prisoner->id }}@if($prisoner->prisoner_birthday) · sinh {{ $prisoner->prisoner_birthday }}@endif</p>
<div class="commerce-lookup-stats">
<div>Đã nhận lưu ký (sổ)<strong>{{ $vnd($ledgerTotals->get($prisoner->id, 0)) }} đ</strong></div>
<div>Lưu ký đã gửi xong<strong>{{ $vnd($pDeposits->where('status', 'COMPLETED')->sum('amount')) }} đ</strong></div>
<div>Lưu ký đang xử lý<strong>{{ $receivedDeposits->whereIn('status', ['PAYMENT_RECEIVED','CREDITED','PREPARING'])->count() }} yêu cầu</strong></div>
<div>Đơn hàng đã thanh toán<strong>{{ $receivedOrders->count() }} đơn · {{ $vnd($receivedOrders->sum('total')) }} đ</strong></div>
<div>Đơn đã giao<strong>{{ $pOrders->where('status', 'DELIVERED')->count() }} đơn</strong></div>
</div>

<h4>Tiền lưu ký ({{ $pDeposits->count() }})</h4>
@if($pDeposits->isEmpty())<p class="commerce-empty">Chưa có yêu cầu lưu ký.</p>@else
<div class="commerce-table"><table>
<thead><tr><th>Mã</th><th>Thời gian</th><th>Người gửi</th><th>Số tiền (VNĐ)</th><th>Trạng thái</th></tr></thead>
<tbody>@foreach($pDeposits as $d)
<tr><td>#{{ $d->id }}</td><td class="commerce-date">{{ $time($d->created_at) }}@if($d->payment?->paid_at)<br>Nhận tiền: {{ $time($d->payment->paid_at) }}@endif</td>
<td>{{ $d->sender_details['name'] ?? 'Thân nhân #'.$d->customer_id }}@if(!empty($d->sender_details['phone'])) · {{ $d->sender_details['phone'] }}@endif<br>Mã CK: {{ $d->payment?->code ?? '—' }}</td>
<td class="commerce-amount">{{ $vnd($d->amount) }}</td>
<td><span class="commerce-status commerce-status--{{ strtolower($d->status) }}">{{ $depositStatuses[$d->status] ?? $d->status }}</span></td></tr>
@endforeach</tbody></table></div>
@endif

<h4>Đơn hàng ({{ $pOrders->count() }})</h4>
@if($pOrders->isEmpty())<p class="commerce-empty">Chưa có đơn hàng.</p>@else
<div class="commerce-table"><table>
<thead><tr><th>Mã</th><th>Thời gian</th><th>Mặt hàng</th><th>Tổng (VNĐ)</th><th>Trạng thái</th></tr></thead>
<tbody>@foreach($pOrders as $o)
<tr><td>#{{ $o->id }}</td><td class="commerce-date">{{ $time($o->created_at) }}@if($o->payment?->paid_at)<br>Nhận tiền: {{ $time($o->payment->paid_at) }}@endif</td>
<td>@foreach($o->items as $item){{ $item->name }} × {{ $item->quantity }}@if(!$loop->last), @endif @endforeach
<br>Người gửi: {{ $o->sender_details['name'] ?? 'Thân nhân #'.$o->customer_id }}</td>
<td class="commerce-amount">{{ $vnd($o->total) }}</td>
<td><span class="commerce-status commerce-status--{{ strtolower($o->status) }}">{{ $orderStatuses[$o->status] ?? $o->status }}</span></td></tr>
@endforeach</tbody></table></div>
@endif
</section>
@endforeach
</div>
@endsection
