<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Order extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['sender_details' => 'array', 'recipient_details' => 'array', 'trashed_at' => 'datetime'];

    /** Ẩn khỏi trang admin (thùng rác), không ảnh hưởng app của thân nhân. */
    protected $hidden = ['trashed_at'];

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function prisoner()
    {
        return $this->belongsTo(Prisoner::class);
    }

    public function items()
    {
        return $this->hasMany(OrderItem::class);
    }

    /** Thanh toán mới nhất (mã QR đang dùng). */
    public function payment()
    {
        return $this->hasOne(Payment::class)->latestOfMany();
    }

    public function payments()
    {
        return $this->hasMany(Payment::class);
    }
}
