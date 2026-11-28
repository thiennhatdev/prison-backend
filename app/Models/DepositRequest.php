<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DepositRequest extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['sender_details' => 'array', 'recipient_details' => 'array', 'trashed_at' => 'datetime'];

    /** Ẩn khỏi trang admin (thùng rác), không ảnh hưởng app của thân nhân. */
    protected $hidden = ['trashed_at'];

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
