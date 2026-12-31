<?php

use App\Services\HapvidaImportacao\PaginaParser;
use App\Services\HapvidaImportacao\PdfTexto;
use App\Services\HapvidaImportacao\Texto;

/**
 * Parser das páginas dos PDFs de preço da Hapvida (fixtures = texto do pdftotext -table
 * dos PDFs de exemplo 01/07/2026–30/09/2026, usados SÓ para validar o formato).
 */
function paginaHapvida(string $fixture): array
{
    return (new PaginaParser())->parse(file_get_contents(__DIR__ . '/../Fixtures/hapvida/' . $fixture . '.txt'), 1, null);
}

function blocoHapvida(array $pagina, int $planoId): array
{
    foreach ($pagina['blocos'] as $b) {
        if ($b['plano_id'] === $planoId && !$b['ignorado']) {
            return $b;
        }
    }
    throw new RuntimeException("Bloco do plano {$planoId} não encontrado");
}

function valorHapvida(array $bloco, int $acom, int $copart, int $odonto, int $faixa): ?float
{
    foreach ($bloco['registros'] as $r) {
        if ($r['acomodacao_id'] === $acom && $r['coparticipacao'] === $copart && $r['odonto'] === $odonto && $r['faixa_etaria_id'] === $faixa) {
            return $r['valor'];
        }
    }
    return null;
}

test('Texto: normalização e dinheiro', function () {
    expect(Texto::normalizar('Nosso Médico - João Pessoa'))->toBe('NOSSO MEDICO - JOAO PESSOA')
        ->and(Texto::dinheiro('1.234,56'))->toBe(1234.56)
        ->and(Texto::dinheiro('R$ 45,79'))->toBe(45.79)
        ->and(Texto::moeda(1516.4))->toBe('1.516,40');
});

test('Individual Recife: cidade, tipo, planos 1 e 23, odonto = Médica¹ + VALOR PROMO, MIX ignorado', function () {
    $p = paginaHapvida('ind-recife');
    expect($p['cidade'])->toBe('RECIFE')->and($p['uf'])->toBe('PE')
        ->and($p['tipo'])->toBe(PaginaParser::TIPO_INDIVIDUAL)
        ->and($p['promo'])->toBe(24.5)->and($p['valor_odonto'])->toBe(75.84);

    $np = blocoHapvida($p, 1);
    expect($np['registros'])->toHaveCount(80)->and($np['pendencias'])->toBe([]);
    // Apartamento, copart parcial, faixa 00-18: Médica² = 508,26 (sem odonto); Médica¹ 482,76 + 24,50 = 507,26 (com odonto)
    expect(valorHapvida($np, PaginaParser::ACOM_APARTAMENTO, PaginaParser::COPART_PARCIAL, 0, 1))->toBe(508.26)
        ->and(valorHapvida($np, PaginaParser::ACOM_APARTAMENTO, PaginaParser::COPART_PARCIAL, 1, 1))->toBe(507.26)
        ->and(valorHapvida($np, PaginaParser::ACOM_ENFERMARIA, PaginaParser::COPART_TOTAL, 0, 1))->toBe(251.97);

    $nm = blocoHapvida($p, 23);
    expect($nm['registros'])->toHaveCount(80)
        ->and(valorHapvida($nm, PaginaParser::ACOM_ENFERMARIA, PaginaParser::COPART_PARCIAL, 0, 1))->toBe(299.05);

    $mix = collect($p['blocos'])->firstWhere('titulo', 'MIX');
    expect($mix['ignorado'])->toBeTrue()->and($mix['plano_id'])->toBeNull();
});

