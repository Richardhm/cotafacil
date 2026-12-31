<?php

namespace App\Services\HapvidaImportacao;

/**
 * Lê UMA página (texto do `pdftotext -table -enc UTF-8`) de uma tabela de
 * vendas Hapvida e devolve os blocos de preço encontrados, já convertidos
 * para registros da tabela `tabelas` (plano, acomodação, faixa, copart,
 * odonto, valor), além da grade de coparticipação (tabela `pdf`).
 *
 * Princípios: nada é estimado. Toda situação não reconhecida vira uma
 * pendência com o motivo, e o bloco (ou parte dele) deixa de gerar registros.
 *
 * Estrutura de uma página (-table): linha com o título do produto
 * ("NOSSO PLANO", "NOSSO MÉDICO", "PLENO", "INTEGRADO", "MIX"), linhas de
 * cabeçalho (COPARTICIPAÇÃO / SEGMENTAÇÃO / ACOMODAÇÃO / ASSISTÊNCIA) e 10
 * linhas de faixa etária ("00 a 18 anos ... 59 anos ou mais"). As colunas
 * são identificadas pela POSIÇÃO horizontal dos tokens do cabeçalho em
 * relação aos valores, e não por contagem fixa.
 */
final class PaginaParser
{
    public const TIPO_INDIVIDUAL   = 'individual';
    public const TIPO_SUPER_SIMPLES = 'super_simples';
    public const TIPO_AMBULATORIAL = 'ambulatorial';

    public const ACOM_APARTAMENTO = 1;
    public const ACOM_ENFERMARIA  = 2;
    public const ACOM_SEM         = 3;

    public const COPART_PARCIAL = 0; // "COM COPARTICIPAÇÃO PARCIAL" (mais caro)
    public const COPART_TOTAL   = 1; // "COM COPARTICIPAÇÃO" (mais barato)

    /** Planos por título, conforme o tipo de PDF. */
    public const PLANOS = [
        self::TIPO_INDIVIDUAL => [
            'NOSSO PLANO'  => 1,
            'NOSSO MEDICO' => 23,
            'INTEGRADO'    => 138,
            'PLENO'        => 139,
        ],
        self::TIPO_SUPER_SIMPLES => [
            'NOSSO PLANO'           => 5,
            'NOSSO PLANO MUNICIPAL' => 5,
            'NOSSO MEDICO'          => 24,
            'INTEGRADO'             => 10,
            'PLENO'                 => 11,
        ],
        self::TIPO_AMBULATORIAL => [
            'NOSSO PLANO AMBULATORIAL' => 1,
        ],
    ];

    public const PROCEDIMENTOS = [
        'CONSULTAS ELETIVAS'             => 'consultas_eletivas',
        'CONSULTAS DE URGENCIA'          => 'consultas_de_urgencia',
        'EXAMES SIMPLES'                 => 'exames_simples',
        'EXAMES COMPLEXOS'               => 'exames_complexos',
        'TERAPIAS PEDIATRICAS ESPECIAIS' => 'terapias_especiais',
        'TERAPIAS ESPECIAIS'             => 'terapias_especiais',
        'DEMAIS TERAPIAS'                => 'demais_terapias',
    ];

    private const FAIXAS = [
        '00-18' => 1, '19-23' => 2, '24-28' => 3, '29-33' => 4, '34-38' => 5,
        '39-43' => 6, '44-48' => 7, '49-53' => 8, '54-58' => 9, '59+' => 10,
    ];

    // Regex sobre a linha SEM espaços (ver Texto::tokens)
    private const RE_TITULO  = 'NOSSOMEDICO|NOSSOPLANO-?MUNI?CIPAL|NOSSOPLANO-?GRUPODEMUNICIPIOS|NOSSOPLANO-?AMB(?:ULATORIAL)?|NOSSOPLANO|PLENO|INTEGRADO|MIX';
    private const RE_COPART  = '/SEMCOPART(?:ICIPACAO)?|COMCOPART(?:ICIPACAO)?PARCIAL|COPARTICIPACAOPARCIAL|COMCOPART(?:ICIPACAO)?/';
    private const RE_ACOM    = '/ENFERMARIA|ENFERM|APARTAMENTO|APART|S\/ACOM|SEMACOMODACAO/';
    private const RE_MEDICA  = '/MEDICA[12]?/';
    private const RE_SEG     = '/AMBULATORIAL\+HOSPITALAR\+OBST(?:ETRICIA)?|AMB\+HOSP\+OBST|AMBULATORIAL\+HOSPITALAR|AMB\+HOSP/';

    private const RE_DINHEIRO = '/\GR\$\s*(\d{1,3}(?:\.\d{3})*,\d{2}|\d+,\d{2})/';

    /**
     * @return array{
     *   pagina:int, tipo:?string, cidade:?string, uf:?string, promo:?float, valor_odonto:?float,
     *   adesao:?float, grade:array, blocos:array, avisos:string[], tem_precos:bool
     * }
     */
    public function parse(string $textoPagina, int $numeroPagina = 1, ?string $tipoForcado = null): array
    {
        $linhas = preg_split('/\r?\n/', $textoPagina) ?: [];
        $norm = array_map(fn ($l) => Texto::normalizar($l), $linhas);
        $textoNorm = implode("\n", $norm);
        [$semEsp] = Texto::semEspacos(str_replace("\n", ' ', $textoNorm));

        $resultado = [
            'pagina'       => $numeroPagina,
            'tipo'         => $tipoForcado ?? $this->detectarTipo($semEsp),
            'cidade'       => null,
            'uf'           => null,
            'promo'        => null,
            'valor_odonto' => null,
            'adesao'       => null,
            'grade'        => [],
            'blocos'       => [],
            'avisos'       => [],
            'tem_precos'   => false,
        ];

        [$resultado['cidade'], $resultado['uf']] = $this->detectarCidade($norm);

        $blocos = $this->montarBlocos($norm);
        $resultado['tem_precos'] = count($blocos) > 0;
        if (!$resultado['tem_precos']) {
            return $resultado; // verso com reajustes, página em branco etc.
        }
        if ($resultado['tipo'] === null) {
            $resultado['avisos'][] = 'Tipo da tabela não identificado (Individual / Super Simples / Ambulatorial).';
            return $resultado;
        }

        $tipo = $resultado['tipo'];
        $resultado['adesao'] = $this->detectarAdesao($norm);
        $resultado['grade']  = $this->lerGrade($norm);

        // Super Simples: o VALOR PROMO do odonto vem da linha PREMIUM NACIONAL
        if ($tipo === self::TIPO_SUPER_SIMPLES) {
            [$resultado['promo'], $resultado['valor_odonto']] = $this->detectarPremiumNacional($norm);
            if ($resultado['promo'] === null) {
                $resultado['avisos'][] = 'VALOR PROMO do odonto (PREMIUM NACIONAL) não encontrado na página.';
            }
        }

        // 1ª passada: analisa colunas de cada bloco (e descobre promo/valor do odonto nas colunas constantes)
        $analises = [];
        foreach ($blocos as $i => $bloco) {
            $analises[$i] = $this->analisarBloco($bloco, $tipo);
            if ($tipo !== self::TIPO_SUPER_SIMPLES) {
                $od = $analises[$i]['odonto'];
                if ($od['promo'] !== null && $resultado['promo'] === null) {
                    $resultado['promo'] = $od['promo'];
                }
                if ($od['valor'] !== null && $resultado['valor_odonto'] === null) {
                    $resultado['valor_odonto'] = $od['valor'];
                }
                if ($od['promo'] !== null && $resultado['promo'] !== null && abs($od['promo'] - $resultado['promo']) > 0.001) {
                    $resultado['avisos'][] = sprintf('Blocos com VALOR PROMO diferentes na mesma página (%s x %s).', Texto::moeda($resultado['promo']), Texto::moeda($od['promo']));
                }
            }
        }

        // Títulos ausentes: tenta deduzir pela legenda da página
        $this->deduzirTitulos($blocos, $norm, $tipo, $resultado['avisos']);

        // 2ª passada: gera os registros
        foreach ($blocos as $i => $bloco) {
            $resultado['blocos'] = array_merge(
                $resultado['blocos'],
                $this->gerarRegistros($bloco, $analises[$i], $tipo, $resultado['promo'], $resultado['valor_odonto'], $blocos)
            );
        }
        $this->resolverDuplicados($resultado['blocos']);

        return $resultado;
    }

