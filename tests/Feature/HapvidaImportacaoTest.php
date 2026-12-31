<?php

use App\Models\HapvidaImportacao;
use App\Models\HapvidaImportacaoItem;
use App\Models\User;
use App\Services\HapvidaImportacao\ImportacaoService;
use App\Services\HapvidaImportacao\PdfTexto;
use Illuminate\Support\Facades\DB;

/**
 * Importação automática Hapvida: análise → itens, gravação (UPDATE/INSERT), idempotência,
 * fator só na parte médica, desfazer, SQL de produção/reversão e telas. Roda no sqlite em memória.
 */
function fixtureHapvida(string $nome): string
{
    return file_get_contents(__DIR__ . '/../Fixtures/hapvida/' . $nome . '.txt');
}

/** Catálogo mínimo: administradora 4, planos, faixas, acomodações e as cidades Recife e Uberaba. */
function seedHapvidaCatalogo(): array
{
    $agora = now();
    DB::table('administradoras')->insert(['id' => 4, 'nome' => 'Hapvida', 'created_at' => $agora, 'updated_at' => $agora]);
    foreach ([1 => 'Individual', 5 => 'Super Simples', 10 => 'Super Simples - Integrado', 11 => 'Super Simples - Pleno', 23 => 'Nosso Médico', 24 => 'Super Simples - Nosso Médico', 138 => 'Integrado', 139 => 'Pleno'] as $id => $nome) {
        DB::table('planos')->insert(['id' => $id, 'nome' => $nome, 'created_at' => $agora, 'updated_at' => $agora]);
    }
    foreach (['00 a 18', '19 a 23', '24 a 28', '29 a 33', '34 a 38', '39 a 43', '44 a 48', '49 a 53', '54 a 58', '59 ou mais'] as $i => $nome) {
        DB::table('faixa_etarias')->insert(['id' => $i + 1, 'nome' => $nome, 'created_at' => $agora, 'updated_at' => $agora]);
    }
    foreach ([1 => 'Apartamento', 2 => 'Enfermaria', 3 => 'Sem acomodação'] as $id => $nome) {
        DB::table('acomodacoes')->insert(['id' => $id, 'nome' => $nome, 'created_at' => $agora, 'updated_at' => $agora]);
    }
    $recife  = DB::table('tabela_origens')->insertGetId(['nome' => 'Recife', 'uf' => 'PE', 'created_at' => $agora, 'updated_at' => $agora]);
    $uberaba = DB::table('tabela_origens')->insertGetId(['nome' => 'Uberaba', 'uf' => 'MG', 'created_at' => $agora, 'updated_at' => $agora]);

    return [$recife, $uberaba];
}

/** Preços "antigos" do plano 1 de Recife: 80 linhas com valor 100,00 e a linha da tabela pdf. */
function seedRecifeAtual(int $recife): void
{
    $agora = now();
    foreach ([0, 1] as $copart) {
        foreach ([0, 1] as $odonto) {
            foreach ([1, 2] as $acom) {
                foreach (range(1, 10) as $faixa) {
                    DB::table('tabelas')->insert(['administradora_id' => 4, 'tabela_origens_id' => $recife, 'plano_id' => 1, 'acomodacao_id' => $acom, 'faixa_etaria_id' => $faixa, 'coparticipacao' => $copart, 'odonto' => $odonto, 'valor' => 100, 'created_at' => $agora, 'updated_at' => $agora]);
                }
            }
        }
    }
    DB::table('pdf')->insert(['plano_id' => 1, 'tabela_origens_id' => $recife, 'ambulatorial' => 0, 'linha01' => 'Coparticipação somente em Terapias', 'consultas_eletivas_total' => 'R$ 20,00', 'consultas_eletivas_parcial' => 'Isento', 'created_at' => $agora, 'updated_at' => $agora]);
}

function analisarFixture(string $fixture, string $nome = 'Individual.pdf'): HapvidaImportacao
{
    $texto = fixtureHapvida($fixture);

    return app(ImportacaoService::class)->processarTexto(PdfTexto::separarPaginas($texto), $nome, hash('sha256', $nome . $texto), null);
}

function devHapvida(): User
{
    return User::factory()->create(['email' => 'richardjonhshm@gmail.com', 'layout_id' => null]);
}

