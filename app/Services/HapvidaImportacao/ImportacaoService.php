<?php

namespace App\Services\HapvidaImportacao;

use App\Models\HapvidaImportacao;
use App\Models\HapvidaImportacaoItem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Orquestra a importação das tabelas Hapvida:
 *   1. processarArquivo(): guarda o PDF, extrai o texto, lê as páginas (PaginaParser),
 *      identifica a cidade, compara com o banco e grava os itens de staging.
 *   2. gravar(): aplica os itens escolhidos em `tabelas`/`pdf`, numa transação por
 *      cidade, guardando os valores anteriores.
 *   3. desfazer(): devolve os valores anteriores.
 *   4. sqlProducao()/sqlReversao(): SQL para o Richard rodar no phpMyAdmin da produção.
 *
 * Regras: nada é estimado (pendência em vez de valor), importar o mesmo arquivo duas
 * vezes não duplica (UPDATE pela chave, INSERT só quando a chave não existe).
 */
final class ImportacaoService
{
    public const ADMINISTRADORA_HAPVIDA = 4;

    public const CHAVE = ['tabela_origens_id', 'plano_id', 'acomodacao_id', 'faixa_etaria_id', 'coparticipacao', 'odonto'];

    public const CAMPOS_PDF = ['consultas_eletivas', 'consultas_de_urgencia', 'exames_simples', 'exames_complexos', 'terapias_especiais', 'demais_terapias'];

    /** Planos cuja grade de copart é a do bloco NOSSO MÉDICO. */
    private const PLANOS_NOSSO_MEDICO = [23, 24];

    public function __construct(
        private readonly PaginaParser $parser = new PaginaParser(),
        private readonly PdfTexto $pdfTexto = new PdfTexto(),
    ) {}

    // ------------------------------------------------------------------
    // 1. Análise
    // ------------------------------------------------------------------

    public function processarArquivo(UploadedFile $arquivo, ?int $userId): HapvidaImportacao
    {
        $hash = hash_file('sha256', $arquivo->getRealPath());
        $pasta = storage_path('app/private/hapvida-importacao');
        if (!is_dir($pasta)) {
            mkdir($pasta, 0775, true);
        }
        $destino = $pasta . DIRECTORY_SEPARATOR . $hash . '.pdf';
        if (!is_file($destino)) {
            copy($arquivo->getRealPath(), $destino);
        }

        $paginas = $this->pdfTexto->paginas($destino);

        return $this->processarTexto($paginas, $arquivo->getClientOriginalName(), $hash, $userId, $destino);
    }

    /**
     * Mesmo fluxo a partir do texto já extraído (usado nos testes e pelo comando de linha).
     *
     * @param string[] $paginas
     */
    public function processarTexto(array $paginas, string $nomeArquivo, string $hash, ?int $userId, ?string $caminho = null): HapvidaImportacao
    {
        $avisos = [];
        $anterior = HapvidaImportacao::where('arquivo_hash', $hash)->whereIn('status', ['gravado', 'parcial'])->latest('id')->first();
        if ($anterior) {
            $avisos[] = sprintf('Este mesmo arquivo já foi gravado na importação #%d em %s. Gravar de novo não duplica nada (atualiza pela chave).', $anterior->id, $anterior->gravado_em?->format('d/m/Y H:i'));
        }

        $cidades = $this->mapaCidades();
        $tipos = [];
        $lidas = [];
        foreach ($paginas as $i => $texto) {
            $pag = $this->parser->parse($texto, $i + 1);
            if (!$pag['tem_precos']) {
                continue;
            }
            $tipos[] = $pag['tipo'];
            $lidas[] = $pag;
        }
        $tipos = array_values(array_unique(array_filter($tipos)));

        // VALOR PROMO / VALOR do odonto que falte numa página (Ambulatorial de Uberaba) pode vir de outra página da mesma cidade
        $odontoPorCidade = [];
        foreach ($lidas as $pag) {
            $k = $pag['cidade'] . '|' . $pag['uf'];
            if ($pag['promo'] !== null || $pag['valor_odonto'] !== null) {
                $odontoPorCidade[$k] = ['promo' => $pag['promo'], 'valor' => $pag['valor_odonto']];
            }
        }
        // ...ou de outro PDF da mesma cidade já analisado neste sistema (Individual enviado antes do Ambulatorial)
        foreach ($lidas as $pag) {
            $k = $pag['cidade'] . '|' . $pag['uf'];
            if ($pag['cidade'] === null || isset($odontoPorCidade[$k])) {
                continue;
            }
            // preferência: página do Individual (mesmo regime PF do Ambulatorial), depois qualquer outra
            $outro = HapvidaImportacaoItem::where('cidade_pdf', $pag['cidade'])->where('uf_pdf', $pag['uf'])
                ->where('tipo_item', 'tabelas')->where('ambulatorial', 0)
                ->where(fn ($q) => $q->whereNotNull('promo')->orWhereNotNull('valor_odonto'))
                ->orderByRaw('CASE WHEN plano_id IN (1, 23) THEN 0 ELSE 1 END')->orderByDesc('id')->first();
            if ($outro) {
                $odontoPorCidade[$k] = [
                    'promo'  => $outro->promo !== null ? (float) $outro->promo : null,
                    'valor'  => $outro->valor_odonto !== null ? (float) $outro->valor_odonto : null,
                    'origem' => $outro->importacao_id,
                ];
            }
        }

        $importacao = HapvidaImportacao::create([
            'user_id'         => $userId,
            'arquivo_nome'    => $nomeArquivo,
            'arquivo_hash'    => $hash,
            'arquivo_caminho' => $caminho,
            'tipo'            => count($tipos) === 1 ? $tipos[0] : ($tipos ? 'misto' : null),
            'paginas'         => count($paginas),
            'status'          => 'analisado',
            'opcoes'          => ['formato_valor' => 'sem_rs', 'formato_isento' => 'auto'],
            'avisos'          => $avisos,
        ]);

        foreach ($lidas as $pag) {
            foreach ($pag['avisos'] as $a) {
                $avisos[] = sprintf('Página %d (%s): %s', $pag['pagina'], $pag['cidade'] ?? '?', $a);
            }
            $cidadeId = $this->resolverCidade($pag['cidade'], $pag['uf'], $cidades);
            foreach ($this->montarItens($pag, $cidadeId, $odontoPorCidade) as $dados) {
                $importacao->itens()->create($dados);
            }
        }
        $importacao->update(['avisos' => $avisos]);

        return $importacao->fresh();
    }

