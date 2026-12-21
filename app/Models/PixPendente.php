<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PixPendente extends Model
{
    protected $fillable = [
        'txid', 'status', 'tipo', 'user_id', 'id_rec', 'valor', 'assinatura_id', 'pending_ids',
        // PIX avulso (21/12/2026)
        'descricao', 'pagador_nome', 'loc_id', 'copia_cola', 'expira_em', 'pago_em',
    ];

    protected $casts = [
        'valor'       => 'decimal:2',
        'pending_ids' => 'array',
        'expira_em'   => 'datetime',
        'pago_em'     => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function assinatura()
    {
        return $this->belongsTo(Assinatura::class);
    }
}