test('análise do Individual de Recife gera itens prontos por plano + grade pdf e compara com o banco', function () {
    [$recife] = seedHapvidaCatalogo();
    seedRecifeAtual($recife);

    $imp = analisarFixture('ind-recife');

    expect($imp->tipo)->toBe('individual')->and($imp->status)->toBe('analisado');
    $itens = $imp->itens;
    expect($itens->where('tipo_item', 'tabelas')->where('plano_id', 1)->first()->status)->toBe('pronto')
        ->and($itens->where('tipo_item', 'tabelas')->where('plano_id', 23)->first()->status)->toBe('pronto')
        ->and($itens->where('tipo_item', 'pdf')->where('plano_id', 1)->count())->toBe(1)
        ->and($itens->where('titulo', 'MIX')->first()->status)->toBe('ignorado');

    $np = $itens->where('tipo_item', 'tabelas')->where('plano_id', 1)->first();
    expect($np->tabela_origens_id)->toBe($recife)
        ->and($np->dados_novos)->toHaveCount(80)
        ->and(collect($np->dados_atuais)->pluck('valor')->unique()->all())->toEqual([100])
        ->and(implode(' ', $np->alertas))->toContain('fora de -5% a +40%');

    // Nosso Médico não existe no banco: tudo seria INSERT
    $nm = $itens->where('tipo_item', 'tabelas')->where('plano_id', 23)->first();
    expect(implode(' ', $nm->alertas))->toContain('ainda não existe no banco');
});

test('cidade que não está em tabela_origens fica pendente e pode ser definida ou ignorada na tela', function () {
    seedHapvidaCatalogo();
    $imp = analisarFixture('ind-barretos');
    $item = $imp->itens->where('tipo_item', 'tabelas')->where('plano_id', 138)->first();
    expect($item->status)->toBe('pendente')->and($item->tabela_origens_id)->toBeNull()
        ->and(implode(' ', $item->pendencias))->toContain('não encontrada');

    $barretos = DB::table('tabela_origens')->insertGetId(['nome' => 'Barretos', 'uf' => 'SP', 'created_at' => now(), 'updated_at' => now()]);
    app(ImportacaoService::class)->definirCidade($imp, 1, $barretos);
    $item->refresh();
    expect($item->status)->toBe('pronto')->and($item->tabela_origens_id)->toBe($barretos)->and($item->pendencias)->toBe([]);

    app(ImportacaoService::class)->definirCidade($imp, 1, null);
    expect($item->fresh()->status)->toBe('ignorado');
});

test('gravar atualiza o que existe, insere o que falta, guarda os anteriores e é idempotente', function () {
    [$recife] = seedHapvidaCatalogo();
    seedRecifeAtual($recife);
    $svc = app(ImportacaoService::class);
    $imp = analisarFixture('ind-recife');
    $ids = $imp->itens->where('status', 'pronto')->pluck('id')->all();

    // formato_isento 'auto': a linha atual de Recife usa "Isento" → mantém
    $res = $svc->gravar($imp, $ids, [], ['formato_valor' => 'sem_rs', 'formato_isento' => 'auto']);
    expect($res['erros'])->toBe([])->and($res['gravados'])->toBe(count($ids));

    // plano 1: 80 UPDATEs; plano 23: 80 INSERTs
    expect(DB::table('tabelas')->where('plano_id', 1)->count())->toBe(80)
        ->and(DB::table('tabelas')->where('plano_id', 23)->count())->toBe(80)
        ->and((float) DB::table('tabelas')->where(['plano_id' => 1, 'acomodacao_id' => 1, 'faixa_etaria_id' => 1, 'coparticipacao' => 0, 'odonto' => 0])->value('valor'))->toBe(508.26)
        ->and((float) DB::table('tabelas')->where(['plano_id' => 1, 'acomodacao_id' => 1, 'faixa_etaria_id' => 1, 'coparticipacao' => 0, 'odonto' => 1])->value('valor'))->toBe(507.26)
        ->and((float) DB::table('tabelas')->where(['plano_id' => 23, 'acomodacao_id' => 2, 'faixa_etaria_id' => 1, 'coparticipacao' => 0, 'odonto' => 0])->value('valor'))->toBe(299.05);

    // tabela pdf: linha do plano 1 atualizada no formato "45,79" / "Isento"; a do 23 inserida
    $pdf1 = DB::table('pdf')->where(['tabela_origens_id' => $recife, 'plano_id' => 1, 'ambulatorial' => 0])->first();
    expect($pdf1->consultas_eletivas_total)->toBe('25,42')->and($pdf1->consultas_eletivas_parcial)->toBe('Isento')
        ->and($pdf1->exames_simples_total)->toBe('45,79')
        ->and($pdf1->linha02)->toBe('Terapias Especiais - R$ 78,87 | Demais Terapias - R$ 24,27')
        ->and(DB::table('pdf')->where(['tabela_origens_id' => $recife, 'plano_id' => 23])->count())->toBe(1)
        ->and(DB::table('pdf')->where(['tabela_origens_id' => $recife, 'plano_id' => 23])->value('consultas_eletivas_total'))->toBe('40,00');

    $imp->refresh();
    expect($imp->status)->toBe('gravado')->and($imp->gravado_em)->not->toBeNull();
    $np = $imp->itens->where('tipo_item', 'tabelas')->where('plano_id', 1)->first();
    expect($np->status)->toBe('gravado')->and($np->dados_anteriores)->toHaveCount(80)
        ->and($np->dados_anteriores[0]['valor'])->toEqual(100);

    // gravar de novo: nada muda, nada duplica
    $res2 = $svc->gravar($imp, $ids, [], []);
    expect($res2['gravados'])->toBe(0)
        ->and(DB::table('tabelas')->count())->toBe(160)
        ->and(DB::table('pdf')->count())->toBe(2);

    // mesmo arquivo analisado outra vez gera aviso de hash já gravado
    $imp2 = analisarFixture('ind-recife');
    expect(implode(' ', $imp2->avisos))->toContain('já foi');
});