    /** @return array<string,int> "NOME|UF" => id */
    private function mapaCidades(): array
    {
        $mapa = [];
        foreach (DB::table('tabela_origens')->select('id', 'nome', 'uf')->get() as $c) {
            $mapa[Texto::chave((string) $c->nome) . '|' . strtoupper((string) $c->uf)] = (int) $c->id;
        }

        return $mapa;
    }

    private function resolverCidade(?string $nome, ?string $uf, array $mapa): ?int
    {
        if ($nome === null) {
            return null;
        }
        $chave = Texto::chave($nome);
        if (isset($mapa[$chave . '|' . $uf])) {
            return $mapa[$chave . '|' . $uf];
        }
        $candidatos = [];
        foreach ($mapa as $k => $id) {
            if (str_starts_with($k, $chave . '|')) {
                $candidatos[] = $id;
            }
        }

        return count($candidatos) === 1 ? $candidatos[0] : null; // ambígua ou inexistente => o usuário escolhe na tela
    }

    /** @return array<int, array> dados para HapvidaImportacaoItem::create */
    private function montarItens(array $pag, ?int $cidadeId, array $odontoPorCidade): array
    {
        $itens = [];
        $ambulatorial = $pag['tipo'] === PaginaParser::TIPO_AMBULATORIAL;
        $chaveCidade = $pag['cidade'] . '|' . $pag['uf'];

        foreach ($pag['blocos'] as $bloco) {
            $pendencias = $bloco['pendencias'];
            $alertas = $bloco['alertas'];
            $obs = $bloco['obs'] ?? [];
            $registros = $bloco['registros'];

            // odonto emprestado de outra página da mesma cidade
            $semOdonto = array_filter($pendencias, fn ($p) => str_contains($p, 'COM odonto não calculado'));
            if ($semOdonto && $registros && isset($odontoPorCidade[$chaveCidade]) && $bloco['plano_id'] !== null) {
                $od = $odontoPorCidade[$chaveCidade];
                $acrescimo = $od['promo'] ?? $od['valor'];
                if ($acrescimo !== null) {
                    $comOdonto = [];
                    foreach ($registros as $r) {
                        if ($r['odonto'] === 0) {
                            $base = $this->baseMedica1($bloco, $r);
                            $comOdonto[] = ['acomodacao_id' => $r['acomodacao_id'], 'faixa_etaria_id' => $r['faixa_etaria_id'], 'coparticipacao' => $r['coparticipacao'], 'odonto' => 1, 'valor' => $base === null ? null : round($base + $acrescimo, 2)];
                        }
                    }
                    if (!in_array(null, array_column($comOdonto, 'valor'), true)) {
                        $registros = array_merge($registros, $comOdonto);
                        $pendencias = array_values(array_diff($pendencias, $semOdonto));
                        $alertas[] = isset($od['origem'])
                            ? sprintf('Odonto: a página não traz VALOR PROMO; usado R$ %s (%s) lido em outro PDF desta cidade (importação #%d).', Texto::moeda($acrescimo), $od['promo'] !== null ? 'VALOR PROMO' : 'VALOR cheio, tabela sem promoção', $od['origem'])
                            : sprintf('Odonto: a página não traz VALOR PROMO; usado R$ %s de outra página desta cidade no mesmo arquivo.', Texto::moeda($acrescimo));
                    }
                }
            }

            $status = $bloco['ignorado'] ? 'ignorado' : ($pendencias ? 'pendente' : 'pronto');
            if ($cidadeId === null && !$bloco['ignorado']) {
                $pendencias[] = $pag['cidade'] === null ? 'Cidade não identificada na página.' : 'Cidade "' . $pag['cidade'] . ' - ' . $pag['uf'] . '" não encontrada em tabela_origens (escolher ou ignorar).';
                $status = 'pendente';
            }

            $novos = [];
            foreach ($registros as $r) {
                $novos[] = $r;
            }
            usort($novos, fn ($a, $b) => [$a['coparticipacao'], $a['odonto'], $a['acomodacao_id'], $a['faixa_etaria_id']] <=> [$b['coparticipacao'], $b['odonto'], $b['acomodacao_id'], $b['faixa_etaria_id']]);

            $atuais = ($cidadeId !== null && $bloco['plano_id'] !== null) ? $this->valoresAtuais($cidadeId, (int) $bloco['plano_id'], $novos) : [];
            $alertas = array_merge($alertas, $this->alertasComparacao($novos, $atuais));

            $base = [
                'pagina'            => $pag['pagina'],
                'cidade_pdf'        => $pag['cidade'],
                'uf_pdf'            => $pag['uf'],
                'tabela_origens_id' => $cidadeId,
                'plano_id'          => $bloco['plano_id'],
                'titulo'            => $bloco['titulo'],
                'titulo_pdf'        => $bloco['titulo_pdf'] ?? null,
                'ambulatorial'      => $ambulatorial,
                'promo'             => $pag['promo'],
                'valor_odonto'      => $pag['valor_odonto'],
            ];

            $itens[] = $base + [
                'tipo_item'    => 'tabelas',
                'status'       => $status,
                'dados_novos'  => $novos,
                'dados_atuais' => $atuais,
                'pendencias'   => array_values(array_unique($pendencias)),
                'alertas'      => array_values(array_unique($alertas)),
                'obs'          => array_values(array_unique($obs)),
            ];

            // grade de coparticipação (tabela pdf) - só para produtos importáveis
            if ($bloco['plano_id'] !== null && !$bloco['ignorado'] && $pag['grade']) {
                $grupo = in_array((int) $bloco['plano_id'], self::PLANOS_NOSSO_MEDICO, true) ? 'nosso_medico' : 'demais';
                $campos = [];
                foreach (self::CAMPOS_PDF as $campo) {
                    $g = $pag['grade'][$campo][$grupo] ?? null;
                    if ($g !== null) {
                        $campos[$campo] = ['parcial' => $g['parcial']['valor'], 'total' => $g['total']['valor']];
                    }
                }
                if (count($campos) === count(self::CAMPOS_PDF)) {
                    $pdfAtual = $cidadeId !== null ? $this->pdfAtual($cidadeId, (int) $bloco['plano_id'], $ambulatorial) : null;
                    $itens[] = $base + [
                        'tipo_item'    => 'pdf',
                        'status'       => $cidadeId === null ? 'pendente' : 'pronto',
                        'dados_novos'  => ['campos' => $campos, 'adesao' => $pag['adesao'], 'tipo' => $pag['tipo']],
                        'dados_atuais' => $pdfAtual,
                        'pendencias'   => $cidadeId === null ? ['Cidade não identificada.'] : [],
                        'alertas'      => [],
                        'obs'          => $grupo === 'nosso_medico' ? ['Grade do bloco NOSSO MÉDICO.'] : [],
                    ];
                } else {
                    $itens[count($itens) - 1]['obs'][] = 'Grade de coparticipação incompleta na página (' . count($campos) . ' de 6 procedimentos) - tabela pdf não será alterada.';
                }
            }
        }

        return $itens;
    }

