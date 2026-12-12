<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Payment extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['expires_at' => 'datetime', 'paid_at' => 'datetime', 'amount' => 'integer',
        'zalo_result_code' => 'integer', 'zalo_synced_at' => 'datetime'];

    protected $hidden = ['idempotency_key', 'request_hash', 'sepay_order_id', 'bank_account_number', 'zalo_last_error'];

    /** Trả thời gian trong JSON theo giờ Việt Nam, kèm offset (vd 2026-11-28T09:00:00+07:00). */
    protected function serializeDate(\DateTimeInterface $date): string
    {
        return \Illuminate\Support\Carbon::instance($date)->setTimezone('Asia/Ho_Chi_Minh')->toIso8601String();
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function depositRequest()
    {
        return $this->belongsTo(DepositRequest::class);
    }
}
