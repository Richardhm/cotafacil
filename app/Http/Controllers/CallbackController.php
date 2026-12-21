<?php

namespace App\Http\Controllers;

use App\Models\SubscriptionCharge;
use App\Services\TeamUserActivator;
use Carbon\Carbon;
use Illuminate\Http\Request;
use App\Models\Assinatura;
use Efi\Exception\EfiException;
use Efi\EfiPay;
use Illuminate\Support\Facades\Log;


class CallbackController extends Controller
{
    private $efi = null;

    private array $efiOptions = [];

    public function __construct()
    {
        $mode = config('gerencianet.mode');
        $certificate = config("gerencianet.{$mode}.certificate_name");

        $client_id = config("gerencianet.{$mode}.client_id");
        $client_secret = config("gerencianet.{$mode}.client_secret");
        $certificate_path = base_path("certs/{$certificate}");

        $options = [
            'client_id'     => $client_id,
            'client_secret' => $client_secret,
            'sandbox'       => config('gerencianet.is_sandbox'),
            'debug'         => config('gerencianet.debug', false),
        ];

        $this->efiOptions = $options;
    }

    /** SDK da Efi só quando uma rota precisa dele: o webhook PIX de equipe não deve cair se o SDK não subir. */
    private function efi(): EfiPay
    {
        if ($this->efi === null) {
            $this->efi = new EfiPay($this->efiOptions);
        }

        return $this->efi;
    }

    private function efiOuNull(): ?EfiPay
    {
        try {
            return $this->efi();
        } catch (\Throwable $e) {
            Log::warning('Efi SDK indisponível no webhook: ' . $e->getMessage());
            return null;
        }
    }

    public function index()
    {
        $token = request()->notification;
        $params = [
            "token" => $token
        ];
        try {
            \Log::channel('gerencianet')->info("Iniciando processamento da notificação", [
                'token' => $token,
                'ip' => request()->ip(),
                'user_agent' => request()->userAgent()
            ]);
            $response = $this->efi()->getNotification($params);

            \Log::channel('gerencianet')->debug("Resposta completa da API", [
                'raw_response' => $response,
                'memory_usage' => memory_get_usage(true) / 1024 / 1024 . " MB"
            ]);


            header("HTTP/1.1 200");
            if ($response && isset($response['data'])) {

                $this->processNotifications($response['data']);

                \Log::channel('gerencianet')->info("Notificação processada com sucesso", [
                    'subscription_id' => $response['data'][0]['identifiers']['subscription_id'] ?? null,
                    'event_count' => count($response['data'])
                ]);

                return response()->json(['success' => true]);
                //return response()->json($response['data']);

//                return response()->json([
//                    'success' => true,
//                    'data' => $response
//                ], 200, [], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);


            }
            return response()->json(['error' => 'Resposta inválida'], 400);
        } catch (EfiException $e) {
            header("HTTP/1.1 400");
            print_r($e->code . "<br>");
            print_r($e->error . "<br>");
            print_r($e->errorDescription);
        } catch (Exception $e) {
            header("HTTP/1.1 403");
            print_r($e->getMessage());
        }
    }


    private function processNotifications(array $notifications)
    {
        foreach ($notifications as $event) {
            try {
                switch ($event['type']) {
                    case 'subscription':
                        $this->processSubscription($event);
                        break;

                    case 'subscription_charge':
                        $this->processCharge($event);
                        break;
                }
            } catch (\Exception $e) {
                \Log::error("Erro processando evento {$event['id']}: " . $e->getMessage());
            }
        }
    }

    private function processSubscription(array $subscriptionEvent)
    {
        $statusMap = [
            'active'    => 'ativo',
            'inactive'  => 'inativo',
            'suspended' => 'inativo',
            'canceled'  => 'cancelado',
        ];

        $statusEfi = $subscriptionEvent['status']['current'];
        $status    = $statusMap[$statusEfi] ?? $statusEfi;

        Assinatura::updateOrCreate(
            ['subscription_id' => $subscriptionEvent['identifiers']['subscription_id']],
            [
                'status'       => $status,
                'last_updated' => $subscriptionEvent['created_at'],
            ]
        );
    }

    /**
     * Webhook para PIX Automático — notificação de autorização da recorrência
     * Endpoint: POST /pix/webhook-rec
     */
    public function pixWebhookRec(Request $request)
    {
        $body = $request->getContent();
        \Log::channel('gerencianet')->info('PIX webhook-rec recebido', ['body' => $body]);

        $data = json_decode($body, true);

        // Notificação de autorização da recorrência
        if (isset($data['rec'][0]['idRec'])) {
            $idRec  = $data['rec'][0]['idRec'];
            $status = $data['rec'][0]['status'] ?? null;

            if ($status === 'AUTORIZADO') {
                \App\Models\PixPendente::where('id_rec', $idRec)
                    ->where('status', 'pending')
                    ->update(['status' => 'approved']);
            }
        }

        // Notificação de cobrança automática mensal
        if (isset($data['cobr'][0]['idRec'])) {
            $idRec  = $data['cobr'][0]['idRec'];
            $status = $data['cobr'][0]['status'] ?? null;

            if ($status === 'CONCLUIDA') {
                // Atualiza next_charge da assinatura vinculada
                \App\Models\Assinatura::where('contrato', $idRec)
                    ->update(['next_charge' => now()->addMonth()]);
            }
        }

        return response()->json(['success' => true], 200);
    }