    /** Médica¹ (valor sem odonto menos a diferença Médica²-Médica¹) não está nos registros; recalcula a partir do bloco original. */
    private function baseMedica1(array $bloco, array $registroSemOdonto): ?float
    {
        // No Ambulatorial (único caso em que falta o odonto na página) o parser guarda Médica¹ em 'base_medica1' quando existe.
        foreach ($bloco['bases'] ?? [] as $b) {
            if ($b['acomodacao_id'] === $registroSemOdonto['acomodacao_id'] && $b['faixa_etaria_id'] === $registroSemOdonto['faixa_etaria_id'] && $b['coparticipacao'] === $registroSemOdonto['coparticipacao']) {
                return $b['valor'];
            }
        }

        return null;
    }

    /** @return array<int, array> mesma ordem/chaves dos novos, com 'valor' atual (null = não existe) e 'id' */
    private function valoresAtuais(int $cidadeId, int $planoId, array $novos): array
    {
        $linhas = DB::table('tabelas')
            ->where('administradora_id', self::ADMINISTRADORA_HAPVIDA)
            ->where('tabela_origens_id', $cidadeId)
            ->where('plano_id', $planoId)
            ->get(['id', 'acomodacao_id', 'faixa_etaria_id', 'coparticipacao', 'odonto', 'valor']);
        $idx = [];
        foreach ($linhas as $l) {
            $idx[$l->acomodacao_id . '|' . $l->faixa_etaria_id . '|' . $l->coparticipacao . '|' . $l->odonto] = $l;
        }
        $atuais = [];
        foreach ($novos as $r) {
            $k = $r['acomodacao_id'] . '|' . $r['faixa_etaria_id'] . '|' . $r['coparticipacao'] . '|' . $r['odonto'];
            $atuais[] = ['acomodacao_id' => $r['acomodacao_id'], 'faixa_etaria_id' => $r['faixa_etaria_id'], 'coparticipacao' => $r['coparticipacao'], 'odonto' => $r['odonto'],
                'valor' => isset($idx[$k]) ? (float) $idx[$k]->valor : null, 'id' => isset($idx[$k]) ? (int) $idx[$k]->id : null];
        }

        return $atuais;
    }

