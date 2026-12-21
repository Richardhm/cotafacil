<?php

use App\Models\Assinatura;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * /financeiro: a data da coluna "Próx. Cobrança" é editável à mão (21/12/2026).
 * Conta paga edita next_charge; conta em trial edita trial_ends_at. A hora gravada
 * é 23:59:59 do dia escolhido (acesso vale até o fim do dia).
 */

function devFinanceiro(): User
{
    DB::table('layouts')->insertOrIgnore(['id' => 1, 'imagem' => 'layout1.png', 'nome' => 'Padrão', 'created_at' => now(), 'updated_at' => now()]);

    return User::factory()->create(['email' => 'richardjonhshm@gmail.com', 'layout_id' => null]);
}

function assinaturaFinanceiro(User $dono, array $extra = []): int
{
    $tipoPlanoId = DB::table('tipos_planos')->insertGetId([
        'nome' => 'Individual', 'valor_base' => 29.90, 'valor_por_email' => 29.90,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    return DB::table('assinaturas')->insertGetId(array_merge([
        'user_id'           => $dono->id,
        'tipo_plano_id'     => $tipoPlanoId,
        'preco_base'        => 29.90,
        'preco_total'       => 29.90,
        'emails_permitidos' => 1,
        'emails_extra'      => 0,
        'status'            => 'ativo',
        'tipo'              => 'PIX',
        'next_charge'       => '2026-12-01 10:15:00',
        'created_at'        => now(),
        'updated_at'        => now(),
    ], $extra));
}

test('usuario comum nao edita vencimento', function () {
    DB::table('layouts')->insertOrIgnore(['id' => 1, 'imagem' => 'layout1.png', 'nome' => 'Padrão', 'created_at' => now(), 'updated_at' => now()]);
    $comum = User::factory()->create(['layout_id' => null]);
    $id    = assinaturaFinanceiro($comum);

    $this->actingAs($comum)->postJson('/financeiro/vencimento', ['assinatura_id' => $id, 'campo' => 'next_charge', 'data' => '2027-01-31'])
        ->assertForbidden();

    expect(Assinatura::find($id)->next_charge->format('Y-m-d'))->toBe('2026-12-01');
});

test('desenvolvedor altera next_charge e a conta vencida volta a Ativo', function () {
    $dev = devFinanceiro();
    $id  = assinaturaFinanceiro($dev); // vencida em 01/12

    $this->travelTo('2026-12-21 09:00:00');

    $this->actingAs($dev)->postJson('/financeiro/vencimento', ['assinatura_id' => $id, 'campo' => 'next_charge', 'data' => '2027-01-31'])
        ->assertOk()
        ->assertJson(['success' => true, 'data_fmt' => '31/01/2027', 'data_iso' => '2027-01-31', 'status_label' => 'Ativo', 'status_class' => 'badge-status-ativo']);

    $a = Assinatura::find($id);
    expect($a->next_charge->format('Y-m-d H:i:s'))->toBe('2027-01-31 23:59:59')
        ->and($a->estaVencida())->toBeFalse();
});

test('data no passado grava e devolve o selo Pendente', function () {
    $dev = devFinanceiro();
    $id  = assinaturaFinanceiro($dev, ['next_charge' => '2027-03-01 00:00:00']);

    $this->travelTo('2026-12-21 09:00:00');

    $this->actingAs($dev)->postJson('/financeiro/vencimento', ['assinatura_id' => $id, 'campo' => 'next_charge', 'data' => '2026-12-10'])
        ->assertOk()->assertJson(['success' => true, 'status_label' => 'Pendente', 'status_class' => 'badge-status-pendente']);

    expect(Assinatura::find($id)->estaVencida())->toBeTrue();
});

test('conta em trial edita trial_ends_at', function () {
    $dev = devFinanceiro();
    $id  = assinaturaFinanceiro($dev, ['status' => 'trial', 'next_charge' => null, 'trial_ends_at' => '2026-12-15 00:00:00']);

    $this->travelTo('2026-12-21 09:00:00');

    $this->actingAs($dev)->postJson('/financeiro/vencimento', ['assinatura_id' => $id, 'campo' => 'trial_ends_at', 'data' => '2026-12-28'])
        ->assertOk()->assertJson(['success' => true, 'data_fmt' => '28/12/2026', 'status_label' => 'Trial', 'status_class' => 'badge-status-trial']);

    $a = Assinatura::find($id);
    expect(\Carbon\Carbon::parse($a->trial_ends_at)->format('Y-m-d H:i:s'))->toBe('2026-12-28 23:59:59') // trial_ends_at nao tem cast no model
        ->and($a->next_charge)->toBeNull()
        ->and($a->estaVencida())->toBeFalse();
});

test('dados invalidos sao recusados', function () {
    $dev = devFinanceiro();
    $id  = assinaturaFinanceiro($dev);

    $this->actingAs($dev)->postJson('/financeiro/vencimento', ['assinatura_id' => $id, 'campo' => 'next_charge', 'data' => '31/01/2027'])
        ->assertStatus(422)->assertJsonValidationErrors(['data']);
    $this->actingAs($dev)->postJson('/financeiro/vencimento', ['assinatura_id' => $id, 'campo' => 'preco_total', 'data' => '2027-01-31'])
        ->assertStatus(422)->assertJsonValidationErrors(['campo']);
    $this->actingAs($dev)->postJson('/financeiro/vencimento', ['assinatura_id' => 999999, 'campo' => 'next_charge', 'data' => '2027-01-31'])
        ->assertStatus(422)->assertJsonValidationErrors(['assinatura_id']);

    expect(Assinatura::find($id)->next_charge->format('Y-m-d'))->toBe('2026-12-01');
});

test('a tabela do financeiro mostra a celula editavel e nao mostra mais o botao PIX Avulso', function () {
    $dev = devFinanceiro();
    $id  = assinaturaFinanceiro($dev, ['next_charge' => now()->addDays(10)]);
    DB::table('emails_assinatura')->insert([
        'assinatura_id' => $id, 'email' => $dev->email, 'user_id' => $dev->id,
        'is_administrador' => 1, 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->actingAs($dev)->get('/financeiro')
        ->assertOk()
        ->assertSee('data-campo="next_charge"', false)
        ->assertSee('venc-input', false)
        ->assertDontSee('PIX Avulso');
});
