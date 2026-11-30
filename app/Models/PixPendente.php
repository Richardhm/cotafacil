<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PixPendente extends Model
{
    protected $fillable = ['txid', 'status', 'tipo', 'user_id', 'id_rec', 'valor', 'assinatura_id', 'pending_ids'];

    protected $casts = ['valor' => 'decimal:2', 'pending_ids' => 'array'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function assinatura()
    {
        return $this->belongsTo(Assinatura::class);
    }
}
