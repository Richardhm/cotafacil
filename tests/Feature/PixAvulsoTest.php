<?php

use App\Models\PixPendente;
use App\Models\User;
use App\Services\PixAvulsoService;
use Efi\EfiPay;
use Illuminate\Support\Facades\DB;

/**
 * PIX avulso (21/12/2026): o desenvolvedor gera no /financeiro um QR Code + copia e
 * cola de valor livre pela Efi e acompanha o pagamento (webhook ou "verificar agora"),
 * sem abrir o app do banco.
 */

function desenvolvedor(): User
{
    DB::table('layouts')->insertOrIgnore(['id' => 1, 'imagem' => 'layout1.png', 'nome' => 'Padrão', 'created_at' => now(), 'updated_at' => now()]);

    // isDesenvolvedor() é uma lista fixa de e-mails em User.php
    return User::factory()->create(['email' => 'richardjonhshm@gmail.com', 'layout_id' => null]);
}

function efiFalsa(): \Mockery\MockInterface
{
    $efi = Mockery::mock(EfiPay::class);
    app()->instance(EfiPay::class, $efi);

    return $efi;
}

function avulsoPendente(array $extra = []): PixPendente
{
    return PixPendente::create(array_merge([
        'txid'       => 'AVULSO500TXID',
        'status'     => 'pending',
        'tipo'       => 'avulso',
        'valor'      => 500.00,
        'descricao'  => 'CotaFácil - anual',
        'loc_id'     => null,
        'copia_cola' => '00020126...5802BR...6304ABCD',
        'expira_em'  => null,
    ], $extra));
}

test('a tela e protegida: usuario comum recebe 403', function () {
    DB::table('layouts')->insertOrIgnore(['id' => 1, 'imagem' => 'layout1.png', 'nome' => 'Padrão', 'created_at' => now(), 'updated_at' => now()]);
    $comum = User::factory()->create(['layout_id' => null]);

    $this->actingAs($comum)->get('/financeiro/pix-avulso')->assertForbidden();
    $this->actingAs($comum)->postJson('/financeiro/pix-avulso', ['valor' => 500, 'descricao' => 'x'])->assertForbidden();
});

test('desenvolvedor abre a tela e ve os avulsos ja gerados', function () {
    $dev = desenvolvedor();
    avulsoPendente(['pagador_nome' => 'Fulano da Silva']);

    $this->actingAs($dev)->get('/financeiro/pix-avulso')
        ->assertOk()
        ->assertSee('PIX Avulso')
        ->assertSee('Fulano da Silva')
        ->assertSee('500,00');
});

test('o payload estatico reproduz byte a byte o codigo gerado pelo app da Efi', function () {
    // Código real gerado por Richard no app da Efi em 16/12/2026 (R$ 109,90, sem txid)
    $real = '00020126580014BR.GOV.BCB.PIX0136130ceaee-b233-481e-8feb-6029a5429b755204000053039865406109.905802BR5925BMSYS SOLUCOES TECNOLOGIC6015APARECIDA DE GO62070503***6304F879';

    $gerado = PixAvulsoService::montarPayloadEstatico('130ceaee-b233-481e-8feb-6029a5429b75', 109.90, '***', 'BMSYS SOLUCOES TECNOLOGIC', 'APARECIDA DE GO');

    expect($gerado)->toBe($real);
});

test('o payload nao carrega dominio nenhum (e o que faz o WhatsApp virar link em vez de Pix)', function () {
    $p = PixAvulsoService::montarPayloadEstatico('130ceaee-b233-481e-8feb-6029a5429b75', 29.90, 'CF251221101500ABCDEFGHIJK', 'BMSYS SOLUCOES TECNOLOGIC', 'APARECIDA DE GO', 'CotaFácil - mensalidade');

    expect($p)->not->toContain('sejaefi')->not->toContain('http')->not->toContain('.com')
        ->and($p)->toContain('0525CF251221101500ABCDEFGHIJK')     // txid no campo 62/05 (25 chars)
        ->and($p)->toContain('540529.90')                           // valor
        ->and($p)->toContain('0223CotaFacil - mensalidade')         // descrição sem acento no campo 26/02
        ->and(strlen($p))->toBeLessThan(300);
});

