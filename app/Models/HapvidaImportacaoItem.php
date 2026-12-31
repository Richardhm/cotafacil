<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Uma cidade × plano lida de uma página do PDF Hapvida.
 *
 * tipo_item = 'tabelas': dados_novos = lista de registros
 *   [acomodacao_id, faixa_etaria_id, coparticipacao, odonto, valor]
 *   dados_atuais = mesma lista com o valor atual do banco (null = não existe).
 * tipo_item = 'pdf': dados_novos = grade de coparticipação por procedimento
 *   ['campos' => [procedimento => ['parcial' => float|null, 'total' => float|null]], 'adesao' => float|null]
 *   dados_atuais = linha atual da tabela pdf (ou null).
 * dados_anteriores = o que estava no banco na hora da gravação (para desfazer).
 */
class HapvidaImportacaoItem extends Model
{
    protected $table = 'hapvida_importacao_itens';

    protected $guarded = [];

    protected $casts = [
        'dados_novos'      => 'array',
        'dados_atuais'     => 'array',
        'dados_anteriores' => 'array',
        'pendencias'       => 'array',
        'alertas'          => 'array',
        'obs'              => 'array',
        'ambulatorial'     => 'boolean',
        'promo'            => 'decimal:2',
        'fator'            => 'decimal:4',
        'gravado_em'       => 'datetime',
        'desfeito_em'      => 'datetime',
    ];

    public function importacao(): BelongsTo
    {
        return $this->belongsTo(HapvidaImportacao::class, 'importacao_id');
    }

    public function cidade(): BelongsTo
    {
        return $this->belongsTo(TabelaOrigens::class, 'tabela_origens_id');
    }

    public function plano(): BelongsTo
    {
        return $this->belongsTo(Plano::class, 'plano_id');
    }

    public function podeGravar(): bool
    {
        return in_array($this->status, ['pronto', 'pendente'], true)
            && $this->tabela_origens_id !== null
            && $this->plano_id !== null
            && !empty($this->dados_novos);
    }
}