    // ------------------------------------------------------------------
    // Detecções gerais
    // ------------------------------------------------------------------

    public function detectarTipo(string $textoSemEspacos): ?string
    {
        if (str_contains($textoSemEspacos, 'PORTEI(DE2A15VIDAS)') || str_contains($textoSemEspacos, 'PREMIUMNACIONAL') || str_contains($textoSemEspacos, 'TX.ADESAO*')) {
            return self::TIPO_SUPER_SIMPLES;
        }
        if (str_contains($textoSemEspacos, 'NOSSOPLANO-AMB')) {
            return self::TIPO_AMBULATORIAL;
        }
        if (str_contains($textoSemEspacos, 'PLANODESAUDEINDIVIDUAL') || str_contains($textoSemEspacos, 'TABELADEVENDAS')) {
            return self::TIPO_INDIVIDUAL;
        }

        return null;
    }

    /** @return array{0:?string,1:?string} */
    private function detectarCidade(array $norm): array
    {
        foreach (array_slice($norm, 0, 10) as $l) {
            $t = trim((string) preg_replace('/\s+/', ' ', $l));
            if ($t !== '' && preg_match("/^([A-Z][A-Z' ]{1,40}?)\s*-\s*([A-Z]{2})$/", $t, $m)) {
                return [trim($m[1]), $m[2]];
            }
        }

        return [null, null];
    }

    private function detectarAdesao(array $norm): ?float
    {
        foreach ($norm as $l) {
            if (str_contains($l, 'ADESAO') && preg_match('/TX\.?\s*ADESAO\*?\s+R\$\s*(\d{1,3}(?:\.\d{3})*,\d{2})/', $l, $m)) {
                return Texto::dinheiro($m[1]);
            }
        }

        return null;
    }

    /** @return array{0:?float,1:?float} [promo, valor] */
    private function detectarPremiumNacional(array $norm): array
    {
        foreach ($norm as $l) {
            if (!str_contains($l, 'PREMIUM NACIONAL')) {
                continue;
            }
            preg_match_all('/R\$\s*(\d{1,3}(?:\.\d{3})*,\d{2})/', $l, $m);
            $vals = array_map([Texto::class, 'dinheiro'], $m[1]);
            // descarta a taxa de adesão (20,00) que pode cair na mesma linha
            $vals = array_values(array_filter($vals, fn ($v) => abs($v - 20.0) > 0.001 && $v > 0));
            if (count($vals) >= 2) {
                return [min($vals), max($vals)];
            }
            if (count($vals) === 1) {
                return [$vals[0] < 50 ? $vals[0] : null, $vals[0] >= 50 ? $vals[0] : null];
            }
        }

        return [null, null];
    }

    // ------------------------------------------------------------------
    // Blocos
    // ------------------------------------------------------------------

    /**
     * Separa a página em blocos: título(s) + linhas de cabeçalho + linhas de faixa.
     *
     * @return array<int, array{titulos:array, cabecalho:array<string,string>, linhas:array}>
     */
    private function montarBlocos(array $norm): array
    {
        $blocos = [];
        $atual = $this->novoBloco([]);

        foreach ($norm as $l) {
            $faixa = $this->lerLinhaFaixa($l);
            if ($faixa !== null) {
                $atual['linhas'][] = $faixa;
                continue;
            }

            $titulos = $this->linhaDeTitulo($l);
            if ($titulos !== null) {
                if ($atual['linhas']) {
                    $blocos[] = $atual;
                }
                $atual = $this->novoBloco($titulos);
                continue;
            }

            if ($this->rotuloCabecalho($l) !== null && $atual['linhas']) {
                // cabeçalho depois das faixas = começo de um novo bloco sem título
                $blocos[] = $atual;
                $atual = $this->novoBloco([]);
            }
            if (!$atual['linhas'] && $this->linhaDeCabecalho($l)) {
                $atual['cabecalho'][] = $l;
            }
        }
        if ($atual['linhas']) {
            $blocos[] = $atual;
        }

        return $blocos;
    }

    /** Linha da zona de cabeçalho que pode carregar tokens de coluna (exclui grade, legenda, registros). */
    private function linhaDeCabecalho(string $l): bool
    {
        if (preg_match('/^\s*(PROCEDIMENTO|OBS|PLANO\b|TX\.|REGISTRO|COD\.|ODONTOLOGIA|PREMIUM|\*|-)/', $l)) {
            return false;
        }
        if (str_contains($l, 'DEMAIS PRODUTOS') || str_contains($l, 'TABELA DE VENDAS')) {
            return false;
        }
        [$str] = Texto::semEspacos($l);

        return (bool) preg_match('/COPART|ENFERM|APART|S\/ACOM|SEMACOMODACAO|MEDICA|AMB\+HOSP|AMBULATORIAL\+HOSPITALAR/', $str);
    }

    private function novoBloco(array $titulos): array
    {
        return ['titulos' => $titulos, 'cabecalho' => [], 'linhas' => []];
    }

    /**
     * Linha de título de produto: começa por um título ("NOSSO PLANO", "PLENO"...),
     * não tem valores e não é cabeçalho. À direita pode haver texto da declaração
     * ("PLANOS ODONTOLÓGICOS", "CIÊNCIA DOS FATORES...") e até outro produto lado a
     * lado (Salvador: "NOSSO MÉDICO ... NOSSO PLANO"); todos os títulos da linha
     * são devolvidos com posição e filtrados depois pela faixa das colunas.
     */
    private function linhaDeTitulo(string $l): ?array
    {
        if (str_contains($l, 'R$')) {
            return null;
        }
        [$str] = Texto::semEspacos($l);
        if ($str === '' || !preg_match('/^(?:' . self::RE_TITULO . ')/', $str)) {
            return null;
        }
        $tokens = Texto::tokens($l, '/' . self::RE_TITULO . '/');
        foreach ($tokens as &$t) {
            $t['nome'] = $this->nomeTitulo($t['tok']);
            // texto como está no PDF: o título inteiro + o que o segue até o primeiro vão de 3+ espaços
            // ("NOSSO PLANO - FRANQUIA", "NOSSO PLANO 2"); o próprio título pode ter vãos internos ("NOSSO   PLANO")
            // ('fim' é o índice do último caractere do título). Complementos aceitos: "- FRANQUIA", "- MUNICIPAL", "2";
            // outro título ou cabeçalho na mesma linha ("PLANOS ODONTOLÓGICOS", "PLENO") não entra.
            $cauda = '';
            foreach (preg_split('/\s{3,}/', trim(substr($l, $t['fim'] + 1))) as $seg) {
                $segN = Texto::normalizar(trim($seg));
                if ($segN === '' || str_word_count($segN) > 3
                    || !preg_match('/^(-\s*)?[A-Z0-9 ]{1,24}$/', $segN)
                    || preg_match('/PLANO|PLENO|INTEGRADO|MIX|NOSSO|MEDICO|ODONTO|TABELA|REAJUSTE|COPART|SEGMENT|ACOMOD|ASSIST|REFER/', $segN)) {
                    break;
                }
                $cauda .= ' ' . trim($seg);
                if (!str_starts_with($segN, '-')) {
                    break;
                }
            }
            $cauda = preg_replace('/\s+(?=[A-Za-z]\b)/u', '', $cauda); // "FRANQU I A" (letras soltas pelo pdftotext) -> "FRANQUIA"
            $t['titulo_pdf'] = trim((string) preg_replace('/\s+/', ' ', substr($l, $t['ini'], $t['fim'] - $t['ini'] + 1) . $cauda));
        }

        return $tokens;
    }

