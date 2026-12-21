<?php

use App\Models\PixPendente;
use App\Models\User;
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
        'loc_id'     => 777,
        'copia_cola' => '00020126...5802BR...6304ABCD',
        'expira_em'  => now()->addDay(),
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

test('gerar cria a cobranca na Efi com valor livre e grava pix_pendentes tipo avulso', function () {
    $dev = desenvolvedor();
    $efi = efiFalsa();

    $efi->shouldReceive('pixCreateImmediateCharge')
        ->once()
        ->withArgs(function ($params, $body) {
            return $params === []
                && $body['valor']['original'] === '500.00'
                && $body['calendario']['expiracao'] === 86400
                && $body['solicitacaoPagador'] === 'CotaFácil - plano anual'
                && $body['devedor'] === ['cpf' => '12345678901', 'nome' => 'Fulano da Silva'];
        })
        ->andReturn(['txid' => 'TXIDNOVO123', 'loc' => ['id' => 4242]]);

    $efi->shouldReceive('pixGenerateQRCode')
        ->once()
        ->with(['id' => 4242])
        ->andReturn(['qrcode' => 'https://00020126...COPIACOLA', 'imagemQrcode' => 'data:image/png;base64,AAA']); // producao vem com https:// na frente

    $resp = $this->actingAs($dev)->postJson('/financeiro/pix-avulso', [
        'valor'     => '500.00',
        'descricao' => 'CotaFácil - plano anual',
        'nome'      => 'Fulano da Silva',
        'cpf'       => '123.456.789-01',
    ]);

    $resp->assertOk()->assertJson([
        'success'   => true,
        'txid'      => 'TXIDNOVO123',
        'imagem'    => 'data:image/png;base64,AAA',
        'copiacola' => '00020126...COPIACOLA',
        'valor_fmt' => 'R$ 500,00',
    ]);

    $this->assertDatabaseHas('pix_pendentes', [
        'txid'         => 'TXIDNOVO123',
        'tipo'         => 'avulso',
        'status'       => 'pending',
        'valor'        => 500.00,
        'descricao'    => 'CotaFácil - plano anual',
        'pagador_nome' => 'Fulano da Silva',
        'loc_id'       => 4242,
        'copia_cola'   => '00020126...COPIACOLA',
        'user_id'      => $dev->id,
    ]);
});

test('sem CPF a cobranca vai sem devedor (a Efi exige cpf e nome juntos)', function () {
    $dev = desenvolvedor();
    $efi = efiFalsa();

    $efi->shouldReceive('pixCreateImmediateCharge')
        ->once()
        ->withArgs(fn ($params, $body) => !array_key_exists('devedor', $body) && $body['valor']['original'] === '1250.50')
        ->andReturn(['txid' => 'TXIDSEMDEVEDOR', 'loc' => ['id' => 1]]);
    $efi->shouldReceive('pixGenerateQRCode')->once()->andReturn(['qrcode' => 'CC', 'imagemQrcode' => 'IMG']);

    $this->actingAs($dev)->postJson('/financeiro/pix-avulso', [
        'valor'     => 1250.50,
        'descricao' => 'CotaFácil',
        'nome'      => 'Só o nome, sem CPF',
    ])->assertOk()->assertJson(['success' => true, 'valor_fmt' => 'R$ 1.250,50']);

    $this->assertDatabaseHas('pix_pendentes', ['txid' => 'TXIDSEMDEVEDOR', 'pagador_nome' => 'Só o nome, sem CPF']);
});

