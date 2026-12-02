<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Order extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['sender_details' => 'array', 'recipient_details' => 'array', 'trashed_at' => 'datetime',
        // Mốc thời gian của từng trạng thái (null nếu chưa tới bước đó).
        'payment_received_at' => 'datetime', 'preparing_at' => 'datetime',
        'delivered_at' => 'datetime', 'cancelled_at' => 'datetime',
    ];

    /** Ẩn khỏi trang admin (thùng rác), không ảnh hưởng app của thân nhân. */
    protected $hidden = ['trashed_at'];

    /** Trả thời gian trong JSON theo giờ Việt Nam, kèm offset (giống Payment). */
    protected function serializeDate(\DateTimeInterface $date): string
    {
        return \Illuminate\Support\Carbon::instance($date)->setTimezone('Asia/Ho_Chi_Minh')->toIso8601String();
    }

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