    private function pdfAtual(int $cidadeId, int $planoId, bool $ambulatorial): ?array
    {
        $linha = DB::table('pdf')->where('tabela_origens_id', $cidadeId)->where('plano_id', $planoId)->where('ambulatorial', $ambulatorial ? 1 : 0)->orderBy('id')->first();

        return $linha ? (array) $linha : null;
    }

    /** Variação fora de -5%..+40%, banco = PDF × fator constante (interior SP ×1,02). */
    private function alertasComparacao(array $novos, array $atuais): array
    {
        if (!$novos || !$atuais) {
            return [];
        }
        $alertas = [];
        $fatores = [];
        $fora = 0;
        foreach ($novos as $i => $r) {
            $atual = $atuais[$i]['valor'] ?? null;
            if ($atual === null || $atual <= 0 || $r['valor'] <= 0) {
                continue;
            }
            if ((int) $r['odonto'] === 0) { // o odonto é acréscimo fixo, não entra no fator
                $fatores[] = $atual / $r['valor'];
            }
            $var = ($r['valor'] - $atual) / $atual;
            if ($var < -0.05 || $var > 0.40) {
                $fora++;
            }
        }
        $fator = self::fatorConstante($fatores);
        if ($fator !== null) {
            $alertas[] = sprintf('Valores atuais do banco ≈ PDF × %s (de %s a %s). Se a cidade deve continuar com esse acréscimo, informe o fator na conferência; com fator 1 os valores do PDF são gravados como estão.',
                number_format($fator, 4, ',', '.'), number_format(min($fatores), 4, ',', '.'), number_format(max($fatores), 4, ',', '.'));
        } elseif ($fora > 0) {
            $alertas[] = sprintf('%d valor(es) com variação fora de -5%% a +40%% em relação ao banco.', $fora);
        }
        $novosNoBanco = count(array_filter($atuais, fn ($a) => $a['valor'] === null));
        if ($novosNoBanco === count($atuais)) {
            $alertas[] = 'Plano ainda não existe no banco para esta cidade (todos os registros seriam INSERT).';
        } elseif ($novosNoBanco > 0) {
            $alertas[] = sprintf('%d registro(s) não existem no banco e seriam inseridos.', $novosNoBanco);
        }

        return $alertas;
    }

    /**
     * Fator único banco/PDF quando todas as razões (odonto=0) ficam a menos de 0,2% da mediana
     * e a mediana se afasta mais de 0,5% de 1 (interior de SP: ~1,02). null = sem fator constante.
     */
    public static function fatorConstante(array $razoes): ?float
    {
        if (count($razoes) < 4) {
            return null;
        }
        sort($razoes);
        $mediana = $razoes[intdiv(count($razoes), 2)];
        if (abs($mediana - 1) <= 0.005) {
            return null;
        }
        foreach ($razoes as $r) {
            if (abs($r - $mediana) / $mediana > 0.002) {
                return null;
            }
        }
        $arredondado = round($mediana, 2);

        return abs($arredondado - $mediana) / $mediana <= 0.001 ? $arredondado : round($mediana, 4);
    }

    // ------------------------------------------------------------------
    // 2. Gravação
    // ------------------------------------------------------------------

