<?php

namespace App\Services;

use App\Models\Assinatura;
use App\Models\EmailAssinatura;
use App\Models\PendingTeamUser;
use App\Models\PixPendente;
use App\Models\User;
use Carbon\Carbon;
use Efi\EfiPay;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Ativação de usuário de equipe pago (PIX pelo webhook ou pelo polling, ou cartão).
 *
 * Caso Amuedo (26/11/2026): o suporte inseriu a funcionária à mão em users e
 * emails_assinatura enquanto o cliente pagava o PIX. A ativação automática fazia
 * User::create cru, estourou "Duplicate entry users_email_unique" 71 vezes (polling
 * a cada 5 s devolvendo 500) e o pedido ficou preso em 'pending'.
 *
 * Regras desta classe:
 *  - usuário e vínculo já existentes são reaproveitados (ativação idempotente);
 *  - preço recalculado pela contagem real de ativos (mesma regra do toggle);
 *  - pedidos são achados pelo txid gravado no pedido OU pelos ids gravados em
 *    pix_pendentes.pending_ids (cada clique em "gerar PIX" cria um txid novo e o
 *    pedido só guardava o último: pagar um QR antigo não ativava ninguém);
 *  - pedido marcado 'expired' pelo polling ainda é ativado se o dinheiro entrou.
 */
class TeamUserActivator
{
    public const PRECO_POR_USUARIO = 29.90;

    public function __construct(private ?EfiPay $efi = null)
    {
    }

    /** Ids de pedidos ligados a um txid: pelo txid do pedido ou pela lista gravada no PIX. */
    public static function idsDoTxid(string $txid): array
    {
        $ids = PendingTeamUser::where('txid', $txid)->pluck('id');

        $pix = PixPendente::where('txid', $txid)->first();
        if ($pix && is_array($pix->pending_ids)) {
            $ids = $ids->merge($pix->pending_ids);
        }

        return $ids->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /** Pedidos desse txid ainda não ativados ('pending' ou 'expired'). */
    public static function pendentesDoTxid(string $txid, ?int $adminId = null): Collection
    {
        return PendingTeamUser::whereIn('id', self::idsDoTxid($txid))
            ->when($adminId, fn ($q) => $q->where('admin_user_id', $adminId))
            ->whereIn('status', ['pending', 'expired'])
            ->get();
    }

    /** Ativa todos numa transação. Lança RuntimeException com mensagem legível quando não dá. */
    public function ativarTodos(Collection $pendings): void
    {
        DB::transaction(function () use ($pendings) {
            foreach ($pendings as $pending) {
                $this->ativar($pending);
            }
        });
    }

    public function ativar(PendingTeamUser $pending): void
    {
        $pending->refresh();
        if ($pending->status === 'paid') {
            return;
        }

        $assinatura = Assinatura::findOrFail($pending->assinatura_id);
        $email      = mb_strtolower(trim((string) $pending->email));

        // Vínculo já existente (inserção manual ou reprocessamento): só vale se for desta assinatura.
        $vinculo = EmailAssinatura::where('email', $email)->first();
        if ($vinculo && (int) $vinculo->assinatura_id !== (int) $assinatura->id) {
            throw new RuntimeException(
                "O e-mail {$email} já pertence a outra equipe (assinatura {$vinculo->assinatura_id})."
            );
        }

        $user = User::where('email', $email)->first();
        if (! $user) {
            $user = User::create([
                'name'              => $pending->name,
                'email'             => $email,
                'phone'             => $pending->phone,
                'password'          => bcrypt('12345678'),
                'email_verified_at' => now(),
                'primeiro_acesso'   => 1,
                'status'            => 1,
            ]);
        } elseif (! $user->status) {
            // Reativação de alguém que já foi da equipe: o cliente está pagando por ela.
            $user->status = 1;
            $user->save();
        }

        if (! $vinculo) {
            EmailAssinatura::create([
                'assinatura_id'    => $assinatura->id,
                'email'            => $email,
                'user_id'          => $user->id,
                'is_administrador' => false,
            ]);
        } elseif ((int) $vinculo->user_id !== (int) $user->id) {
            $vinculo->user_id = $user->id;
            $vinculo->save();
        }

        if ($pending->inclui_ativacao_admin) {
            $assinatura->status        = 'ativo';
            $assinatura->trial_ends_at = null;
            $assinatura->next_charge   = Carbon::now()->addMonth();
            $assinatura->save();
        }

        // Preço pela contagem real de usuários ativos (mesma regra do ativar/desativar).
        $assinatura->refresh()->recalcularPrecoPorAtivos();

        if (strtolower((string) $assinatura->tipo) === 'cartao' && $assinatura->subscription_id && $this->efi) {
            try {
                $this->efi->updateSubscription(
                    ['id' => $assinatura->subscription_id],
                    ['items' => [[
                        'name'  => 'Plano Multiusuário',
                        'value' => intval(round($assinatura->preco_total * 100)),
                    ]]]
                );
            } catch (\Throwable $e) {
                Log::warning("Equipe: não atualizou o valor na Efi da assinatura {$assinatura->id}: " . $e->getMessage());
            }
        }

        $pending->update(['status' => 'paid']);
    }
}