test('valor ou descricao invalidos nao chamam a Efi', function () {
    $dev = desenvolvedor();
    $efi = efiFalsa();
    $efi->shouldNotReceive('pixCreateImmediateCharge');

    $this->actingAs($dev)->postJson('/financeiro/pix-avulso', ['valor' => 0.5, 'descricao' => 'x'])
        ->assertStatus(422)->assertJsonValidationErrors(['valor']);

    $this->actingAs($dev)->postJson('/financeiro/pix-avulso', ['valor' => 100, 'descricao' => ''])
        ->assertStatus(422)->assertJsonValidationErrors(['descricao']);

    $this->actingAs($dev)->postJson('/financeiro/pix-avulso', ['valor' => 100, 'descricao' => 'ok', 'cpf' => '123'])
        ->assertStatus(422)->assertJson(['success' => false]);

    expect(PixPendente::count())->toBe(0);
});

test('erro da Efi ao gerar volta como JSON de erro sem gravar nada', function () {
    $dev = desenvolvedor();
    $efi = efiFalsa();
    $efi->shouldReceive('pixCreateImmediateCharge')->once()->andThrow(new RuntimeException('chave invalida'));

    $this->actingAs($dev)->postJson('/financeiro/pix-avulso', ['valor' => 100, 'descricao' => 'ok'])
        ->assertStatus(500)->assertJson(['success' => false]);

    expect(PixPendente::count())->toBe(0);
});

test('verificar consulta a Efi e marca pago quando CONCLUIDA', function () {
    $dev = desenvolvedor();
    $pix = avulsoPendente();
    $efi = efiFalsa();
    $efi->shouldReceive('pixDetailCharge')->once()->with(['txid' => 'AVULSO500TXID'])->andReturn(['status' => 'CONCLUIDA']);

    $this->actingAs($dev)->postJson("/financeiro/pix-avulso/{$pix->id}/verificar")
        ->assertOk()->assertJson(['pago' => true, 'status_efi' => 'CONCLUIDA']);

    $pix->refresh();
    expect($pix->status)->toBe('approved')
        ->and($pix->pago_em)->not->toBeNull();
});

test('verificar com a cobranca ainda ATIVA mantem pendente', function () {
    $dev = desenvolvedor();
    $pix = avulsoPendente();
    $efi = efiFalsa();
    $efi->shouldReceive('pixDetailCharge')->once()->andReturn(['status' => 'ATIVA']);

    $this->actingAs($dev)->postJson("/financeiro/pix-avulso/{$pix->id}/verificar")
        ->assertOk()->assertJson(['pago' => false, 'status_efi' => 'ATIVA']);

    expect($pix->refresh()->status)->toBe('pending')
        ->and($pix->pago_em)->toBeNull();
});