test('formato_isento auto segue a convenção "-" da linha atual da cidade', function () {
    [$recife] = seedHapvidaCatalogo();
    DB::table('pdf')->insert(['plano_id' => 1, 'tabela_origens_id' => $recife, 'ambulatorial' => 0, 'consultas_eletivas_total' => 'R$ 20,00', 'consultas_eletivas_parcial' => '-', 'created_at' => now(), 'updated_at' => now()]);
    $svc = app(ImportacaoService::class);
    $imp = analisarFixture('ind-recife');
    $pdfItem = $imp->itens->where('tipo_item', 'pdf')->where('plano_id', 1)->first();

    $svc->gravar($imp, [$pdfItem->id], [], ['formato_valor' => 'com_rs', 'formato_isento' => 'auto']);

    $linha = DB::table('pdf')->where(['tabela_origens_id' => $recife, 'plano_id' => 1])->first();
    expect($linha->consultas_eletivas_parcial)->toBe('-')->and($linha->consultas_eletivas_total)->toBe('R$ 25,42');
});

test('fator incide só na parte médica: odonto continua sendo o acréscimo fixo', function () {
    [$recife] = seedHapvidaCatalogo();
    $svc = app(ImportacaoService::class);
    $imp = analisarFixture('ind-recife');
    $np = $imp->itens->where('tipo_item', 'tabelas')->where('plano_id', 1)->first();

    $svc->gravar($imp, [$np->id], [$np->id => 1.02], []);

    $sem = (float) DB::table('tabelas')->where(['plano_id' => 1, 'acomodacao_id' => 1, 'faixa_etaria_id' => 1, 'coparticipacao' => 0, 'odonto' => 0])->value('valor');
    $com = (float) DB::table('tabelas')->where(['plano_id' => 1, 'acomodacao_id' => 1, 'faixa_etaria_id' => 1, 'coparticipacao' => 0, 'odonto' => 1])->value('valor');
    expect($sem)->toBe(round(508.26 * 1.02, 2))            // 518,43
        ->and($com)->toBe(round(round(508.26 * 1.02, 2) + (507.26 - 508.26), 2)) // 517,43: diferença do odonto (-1,00) preservada
        ->and((float) $np->fresh()->fator)->toBe(1.02);

    expect(ImportacaoService::fatorConstante([1.02, 1.0201, 1.0199, 1.02, 1.0200]))->toBe(1.02)
        ->and(ImportacaoService::fatorConstante([1.0, 1.0, 1.0, 1.0]))->toBeNull()
        ->and(ImportacaoService::fatorConstante([1.02, 1.5, 1.02, 1.02]))->toBeNull();
});