test('Individual: valores crescem por faixa e Apartamento > Enfermaria, parcial > total', function () {
    $np = blocoHapvida(paginaHapvida('ind-recife'), 1);
    foreach ([PaginaParser::COPART_PARCIAL, PaginaParser::COPART_TOTAL] as $c) {
        $anterior = 0;
        foreach (range(1, 10) as $f) {
            $v = valorHapvida($np, PaginaParser::ACOM_ENFERMARIA, $c, 0, $f);
            expect($v)->toBeGreaterThanOrEqual($anterior);
            $anterior = $v;
            expect(valorHapvida($np, PaginaParser::ACOM_APARTAMENTO, $c, 0, $f))->toBeGreaterThan($v);
        }
    }
    expect(valorHapvida($np, PaginaParser::ACOM_ENFERMARIA, PaginaParser::COPART_PARCIAL, 0, 5))
        ->toBeGreaterThan(valorHapvida($np, PaginaParser::ACOM_ENFERMARIA, PaginaParser::COPART_TOTAL, 0, 5));
});

test('Super Simples Recife: planos 5 e 24 com S/ACOM, odonto = valor + VALOR PROMO 23,25, adesão 20', function () {
    $p = paginaHapvida('ss-recife');
    expect($p['tipo'])->toBe(PaginaParser::TIPO_SUPER_SIMPLES)->and($p['promo'])->toBe(23.25)->and($p['adesao'])->toBe(20.0);

    $np = blocoHapvida($p, 5);
    expect($np['registros'])->toHaveCount(120)
        ->and(valorHapvida($np, PaginaParser::ACOM_APARTAMENTO, PaginaParser::COPART_PARCIAL, 0, 1))->toBe(371.35)
        ->and(valorHapvida($np, PaginaParser::ACOM_APARTAMENTO, PaginaParser::COPART_PARCIAL, 1, 1))->toBe(394.6)
        ->and(valorHapvida($np, PaginaParser::ACOM_SEM, PaginaParser::COPART_TOTAL, 0, 1))->toBe(139.0)
        ->and(valorHapvida($np, PaginaParser::ACOM_SEM, PaginaParser::COPART_TOTAL, 1, 1))->toBe(162.25);

    // Nosso Médico SS não tem S/ACOM na página: fica 0,00 (decisão: manter zero quando não tem valor)
    $nm = blocoHapvida($p, 24);
    expect($nm['registros'])->toHaveCount(120)
        ->and(valorHapvida($nm, PaginaParser::ACOM_SEM, PaginaParser::COPART_PARCIAL, 0, 1))->toBe(0.0)
        ->and(valorHapvida($nm, PaginaParser::ACOM_ENFERMARIA, PaginaParser::COPART_PARCIAL, 0, 1))->toBe(211.06);
});

test('Ambulatorial Recife: plano 1, só Sem acomodação, odonto com promo própria (3,85)', function () {
    $p = paginaHapvida('amb-recife');
    expect($p['tipo'])->toBe(PaginaParser::TIPO_AMBULATORIAL)->and($p['promo'])->toBe(3.85);
    $b = blocoHapvida($p, 1);
    expect($b['registros'])->toHaveCount(40)
        ->and(collect($b['registros'])->pluck('acomodacao_id')->unique()->all())->toBe([PaginaParser::ACOM_SEM])
        ->and(valorHapvida($b, PaginaParser::ACOM_SEM, PaginaParser::COPART_TOTAL, 0, 1))->toBe(132.32)
        ->and(valorHapvida($b, PaginaParser::ACOM_SEM, PaginaParser::COPART_TOTAL, 1, 1))->toBe(131.32);
});