    private function nomeTitulo(string $tok): string
    {
        return match (true) {
            str_starts_with($tok, 'NOSSOMEDICO') => 'NOSSO MEDICO',
            (bool) preg_match('/^NOSSOPLANO-?MUNI?CIPAL$/', $tok) => 'NOSSO PLANO MUNICIPAL',
            (bool) preg_match('/^NOSSOPLANO-?GRUPODEMUNICIPIOS$/', $tok) => 'NOSSO PLANO GRUPO DE MUNICIPIOS',
            str_starts_with($tok, 'NOSSOPLANO-AMB'), str_starts_with($tok, 'NOSSOPLANOAMB') => 'NOSSO PLANO AMBULATORIAL',
            $tok === 'NOSSOPLANO' => 'NOSSO PLANO',
            default => $tok, // PLENO, INTEGRADO, MIX
        };
    }

    private function rotuloCabecalho(string $l): ?string
    {
        if (preg_match('/^\s*(COPARTICIPACAO|COPART|SEGMENTACAO|ACOMODACAO|ASSISTENCIA)\b/', $l, $m)) {
            // a linha "COPARTICIPAÇÃO   NOSSO MÉDICO   DEMAIS PRODUTOS" (grade) não é cabeçalho de preços
            if (str_contains($l, 'DEMAIS PRODUTOS')) {
                return null;
            }

            return $m[1] === 'COPART' ? 'COPARTICIPACAO' : $m[1];
        }

        return null;
    }