test('desfazer devolve os valores anteriores e apaga as linhas inseridas', function () {
    [$recife] = seedHapvidaCatalogo();
    seedRecifeAtual($recife);
    $svc = app(ImportacaoService::class);
    $imp = analisarFixture('ind-recife');
    $svc->gravar($imp, $imp->itens->where('status', 'pronto')->pluck('id')->all(), [], []);
    expect(DB::table('tabelas')->count())->toBe(160);

    $n = $svc->desfazer($imp->fresh());

    expect($n)->toBeGreaterThan(0)
        ->and(DB::table('tabelas')->count())->toBe(80)
        ->and(DB::table('tabelas')->where('plano_id', 23)->count())->toBe(0)
        ->and((float) DB::table('tabelas')->where(['plano_id' => 1, 'acomodacao_id' => 1, 'faixa_etaria_id' => 1, 'coparticipacao' => 0, 'odonto' => 0])->value('valor'))->toBe(100.0)
        ->and(DB::table('pdf')->count())->toBe(1)
        ->and(DB::table('pdf')->value('consultas_eletivas_total'))->toBe('R$ 20,00')
        ->and($imp->fresh()->status)->toBe('desfeito');
});

test('SQL de produção e de reversão trazem os valores gravados e a marca de created_at', function () {
    [$recife] = seedHapvidaCatalogo();
    seedRecifeAtual($recife);
    $svc = app(ImportacaoService::class);
    $imp = analisarFixture('ind-recife');
    $svc->gravar($imp, $imp->itens->where('status', 'pronto')->pluck('id')->all(), [], []);
    $imp->refresh();
    $marca = $imp->gravado_em->format('Y-m-d H:i:s');

    $sql = $svc->sqlProducao($imp);
    expect($sql)->toContain('START TRANSACTION;')->toContain('COMMIT;')
        ->toContain("({$recife},1,1,1,0,0,508.26)")
        ->toContain("({$recife},1,1,1,0,1,507.26)")
        ->toContain("({$recife},23,2,1,0,0,299.05)")
        ->toContain('UPDATE tabelas t JOIN tmp_hapvida_imp')
        ->toContain("WHERE t.id IS NULL")
        ->toContain("'{$marca}'")
        ->toContain("UPDATE pdf SET")
        ->toContain("`consultas_eletivas_total` = '25,42'");

    $rev = $svc->sqlReversao($imp);
    expect($rev)->toContain("({$recife},1,1,1,0,0,100.00)")
        ->toContain("DELETE FROM tabelas WHERE administradora_id = 4 AND created_at = '{$marca}'")
        ->toContain("`consultas_eletivas_total` = 'R$ 20,00'")
        ->toContain("DELETE FROM pdf WHERE tabela_origens_id = {$recife} AND plano_id = 23");
});

test('Ambulatorial de Uberaba pega o VALOR do odonto do Individual já analisado', function () {
    [, $uberaba] = seedHapvidaCatalogo();
    analisarFixture('ind-uberaba', 'Individual.pdf');
    $amb = analisarFixture('amb-uberaba', 'Ambulatorial.pdf');

    $item = $amb->itens->where('tipo_item', 'tabelas')->first();
    expect($item->status)->toBe('pronto')
        ->and($item->tabela_origens_id)->toBe($uberaba)
        ->and(collect($item->dados_novos)->where('odonto', 1))->toHaveCount(20)
        ->and(implode(' ', $item->alertas))->toContain('75,84');
    $semOd = collect($item->dados_novos)->first(fn ($r) => $r['odonto'] === 0 && $r['coparticipacao'] === 1 && $r['faixa_etaria_id'] === 1);
    $comOd = collect($item->dados_novos)->first(fn ($r) => $r['odonto'] === 1 && $r['coparticipacao'] === 1 && $r['faixa_etaria_id'] === 1);
    expect($semOd['valor'])->toBe(141.64)->and($comOd['valor'])->toBe(round(141.64 + 75.84, 2));
});