    public function pixWebhook(Request $request)
    {
        $body = $request->getContent();
        \Log::channel('gerencianet')->info('PIX webhook recebido', ['body' => $body]);

        $data = json_decode($body, true);

        if (isset($data['pix'][0]['txid'])) {
            $txid = $data['pix'][0]['txid'];

            $pixPendente = \App\Models\PixPendente::where('txid', $txid)->first();

            if ($pixPendente && $pixPendente->tipo === 'renewal') {
                // Renovação de assinatura: libera em tempo real. Idempotente — o polling
                // do navegador é apenas reserva e não reprocessa.
                app(\App\Services\PixSubscriptionService::class)->confirmarRenovacao($txid);
            } else {
                \App\Models\PixPendente::where('txid', $txid)
                    ->where('status', 'pending')
                    ->update(['status' => 'approved']);

                if ($pixPendente && $pixPendente->tipo === 'avulso') {
                    // PIX avulso (valor livre, gerado no /financeiro): só registra a hora do pagamento.
                    \App\Services\PixAvulsoService::marcarPago($txid);
                }

                if ($pixPendente && $pixPendente->tipo === 'team_user') {
                    // Acha os pedidos pelo txid OU pela lista gravada no PIX (QR antigo pago),
                    // inclusive os que o polling já marcou como 'expired': o dinheiro entrou.
                    $pendings = TeamUserActivator::pendentesDoTxid($txid);

                    if ($pendings->isNotEmpty()) {
                        try {
                            (new TeamUserActivator($this->efiOuNull()))->ativarTodos($pendings);
                        } catch (\Throwable $e) {
                            Log::error("Webhook PIX {$txid}: ativação de equipe falhou: " . $e->getMessage());
                        }
                    }
                }
            }
        }

        return response()->json(['success' => true], 200);
    }


    public function processCharge(array $chargeEvent)
    {
        // Converter valores para decimal
        try {
            $params = ['id' => $chargeEvent['identifiers']['subscription_id']];
            $chargeDetails = $this->efi()->detailSubscription($params);

            $value = $chargeDetails['data']['value'] / 100; // Valor em decimal
        } catch (\Exception $e) {
            \Log::error("Erro ao buscar detalhes da cobrança: " . $e->getMessage());
            $value = 0;
        }

        // Gravar cobrança individual
        SubscriptionCharge::updateOrCreate(
            [
                'charge_id' => $chargeEvent['identifiers']['charge_id'],
                'subscription_id' => $chargeEvent['identifiers']['subscription_id']
            ],
            [
                'status' => $chargeEvent['status']['current'],
                'value' => $value,
                'payment_date' => isset($chargeEvent['received_by_bank_at'])
                    ? Carbon::parse($chargeEvent['received_by_bank_at'])
                    : null,
                'event_date' => Carbon::parse($chargeEvent['created_at']),
                'metadata' => json_encode($chargeEvent)
            ]
        );

        $chargeStatus = $chargeEvent['status']['current'];

        if ($chargeStatus === 'paid') {
            // Evento de CARTÃO vem sem received_by_bank_at (campo de PIX/boleto):
            // o acesso direto estourava "Undefined array key" e a renovação
            // automática nunca gravava (caso Nilo, 29/10/2026). Usa a data que vier.
            $pagoEm = isset($chargeEvent['received_by_bank_at'])
                ? Carbon::parse($chargeEvent['received_by_bank_at'])
                : Carbon::parse($chargeEvent['created_at'] ?? now());

            Assinatura::where('subscription_id', $chargeEvent['identifiers']['subscription_id'])
                ->update([
                    'status'       => 'ativo',
                    'last_payment' => $pagoEm,
                    'next_charge'  => $pagoEm->copy()->addMonth(),
                ]);
        } elseif (in_array($chargeStatus, ['unpaid', 'overdue', 'canceled'])) {
            // Evento de COBRANÇA não derruba mais o status da assinatura: marcar
            // 'inativo' aqui bloqueava o cliente no minuto da recusa do cartão e
            // anulava a carência de 3 dias (caso Nara Jane, 29/10/2026 — a Efi
            // mantinha a assinatura "Ativa" e só a cobrança falhou). Quem manda no
            // status é o evento de ASSINATURA (processSubscription) e o
            // cartao:sincronizar; a cobrança em atraso bloqueia pela data em
            // Assinatura::cartaoInadimplente (next_charge + CARENCIA_CARTAO_DIAS).
            Log::info("Efi: cobrança {$chargeStatus} recebida, status da assinatura preservado", [
                'subscription_id' => $chargeEvent['identifiers']['subscription_id'],
                'charge_id'       => $chargeEvent['identifiers']['charge_id'],
            ]);
        }
    }

}