    /**
     * @param int[] $itemIds itens escolhidos na conferência
     * @param array<int,float> $fatores fator por item (padrão 1)
     * @return array{gravados:int, erros:string[]}
     */
    public function gravar(HapvidaImportacao $importacao, array $itemIds, array $fatores = [], array $opcoes = []): array
    {
        if ($opcoes) {
            $importacao->update(['opcoes' => array_merge($importacao->opcoes ?? [], $opcoes)]);
            $importacao->refresh();
        }
        $itens = $importacao->itens()->whereIn('id', $itemIds)->get()->filter(fn ($i) => $i->podeGravar());
        $porCidade = $itens->groupBy('tabela_origens_id');
        $gravados = 0;
        $erros = [];
        $agora = Carbon::now();

        foreach ($porCidade as $cidadeId => $grupo) {
            try {
                DB::transaction(function () use ($grupo, $fatores, $agora, $importacao, &$gravados) {
                    foreach ($grupo as $item) {
                        $fator = (float) ($fatores[$item->id] ?? 1);
                        if ($fator <= 0 || $fator > 5) {
                            throw new RuntimeException('Fator inválido para o item #' . $item->id);
                        }
                        if ($item->tipo_item === 'tabelas') {
                            $anteriores = $this->gravarTabelas($item, $fator, $agora);
                        } else {
                            $anteriores = $this->gravarPdf($item, $importacao, $agora);
                        }
                        $item->update(['status' => 'gravado', 'fator' => $fator, 'dados_anteriores' => $anteriores, 'gravado_em' => $agora]);
                        $gravados++;
                    }
                });
            } catch (\Throwable $e) {
                $erros[] = 'Cidade #' . $cidadeId . ': ' . $e->getMessage();
            }
        }

        $this->atualizarStatus($importacao, $agora);

        return ['gravados' => $gravados, 'erros' => $erros];
    }

    private function gravarTabelas(HapvidaImportacaoItem $item, float $fator, Carbon $agora): array
    {
        $anteriores = [];
        foreach ($item->dados_novos as $r) {
            $valor = self::aplicarFator($item->dados_novos, $r, $fator);
            $chave = [
                'administradora_id' => self::ADMINISTRADORA_HAPVIDA,
                'tabela_origens_id' => $item->tabela_origens_id,
                'plano_id'          => $item->plano_id,
                'acomodacao_id'     => $r['acomodacao_id'],
                'faixa_etaria_id'   => $r['faixa_etaria_id'],
                'coparticipacao'    => $r['coparticipacao'],
                'odonto'            => $r['odonto'],
            ];
            $existentes = DB::table('tabelas')->where($chave)->orderBy('id')->get(['id', 'valor']);
            if ($existentes->isEmpty()) {
                $id = DB::table('tabelas')->insertGetId($chave + ['valor' => $valor, 'created_at' => $agora, 'updated_at' => $agora]);
                $anteriores[] = ['id' => $id, 'valor' => null, 'novo' => $valor] + array_intersect_key($chave, array_flip(['acomodacao_id', 'faixa_etaria_id', 'coparticipacao', 'odonto']));
            } else {
                foreach ($existentes as $ex) { // duplicatas da mesma chave recebem o mesmo valor
                    DB::table('tabelas')->where('id', $ex->id)->update(['valor' => $valor, 'updated_at' => $agora]);
                    $anteriores[] = ['id' => (int) $ex->id, 'valor' => (float) $ex->valor, 'novo' => $valor] + array_intersect_key($chave, array_flip(['acomodacao_id', 'faixa_etaria_id', 'coparticipacao', 'odonto']));
                }
            }
        }

        return $anteriores;
    }

    /**
     * Valor final de um registro com o fator informado na conferência.
     * O fator incide só sobre a parte médica: no registro COM odonto, a diferença para o
     * registro SEM odonto equivalente (VALOR PROMO) é somada depois, sem reajuste.
     */
    public static function aplicarFator(array $registros, array $r, float $fator): float
    {
        $valor = (float) $r['valor'];
        if (abs($fator - 1) < 0.00001) {
            return round($valor, 2);
        }
        if ((int) $r['odonto'] === 1) {
            foreach ($registros as $s) {
                if ((int) $s['odonto'] === 0 && $s['acomodacao_id'] == $r['acomodacao_id'] && $s['faixa_etaria_id'] == $r['faixa_etaria_id'] && $s['coparticipacao'] == $r['coparticipacao']) {
                    $sem = (float) $s['valor'];

                    return round(round($sem * $fator, 2) + ($valor - $sem), 2);
                }
            }
        }

        return round($valor * $fator, 2);
    }

    private function gravarPdf(HapvidaImportacaoItem $item, HapvidaImportacao $importacao, Carbon $agora): array
    {
        $valores = $this->valoresPdf($item, $importacao);
        $atual = DB::table('pdf')->where('tabela_origens_id', $item->tabela_origens_id)->where('plano_id', $item->plano_id)->where('ambulatorial', $item->ambulatorial ? 1 : 0)->orderBy('id')->first();
        if ($atual) {
            DB::table('pdf')->where('id', $atual->id)->update($valores + ['updated_at' => $agora]);

            return ['id' => (int) $atual->id, 'linha' => (array) $atual, 'novo' => $valores];
        }
        $id = DB::table('pdf')->insertGetId($valores + [
            'plano_id'          => $item->plano_id,
            'tabela_origens_id' => $item->tabela_origens_id,
            'ambulatorial'      => $item->ambulatorial ? 1 : 0,
            'linha01'           => 'Coparticipação somente em Terapias',
            'created_at'        => $agora,
            'updated_at'        => $agora,
        ]);

        return ['id' => $id, 'linha' => null, 'novo' => $valores];
    }