test('grade de coparticipação: 6 procedimentos, Nosso Médico separado dos demais (SS Recife)', function () {
    $g = paginaHapvida('ss-recife')['grade'];
    expect(array_keys($g))->toBe(['consultas_eletivas', 'consultas_de_urgencia', 'exames_simples', 'exames_complexos', 'terapias_especiais', 'demais_terapias'])
        ->and($g['consultas_eletivas']['demais']['total']['valor'])->toBe(25.42)
        ->and($g['consultas_eletivas']['demais']['parcial']['valor'])->toBeNull()
        ->and($g['consultas_eletivas']['nosso_medico']['total']['valor'])->toBe(40.0)
        ->and($g['exames_simples']['demais']['total']['valor'])->toBe(45.79)
        ->and($g['terapias_especiais']['demais']['parcial']['valor'])->toBe(78.87)
        ->and($g['demais_terapias']['demais']['total']['valor'])->toBe(24.27);

    $amb = paginaHapvida('amb-recife')['grade'];
    expect($amb['consultas_eletivas']['nosso_medico'])->toBeNull()
        ->and($amb['consultas_eletivas']['demais']['total']['valor'])->toBe(25.42);
});

test('Uberaba Individual: tabela sem promoção usa o VALOR cheio do odonto (75,84)', function () {
    $p = paginaHapvida('ind-uberaba');
    expect($p['promo'])->toBeNull()->and($p['valor_odonto'])->toBe(75.84);
    $np = blocoHapvida($p, 1);
    expect(valorHapvida($np, PaginaParser::ACOM_ENFERMARIA, PaginaParser::COPART_PARCIAL, 0, 1))->toBe(290.55)
        ->and(valorHapvida($np, PaginaParser::ACOM_ENFERMARIA, PaginaParser::COPART_PARCIAL, 1, 1))->toBe(366.39); // 290,55 + 75,84
});

test('Uberaba Ambulatorial: sem VALOR do odonto na página → registros com odonto ficam pendentes, Médica¹ guardada em bases', function () {
    $b = blocoHapvida(paginaHapvida('amb-uberaba'), 1);
    expect($b['registros'])->toHaveCount(20)
        ->and(collect($b['registros'])->pluck('odonto')->unique()->all())->toBe([0])
        ->and($b['pendencias'][0])->toContain('COM odonto não calculado')
        ->and($b['bases'])->toHaveCount(20)
        ->and($b['bases'][0])->toHaveKeys(['acomodacao_id', 'faixa_etaria_id', 'coparticipacao', 'valor']);
});

test('Salvador SS: dois títulos na mesma linha; Nosso Médico só com copart total (60 registros)', function () {
    $p = paginaHapvida('ss-salvador');
    expect(blocoHapvida($p, 5)['registros'])->toHaveCount(120)
        ->and(blocoHapvida($p, 24)['registros'])->toHaveCount(60)
        ->and(collect(blocoHapvida($p, 24)['registros'])->pluck('coparticipacao')->unique()->all())->toBe([PaginaParser::COPART_TOTAL]);
});

test('Teresina SS: "Nosso Plano - Municipal" é o plano 5 e "Grupo de Municípios" é ignorado; NM com #REF! fica pendente', function () {
    $p = paginaHapvida('ss-teresina');
    $municipal = blocoHapvida($p, 5);
    expect($municipal['titulo'])->toBe('NOSSO PLANO MUNICIPAL')->and($municipal['registros'])->toHaveCount(120)
        ->and(valorHapvida($municipal, PaginaParser::ACOM_SEM, PaginaParser::COPART_PARCIAL, 0, 1))->toBe(101.16);
    $grupo = collect($p['blocos'])->firstWhere('titulo', 'NOSSO PLANO GRUPO DE MUNICIPIOS');
    expect($grupo['ignorado'])->toBeTrue();
    $nm = collect($p['blocos'])->firstWhere('plano_id', 24);
    expect($nm['registros'])->toBe([])->and($nm['pendencias'][0])->toContain('quantidades diferentes');
});

