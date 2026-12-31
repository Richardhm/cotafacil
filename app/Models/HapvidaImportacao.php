<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Um PDF de tabela Hapvida enviado para importação (ver ImportacaoService).
 */
class HapvidaImportacao extends Model
{
    protected $table = 'hapvida_importacoes';

    protected $guarded = [];

    protected $casts = [
        'opcoes'      => 'array',
        'avisos'      => 'array',
        'gravado_em'  => 'datetime',
        'desfeito_em' => 'datetime',
    ];

    public function itens(): HasMany
    {
        return $this->hasMany(HapvidaImportacaoItem::class, 'importacao_id')->orderBy('pagina')->orderBy('plano_id')->orderBy('tipo_item');
    }

    public function opcao(string $chave, string $padrao = ''): string
    {
        return (string) (($this->opcoes ?? [])[$chave] ?? $padrao);
    }
}