    /** Colunas da tabela pdf a partir da grade lida, no formato escolhido nas opções. */
    public function valoresPdf(HapvidaImportacaoItem $item, HapvidaImportacao $importacao): array
    {
        $comRs = $importacao->opcao('formato_valor', 'sem_rs') === 'com_rs';
        $isento = $importacao->opcao('formato_isento', 'auto');
        if ($isento === 'auto') { // mantém a convenção da linha atual da cidade ("Isento" ou "-"); linha nova = "Isento"
            $isento = 'Isento';
            foreach ($item->dados_atuais ?? [] as $col => $v) {
                if (str_ends_with((string) $col, '_parcial') && trim((string) $v) === '-') {
                    $isento = '-';
                    break;
                }
            }
        }
        $fmt = fn (?float $v) => $v === null ? $isento : ($comRs ? 'R$ ' : '') . Texto::moeda($v);

        $campos = $item->dados_novos['campos'];
        $valores = [];
        foreach (self::CAMPOS_PDF as $campo) {
            $valores[$campo . '_total']   = $fmt($campos[$campo]['total'] ?? null);
            $valores[$campo . '_parcial'] = $fmt($campos[$campo]['parcial'] ?? null);
        }
        $te = $campos['terapias_especiais']['total'] ?? null;
        $dt = $campos['demais_terapias']['total'] ?? null;
        if ($te !== null && $dt !== null) {
            $valores['linha02'] = 'Terapias Especiais - R$ ' . Texto::moeda($te) . ' | Demais Terapias - R$ ' . Texto::moeda($dt);
        }
        $adesao = $item->dados_novos['adesao'] ?? null;
        if ($adesao !== null) {
            $valores['linha03'] = 'Adesão de R$ ' . Texto::moeda((float) $adesao) . (($item->dados_novos['tipo'] ?? '') === PaginaParser::TIPO_SUPER_SIMPLES ? ' por pessoa' : ' por contrato');
        }

        return $valores;
    }

    private function atualizarStatus(HapvidaImportacao $importacao, Carbon $agora): void
    {
        $itens = $importacao->itens()->whereNotIn('status', ['ignorado'])->get();
        $gravados = $itens->where('status', 'gravado')->count();
        $status = $gravados === 0 ? 'analisado' : ($gravados === $itens->count() ? 'gravado' : 'parcial');
        $importacao->update(['status' => $status, 'gravado_em' => $gravados ? $agora : null]);
    }

    // ------------------------------------------------------------------
    // 3. Desfazer (local)
    // ------------------------------------------------------------------

    public function desfazer(HapvidaImportacao $importacao): int
    {
        $n = 0;
        $agora = Carbon::now();
        foreach ($importacao->itens()->where('status', 'gravado')->get() as $item) {
            DB::transaction(function () use ($item, $agora, &$n) {
                if ($item->tipo_item === 'tabelas') {
                    foreach ($item->dados_anteriores ?? [] as $a) {
                        if ($a['valor'] === null) {
                            DB::table('tabelas')->where('id', $a['id'])->delete();
                        } else {
                            DB::table('tabelas')->where('id', $a['id'])->update(['valor' => $a['valor'], 'updated_at' => $agora]);
                        }
                    }
                } else {
                    $ant = $item->dados_anteriores ?? [];
                    if (($ant['linha'] ?? null) === null) {
                        DB::table('pdf')->where('id', $ant['id'] ?? 0)->delete();
                    } else {
                        $linha = $ant['linha'];
                        unset($linha['id']);
                        DB::table('pdf')->where('id', $ant['id'])->update($linha);
                    }
                }
                $item->update(['status' => 'desfeito', 'desfeito_em' => $agora]);
                $n++;
            });
        }
        $importacao->update(['status' => 'desfeito', 'desfeito_em' => $agora]);

        return $n;
    }

    // ------------------------------------------------------------------
    // 4. SQL para produção
    // ------------------------------------------------------------------