test('Ambulatorial de Uberaba sem Individual antes fica pendente (nada é inventado)', function () {
    seedHapvidaCatalogo();
    $amb = analisarFixture('amb-uberaba', 'Ambulatorial.pdf');
    $item = $amb->itens->where('tipo_item', 'tabelas')->first();
    expect($item->status)->toBe('pendente')
        ->and(collect($item->dados_novos)->where('odonto', 1))->toHaveCount(0)
        ->and(implode(' ', $item->pendencias))->toContain('COM odonto não calculado');
});

test('telas: só desenvolvedor acessa; índice e conferência renderizam; gravar e desfazer pela rota', function () {
    [$recife] = seedHapvidaCatalogo();
    seedRecifeAtual($recife);
    $imp = analisarFixture('ind-recife');

    $this->get('/hapvida-importacao')->assertRedirect('/login');
    $comum = User::factory()->create(['layout_id' => null]);
    $this->actingAs($comum)->get('/hapvida-importacao')->assertForbidden();

    $dev = devHapvida();
    $this->actingAs($dev)->get('/hapvida-importacao')->assertOk()->assertSee('Individual.pdf')->assertSee('Importações');
    $this->actingAs($dev)->get('/hapvida-importacao/' . $imp->id)->assertOk()
        ->assertSee('RECIFE - PE')->assertSee('508,26')->assertSee('507,26')->assertSee('Gravar selecionados');

    $np = $imp->itens->where('tipo_item', 'tabelas')->where('plano_id', 1)->first();
    $this->actingAs($dev)->post('/hapvida-importacao/' . $imp->id . '/gravar', [
        'itens' => [$np->id], 'fator' => [$np->id => '1'], 'formato_valor' => 'com_rs', 'formato_isento' => '-',
    ])->assertRedirect('/hapvida-importacao/' . $imp->id);
    expect((float) DB::table('tabelas')->where(['plano_id' => 1, 'acomodacao_id' => 1, 'faixa_etaria_id' => 1, 'coparticipacao' => 0, 'odonto' => 0])->value('valor'))->toBe(508.26)
        ->and($imp->fresh()->opcao('formato_valor'))->toBe('com_rs');

    $this->actingAs($dev)->get('/hapvida-importacao/' . $imp->id . '/sql')->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="hapvida-importacao-' . $imp->id . '-APLICAR.sql"');
    $this->actingAs($dev)->get('/hapvida-importacao/' . $imp->id . '/sql-reversao')->assertOk();

    $this->actingAs($dev)->post('/hapvida-importacao/' . $imp->id . '/desfazer')->assertRedirect();
    expect((float) DB::table('tabelas')->where(['plano_id' => 1, 'acomodacao_id' => 1, 'faixa_etaria_id' => 1, 'coparticipacao' => 0, 'odonto' => 0])->value('valor'))->toBe(100.0);

    // fator inválido é recusado antes de gravar
    $this->actingAs($dev)->from('/hapvida-importacao/' . $imp->id)->post('/hapvida-importacao/' . $imp->id . '/gravar', [
        'itens' => [$np->id], 'fator' => [$np->id => 'abc'], 'formato_valor' => 'sem_rs', 'formato_isento' => 'Isento',
    ])->assertRedirect('/hapvida-importacao/' . $imp->id)->assertSessionHas('erro');
});

test('definir cidade pela rota recompara e página pode ser ignorada', function () {
    seedHapvidaCatalogo();
    $dev = devHapvida();
    $imp = analisarFixture('ind-barretos');
    $barretos = DB::table('tabela_origens')->insertGetId(['nome' => 'Barretos', 'uf' => 'SP', 'created_at' => now(), 'updated_at' => now()]);

    $this->actingAs($dev)->post('/hapvida-importacao/' . $imp->id . '/cidade', ['pagina' => 1, 'cidade_id' => $barretos])->assertRedirect();
    expect($imp->itens()->where('status', 'pronto')->count())->toBeGreaterThan(0);

    $this->actingAs($dev)->post('/hapvida-importacao/' . $imp->id . '/cidade', ['pagina' => 1, 'ignorar' => 1])->assertRedirect();
    expect($imp->itens()->whereIn('status', ['pronto', 'pendente'])->count())->toBe(0);

    $this->actingAs($dev)->delete('/hapvida-importacao/' . $imp->id)->assertRedirect('/hapvida-importacao');
    expect(HapvidaImportacao::count())->toBe(0)->and(HapvidaImportacaoItem::count())->toBe(0);
});