test('Barretos Individual: só Integrado (138, só Enfermaria) e Pleno (139)', function () {
    $p = paginaHapvida('ind-barretos');
    expect(collect($p['blocos'])->pluck('plano_id')->filter()->values()->all())->toBe([138, 139]);
    $int = blocoHapvida($p, 138);
    expect($int['registros'])->toHaveCount(40)
        ->and(collect($int['registros'])->pluck('acomodacao_id')->unique()->all())->toBe([PaginaParser::ACOM_ENFERMARIA])
        ->and(valorHapvida($int, PaginaParser::ACOM_ENFERMARIA, PaginaParser::COPART_PARCIAL, 0, 1))->toBe(400.29);
    expect(blocoHapvida($p, 139)['registros'])->toHaveCount(80);
});

test('Araraquara Individual: INTEGRADO só com coluna Referência é ignorado; Pleno sem linha ACOMODAÇÃO é lido', function () {
    $p = paginaHapvida('ind-araraquara');
    $int = collect($p['blocos'])->firstWhere('titulo', 'INTEGRADO');
    expect($int['ignorado'])->toBeTrue()->and($int['registros'])->toBe([]);
    expect(blocoHapvida($p, 139)['registros'])->toHaveCount(80)
        ->and(valorHapvida(blocoHapvida($p, 139), PaginaParser::ACOM_ENFERMARIA, PaginaParser::COPART_PARCIAL, 0, 1))->toBe(436.53);
});

test('titulo_pdf guarda o nome como está no PDF só quando difere do título padrão', function () {
    $recife = blocoHapvida(paginaHapvida('ind-recife'), 1);
    expect($recife['titulo_pdf'] ?? null)->toBeNull();
    $feira = blocoHapvida(paginaHapvida('ind-feira-de-santana'), 1);
    expect($feira['titulo_pdf'])->toBe('NOSSO PLANO - FRANQUIA');
    $aracaju = blocoHapvida(paginaHapvida('ss-aracaju'), 5);
    expect($aracaju['titulo_pdf'])->toBe('NOSSO PLANO 2');
});

test('Feira de Santana: bloco AMB+HOSP (com Referência) ignorado, AMB+HOSP+OBST vira o plano 1', function () {
    $p = paginaHapvida('ind-feira-de-santana');
    $blocos = collect($p['blocos'])->where('plano_id', 1);
    expect($blocos)->toHaveCount(2)
        ->and($blocos->where('ignorado', false))->toHaveCount(1)
        ->and(blocoHapvida($p, 1)['registros'])->toHaveCount(80)
        ->and(valorHapvida(blocoHapvida($p, 1), PaginaParser::ACOM_ENFERMARIA, PaginaParser::COPART_PARCIAL, 0, 1))->toBe(295.58);
});

test('João Pessoa Individual: Nosso Médico sem linha ASSISTÊNCIA lido pela ordem com observação', function () {
    $nm = blocoHapvida(paginaHapvida('ind-joao-pessoa'), 23);
    expect($nm['registros'])->toHaveCount(80)
        ->and(valorHapvida($nm, PaginaParser::ACOM_ENFERMARIA, PaginaParser::COPART_PARCIAL, 0, 1))->toBe(369.19);
});

test('Belo Horizonte SS: faixa 39-43 sem valores no PDF → bloco pendente, nada inventado', function () {
    $p = paginaHapvida('ss-belo-horizonte');
    $b = collect($p['blocos'])->first();
    expect($b['registros'])->toBe([])->and($b['pendencias'][0])->toContain('10/10/10/10/10/0/10/10/10/10');
});

test('Joinville Individual: cidade lida (não existe no banco) e colunas que não casam ficam pendentes', function () {
    $p = paginaHapvida('ind-joinville');
    expect($p['cidade'])->toBe('JOINVILLE')->and($p['uf'])->toBe('SC');
    $pendentes = collect($p['blocos'])->filter(fn ($b) => $b['pendencias'] && !$b['ignorado']);
    expect($pendentes->count())->toBeGreaterThan(0);
});

test('separarPaginas divide pelo form feed e descarta páginas vazias no fim', function () {
    $pags = PdfTexto::separarPaginas("a\fb\f\f");
    expect($pags)->toBe(['a', 'b']);
});