test('verificar um avulso ja pago nao consulta a Efi de novo', function () {
    $dev = desenvolvedor();
    $pix = avulsoPendente(['status' => 'approved', 'pago_em' => now()->subHour()]);
    $efi = efiFalsa();
    $efi->shouldNotReceive('pixDetailCharge');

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

test('qrcode regera a imagem pelo loc_id e devolve o copia e cola gravado', function () {
    $dev = desenvolvedor();
    $pix = avulsoPendente(['copia_cola' => 'https://00020126...5802BR...6304ABCD']); // gravado antes da limpeza
    $efi = efiFalsa();
    $efi->shouldReceive('pixGenerateQRCode')->once()->with(['id' => 777])->andReturn(['qrcode' => 'x', 'imagemQrcode' => 'data:image/png;base64,QR']);

    $this->actingAs($dev)->getJson("/financeiro/pix-avulso/{$pix->id}/qrcode")
        ->assertOk()->assertJson([
            'success'   => true,
            'imagem'    => 'data:image/png;base64,QR',
            'copiacola' => '00020126...5802BR...6304ABCD',
            'valor_fmt' => 'R$ 500,00',
        ]);
});

test('rotas de verificar e qrcode recusam pix que nao e avulso', function () {
    $dev = desenvolvedor();
    $renovacao = PixPendente::create(['txid' => 'RENEWALTX', 'status' => 'pending', 'tipo' => 'renewal', 'valor' => 29.90]);
    efiFalsa()->shouldNotReceive('pixDetailCharge');

    $this->actingAs($dev)->postJson("/financeiro/pix-avulso/{$renovacao->id}/verificar")->assertNotFound();
    $this->actingAs($dev)->getJson("/financeiro/pix-avulso/{$renovacao->id}/qrcode")->assertNotFound();
});

test('cancelar remove a cobranca na Efi e marca cancelled', function () {
    $dev = desenvolvedor();
    $pix = avulsoPendente(['valor' => 2990.00]); // valor digitado errado (queria 29,90)
    $efi = efiFalsa();
    $efi->shouldReceive('pixDetailCharge')->once()->with(['txid' => 'AVULSO500TXID'])->andReturn(['status' => 'ATIVA']);
    $efi->shouldReceive('pixUpdateCharge')
        ->once()
        ->with(['txid' => 'AVULSO500TXID'], ['status' => 'REMOVIDA_PELO_USUARIO_RECEBEDOR'])
        ->andReturn(['status' => 'REMOVIDA_PELO_USUARIO_RECEBEDOR']);

    $this->actingAs($dev)->postJson("/financeiro/pix-avulso/{$pix->id}/cancelar")
        ->assertOk()->assertJson(['success' => true, 'status' => 'cancelled']);

    expect($pix->refresh()->status)->toBe('cancelled');

    // Depois de cancelado, verificar não consulta a Efi e informa que foi cancelado
    $this->actingAs($dev)->postJson("/financeiro/pix-avulso/{$pix->id}/verificar")
        ->assertOk()->assertJson(['pago' => false, 'cancelado' => true]);
});

test('cancelar uma cobranca que acabou de ser paga registra o pagamento em vez de cancelar', function () {
    $dev = desenvolvedor();
    $pix = avulsoPendente();
    $efi = efiFalsa();
    $efi->shouldReceive('pixDetailCharge')->once()->andReturn(['status' => 'CONCLUIDA']);
    $efi->shouldNotReceive('pixUpdateCharge');

    $this->actingAs($dev)->postJson("/financeiro/pix-avulso/{$pix->id}/cancelar")
        ->assertStatus(422)->assertJson(['success' => false, 'pago' => true]);

    expect($pix->refresh()->status)->toBe('approved')
        ->and($pix->pago_em)->not->toBeNull();
});

test('cancelar um avulso ja pago ou ja cancelado e recusado sem chamar a Efi', function () {
    $dev = desenvolvedor();
    $pago      = avulsoPendente(['status' => 'approved', 'txid' => 'PAGO1']);
    $cancelado = avulsoPendente(['status' => 'cancelled', 'txid' => 'CANC1']);
    $efi = efiFalsa();
    $efi->shouldNotReceive('pixDetailCharge');
    $efi->shouldNotReceive('pixUpdateCharge');

    $this->actingAs($dev)->postJson("/financeiro/pix-avulso/{$pago->id}/cancelar")->assertStatus(422);
    $this->actingAs($dev)->postJson("/financeiro/pix-avulso/{$cancelado->id}/cancelar")->assertStatus(422);

    expect($pago->refresh()->status)->toBe('approved')
        ->and($cancelado->refresh()->status)->toBe('cancelled');
});

test('a tela mostra o badge Cancelado e nao oferece acoes para ele', function () {
    $dev = desenvolvedor();
    $cancelado = avulsoPendente(['status' => 'cancelled', 'descricao' => 'Valor errado 2990', 'txid' => 'CANC1']);
    $aberto    = avulsoPendente(['descricao' => 'Ainda aberto', 'txid' => 'ABERTO1']);

    $this->actingAs($dev)->get('/financeiro/pix-avulso')
        ->assertOk()
        ->assertSee('Cancelado')
        ->assertSee('Valor errado 2990')
        ->assertSee("onclick=\"cancelar({$aberto->id}, this)\"", false)
        ->assertDontSee("onclick=\"cancelar({$cancelado->id}, this)\"", false)
        ->assertDontSee("onclick=\"abrirQr({$cancelado->id})\"", false);
});
