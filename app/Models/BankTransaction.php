<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BankTransaction extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['payload' => 'array', 'reconciled_at' => 'datetime', 'trashed_at' => 'datetime'];

    public function payment()
    {
        return $this->belongsTo(Payment::class);
    }
}