test('gerar grava um PIX estatico com txid proprio sem chamar a Efi', function () {
    config(['gerencianet.default_key_pix' => '130ceaee-b233-481e-8feb-6029a5429b75']);
    $dev = desenvolvedor();
    $efi = efiFalsa();
    $efi->shouldNotReceive('pixCreateImmediateCharge');
    $efi->shouldNotReceive('pixGenerateQRCode');

    $resp = $this->actingAs($dev)->postJson('/financeiro/pix-avulso', [
        'valor'     => '500.00',
        'descricao' => 'CotaFácil - plano anual',
        'nome'      => 'Fulano da Silva',
        'cpf'       => '123.456.789-01',
    ]);

    $resp->assertOk()->assertJson(['success' => true, 'valor_fmt' => 'R$ 500,00']);
    $txid  = $resp->json('txid');
    $copia = $resp->json('copiacola');

    expect($txid)->toMatch('/^CF[A-Z0-9]{23}$/')
        ->and($copia)->toStartWith('00020126')
        ->and($copia)->toContain('5406500.00')
        ->and($copia)->toContain('05' . '25' . $txid)
        ->and($copia)->toContain('5925BMSYS SOLUCOES TECNOLOGIC6015APARECIDA DE GO');

    $this->assertDatabaseHas('pix_pendentes', [
        'txid'         => $txid,
        'tipo'         => 'avulso',
        'status'       => 'pending',
        'valor'        => 500.00,
        'descricao'    => 'CotaFácil - plano anual',
        'pagador_nome' => 'Fulano da Silva',
        'copia_cola'   => $copia,
        'loc_id'       => null,
        'expira_em'    => null,
        'user_id'      => $dev->id,
    ]);
});

test('valor ou descricao invalidos sao recusados', function () {
    $dev = desenvolvedor();

    $this->actingAs($dev)->postJson('/financeiro/pix-avulso', ['valor' => 0.5, 'descricao' => 'x'])
        ->assertStatus(422)->assertJsonValidationErrors(['valor']);

    $this->actingAs($dev)->postJson('/financeiro/pix-avulso', ['valor' => 100, 'descricao' => ''])
        ->assertStatus(422)->assertJsonValidationErrors(['descricao']);

    $this->actingAs($dev)->postJson('/financeiro/pix-avulso', ['valor' => 100, 'descricao' => 'ok', 'cpf' => '123'])
        ->assertStatus(422)->assertJson(['success' => false]);

    expect(PixPendente::count())->toBe(0);
});

test('verificar consulta os Pix recebidos na Efi e marca pago quando o txid aparece', function () {
    $dev = desenvolvedor();
    $pix = avulsoPendente();
    $efi = efiFalsa();
    $efi->shouldReceive('pixReceivedList')
        ->once()
        ->withArgs(fn ($params) => $params['txid'] === 'AVULSO500TXID' && isset($params['inicio'], $params['fim']))
        ->andReturn(['pix' => [['endToEndId' => 'E123', 'txid' => 'AVULSO500TXID', 'valor' => '500.00', 'horario' => '2026-12-21T13:00:00.000Z']]]);

    $this->actingAs($dev)->postJson("/financeiro/pix-avulso/{$pix->id}/verificar")
        ->assertOk()->assertJson(['pago' => true, 'status_efi' => 'CONCLUIDA']);

    $pix->refresh();
    expect($pix->status)->toBe('approved')
        ->and($pix->pago_em)->not->toBeNull();
});

test('verificar sem Pix recebido com o txid mantem pendente', function () {
    $dev = desenvolvedor();
    $pix = avulsoPendente();
    $efi = efiFalsa();
    $efi->shouldReceive('pixReceivedList')->once()->andReturn(['pix' => []]);

    $this->actingAs($dev)->postJson("/financeiro/pix-avulso/{$pix->id}/verificar")
        ->assertOk()->assertJson(['pago' => false, 'status_efi' => 'ATIVA']);

    expect($pix->refresh()->status)->toBe('pending')
        ->and($pix->pago_em)->toBeNull();
});

test('verificar um avulso ja pago nao consulta a Efi de novo', function () {
    $dev = desenvolvedor();
    $pix = avulsoPendente(['status' => 'approved', 'pago_em' => now()->subHour()]);
    $efi = efiFalsa();
    $efi->shouldNotReceive('pixReceivedList');

    $this->actingAs($dev)->postJson("/financeiro/pix-avulso/{$pix->id}/verificar")
        ->assertOk()->assertJson(['pago' => true]);
});

test('webhook da Efi marca o avulso como pago e registra a hora', function () {
    $pix = avulsoPendente();

    $this->postJson('/pix/webhook', ['pix' => [['txid' => 'AVULSO500TXID', 'valor' => '500.00']]])->assertOk();

    $pix->refresh();
    expect($pix->status)->toBe('approved')
        ->and($pix->pago_em)->not->toBeNull();

    // Webhook repetido (a Efi reenvia) não mexe na hora original
    $primeiro = $pix->pago_em;
    $this->travel(5)->minutes();
    $this->postJson('/pix/webhook', ['pix' => [['txid' => 'AVULSO500TXID', 'valor' => '500.00']]])->assertOk();
    expect($pix->refresh()->pago_em->equalTo($primeiro))->toBeTrue();
});

