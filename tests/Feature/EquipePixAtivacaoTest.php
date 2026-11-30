<?php

use App\Models\EmailAssinatura;
use App\Models\PendingTeamUser;
use App\Models\PixPendente;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Ativação de usuário de equipe pago por PIX (27/11/2026).
 *
 * Caso real (Amuedo, assinatura 106, 26/11/2026): o suporte inseriu a funcionária à
 * mão em users/emails_assinatura; quando o PIX foi pago, a ativação automática fez
 * User::create cru, estourou "Duplicate entry users_email_unique" 71 vezes (polling a
 * cada 5 s com 500) e o pedido ficou preso em 'pending'. Além disso, cada clique em
 * "gerar PIX" criava um txid novo e o pedido só guardava o último.
 */

function criarAdminEquipe(array $assinatura = []): array
{
    // users.layout_id tem default 1 com FK para layouts; em produção a linha existe, no sqlite de teste não
    DB::table('layouts')->insertOrIgnore(['id' => 1, 'imagem' => 'layout1.png', 'nome' => 'Padrão', 'created_at' => now(), 'updated_at' => now()]);

    $admin = User::factory()->create(['layout_id' => null]);

    $tipoPlanoId = DB::table('tipos_planos')->insertGetId([
        'nome' => 'Individual', 'valor_base' => 29.90, 'valor_por_email' => 29.90,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $assinaturaId = DB::table('assinaturas')->insertGetId(array_merge([
        'user_id'           => $admin->id,
        'tipo_plano_id'     => $tipoPlanoId,
        'preco_base'        => 29.90,
        'preco_total'       => 29.90,
        'emails_permitidos' => 1,
        'emails_extra'      => 1,
        'status'            => 'ativo',
        'tipo'              => 'PIX',
        'next_charge'       => now()->addMonth(),
        'created_at'        => now(),
        'updated_at'        => now(),
    ], $assinatura));

    DB::table('emails_assinatura')->insert([
        'assinatura_id' => $assinaturaId, 'email' => $admin->email, 'user_id' => $admin->id,
        'is_administrador' => 1, 'created_at' => now(), 'updated_at' => now(),
    ]);

    return [$admin, $assinaturaId];
}

function criarPedidoComPix(User $admin, int $assinaturaId, string $email, string $txid, array $extra = []): PendingTeamUser
{
    $pending = PendingTeamUser::create(array_merge([
        'assinatura_id'         => $assinaturaId,
        'admin_user_id'         => $admin->id,
        'name'                  => 'Walesca Guimaraes',
        'email'                 => $email,
        'phone'                 => '(62) 9 9175-2180',
        'valor'                 => 29.90,
        'inclui_ativacao_admin' => false,
        'txid'                  => $txid,
        'payment_method'        => 'pix',
        'status'                => 'pending',
        'expires_at'            => now()->addMinutes(30),
    ], $extra));

    PixPendente::create([
        'txid' => $txid, 'status' => 'pending', 'tipo' => 'team_user',
        'user_id' => $admin->id, 'pending_ids' => [$pending->id],
    ]);

    return $pending;
}

function webhookPix(string $txid)
{
    return test()->postJson('/pix/webhook', ['pix' => [['txid' => $txid, 'valor' => '29.90']]]);
}

test('webhook PIX ativa funcionaria nova: cria usuario, vinculo, recalcula o preco e marca pago', function () {
    [$admin, $assinaturaId] = criarAdminEquipe();
    $pending = criarPedidoComPix($admin, $assinaturaId, 'walesca@example.com', 'TXID-NOVA');

    webhookPix('TXID-NOVA')->assertOk();

    $user = User::where('email', 'walesca@example.com')->first();
    expect($user)->not->toBeNull()
        ->and((int) $user->status)->toBe(1)
        ->and(EmailAssinatura::where('email', 'walesca@example.com')->value('assinatura_id'))->toBe($assinaturaId)
        ->and($pending->fresh()->status)->toBe('paid')
        ->and(PixPendente::where('txid', 'TXID-NOVA')->value('status'))->toBe('approved');

    $assinatura = DB::table('assinaturas')->find($assinaturaId);
    expect((float) $assinatura->preco_total)->toBe(59.80)
        ->and((int) $assinatura->emails_extra)->toBe(2);
});

test('caso Amuedo: usuario e vinculo inseridos a mao sao reaproveitados, sem Duplicate entry', function () {
    [$admin, $assinaturaId] = criarAdminEquipe();
    $pending = criarPedidoComPix($admin, $assinaturaId, 'walesca@example.com', 'TXID-AMUEDO');

    // O suporte inseriu na mão antes do pagamento cair
    $manual = User::factory()->create(['email' => 'walesca@example.com', 'layout_id' => null]);
    DB::table('emails_assinatura')->insert([
        'assinatura_id' => $assinaturaId, 'email' => 'walesca@example.com', 'user_id' => $manual->id,
        'is_administrador' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $usersAntes = User::count();

    webhookPix('TXID-AMUEDO')->assertOk();

    expect(User::count())->toBe($usersAntes)
        ->and(EmailAssinatura::where('email', 'walesca@example.com')->count())->toBe(1)
        ->and($pending->fresh()->status)->toBe('paid')
        ->and((float) DB::table('assinaturas')->find($assinaturaId)->preco_total)->toBe(59.80);
});

test('pagar um QR antigo ativa o pedido pela lista pending_ids do PIX (txid orfao)', function () {
    [$admin, $assinaturaId] = criarAdminEquipe();
    $pending = criarPedidoComPix($admin, $assinaturaId, 'walesca@example.com', 'TXID-ANTIGO');

    // Cliente clicou em "gerar PIX" de novo: o pedido passa a guardar só o txid novo
    $pending->update(['txid' => 'TXID-NOVO']);
    PixPendente::create([
        'txid' => 'TXID-NOVO', 'status' => 'pending', 'tipo' => 'team_user',
        'user_id' => $admin->id, 'pending_ids' => [$pending->id],
    ]);

    // ...mas pagou o QR antigo
    webhookPix('TXID-ANTIGO')->assertOk();

    expect($pending->fresh()->status)->toBe('paid')
        ->and(User::where('email', 'walesca@example.com')->exists())->toBeTrue();

    // O polling do navegador, que ainda consulta o txid antigo, enxerga o pagamento
    $this->actingAs($admin)
        ->getJson(route('equipe.verificar', ['txid' => 'TXID-ANTIGO']))
        ->assertOk()
        ->assertJson(['pago' => true]);
});

test('pedido marcado expired pelo polling ainda e ativado pelo webhook se o dinheiro entrou', function () {
    [$admin, $assinaturaId] = criarAdminEquipe();
    $pending = criarPedidoComPix($admin, $assinaturaId, 'walesca@example.com', 'TXID-EXP', [
        'status' => 'expired', 'expires_at' => now()->subMinute(),
    ]);

    webhookPix('TXID-EXP')->assertOk();

    expect($pending->fresh()->status)->toBe('paid')
        ->and(User::where('email', 'walesca@example.com')->exists())->toBeTrue();
});

test('e-mail que ja pertence a outra equipe nao derruba o webhook e deixa o pedido aberto', function () {
    [$admin, $assinaturaId]   = criarAdminEquipe();
    [$outroAdmin, $outraAssinatura] = criarAdminEquipe();

    $outra = User::factory()->create(['email' => 'walesca@example.com', 'layout_id' => null]);
    DB::table('emails_assinatura')->insert([
        'assinatura_id' => $outraAssinatura, 'email' => 'walesca@example.com', 'user_id' => $outra->id,
        'is_administrador' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]);

    $pending = criarPedidoComPix($admin, $assinaturaId, 'walesca@example.com', 'TXID-OUTRA');

    webhookPix('TXID-OUTRA')->assertOk();

    expect($pending->fresh()->status)->toBe('pending')
        ->and(EmailAssinatura::where('email', 'walesca@example.com')->value('assinatura_id'))->toBe($outraAssinatura)
        ->and((float) DB::table('assinaturas')->find($assinaturaId)->preco_total)->toBe(29.90);
});

test('webhook repetido para o mesmo txid nao cobra duas vezes', function () {
    [$admin, $assinaturaId] = criarAdminEquipe();
    criarPedidoComPix($admin, $assinaturaId, 'walesca@example.com', 'TXID-REPETE');

    webhookPix('TXID-REPETE')->assertOk();
    webhookPix('TXID-REPETE')->assertOk();

    expect(User::where('email', 'walesca@example.com')->count())->toBe(1)
        ->and((float) DB::table('assinaturas')->find($assinaturaId)->preco_total)->toBe(59.80)
        ->and((int) DB::table('assinaturas')->find($assinaturaId)->emails_extra)->toBe(2);
});

test('salvar recusa e-mail que ja faz parte de uma equipe', function () {
    [$admin, $assinaturaId] = criarAdminEquipe();
    [$outroAdmin, $outraAssinatura] = criarAdminEquipe();

    // Vínculo existente sem usuário correspondente (a validação unique:users não pega esse caso)
    DB::table('emails_assinatura')->insert([
        'assinatura_id' => $outraAssinatura, 'email' => 'ja.na.equipe@example.com', 'user_id' => $outroAdmin->id,
        'is_administrador' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->actingAs($admin)
        ->postJson(route('equipe.salvar'), [
            'name' => 'Fulana', 'email' => 'ja.na.equipe@example.com', 'phone' => '(62) 9 9999-9999',
        ])
        ->assertOk()
        ->assertJson(['success' => false, 'error' => 'Este e-mail já faz parte de uma equipe.']);

    expect(PendingTeamUser::where('email', 'ja.na.equipe@example.com')->exists())->toBeFalse();
});