    public function sqlProducao(HapvidaImportacao $importacao): string
    {
        $itens = $importacao->itens()->where('status', 'gravado')->get();
        $marca = ($importacao->gravado_em ?? Carbon::now())->format('Y-m-d H:i:s');
        $out = [];
        $out[] = '-- Importação Hapvida #' . $importacao->id . ' (' . $importacao->arquivo_nome . ') - gerado em ' . Carbon::now()->format('d/m/Y H:i');
        $out[] = '-- Aplica em producao exatamente o que foi gravado no local. Rodar UMA vez no phpMyAdmin (bmsysc98_orcamento).';
        $out[] = '-- Linhas inseridas recebem created_at = ' . $marca . ' (o SQL de reversao usa essa marca para apagar so o que foi inserido).';
        $out[] = 'START TRANSACTION;';

        $linhas = [];
        foreach ($itens->where('tipo_item', 'tabelas') as $item) {
            foreach ($item->dados_anteriores ?? [] as $a) {
                $linhas[] = sprintf('(%d,%d,%d,%d,%d,%d,%s)', $item->tabela_origens_id, $item->plano_id, $a['acomodacao_id'], $a['faixa_etaria_id'], $a['coparticipacao'], $a['odonto'], number_format((float) $a['novo'], 2, '.', ''));
            }
        }
        $linhas = array_values(array_unique($linhas));
        if ($linhas) {
            $out[] = '';
            $out[] = '-- ===== tabelas: ' . count($linhas) . ' registros =====';
            $out[] = 'DROP TEMPORARY TABLE IF EXISTS tmp_hapvida_imp;';
            $out[] = 'CREATE TEMPORARY TABLE tmp_hapvida_imp (tabela_origens_id BIGINT UNSIGNED, plano_id BIGINT UNSIGNED, acomodacao_id BIGINT UNSIGNED, faixa_etaria_id BIGINT UNSIGNED, coparticipacao TINYINT, odonto TINYINT, valor DECIMAL(8,2), KEY k (tabela_origens_id, plano_id, acomodacao_id, faixa_etaria_id, coparticipacao, odonto));';
            foreach (array_chunk($linhas, 400) as $chunk) {
                $out[] = 'INSERT INTO tmp_hapvida_imp VALUES ' . implode(",\n", $chunk) . ';';
            }
            $join = 't.administradora_id = 4 AND t.tabela_origens_id = i.tabela_origens_id AND t.plano_id = i.plano_id AND t.acomodacao_id = i.acomodacao_id AND t.faixa_etaria_id = i.faixa_etaria_id AND t.coparticipacao = i.coparticipacao AND t.odonto = i.odonto';
            $out[] = "UPDATE tabelas t JOIN tmp_hapvida_imp i ON {$join} SET t.valor = i.valor, t.updated_at = '{$marca}';";
            $out[] = 'INSERT INTO tabelas (administradora_id, tabela_origens_id, plano_id, acomodacao_id, faixa_etaria_id, coparticipacao, odonto, valor, created_at, updated_at)';
            $out[] = "SELECT 4, i.tabela_origens_id, i.plano_id, i.acomodacao_id, i.faixa_etaria_id, i.coparticipacao, i.odonto, i.valor, '{$marca}', '{$marca}'";
            $out[] = "FROM tmp_hapvida_imp i LEFT JOIN tabelas t ON {$join} WHERE t.id IS NULL;";
            $out[] = 'DROP TEMPORARY TABLE tmp_hapvida_imp;';
        }

        $pdfs = $itens->where('tipo_item', 'pdf');
        if ($pdfs->isNotEmpty()) {
            $out[] = '';
            $out[] = '-- ===== pdf (grade de coparticipação): ' . $pdfs->count() . ' linhas =====';
            foreach ($pdfs as $item) {
                $novo = $item->dados_anteriores['novo'] ?? [];
                $set = [];
                foreach ($novo as $col => $v) {
                    $set[] = '`' . $col . '` = ' . $this->sqlStr($v);
                }
                $where = sprintf('tabela_origens_id = %d AND plano_id = %d AND ambulatorial = %d', $item->tabela_origens_id, $item->plano_id, $item->ambulatorial ? 1 : 0);
                $out[] = "UPDATE pdf SET " . implode(', ', $set) . ", updated_at = '{$marca}' WHERE {$where};";
                $cols = array_merge(['plano_id', 'tabela_origens_id', 'ambulatorial', 'linha01'], array_keys($novo), ['created_at', 'updated_at']);
                $vals = array_merge(
                    [(string) $item->plano_id, (string) $item->tabela_origens_id, $item->ambulatorial ? '1' : '0', $this->sqlStr('Coparticipação somente em Terapias')],
                    array_map(fn ($v) => $this->sqlStr($v), array_values($novo)),
                    [$this->sqlStr($marca), $this->sqlStr($marca)]
                );
                $out[] = 'INSERT INTO pdf (`' . implode('`, `', $cols) . '`) SELECT ' . implode(', ', $vals) . " FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM pdf WHERE {$where});";
            }
        }

        $out[] = '';
        $out[] = 'COMMIT;';
        $out[] = '-- Conferência: SELECT COUNT(*) FROM tabelas WHERE administradora_id = 4 AND updated_at = \'' . $marca . '\';';

        return implode("\n", $out) . "\n";
    }