test('qrcode devolve o copia e cola gravado sem https e sem chamar a Efi', function () {
    $dev = desenvolvedor();
    $pix = avulsoPendente(['copia_cola' => 'https://00020126...5802BR...6304ABCD']); // cobranca dinamica antiga
    $efi = efiFalsa();
    $efi->shouldNotReceive('pixGenerateQRCode');

    $this->actingAs($dev)->getJson("/financeiro/pix-avulso/{$pix->id}/qrcode")
        ->assertOk()->assertJson([
            'success'   => true,
            'copiacola' => '00020126...5802BR...6304ABCD',
            'valor_fmt' => 'R$ 500,00',
        ]);
});

test('rotas de verificar e qrcode recusam pix que nao e avulso', function () {
    $dev = desenvolvedor();
    $renovacao = PixPendente::create(['txid' => 'RENEWALTX', 'status' => 'pending', 'tipo' => 'renewal', 'valor' => 29.90]);
    efiFalsa()->shouldNotReceive('pixReceivedList');

    $this->actingAs($dev)->postJson("/financeiro/pix-avulso/{$renovacao->id}/verificar")->assertNotFound();
    $this->actingAs($dev)->getJson("/financeiro/pix-avulso/{$renovacao->id}/qrcode")->assertNotFound();
});

test('descartar marca cancelled depois de conferir que nao foi pago', function () {
    $dev = desenvolvedor();
    $pix = avulsoPendente(['valor' => 2990.00]); // valor digitado errado (queria 29,90)
    $efi = efiFalsa();
    $efi->shouldReceive('pixReceivedList')->once()->andReturn(['pix' => []]);

    $this->actingAs($dev)->postJson("/financeiro/pix-avulso/{$pix->id}/cancelar")
        ->assertOk()->assertJson(['success' => true, 'status' => 'cancelled']);

    expect($pix->refresh()->status)->toBe('cancelled');

    // Depois de cancelado, verificar não consulta a Efi e informa que foi cancelado
    $this->actingAs($dev)->postJson("/financeiro/pix-avulso/{$pix->id}/verificar")
        ->assertOk()->assertJson(['pago' => false, 'cancelado' => true]);
});

test('descartar uma cobranca que acabou de ser paga registra o pagamento em vez de descartar', function () {
    $dev = desenvolvedor();
    $pix = avulsoPendente();
    $efi = efiFalsa();
    $efi->shouldReceive('pixReceivedList')->once()->andReturn(['pix' => [['txid' => 'AVULSO500TXID', 'valor' => '500.00']]]);

    $this->actingAs($dev)->postJson("/financeiro/pix-avulso/{$pix->id}/cancelar")
        ->assertStatus(422)->assertJson(['success' => false, 'pago' => true]);

    expect($pix->refresh()->status)->toBe('approved')
        ->and($pix->pago_em)->not->toBeNull();
});

test('descartar um avulso ja pago ou ja descartado e recusado sem chamar a Efi', function () {
    $dev = desenvolvedor();
    $pago      = avulsoPendente(['status' => 'approved', 'txid' => 'PAGO1']);
    $cancelado = avulsoPendente(['status' => 'cancelled', 'txid' => 'CANC1']);
    $efi = efiFalsa();
    $efi->shouldNotReceive('pixReceivedList');

    $this->actingAs($dev)->postJson("/financeiro/pix-avulso/{$pago->id}/cancelar")->assertStatus(422);
    $this->actingAs($dev)->postJson("/financeiro/pix-avulso/{$cancelado->id}/cancelar")->assertStatus(422);

    expect($pago->refresh()->status)->toBe('approved')
        ->and($cancelado->refresh()->status)->toBe('cancelled');
});

test('a tela mostra o badge Descartado e nao oferece acoes para ele', function () {
    $dev = desenvolvedor();
    $cancelado = avulsoPendente(['status' => 'cancelled', 'descricao' => 'Valor errado 2990', 'txid' => 'CANC1']);
    $aberto    = avulsoPendente(['descricao' => 'Ainda aberto', 'txid' => 'ABERTO1']);

    $this->actingAs($dev)->get('/financeiro/pix-avulso')
        ->assertOk()
        ->assertSee('Descartado')
        ->assertSee('Valor errado 2990')
        ->assertSee("onclick=\"cancelar({$aberto->id}, this)\"", false)
        ->assertDontSee("onclick=\"cancelar({$cancelado->id}, this)\"", false)
        ->assertDontSee("onclick=\"abrirQr({$cancelado->id})\"", false);
});
