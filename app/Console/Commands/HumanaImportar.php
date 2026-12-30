<?php

namespace App\Console\Commands;

use App\Models\Humana\HumanaFaixaEtaria;
use App\Models\Humana\HumanaPlano;
use App\Models\Humana\HumanaPreco;
use App\Models\Humana\HumanaTabela;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Importa os preços da Humana a partir de um JSON versionado em
 * database/data/humana/ (gerado pela extração dos PDFs oficiais).
 *
 * Idempotente: upsert pela chave natural (plano, acomodação, coparticipação)
 * e (tabela, faixa). Reajuste mensal = novo JSON + rodar de novo.
 * Nunca apaga nada; tabela que sair do PDF fica como está (desativar à mão).
 *
 * Desde 30/12/2026 (HUMANA SÊNIOR TERESINA, PF 49+):
 *  - chave opcional "planos": cria/atualiza linhas de humana_planos pela chave
 *    (contratacao, linha), para o plano novo subir no mesmo comando que os preços;
 *  - a tabela pode apontar o plano por "plano_ref": "pf/SENIOR" (contratacao/linha)
 *    em vez de "plano_id" — o id do plano novo não é conhecido antes do import;
 *  - "faixas_parciais": true libera a tabela a ter só parte das 10 faixas
 *    (o Sênior só tem 49-53, 54-58 e 59+). Sem a flag, continua exigindo 1..10.
 */
class HumanaImportar extends Command
{
    protected $signature = 'humana:importar {arquivo : caminho do JSON (ou nome dentro de database/data/humana)}
                            {--dry-run : valida e mostra o que faria, sem gravar}';

    protected $description = 'Importa/atualiza precos da operadora Humana a partir de um JSON versionado';