    public function sqlReversao(HapvidaImportacao $importacao): string
    {
        $itens = $importacao->itens()->whereIn('status', ['gravado', 'desfeito'])->get();
        $marca = ($importacao->gravado_em ?? Carbon::now())->format('Y-m-d H:i:s');
        $out = [];
        $out[] = '-- REVERSÃO da importação Hapvida #' . $importacao->id . ' (' . $importacao->arquivo_nome . ')';
        $out[] = '-- Devolve os valores que o banco LOCAL tinha antes da gravação e apaga as linhas inseridas (created_at = ' . $marca . ').';
        $out[] = '-- Se a producao tinha valores diferentes do local antes da importacao, eles NAO sao recuperados por este script.';
        $out[] = 'START TRANSACTION;';

        $linhas = [];
        foreach ($itens->where('tipo_item', 'tabelas') as $item) {
            foreach ($item->dados_anteriores ?? [] as $a) {
                if ($a['valor'] !== null) {
                    $linhas[] = sprintf('(%d,%d,%d,%d,%d,%d,%s)', $item->tabela_origens_id, $item->plano_id, $a['acomodacao_id'], $a['faixa_etaria_id'], $a['coparticipacao'], $a['odonto'], number_format((float) $a['valor'], 2, '.', ''));
                }
            }
        }
        $linhas = array_values(array_unique($linhas));
        if ($linhas) {
            $out[] = '';
            $out[] = '-- ===== tabelas: volta ' . count($linhas) . ' valores =====';
            $out[] = 'DROP TEMPORARY TABLE IF EXISTS tmp_hapvida_rev;';
            $out[] = 'CREATE TEMPORARY TABLE tmp_hapvida_rev (tabela_origens_id BIGINT UNSIGNED, plano_id BIGINT UNSIGNED, acomodacao_id BIGINT UNSIGNED, faixa_etaria_id BIGINT UNSIGNED, coparticipacao TINYINT, odonto TINYINT, valor DECIMAL(8,2), KEY k (tabela_origens_id, plano_id, acomodacao_id, faixa_etaria_id, coparticipacao, odonto));';
            foreach (array_chunk($linhas, 400) as $chunk) {
                $out[] = 'INSERT INTO tmp_hapvida_rev VALUES ' . implode(",\n", $chunk) . ';';
            }
            $join = 't.administradora_id = 4 AND t.tabela_origens_id = i.tabela_origens_id AND t.plano_id = i.plano_id AND t.acomodacao_id = i.acomodacao_id AND t.faixa_etaria_id = i.faixa_etaria_id AND t.coparticipacao = i.coparticipacao AND t.odonto = i.odonto';
            $out[] = "UPDATE tabelas t JOIN tmp_hapvida_rev i ON {$join} SET t.valor = i.valor, t.updated_at = NOW();";
            $out[] = 'DROP TEMPORARY TABLE tmp_hapvida_rev;';
        }
        $out[] = "DELETE FROM tabelas WHERE administradora_id = 4 AND created_at = '{$marca}';";

        foreach ($itens->where('tipo_item', 'pdf') as $item) {
            $ant = $item->dados_anteriores ?? [];
            $where = sprintf('tabela_origens_id = %d AND plano_id = %d AND ambulatorial = %d', $item->tabela_origens_id, $item->plano_id, $item->ambulatorial ? 1 : 0);
            if (($ant['linha'] ?? null) === null) {
                $out[] = "DELETE FROM pdf WHERE {$where} AND created_at = '{$marca}';";
            } else {
                $set = [];
                foreach (array_keys($ant['novo'] ?? []) as $col) {
                    $set[] = '`' . $col . '` = ' . $this->sqlStr($ant['linha'][$col] ?? null);
                }
                $out[] = 'UPDATE pdf SET ' . implode(', ', $set) . ", updated_at = NOW() WHERE {$where};";
            }
        }

        $out[] = '';
        $out[] = 'COMMIT;';

        return implode("\n", $out) . "\n";
    }

    private function sqlStr(mixed $v): string
    {
        if ($v === null) {
            return 'NULL';
        }

        return "'" . str_replace(['\\', "'"], ['\\\\', "''"], (string) $v) . "'";
    }

    // ------------------------------------------------------------------
    // Ajustes feitos na tela
    // ------------------------------------------------------------------

    /** Define (ou ignora) a cidade de todos os itens de uma página e recompara com o banco. */
    public function definirCidade(HapvidaImportacao $importacao, int $pagina, ?int $cidadeId): void
    {
        foreach ($importacao->itens()->where('pagina', $pagina)->whereIn('status', ['pronto', 'pendente'])->get() as $item) {
            if ($cidadeId === null) {
                $item->update(['status' => 'ignorado', 'obs' => array_merge($item->obs ?? [], ['Cidade ignorada pelo usuário.'])]);
                continue;
            }
            $pend = array_values(array_filter($item->pendencias ?? [], fn ($p) => !str_contains($p, 'Cidade')));
            $dados = ['tabela_origens_id' => $cidadeId, 'pendencias' => $pend, 'status' => $pend ? 'pendente' : 'pronto'];
            if ($item->plano_id !== null) {
                if ($item->tipo_item === 'tabelas') {
                    $dados['dados_atuais'] = $this->valoresAtuais($cidadeId, (int) $item->plano_id, $item->dados_novos);
                    $dados['alertas'] = array_values(array_unique(array_merge(
                        array_filter($item->alertas ?? [], fn ($a) => !str_contains($a, 'banco')),
                        $this->alertasComparacao($item->dados_novos, $dados['dados_atuais'])
                    )));
                } else {
                    $dados['dados_atuais'] = $this->pdfAtual($cidadeId, (int) $item->plano_id, $item->ambulatorial);
                }
            }
            $item->update($dados);
        }
    }
}