    /**
     * @return array{faixa:int, valores:array<int, array{v:float,x:float}>}|null
     */
    public function lerLinhaFaixa(string $l): ?array
    {
        if (!preg_match('/^\s*(?:(\d{2})\s*A\s*(\d{2})\s*ANOS|(59)\s*ANOS\s*OU\s*MAIS)\b/', $l, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $chave = isset($m[3]) && $m[3][0] === '59' ? '59+' : $m[1][0] . '-' . $m[2][0];
        if (!isset(self::FAIXAS[$chave])) {
            return null;
        }
        $pos = $m[0][1] + strlen($m[0][0]);
        $valores = [];
        $len = strlen($l);
        while ($pos < $len) {
            while ($pos < $len && ($l[$pos] === ' ' || $l[$pos] === "\t")) {
                $pos++;
            }
            if ($pos >= $len || !preg_match(self::RE_DINHEIRO, $l, $mm, PREG_OFFSET_CAPTURE, $pos)) {
                break; // qualquer coisa que não seja dinheiro encerra a linha de preços
            }
            $ini = $mm[0][1];
            $fim = $ini + strlen($mm[0][0]) - 1;
            $valores[] = ['v' => Texto::dinheiro($mm[1][0]), 'x' => ($ini + $fim) / 2];
            $pos = $fim + 1;
        }

        return ['faixa' => self::FAIXAS[$chave], 'valores' => $valores];
    }

    // ------------------------------------------------------------------
    // Análise das colunas de um bloco
    // ------------------------------------------------------------------

    /**
     * Identifica, para um bloco, as colunas (x) e o que cada uma representa.
     *
     * Método: os tokens do cabeçalho (Médica ¹/² ou acomodações) são centrados
     * nas células, então, quando a contagem bate, cada coluna de preço herda a
     * posição do seu token (1:1 em ordem). Em seguida os tokens de COPARTICIPAÇÃO
     * (centrados sobre o grupo) dividem as colunas em grupos pela posição.
     *
     * @return array{
     *   ok:bool, motivo:?string, odonto:array{promo:?float,valor:?float},
     *   grupos:array, colunas:array, faixas:array<int, float[]>, x_min:float, x_max:float
     * }
     */
    private function analisarBloco(array $bloco, string $tipo): array
    {
        $saida = ['ok' => false, 'motivo' => null, 'odonto' => ['promo' => null, 'valor' => null], 'grupos' => [], 'colunas' => [], 'faixas' => [], 'x_min' => 0, 'x_max' => 0, 'obs' => []];

        // 10 faixas, cada uma uma vez
        $porFaixa = [];
        foreach ($bloco['linhas'] as $linha) {
            if (isset($porFaixa[$linha['faixa']])) {
                $saida['motivo'] = 'Faixa etária repetida no bloco (linhas fundidas na extração).';
                return $saida;
            }
            $porFaixa[$linha['faixa']] = $linha['valores'];
        }
        $faltam = array_diff(range(1, 10), array_keys($porFaixa));
        if ($faltam) {
            $saida['motivo'] = 'Faixas ausentes no bloco: ' . implode(', ', array_map(fn ($f) => array_search($f, self::FAIXAS, true), $faltam)) . '.';
            return $saida;
        }
        ksort($porFaixa);

        // mesma quantidade de valores em todas as linhas
        $qtds = array_unique(array_map('count', $porFaixa));
        if (count($qtds) !== 1) {
            $saida['motivo'] = 'Linhas com quantidades diferentes de valores (' . implode('/', array_map('count', $porFaixa)) . ') - célula ilegível ou linha quebrada no PDF.';
            return $saida;
        }
        $n = (int) reset($qtds);
        if ($n === 0) {
            $saida['motivo'] = 'Nenhum valor em R$ nas linhas de faixa.';
            return $saida;
        }

        // colunas: valor por faixa + x (centro do número) mediano
        $colunas = [];
        for ($c = 0; $c < $n; $c++) {
            $xs = [];
            $vs = [];
            foreach ($porFaixa as $f => $vals) {
                $xs[] = $vals[$c]['x'];
                $vs[$f] = $vals[$c]['v'];
            }
            sort($xs);
            $colunas[$c] = ['x' => $xs[intdiv(count($xs), 2)], 'valores' => $vs, 'papel' => 'corpo', 'acom' => null, 'medica' => null];
        }

        // colunas finais constantes em todas as faixas = odonto (VALOR PROMO, VALOR)
        $constantes = [];
        for ($c = $n - 1; $c >= 0 && count($constantes) < 2; $c--) {
            $vs = array_values($colunas[$c]['valores']);
            if (count(array_unique(array_map(fn ($v) => round($v, 2), $vs))) === 1 && $vs[0] < 200) {
                array_unshift($constantes, $c);
            } else {
                break;
            }
        }
        if (count($constantes) === 2) {
            $saida['odonto'] = ['promo' => $colunas[$constantes[0]]['valores'][1], 'valor' => $colunas[$constantes[1]]['valores'][1]];
        } elseif (count($constantes) === 1) {
            $v = $colunas[$constantes[0]]['valores'][1];
            // sozinho, um valor baixo (< 30) só pode ser o VALOR PROMO; acima disso é o VALOR cheio do odonto
            $saida['odonto'] = $v < 30 ? ['promo' => $v, 'valor' => null] : ['promo' => null, 'valor' => $v];
        }
        foreach ($constantes as $c) {
            $colunas[$c]['papel'] = 'odonto';
        }

        // coluna Referência (plano sem copart, > R$ 1.500 na 1ª faixa)
        foreach ($colunas as $c => &$col) {
            if ($col['papel'] === 'corpo' && $col['valores'][1] > 1500) {
                $col['papel'] = 'referencia';
            }
        }
        unset($col);

        $idxCorpo = array_keys(array_filter($colunas, fn ($c) => $c['papel'] === 'corpo'));
        $idxNaoOdonto = array_keys(array_filter($colunas, fn ($c) => $c['papel'] !== 'odonto'));
        if (!$idxCorpo) {
            $saida['motivo'] = 'Bloco sem colunas de preço por faixa (só Referência / odonto).';
            return $saida;
        }

        $acomsTok = $medicaTok = $segsTok = $copartTok = [];
        foreach ($bloco['cabecalho'] as $lc) {
            $acomsTok  = array_merge($acomsTok, Texto::tokens($lc, self::RE_ACOM));
            $medicaTok = array_merge($medicaTok, Texto::tokens($lc, self::RE_MEDICA));
            $segsTok   = array_merge($segsTok, Texto::tokens($lc, self::RE_SEG));
            $copartTok = array_merge($copartTok, Texto::tokens($lc, self::RE_COPART));
        }

        // tokens à direita do último preço (odonto, tabela de reajuste) e à esquerda do primeiro não interessam
        $xMinRaw = min(array_map(fn ($c) => $colunas[$c]['x'], $idxNaoOdonto));
        $xMaxRaw = max(array_map(fn ($c) => $colunas[$c]['x'], $idxNaoOdonto));
        $dentro = fn (array $toks, float $folga) => array_values(array_filter($toks, fn ($t) => $t['x'] >= $xMinRaw - $folga && $t['x'] <= $xMaxRaw + $folga));
        $acomsTok  = $dentro($acomsTok, 12);
        $medicaTok = $dentro($medicaTok, 12);

        // 1:1 Médica x colunas de preço (Individual / Ambulatorial)
        if ($medicaTok && count($medicaTok) === count($idxCorpo)) {
            usort($medicaTok, fn ($a, $b) => $a['x'] <=> $b['x']);
            foreach ($idxCorpo as $k => $c) {
                $colunas[$c]['x'] = $medicaTok[$k]['x'];
                $colunas[$c]['medica'] = (int) (substr($medicaTok[$k]['tok'], -1) === '1' ? 1 : (substr($medicaTok[$k]['tok'], -1) === '2' ? 2 : 0));
            }
        } elseif ($medicaTok) {
            $saida['motivo'] = sprintf('%d colunas "Médica" no cabeçalho para %d colunas de preço.', count($medicaTok), count($idxCorpo));
            return $saida;
        }
        // sem linha ASSISTÊNCIA mas cada acomodação cobre 2 colunas: Médica¹/Médica² pela ordem (João Pessoa - Nosso Médico)
        $nRef = count($idxNaoOdonto) - count($idxCorpo);
        $paresPorOrdem = false;
        if ($acomsTok && !$medicaTok && $tipo !== self::TIPO_SUPER_SIMPLES
            && count($acomsTok) !== count($idxNaoOdonto)
            && (count($acomsTok) - $nRef) * 2 + $nRef === count($idxNaoOdonto)) {
            $paresPorOrdem = true;
        }
        // 1:1 acomodação x colunas (Super Simples, ou Individual sem linha ASSISTÊNCIA)
        if ($acomsTok && !$medicaTok && !$paresPorOrdem && count($acomsTok) === count($idxNaoOdonto)) {
            usort($acomsTok, fn ($a, $b) => $a['x'] <=> $b['x']);
            foreach ($idxNaoOdonto as $k => $c) {
                $colunas[$c]['x'] = $acomsTok[$k]['x'];
                $colunas[$c]['acom'] = $this->acomDoToken($acomsTok[$k]['tok']);
                $colunas[$c]['medica'] = 0;
            }
        } elseif (!$medicaTok && $acomsTok && !$paresPorOrdem && $tipo !== self::TIPO_AMBULATORIAL) {
            $saida['motivo'] = sprintf('%d acomodações no cabeçalho para %d colunas de preço (sem linha ASSISTÊNCIA).', count($acomsTok), count($idxNaoOdonto));
            return $saida;
        } elseif (!$medicaTok && !$acomsTok && $tipo !== self::TIPO_AMBULATORIAL) {
            $saida['motivo'] = 'Cabeçalho sem ACOMODAÇÃO nem ASSISTÊNCIA (Médica) acima do bloco.';
            return $saida;
        }
        if ($tipo === self::TIPO_AMBULATORIAL) {
            foreach ($idxCorpo as $c) {
                $colunas[$c]['acom'] = self::ACOM_SEM;
                $colunas[$c]['medica'] ??= 0;
            }
        }

        $saida['x_min'] = min(array_map(fn ($c) => $colunas[$c]['x'], $idxCorpo));
        $saida['x_max'] = max(array_map(fn ($c) => $colunas[$c]['x'], $idxCorpo));
        $xMin = min(array_map(fn ($c) => $colunas[$c]['x'], $idxNaoOdonto));
        $xMax = max(array_map(fn ($c) => $colunas[$c]['x'], $idxNaoOdonto));

        $xsCols = array_map(fn ($c) => $colunas[$c]['x'], $idxNaoOdonto);
        $copartTok = array_values(array_filter($copartTok, function ($t) use ($xMin, $xMax, $xsCols) {
            if ($t['x'] >= $xMin - 6 && $t['x'] <= $xMax + 6) {
                return true;
            }
            foreach ($xsCols as $x) {
                if ($x >= $t['ini'] && $x <= $t['fim']) {
                    return true;
                }
            }

            return false;
        }));
        if (!$copartTok) {
            $saida['motivo'] = 'Cabeçalho COPARTICIPAÇÃO não encontrado acima do bloco.';
            return $saida;
        }
        usort($copartTok, fn ($a, $b) => $a['x'] <=> $b['x']);

        // ---- células: cada acomodação do cabeçalho ocupa 1 coluna (valor único) ou 2 (Médica¹ e Médica²); Referência ocupa 1
        $temMedica = (bool) $medicaTok || $paresPorOrdem;
        $porCelula = $temMedica ? 2 : 1;
        if ($paresPorOrdem) {
            $saida['obs'][] = 'Linha ASSISTÊNCIA ausente no PDF; Médica¹ e Médica² assumidas pela ordem das colunas (conferir).';
        }
        $colsOrd = $idxNaoOdonto;
        usort($colsOrd, fn ($a, $b) => $colunas[$a]['x'] <=> $colunas[$b]['x']);
        usort($acomsTok, fn ($a, $b) => $a['x'] <=> $b['x']);
        $celulas = [];
        $acomDeduzida = false;
        if ($acomsTok) {
            $k = 0;
            foreach ($acomsTok as $t) {
                if ($k >= count($colsOrd)) {
                    $saida['motivo'] = sprintf('%d acomodações no cabeçalho para %d colunas de preço.', count($acomsTok), count($colsOrd));
                    return $saida;
                }
                $c = $colsOrd[$k];
                if ($colunas[$c]['papel'] === 'referencia') {
                    $celulas[] = ['acom' => $this->acomDoToken($t['tok']), 'cols' => [$c], 'ref' => true];
                    $k++;
                    continue;
                }
                $cols = array_slice($colsOrd, $k, $porCelula);
                foreach ($cols as $cc) {
                    if ($colunas[$cc]['papel'] !== 'corpo') {
                        $saida['motivo'] = 'Coluna Referência no meio de um par Médica¹/Médica² - alinhamento não reconhecido.';
                        return $saida;
                    }
                }
                if (count($cols) !== $porCelula) {
                    $saida['motivo'] = sprintf('%d acomodações no cabeçalho para %d colunas de preço.', count($acomsTok), count($colsOrd));
                    return $saida;
                }
                $celulas[] = ['acom' => $this->acomDoToken($t['tok']), 'cols' => $cols, 'ref' => false];
                $k += $porCelula;
            }
            if ($k !== count($colsOrd)) {
                $saida['motivo'] = sprintf('%d acomodações no cabeçalho para %d colunas de preço (sobraram colunas).', count($acomsTok), count($colsOrd));
                return $saida;
            }
        } else {
            // sem linha ACOMODAÇÃO: Ambulatorial (sempre S/ACOM) ou cabeçalho faltando (PLENO de algumas cidades) - acomodação deduzida por grupo
            $k = 0;
            while ($k < count($colsOrd)) {
                $c = $colsOrd[$k];
                if ($colunas[$c]['papel'] === 'referencia') {
                    $celulas[] = ['acom' => self::ACOM_ENFERMARIA, 'cols' => [$c], 'ref' => true];
                    $k++;
                    continue;
                }
                $cols = array_slice($colsOrd, $k, $porCelula);
                if (count($cols) !== $porCelula || array_filter($cols, fn ($cc) => $colunas[$cc]['papel'] !== 'corpo')) {
                    $saida['motivo'] = 'Colunas de preço não fecham pares Médica¹/Médica² (sem cabeçalho ACOMODAÇÃO).';
                    return $saida;
                }
                $celulas[] = ['acom' => $tipo === self::TIPO_AMBULATORIAL ? self::ACOM_SEM : null, 'cols' => $cols, 'ref' => false];
                $k += $porCelula;
                $acomDeduzida = $tipo !== self::TIPO_AMBULATORIAL;
            }
        }
        foreach ($celulas as &$cel) {
            $cel['x'] = array_sum(array_map(fn ($c) => $colunas[$c]['x'], $cel['cols'])) / count($cel['cols']);
        }
        unset($cel);

        // ---- grupos de coparticipação
        $grupos = [];
        foreach ($copartTok as $i => $t) {
            $grupos[$i] = [
                'copart'  => str_starts_with($t['tok'], 'SEM') ? 'SEM' : (str_ends_with($t['tok'], 'PARCIAL') ? 'PARCIAL' : 'TOTAL'),
                'x'       => $t['x'],
                'ini'     => $t['ini'],
                'fim'     => $t['fim'],
                'celulas' => [],
                'segs'    => [],
                'mapa'    => [],
                'colunas' => [],
            ];
        }
        $valida = function (array &$grupos) use ($celulas): ?string {
            foreach ($grupos as &$g) {
                if ($g['copart'] === 'SEM') {
                    foreach ($g['celulas'] as $ci) {
                        if (!$celulas[$ci]['ref']) {
                            return 'coluna de preço caiu sob o cabeçalho SEM COPARTICIPAÇÃO (Referência)';
                        }
                    }
                    continue;
                }
                // Referência (identificada pelo valor) não pertence a grupo de copart: descarta
                $g['celulas'] = array_values(array_filter($g['celulas'], fn ($ci) => !$celulas[$ci]['ref']));
                if (!$g['celulas']) {
                    return 'grupo "' . $g['copart'] . '" do cabeçalho sem colunas de preço embaixo';
                }
            }
            unset($g);

            return null;
        };
        // pré-atribuição por posição só para descobrir tokens de preço que cobrem apenas a Referência (ex.: "INTEGRADO" de Araraquara)
        $divisasPre = [];
        for ($i = 0; $i < count($grupos) - 1; $i++) {
            $divisasPre[$i] = ($grupos[$i]['fim'] + $grupos[$i + 1]['ini']) / 2;
        }
        $soRef = array_fill(0, count($grupos), true);
        foreach ($celulas as $cel) {
            $gi = count($divisasPre);
            foreach ($divisasPre as $i => $d) {
                if ($cel['x'] <= $d) {
                    $gi = $i;
                    break;
                }
            }
            if (!$cel['ref']) {
                $soRef[$gi] = false;
            }
        }
        $gruposPreco = array_keys(array_filter($grupos, fn ($g, $i) => $g['copart'] !== 'SEM' && !$soRef[$i], ARRAY_FILTER_USE_BOTH));
        if (!$gruposPreco) {
            $saida['motivo'] = 'Cabeçalho COPARTICIPAÇÃO só com SEM COPARTICIPAÇÃO acima do bloco.';
            return $saida;
        }

        // estratégia 1: pela ordem - reinício da sequência de acomodações (S/ACOM < ENF < APT) abre uma nova corrida;
        // corridas casam 1:1 com os grupos de preço, ou com as segmentações (AMB+HOSP e AMB+HOSP+OBST no mesmo grupo)
        $ordem = [self::ACOM_SEM => 0, self::ACOM_ENFERMARIA => 1, self::ACOM_APARTAMENTO => 2];
        $erro = 'acomodações deduzidas';
        if (!$acomDeduzida) {
            $corridas = [];
            $antAcom = null;
            foreach ($celulas as $ci => $cel) {
                if ($cel['ref']) {
                    $antAcom = null;
                    continue;
                }
                if ($antAcom === null || $ordem[$cel['acom']] <= $ordem[$antAcom]) {
                    $corridas[] = [];
                }
                $corridas[count($corridas) - 1][] = $ci;
                $antAcom = $cel['acom'];
            }
            $segsPreco = array_values(array_filter($dentro($segsTok, 12), fn ($t) => true));
            usort($segsPreco, fn ($a, $b) => $a['x'] <=> $b['x']);
            $tent = $grupos;
            $casou = false;
            if (count($corridas) === count($gruposPreco)) {
                foreach ($corridas as $k => $cis) {
                    $tent[$gruposPreco[$k]]['celulas'] = $cis;
                }
                $casou = true;
            } elseif (count($corridas) === count($segsPreco) && count($corridas) > count($gruposPreco)) {
                // agrupa as segmentações em sequências crescentes (AMB+HOSP -> AMB+HOSP+OBST); cada sequência é um grupo
                $seqs = [];
                $antObst = null;
                foreach ($segsPreco as $k => $sg) {
                    $obst = str_contains($sg['tok'], 'OBST');
                    if ($antObst === null || $antObst || !$obst) {
                        $seqs[] = [];
                    }
                    $seqs[count($seqs) - 1][] = $k;
                    $antObst = $obst;
                }
                if (count($seqs) === count($gruposPreco)) {
                    foreach ($seqs as $k => $idx) {
                        foreach ($idx as $ci) {
                            $tent[$gruposPreco[$k]]['celulas'] = array_merge($tent[$gruposPreco[$k]]['celulas'], $corridas[$ci]);
                        }
                    }
                    $casou = true;
                }
            }
            if ($casou) {
                foreach ($tent as $i => &$g) {
                    if ($g['copart'] !== 'SEM' && !in_array($i, $gruposPreco, true)) {
                        $g['copart'] = 'SEM';
                    }
                }
                unset($g);
                $erro = $valida($tent);
                if ($erro === null) {
                    $grupos = $tent;
                }
            } else {
                $erro = sprintf('%d sequências de acomodação para %d grupos de coparticipação', count($corridas), count($gruposPreco));
            }
        }
        // estratégia 2: pela posição - divisas no ponto médio entre tokens vizinhos de COPARTICIPAÇÃO
        if ($erro !== null) {
            foreach ($grupos as $i => &$g) {
                if ($g['copart'] !== 'SEM' && !in_array($i, $gruposPreco, true)) {
                    $g['copart'] = 'SEM'; // só Referência embaixo
                }
            }
            unset($g);
            $divisas = [];
            for ($i = 0; $i < count($grupos) - 1; $i++) {
                $divisas[$i] = ($grupos[$i]['fim'] + $grupos[$i + 1]['ini']) / 2;
            }
            $tent = $grupos;
            foreach ($celulas as $ci => $cel) {
                $gi = count($divisas);
                foreach ($divisas as $i => $d) {
                    if ($cel['x'] <= $d) {
                        $gi = $i;
                        break;
                    }
                }
                $tent[$gi]['celulas'][] = $ci;
            }
            $erro2 = $valida($tent);
            if ($erro2 !== null) {
                $saida['motivo'] = 'Colunas não casam com o cabeçalho COPARTICIPAÇÃO (pela ordem: ' . $erro . '; pela posição: ' . $erro2 . ').';
                return $saida;
            }
            $grupos = $tent;
        }
        foreach ($dentro($segsTok, 12) as $t) {
            // segmentação -> grupo pela posição (só interessa para distinguir AMB+HOSP de AMB+HOSP+OBST)
            $melhor = null;
            foreach ($grupos as $gi => $g) {
                if ($g['copart'] === 'SEM' || !$g['celulas']) {
                    continue;
                }
                $xs = array_map(fn ($ci) => $celulas[$ci]['x'], $g['celulas']);
                $d = $t['x'] < min($xs) ? min($xs) - $t['x'] : ($t['x'] > max($xs) ? $t['x'] - max($xs) : 0);
                if ($melhor === null || $d < $melhor[0]) {
                    $melhor = [$d, $gi];
                }
            }
            if ($melhor !== null) {
                $grupos[$melhor[1]]['segs'][] = ['x' => $t['x'], 'obst' => str_contains($t['tok'], 'OBST')];
            }
        }

        // ---- por grupo: acomodações deduzidas, segmentação escolhida, mapa coluna -> (acom, Médica)
        foreach ($grupos as $i => $g) {
            if ($g['copart'] === 'SEM') {
                continue;
            }
            $cels = array_map(fn ($ci) => $celulas[$ci], $g['celulas']);
            if ($acomDeduzida) {
                $q = count($cels);
                if ($q === 2) {
                    $cels[0]['acom'] = self::ACOM_ENFERMARIA;
                    $cels[1]['acom'] = self::ACOM_APARTAMENTO;
                } elseif ($q === 1) {
                    $cels[0]['acom'] = self::ACOM_ENFERMARIA;
                } else {
                    $saida['motivo'] = sprintf('Grupo "%s" sem cabeçalho ACOMODAÇÃO e com %d acomodações.', $g['copart'], $q);
                    return $saida;
                }
                $grupos[$i]['acom_deduzida'] = true;
            }
            // Médica¹/Médica² por célula (do índice do token; sem índice, pela ordem)
            foreach ($cels as $cel) {
                if (!$temMedica) {
                    continue;
                }
                $meds = array_map(fn ($c) => $colunas[$c]['medica'] ?? 0, $cel['cols']);
                if ($meds === [0, 0]) {
                    $colunas[$cel['cols'][0]]['medica'] = 1;
                    $colunas[$cel['cols'][1]]['medica'] = 2;
                } elseif (!in_array($meds, [[1, 2], [2, 1]], true)) {
                    $saida['motivo'] = sprintf('Grupo "%s": %s com Médica %s em vez de ¹ e ².', $g['copart'], $this->nomeAcom($cel['acom']), implode('/', $meds));
                    return $saida;
                }
            }
            // corridas dentro do grupo (AMB+HOSP e AMB+HOSP+OBST lado a lado): usa a com OBSTETRÍCIA
            $corridas = [[]];
            foreach ($cels as $k => $cel) {
                if ($k > 0 && $ordem[$cel['acom']] <= $ordem[$cels[$k - 1]['acom']]) {
                    $corridas[] = [];
                }
                $corridas[count($corridas) - 1][] = $cel;
            }
            $usar = 0;
            if (count($corridas) > 1) {
                $segsOrd = $g['segs'];
                usort($segsOrd, fn ($a, $b) => $a['x'] <=> $b['x']);
                $obst = array_keys(array_filter($segsOrd, fn ($sg) => $sg['obst']));
                if (count($segsOrd) === count($corridas) && count($obst) === 1) {
                    $usar = $obst[0];
                } else {
                    $usar = count($corridas) - 1;
                    $grupos[$i]['aviso'] = 'Duas segmentações no grupo; usada a última (AMB+HOSP+OBST não localizado no cabeçalho).';
                }
                $grupos[$i]['obs'] = 'Tabela com duas segmentações; usada AMB+HOSP+OBST.';
            } elseif ($g['segs'] && !array_filter($g['segs'], fn ($sg) => $sg['obst'])) {
                $grupos[$i]['aviso'] = 'Segmentação sem OBSTETRÍCIA (AMB+HOSP) - única existente na tabela.';
            }
            $mapa = [];
            $vistos = [];
            foreach ($corridas[$usar] as $cel) {
                if (in_array($cel['acom'], $vistos, true)) {
                    $saida['motivo'] = sprintf('Grupo "%s" com a acomodação %s repetida.', $g['copart'], $this->nomeAcom($cel['acom']));
                    return $saida;
                }
                $vistos[] = $cel['acom'];
                foreach ($cel['cols'] as $c) {
                    $mapa[] = ['col' => $c, 'acom' => $cel['acom'], 'medica' => $colunas[$c]['medica'] ?? 0];
                    $grupos[$i]['colunas'][] = $c;
                }
            }
            $grupos[$i]['mapa'] = $mapa;
        }

        $saida['ok'] = true;
        $saida['grupos'] = $grupos;
        $saida['colunas'] = $colunas;
        $saida['faixas'] = $porFaixa;

        return $saida;
    }

    private function acomDoToken(string $tok): int
    {
        return match (true) {
            str_starts_with($tok, 'ENFERM') => self::ACOM_ENFERMARIA,
            str_starts_with($tok, 'APART')  => self::ACOM_APARTAMENTO,
            default                         => self::ACOM_SEM,
        };
    }

    // ------------------------------------------------------------------
    // Títulos
    // ------------------------------------------------------------------

    private function deduzirTitulos(array &$blocos, array $norm, string $tipo, array &$avisos): void
    {
        if ($tipo === self::TIPO_AMBULATORIAL) {
            foreach ($blocos as &$b) {
                if (!$b['titulos']) {
                    $b['titulos'] = [['nome' => 'NOSSO PLANO AMBULATORIAL', 'x' => 0, 'ini' => 0, 'fim' => 0, 'deduzido' => true]];
                }
            }

            return;
        }

        $semTitulo = array_keys(array_filter($blocos, fn ($b) => !$b['titulos']));
        if (!$semTitulo) {
            return;
        }
        $legenda = $this->legendaProdutos($norm);
        $usados = [];
        foreach ($blocos as $b) {
            foreach ($b['titulos'] as $t) {
                $usados[] = $t['nome'];
            }
        }
        $livres = array_values(array_filter($legenda, fn ($n) => !in_array($n, $usados, true)));
        if (count($livres) === count($semTitulo)) {
            foreach ($semTitulo as $k => $i) {
                $blocos[$i]['titulos'] = [['nome' => $livres[$k], 'x' => 0, 'ini' => 0, 'fim' => 0, 'deduzido' => true]];
            }
        } else {
            $avisos[] = 'Bloco(s) sem título e legenda da página não permitiu deduzir o produto (legenda: ' . (implode(', ', $legenda) ?: 'nenhuma') . ').';
        }
    }

    /** Produtos citados na legenda da página, na ordem ("Os preços contidos na tabela dos produtos ..." ou "PLANO  NOSSO PLANO  MIX"). */
    private function legendaProdutos(array $norm): array
    {
        foreach ($norm as $l) {
            if (str_contains($l, 'PRECOS CONTIDOS NA TABELA') && preg_match_all('/"([A-Z \-]+?)"/', $l, $m)) {
                $nomes = [];
                foreach ($m[1] as $nome) {
                    $tok = Texto::tokens($nome, '/' . self::RE_TITULO . '/');
                    if ($tok) {
                        $nomes[] = $this->nomeTitulo($tok[0]['tok']);
                    }
                }
                if ($nomes) {
                    return array_values(array_unique($nomes));
                }
            }
        }
        foreach ($norm as $l) {
            [$str] = Texto::semEspacos($l);
            if (preg_match('/^PLANO((?:' . self::RE_TITULO . ')+)(?:TX|$|R\$)/', $str, $m)) {
                preg_match_all('/' . self::RE_TITULO . '/', $m[1], $mm);

                return array_values(array_unique(array_map([$this, 'nomeTitulo'], $mm[0])));
            }
        }

        return [];
    }

    // ------------------------------------------------------------------
    // Registros
    // ------------------------------------------------------------------

    /**
     * Converte a análise de um bloco em um ou mais "blocos de saída" (um por produto),
     * cada um com plano_id, registros e pendências.
     */
    private function gerarRegistros(array $bloco, array $analise, string $tipo, ?float $promo, ?float $valorOdonto, array $todosBlocos): array
    {
        $titulos = $bloco['titulos'];

        // títulos fora da faixa horizontal das colunas são texto da declaração ao lado; nomes repetidos contam uma vez
        if ($analise['ok'] && count($titulos) > 1) {
            $dentro = array_values(array_filter($titulos, fn ($t) => !empty($t['deduzido']) || ($t['x'] >= $analise['x_min'] - 30 && $t['x'] <= $analise['x_max'] + 30)));
            if ($dentro) {
                $titulos = $dentro;
            }
        }
        $vistos = [];
        $titulos = array_values(array_filter($titulos, function ($t) use (&$vistos) {
            if (in_array($t['nome'], $vistos, true)) {
                return false;
            }
            $vistos[] = $t['nome'];

            return true;
        }));
        usort($titulos, fn ($a, $b) => $a['x'] <=> $b['x']);
        $nomes = array_map(fn ($t) => $t['nome'], $titulos);

        if (!$analise['ok'] || !$nomes) {
            $nome = implode(' / ', $nomes) ?: '(sem título)';

            return [[
                'titulo'     => $nome,
                'plano_id'   => $nomes ? $this->planoDoTitulo($nomes[0], $tipo, $todosBlocos) : null,
                'registros'  => [],
                'pendencias' => [$analise['ok'] ? 'Produto do bloco não identificado (sem título no PDF e legenda não ajudou).' : $analise['motivo']],
                'alertas'    => [],
                'obs'        => [],
                'ignorado'   => false,
            ]];
        }

        // grupos -> título (por posição, quando há mais de um título na mesma linha)
        $gruposPorTitulo = [];
        if (count($titulos) === 1) {
            $gruposPorTitulo[0] = array_keys($analise['grupos']);
        } else {
            $divisas = [];
            for ($i = 0; $i < count($titulos) - 1; $i++) {
                $divisas[$i] = ($titulos[$i]['fim'] + $titulos[$i + 1]['ini']) / 2;
            }
            foreach ($analise['grupos'] as $gi => $g) {
                if ($g['copart'] === 'SEM' || empty($g['colunas'])) {
                    continue;
                }
                $xs = array_map(fn ($c) => $analise['colunas'][$c]['x'], $g['colunas']);
                $xg = array_sum($xs) / count($xs);
                $ti = count($divisas);
                foreach ($divisas as $i => $d) {
                    if ($xg <= $d) {
                        $ti = $i;
                        break;
                    }
                }
                $gruposPorTitulo[$ti][] = $gi;
            }
        }

        $saida = [];
        foreach ($nomes as $ti => $nome) {
            $planoId = $this->planoDoTitulo($nome, $tipo, $todosBlocos);
            $item = [
                'titulo'     => $nome,
                'plano_id'   => $planoId,
                'registros'  => [],
                'pendencias' => [],
                'alertas'    => [],
                'obs'        => [],
                'bases'      => [], // Médica¹ dos registros cujo preço COM odonto não pôde ser calculado
                'ignorado'   => $planoId === null,
            ];
            if (!empty($titulos[$ti]['deduzido'])) {
                $item['obs'][] = 'Título não impresso acima do bloco; produto deduzido pela legenda da página.';
            }
            foreach ($analise['obs'] as $o) {
                $item['alertas'][] = $o;
            }
            if ($planoId === null) {
                $item['pendencias'][] = $nome === 'MIX' ? 'Produto MIX não entra (decisão do Richard).' : 'Produto "' . $nome . '" não entra na importação (sem plano correspondente).';
                $saida[] = $item;
                continue;
            }

            if (!empty($titulos[$ti]['titulo_pdf']) && Texto::chave($titulos[$ti]['titulo_pdf']) !== $nome) {
                $item['titulo_pdf'] = $titulos[$ti]['titulo_pdf'];
            }
            $gruposDoTitulo = array_values(array_filter($gruposPorTitulo[$ti] ?? [], fn ($gi) => $analise['grupos'][$gi]['copart'] !== 'SEM' && $analise['grupos'][$gi]['celulas']));
            if (!$gruposDoTitulo && count($titulos) > 1) {
                $item['ignorado'] = true;
                $item['obs'][] = 'Só a coluna Referência (plano sem coparticipação) aparece sob este título; nada a importar.';
                $saida[] = $item;
                continue;
            }

            $copartsVistos = [];
            foreach ($gruposDoTitulo as $gi) {
                $g = $analise['grupos'][$gi];
                if ($g['copart'] === 'SEM') {
                    continue;
                }
                $copart = $g['copart'] === 'PARCIAL' ? self::COPART_PARCIAL : self::COPART_TOTAL;
                if (in_array($copart, $copartsVistos, true)) {
                    $item['pendencias'][] = 'Dois grupos "' . $g['copart'] . '" atribuídos ao mesmo produto - provável segundo produto lado a lado sem título legível.';
                    $item['registros'] = [];
                    break;
                }
                $copartsVistos[] = $copart;
                if (!empty($g['aviso'])) {
                    $item['alertas'][] = $g['aviso'];
                }
                if (!empty($g['obs'])) {
                    $item['obs'][] = $g['obs'];
                }
                if (!empty($g['acom_deduzida'])) {
                    $item['alertas'][] = 'Cabeçalho ACOMODAÇÃO ausente no grupo ' . $g['copart'] . '; acomodações deduzidas (ENF/APT).';
                }

                $porAcom = [];
                foreach ($g['mapa'] as $m) {
                    $porAcom[$m['acom']][$m['medica']] = $analise['colunas'][$m['col']]['valores'];
                }
                foreach ($porAcom as $acom => $cols) {
                    $semOd = $cols[2] ?? $cols[0] ?? null;  // Médica² (ou valor único)
                    $base  = $cols[1] ?? $cols[0] ?? null;  // Médica¹ (ou valor único)
                    if ($semOd === null || $base === null) {
                        $item['pendencias'][] = 'Colunas Médica incompletas para ' . $this->nomeAcom($acom) . '.';
                        continue;
                    }
                    foreach ($analise['faixas'] as $f => $_) {
                        $item['registros'][] = ['acomodacao_id' => $acom, 'faixa_etaria_id' => $f, 'coparticipacao' => $copart, 'odonto' => 0, 'valor' => round($semOd[$f], 2)];
                        $v1 = $this->valorComOdonto($base[$f], $tipo, $promo, $valorOdonto, $pendencia);
                        if ($v1 === null) {
                            if ($pendencia && !in_array($pendencia, $item['pendencias'], true)) {
                                $item['pendencias'][] = $pendencia;
                            }
                            $item['bases'][] = ['acomodacao_id' => $acom, 'faixa_etaria_id' => $f, 'coparticipacao' => $copart, 'valor' => round($base[$f], 2)];
                        } else {
                            $item['registros'][] = ['acomodacao_id' => $acom, 'faixa_etaria_id' => $f, 'coparticipacao' => $copart, 'odonto' => 1, 'valor' => $v1];
                        }
                    }
                    if (isset($cols[1], $cols[2]) && $cols[1][1] >= $cols[2][1]) {
                        $item['alertas'][] = 'Médica¹ não é menor que Médica² em ' . $this->nomeAcom($acom) . ' (' . $g['copart'] . ').';
                    }
                }
            }

            if (!$item['registros'] && !$item['pendencias']) {
                $item['pendencias'][] = 'Nenhuma coluna de preço atribuída a este produto.';
            }

            // Super Simples: acomodação ausente no PDF fica 0,00 (regra do Richard: manter zero quando não tem valor)
            if ($tipo === self::TIPO_SUPER_SIMPLES && $item['registros'] && !$item['pendencias']) {
                $acomsPresentes = array_unique(array_column($item['registros'], 'acomodacao_id'));
                foreach ([self::ACOM_APARTAMENTO, self::ACOM_ENFERMARIA, self::ACOM_SEM] as $acom) {
                    if (in_array($acom, $acomsPresentes, false)) {
                        continue;
                    }
                    foreach (array_unique($copartsVistos) as $copart) {
                        foreach (range(1, 10) as $f) {
                            foreach ([0, 1] as $od) {
                                $item['registros'][] = ['acomodacao_id' => $acom, 'faixa_etaria_id' => $f, 'coparticipacao' => $copart, 'odonto' => $od, 'valor' => 0.0];
                            }
                        }
                    }
                    $item['obs'][] = $this->nomeAcom($acom) . ' não existe neste PDF; gravada como 0,00.';
                }
            }

            $item['alertas'] = array_values(array_unique(array_merge($item['alertas'], $this->validarRegistros($item['registros']))));
            $item['obs'] = array_values(array_unique($item['obs']));
            $saida[] = $item;
        }

        return $saida;
    }

    /**
     * O mesmo plano em dois blocos da página (Feira: "NOSSO PLANO - FRANQUIA" AMB+HOSP e AMB+HOSP+OBST):
     * fica o bloco com OBSTETRÍCIA; se não der para decidir, os dois viram pendência.
     */
    private function resolverDuplicados(array &$blocos): void
    {
        $porPlano = [];
        foreach ($blocos as $i => $b) {
            if ($b['plano_id'] !== null && $b['registros']) {
                $porPlano[$b['plano_id']][] = $i;
            }
        }
        foreach ($porPlano as $idx) {
            if (count($idx) < 2) {
                continue;
            }
            $semObst = fn ($i) => (bool) array_filter($blocos[$i]['alertas'], fn ($a) => str_contains($a, 'sem OBSTETR'));
            $comObst = array_values(array_filter($idx, fn ($i) => !$semObst($i)));
            if (count($comObst) === 1) {
                foreach ($idx as $i) {
                    if ($i !== $comObst[0]) {
                        $blocos[$i]['ignorado'] = true;
                        $blocos[$i]['registros'] = [];
                        $blocos[$i]['obs'][] = 'Mesmo produto aparece duas vezes na página; usada a tabela AMB+HOSP+OBST do outro bloco.';
                    }
                }
            } else {
                foreach ($idx as $i) {
                    $blocos[$i]['registros'] = [];
                    $blocos[$i]['pendencias'][] = 'Mesmo produto aparece em mais de um bloco da página e não foi possível escolher.';
                }
            }
        }
    }

    private function valorComOdonto(float $base, string $tipo, ?float $promo, ?float $valorOdonto, ?string &$pendencia): ?float
    {
        $pendencia = null;
        if ($base <= 0) {
            return 0.0;
        }
        if ($promo !== null) {
            return round($base + $promo, 2);
        }
        if ($tipo !== self::TIPO_SUPER_SIMPLES && $valorOdonto !== null) {
            return round($base + $valorOdonto, 2);
        }
        $pendencia = 'Preço COM odonto não calculado: a página não traz VALOR PROMO (nem VALOR) do plano odontológico.';

        return null;
    }

    /** Verificações de sanidade: crescente por faixa, APT > ENF, PARCIAL > TOTAL. */
    private function validarRegistros(array $registros): array
    {
        $alertas = [];
        $idx = [];
        foreach ($registros as $r) {
            $idx[$r['coparticipacao']][$r['odonto']][$r['acomodacao_id']][$r['faixa_etaria_id']] = $r['valor'];
        }
        foreach ($idx as $cp => $porOd) {
            foreach ($porOd as $od => $porAcom) {
                foreach ($porAcom as $acom => $faixas) {
                    ksort($faixas);
                    $ant = null;
                    foreach ($faixas as $f => $v) {
                        if ($ant !== null && $v > 0 && $v < $ant - 0.001) {
                            $alertas[] = sprintf('Valor cai da faixa %d para a %d (%s, %s, odonto %d).', $f - 1, $f, $this->nomeAcom($acom), $cp ? 'copart total' : 'copart parcial', $od);
                            break;
                        }
                        $ant = $v;
                    }
                }
                if (isset($porAcom[self::ACOM_APARTAMENTO][1], $porAcom[self::ACOM_ENFERMARIA][1])
                    && $porAcom[self::ACOM_APARTAMENTO][1] > 0 && $porAcom[self::ACOM_ENFERMARIA][1] > 0
                    && $porAcom[self::ACOM_APARTAMENTO][1] <= $porAcom[self::ACOM_ENFERMARIA][1]) {
                    $alertas[] = sprintf('Apartamento não é mais caro que Enfermaria (%s, odonto %d).', $cp ? 'copart total' : 'copart parcial', $od);
                }
            }
        }
        if (isset($idx[0], $idx[1])) {
            foreach ($idx[0][0] ?? [] as $acom => $faixas) {
                if (isset($idx[1][0][$acom][1]) && $faixas[1] > 0 && $idx[1][0][$acom][1] >= $faixas[1]) {
                    $alertas[] = sprintf('Copart parcial não é mais cara que copart total (%s).', $this->nomeAcom($acom));
                }
            }
        }

        return array_values(array_unique($alertas));
    }

    public function nomeAcom(int $acom): string
    {
        return [self::ACOM_APARTAMENTO => 'Apartamento', self::ACOM_ENFERMARIA => 'Enfermaria', self::ACOM_SEM => 'Sem acomodação'][$acom] ?? (string) $acom;
    }

    private function planoDoTitulo(string $nome, string $tipo, array $todosBlocos): ?int
    {
        if ($tipo === self::TIPO_SUPER_SIMPLES && $nome === 'NOSSO PLANO') {
            // Teresina: existe "NOSSO PLANO - MUNICIPAL" (= plano 5) e um "NOSSO PLANO" comum que não entra
            foreach ($todosBlocos as $b) {
                foreach ($b['titulos'] as $t) {
                    if ($t['nome'] === 'NOSSO PLANO MUNICIPAL') {
                        return null;
                    }
                }
            }
        }

        return self::PLANOS[$tipo][$nome] ?? null;
    }

    // ------------------------------------------------------------------
    // Grade de coparticipação (tabela pdf)
    // ------------------------------------------------------------------

    /**
     * Lê as linhas "Consultas Eletivas ... Demais Terapias". Cada célula é "-",
     * "40,00%", "Limitado a R$ x" ou "Valor fixo R$ x"; as células vêm aos pares
     * (percentual, valor) por grupo de coparticipação: [parcial, total] ou
     * [NM parcial, NM total, DEMAIS parcial, DEMAIS total].
     *
     * @return array<string, array{nosso_medico:?array, demais:?array}> por procedimento:
     *         cada grupo = ['parcial' => ['pct'=>?, 'valor'=>?float], 'total' => [...]]
     */
    private function lerGrade(array $norm): array
    {
        $grade = [];
        foreach ($norm as $l) {
            foreach (self::PROCEDIMENTOS as $rotulo => $campo) {
                $pos = strpos($l, $rotulo);
                if ($pos === false || isset($grade[$campo])) {
                    continue;
                }
                $resto = substr($l, $pos + strlen($rotulo));
                $resto = (string) preg_replace(['/VALOR\s+FIXO\s+R\$\s*/', '/LIMITADO\s+A\s+R\$\s*/', '/(\d),(\d\d)\s*%/'], ['VALOR FIXO R$ ', 'LIMITADO A R$ ', '$1,$2%'], $resto);
                $celulas = preg_split('/\s{2,}/', trim($resto)) ?: [];
                $celulas = array_values(array_filter($celulas, fn ($c) => $c !== ''));
                // células válidas: "-", "NN,NN%", "LIMITADO A R$ x", "VALOR FIXO R$ x"
                $validas = [];
                foreach ($celulas as $c) {
                    if ($c === '-' || preg_match('/^\d{1,3},\d{2}%$/', $c) || preg_match('/^(LIMITADO A|VALOR FIXO)\s+R\$\s*[\d.,]+$/', $c)) {
                        $validas[] = $c;
                    } else {
                        break; // texto da declaração ao lado encerra a grade
                    }
                }
                if (count($validas) % 2 !== 0 || !$validas) {
                    continue;
                }
                $pares = [];
                for ($i = 0; $i < count($validas); $i += 2) {
                    $pares[] = ['pct' => $validas[$i] === '-' ? null : $validas[$i], 'valor' => $this->valorCelula($validas[$i + 1])];
                }
                if (count($pares) === 4) {
                    $grade[$campo] = ['nosso_medico' => ['parcial' => $pares[0], 'total' => $pares[1]], 'demais' => ['parcial' => $pares[2], 'total' => $pares[3]]];
                } elseif (count($pares) === 2) {
                    $grade[$campo] = ['nosso_medico' => null, 'demais' => ['parcial' => $pares[0], 'total' => $pares[1]]];
                }
            }
        }

        return $grade;
    }

    private function valorCelula(string $c): ?float
    {
        if (preg_match('/R\$\s*(\d{1,3}(?:\.\d{3})*,\d{2}|\d+,\d{2})/', $c, $m)) {
            return Texto::dinheiro($m[1]);
        }

        return null;
    }
}