    public function handle(): int
    {
        $caminho = $this->argument('arquivo');
        if (!is_file($caminho)) {
            $caminho = database_path('data/humana/' . $caminho);
        }
        if (!is_file($caminho)) {
            $this->error("Arquivo nao encontrado: {$this->argument('arquivo')}");
            return self::FAILURE;
        }

        $dados = json_decode(file_get_contents($caminho), true);
        if (!is_array($dados) || empty($dados['tabelas'])) {
            $this->error('JSON invalido: chave "tabelas" ausente ou vazia.');
            return self::FAILURE;
        }

        // ---- Validações antes de tocar no banco ----
        $erros    = [];
        $faixaIds = HumanaFaixaEtaria::pluck('id')->all();
        $planoIds = HumanaPlano::pluck('id')->all();

        // Planos do JSON (opcional) + planos do banco, indexados por "contratacao/linha"
        $planosJson = $dados['planos'] ?? [];
        $refsValidas = HumanaPlano::all()->map(fn ($p) => "{$p->contratacao}/{$p->linha}")->all();
        foreach ($planosJson as $i => $p) {
            $rotulo = 'plano #' . $i . (isset($p['nome']) ? " ({$p['nome']})" : '');
            foreach (['nome', 'contratacao', 'linha', 'segmentacao', 'ordem'] as $campo) {
                if (!isset($p[$campo])) $erros[] = "$rotulo: falta '$campo'";
            }
            if (isset($p['contratacao']) && !in_array($p['contratacao'], ['pf', 'pme'])) {
                $erros[] = "$rotulo: contratacao deve ser pf ou pme";
            }
            if (isset($p['contratacao'], $p['linha'])) {
                $refsValidas[] = "{$p['contratacao']}/{$p['linha']}";
            }
        }

        foreach ($dados['tabelas'] as $i => $t) {
            $rotulo = $t['fonte'] ?? "tabela #$i";
            foreach (['acomodacao', 'coparticipacao', 'precos'] as $campo) {
                if (!isset($t[$campo])) $erros[] = "$rotulo: falta '$campo'";
            }
            if (!isset($t['plano_id']) && !isset($t['plano_ref'])) {
                $erros[] = "$rotulo: falta 'plano_id' (ou 'plano_ref' contratacao/linha)";
            }
            if (isset($t['plano_id']) && !in_array($t['plano_id'], $planoIds)) {
                $erros[] = "$rotulo: plano_id {$t['plano_id']} nao existe em humana_planos";
            }
            if (isset($t['plano_ref']) && !in_array($t['plano_ref'], $refsValidas)) {
                $erros[] = "$rotulo: plano_ref '{$t['plano_ref']}' nao existe nem no banco nem em 'planos' do JSON";
            }
            $faixas = array_map('intval', array_keys($t['precos'] ?? []));
            sort($faixas);
            if (!empty($t['faixas_parciais'])) {
                if (!$faixas || array_diff($faixas, $faixaIds)) {
                    $erros[] = "$rotulo: faixas parciais devem ser um subconjunto nao vazio de 1..10, achou [" . implode(',', $faixas) . ']';
                }
            } elseif ($faixas !== $faixaIds) {
                $erros[] = "$rotulo: esperava as faixas 1..10, achou [" . implode(',', $faixas) . '] (use "faixas_parciais": true se for intencional)';
            }
            foreach ($t['precos'] ?? [] as $faixa => $v) {
                if (!is_array($v) || count($v) !== 3 || !is_numeric($v[0]) || $v[0] <= 0) {
                    $erros[] = "$rotulo faixa $faixa: valores invalidos";
                }
            }
        }
        if ($erros) {
            foreach ($erros as $e) $this->error($e);
            return self::FAILURE;
        }

        $this->info(sprintf(
            'JSON ok: %d tabelas%s | vigencia %s a %s | fonte: %s',
            count($dados['tabelas']),
            $planosJson ? ' + ' . count($planosJson) . ' plano(s)' : '',
            $dados['vigencia_inicio'] ?? '?',
            $dados['vigencia_fim'] ?? '?',
            basename($caminho)
        ));

        // ---- Gravação (transação; --dry-run dá rollback no final) ----
        $stats = ['planos_novos' => 0, 'planos_atualizados' => 0, 'tabelas_novas' => 0, 'tabelas_atualizadas' => 0, 'precos_novos' => 0, 'precos_atualizados' => 0, 'precos_iguais' => 0];

        DB::beginTransaction();
        try {
            foreach ($planosJson as $p) {
                $plano = HumanaPlano::firstOrNew([
                    'contratacao' => $p['contratacao'],
                    'linha'       => $p['linha'],
                ]);
                $plano->fill([
                    'nome'        => $p['nome'],
                    'obstetricia' => $p['obstetricia'] ?? null,
                    'segmentacao' => $p['segmentacao'],
                    'abrangencia' => $p['abrangencia'] ?? null,
                    'ordem'       => $p['ordem'],
                    'ativo'       => $p['ativo'] ?? true,
                ]);
                $plano->exists ? $stats['planos_atualizados']++ : $stats['planos_novos']++;
                $plano->save();
            }

            // Mapa contratacao/linha -> id (inclui os planos recém-criados)
            $idPorRef = HumanaPlano::all()->mapWithKeys(fn ($p) => ["{$p->contratacao}/{$p->linha}" => $p->id])->all();

            foreach ($dados['tabelas'] as $t) {
                $planoId = $t['plano_id'] ?? $idPorRef[$t['plano_ref']];
                $tabela = HumanaTabela::firstOrNew([
                    'humana_plano_id' => $planoId,
                    'acomodacao'      => $t['acomodacao'],
                    'coparticipacao'  => $t['coparticipacao'],
                ]);
                $tabela->fill([
                    'registro_ans'    => $t['registro_ans'] ?? null,
                    'vigencia_inicio' => $dados['vigencia_inicio'] ?? null,
                    'vigencia_fim'    => $dados['vigencia_fim'] ?? null,
                ]);
                $tabela->exists ? $stats['tabelas_atualizadas']++ : $stats['tabelas_novas']++;
                $tabela->save();

                foreach ($t['precos'] as $faixaId => [$saude, $essencial, $pleno]) {
                    $preco = HumanaPreco::firstOrNew([
                        'humana_tabela_id'       => $tabela->id,
                        'humana_faixa_etaria_id' => (int) $faixaId,
                    ]);
                    $preco->fill([
                        'valor_saude'           => $saude,
                        'valor_combo_essencial' => $essencial,
                        'valor_combo_pleno'     => $pleno,
                    ]);
                    if (!$preco->exists) {
                        $stats['precos_novos']++;
                    } elseif ($preco->isDirty()) {
                        $stats['precos_atualizados']++;
                    } else {
                        $stats['precos_iguais']++;
                    }
                    $preco->save();
                }
            }

            if ($this->option('dry-run')) {
                DB::rollBack();
                $this->warn('DRY-RUN: nada gravado (rollback).');
            } else {
                DB::commit();
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->error('Falhou, rollback executado: ' . $e->getMessage());
            return self::FAILURE;
        }

        // Colunas de plano só aparecem quando o JSON traz planos (gabaritos antigos continuam com 5 colunas)
        if (!$planosJson) {
            unset($stats['planos_novos'], $stats['planos_atualizados']);
        }
        $this->table(array_keys($stats), [array_values($stats)]);
        $this->info(sprintf(
            'Totais no banco%s: %d planos, %d tabelas, %d precos.',
            $this->option('dry-run') ? ' (sem as mudancas do dry-run)' : '',
            HumanaPlano::count(),
            HumanaTabela::count(),
            HumanaPreco::count()
        ));

        return self::SUCCESS;
    }
}
