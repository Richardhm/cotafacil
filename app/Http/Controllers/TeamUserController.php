<?php

namespace App\Http\Controllers;

use App\Models\Assinatura;
use App\Models\EmailAssinatura;
use App\Models\PendingTeamUser;
use App\Models\PixPendente;
use App\Models\User;
use App\Services\TeamUserActivator;
use Efi\EfiPay;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class TeamUserController extends Controller
{
    private const PRECO_POR_USUARIO = 29.90;

    private ?EfiPay $efi = null;

    /** SDK da Efi criado só quando uma rota precisa dele (salvar/verificar não dependem do certificado). */
    private function efi(): EfiPay
    {
        if ($this->efi === null) {
            $mode    = config('gerencianet.mode');
            $options = [
                'client_id'     => config("gerencianet.{$mode}.client_id"),
                'client_secret' => config("gerencianet.{$mode}.client_secret"),
                'certificate'   => base_path('certs/' . config("gerencianet.{$mode}.certificate_name")),
                'sandbox'       => config('gerencianet.is_sandbox'),
                'debug'         => false,
            ];
            $this->efi = new EfiPay($options);
        }

        return $this->efi;
    }

    private function activator(): TeamUserActivator
    {
        return new TeamUserActivator($this->efi());
    }

    // Salva usuário na fila (sem pagamento ainda)
    public function salvar(Request $request)
    {
        $request->validate([
            'name'  => 'required|string|max:255',
            'email' => 'required|email|unique:users,email',
            'phone' => 'required|string|max:20',
        ], [
            'email.unique' => 'Este e-mail já está cadastrado no sistema.',
        ]);

        // Verifica se já existe um pendente com este e-mail para este admin
        if (PendingTeamUser::where('admin_user_id', Auth::id())
            ->where('email', $request->email)
            ->where('status', 'pending')
            ->exists()) {
            return response()->json(['success' => false, 'error' => 'Este e-mail já está na fila de ativação.']);
        }

        // E-mail que já está em alguma equipe (inclusive inserido à mão pelo suporte)
        if (EmailAssinatura::where('email', $request->email)->exists()) {
            return response()->json(['success' => false, 'error' => 'Este e-mail já faz parte de uma equipe.']);
        }

        $assinatura = Assinatura::where('user_id', Auth::id())->firstOrFail();

        // Conta free: ativa direto sem pagamento
        if ($assinatura->free) {
            $novoUser = User::create([
                'name'              => $request->name,
                'email'             => $request->email,
                'phone'             => $request->phone,
                'password'          => bcrypt('12345678'),
                'email_verified_at' => now(),
                'primeiro_acesso'   => 1,
                'status'            => 1,
            ]);

            EmailAssinatura::create([
                'assinatura_id'    => $assinatura->id,
                'email'            => $request->email,
                'user_id'          => $novoUser->id,
                'is_administrador' => false,
            ]);

            return response()->json([
                'success'    => true,
                'activated'  => true,
                'id'         => null,
                'name'       => $novoUser->name,
                'email'      => $novoUser->email,
                'phone'      => $novoUser->phone,
                'valor_fmt'  => 'R$ 0,00',
                'is_trial'   => false,
                'quantidade' => 1,
            ]);
        }

        $isTrial = $assinatura->status === 'trial';

        // Ativação do admin só é cobrada UMA vez (primeiro da fila)
        $jaTemAtivacao = PendingTeamUser::where('admin_user_id', Auth::id())
            ->where('inclui_ativacao_admin', true)
            ->where('status', 'pending')
            ->exists();

        $incluiAtivacao = $isTrial && !$jaTemAtivacao;
        $quantidade     = $incluiAtivacao ? 2 : 1;
        $valorTotal     = self::PRECO_POR_USUARIO * $quantidade;

        $pending = PendingTeamUser::create([
            'assinatura_id'         => $assinatura->id,
            'admin_user_id'         => Auth::id(),
            'name'                  => $request->name,
            'email'                 => $request->email,
            'phone'                 => $request->phone,
            'valor'                 => $valorTotal,
            'inclui_ativacao_admin' => $incluiAtivacao,
            'payment_method'        => 'pending',
            'status'                => 'pending',
            'expires_at'            => now()->addDays(30),
        ]);

        return response()->json([
            'success'   => true,
            'activated' => false,
            'id'        => $pending->id,
            'name'      => $pending->name,
            'email'     => $pending->email,
            'phone'     => $pending->phone,
            'valor_fmt' => 'R$ ' . number_format($valorTotal, 2, ',', '.'),
            'is_trial'  => $isTrial,
            'quantidade'=> $quantidade,
        ]);
    }

    // Remove um usuário da fila de inativos
    public function remover(Request $request, int $id)
    {
        $pending = PendingTeamUser::where('id', $id)
            ->where('admin_user_id', Auth::id())
            ->where('status', 'pending')
            ->firstOrFail();

        $pending->delete();

        return response()->json(['success' => true]);
    }

    // Gera PIX para ativar TODOS os usuários da fila de uma vez
    public function gerarPixTodos(Request $request)
    {
        $request->validate(['cpf' => 'required|string|min:11']);

        $pendentes = PendingTeamUser::where('admin_user_id', Auth::id())
            ->where('status', 'pending')
            ->get();

        if ($pendentes->isEmpty()) {
            return response()->json(['success' => false, 'error' => 'Nenhum usuário na fila.']);
        }

        $valorTotal = $pendentes->sum('valor');
        $cpf        = preg_replace('/[^0-9]/', '', $request->cpf);

        PendingTeamUser::whereIn('id', $pendentes->pluck('id'))
            ->update(['payment_method' => 'pix']);

        try {
            $body = [
                'calendario'         => ['expiracao' => 1800],
                'devedor'            => ['cpf' => $cpf, 'nome' => Auth::user()->name],
                'valor'              => ['original' => number_format($valorTotal, 2, '.', '')],
                'chave'              => config('gerencianet.default_key_pix', '130ceaee-b233-481e-8feb-6029a5429b75'),
                'solicitacaoPagador' => 'Ativação de equipe - CotaFácil',
            ];

            $responsePix    = $this->efi()->pixCreateImmediateCharge([], $body);
            $txid           = $responsePix['txid'];
            $responseQrcode = $this->efi()->pixGenerateQRCode(['id' => $responsePix['loc']['id']]);
            $qrcode         = preg_replace('/^https?:\/\//', '', $responseQrcode['qrcode']);

            // Grava txid e define expires_at num único UPDATE (evita reset automático do MySQL)
            PendingTeamUser::whereIn('id', $pendentes->pluck('id'))
                ->update(['txid' => $txid, 'expires_at' => now()->addMinutes(30)]);

            // pending_ids: o pagamento deste QR ativa estes pedidos mesmo que outro QR seja gerado depois
            PixPendente::create([
                'txid'        => $txid,
                'status'      => 'pending',
                'tipo'        => 'team_user',
                'user_id'     => Auth::id(),
                'pending_ids' => $pendentes->pluck('id')->map(fn ($id) => (int) $id)->all(),
            ]);

            return response()->json([
                'success'    => true,
                'imagem'     => $responseQrcode['imagemQrcode'],
                'copiacola'  => ' ' . $qrcode,
                'txid'       => $txid,
                'valor_fmt'  => 'R$ ' . number_format($valorTotal, 2, ',', '.'),
                'quantidade' => $pendentes->count(),
            ]);
        } catch (\Exception $e) {
            PendingTeamUser::whereIn('id', $pendentes->pluck('id'))
                ->update(['payment_method' => 'pending', 'expires_at' => now()->addDays(30)]);
            return response()->json(['success' => false, 'error' => $e->getMessage()], 500);
        }
    }

    // Cartão para ativar TODOS os usuários da fila de uma vez
    public function gerarCartaoTodos(Request $request)
    {
        $request->validate(['paymentToken' => 'required|string']);

        $pendentes = PendingTeamUser::where('admin_user_id', Auth::id())
            ->where('status', 'pending')
            ->get();

        if ($pendentes->isEmpty()) {
            return response()->json(['success' => false, 'error' => 'Nenhum usuário na fila.']);
        }

        $valorTotal = $pendentes->sum('valor');

        try {
            $body = [
                'items' => [[
                    'name'   => 'Ativação de equipe - CotaFácil',
                    'amount' => 1,
                    'value'  => intval($valorTotal * 100),
                ]],
                'payment' => [
                    'credit_card' => [
                        'payment_token'   => $request->paymentToken,
                        'billing_address' => [
                            'street'       => 'Av. Não Informado',
                            'number'       => 'S/N',
                            'neighborhood' => 'Centro',
                            'zipcode'      => '74000000',
                            'city'         => 'Goiânia',
                            'state'        => 'GO',
                        ],
                        'customer' => [
                            'name'         => Auth::user()->name,
                            'cpf'          => preg_replace('/[^0-9]/', '', Auth::user()->cpf ?? '01375583174'),
                            'phone_number' => preg_replace('/[^0-9]/', '', Auth::user()->phone ?? '62999999999'),
                            'email'        => Auth::user()->email,
                            'birth'        => '1990-01-01',
                        ],
                    ],
                ],
                'metadata' => ['notification_url' => config('gerencianet.notification_url')],
            ];

            $response = $this->efi()->createOneStepCharge([], $body);

            $status = $response['data']['status'] ?? '';

            if (!in_array($status, ['paid', 'approved'])) {
                return response()->json(['success' => false, 'error' => 'Pagamento recusado pela operadora.']);
            }

            PendingTeamUser::whereIn('id', $pendentes->pluck('id'))->update(['payment_method' => 'cartao']);
            $this->activator()->ativarTodos($pendentes);

            return response()->json(['success' => true]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'error' => $e->getMessage()], 500);
        }
    }

    // Gera cobrança PIX para ativar usuário da fila
    public function gerarPix(Request $request)
    {
        $request->validate([
            'pending_id' => 'required|integer',
            'cpf'        => 'required|string|min:11',
        ]);

        $pending = PendingTeamUser::where('id', $request->pending_id)
            ->where('admin_user_id', Auth::id())
            ->where('status', 'pending')
            ->firstOrFail();

        $pending->update(['payment_method' => 'pix']);

        $cpf = preg_replace('/[^0-9]/', '', $request->cpf);

        try {
            $body = [
                'calendario'         => ['expiracao' => 1800],
                'devedor'            => ['cpf' => $cpf, 'nome' => Auth::user()->name],
                'valor'              => ['original' => number_format($pending->valor, 2, '.', '')],
                'chave'              => config('gerencianet.default_key_pix', '130ceaee-b233-481e-8feb-6029a5429b75'),
                'solicitacaoPagador' => 'Ativação de usuário - Equipe CotaFácil',
            ];

            $responsePix    = $this->efi()->pixCreateImmediateCharge([], $body);
            $txid           = $responsePix['txid'];
            $responseQrcode = $this->efi()->pixGenerateQRCode(['id' => $responsePix['loc']['id']]);
            $qrcode         = preg_replace('/^https?:\/\//', '', $responseQrcode['qrcode']);

            // Define txid e expires_at num único UPDATE (evita reset automático do MySQL)
            $pending->update(['txid' => $txid, 'expires_at' => now()->addMinutes(30)]);

            // pending_ids: o pagamento deste QR ativa este pedido mesmo que outro QR seja gerado depois
            PixPendente::create([
                'txid'        => $txid,
                'status'      => 'pending',
                'tipo'        => 'team_user',
                'user_id'     => Auth::id(),
                'pending_ids' => [(int) $pending->id],
            ]);

            return response()->json([
                'success'   => true,
                'imagem'    => $responseQrcode['imagemQrcode'],
                'copiacola' => ' ' . $qrcode,
                'txid'      => $txid,
                'valor_fmt' => 'R$ ' . number_format($pending->valor, 2, ',', '.'),
                'is_trial'  => $pending->inclui_ativacao_admin,
            ]);
        } catch (\Exception $e) {
            $pending->update(['payment_method' => 'pending', 'expires_at' => now()->addDays(30)]);
            return response()->json(['success' => false, 'error' => $e->getMessage()], 500);
        }
    }

    // Polling: verifica se o PIX foi pago e ativa o usuário
    // Com ?info=1 retorna dados de trial sem necessitar de txid
    public function verificar(Request $request)
    {
        if ($request->boolean('info')) {
            $assinatura = Assinatura::where('user_id', Auth::id())->first();
            $isTrial    = $assinatura && $assinatura->status === 'trial';
            $quantidade = $isTrial ? 2 : 1;
            $valorTotal = self::PRECO_POR_USUARIO * $quantidade;
            return response()->json([
                'is_trial'   => $isTrial,
                'quantidade' => $quantidade,
                'valor_fmt'  => 'R$ ' . number_format($valorTotal, 2, ',', '.'),
            ]);
        }

        $txid     = (string) $request->input('txid');
        $pendings = PendingTeamUser::whereIn('id', TeamUserActivator::idsDoTxid($txid))
            ->where('admin_user_id', Auth::id())
            ->get();

        if ($pendings->isEmpty()) {
            return response()->json(['pago' => false]);
        }

        // Todos já pagos (o webhook pode ter chegado antes do polling)
        if ($pendings->every(fn($p) => $p->status === 'paid')) {
            return response()->json(['pago' => true]);
        }

        $abertos = $pendings->whereIn('status', ['pending', 'expired'])->values();
        $first   = $abertos->first();
        if ($first->status === 'expired' || $first->expires_at->isPast()) {
            PendingTeamUser::whereIn('id', $abertos->pluck('id'))->update(['status' => 'expired']);
            return response()->json(['pago' => false, 'expirado' => true]);
        }

        // Consulta status direto na Efi Bank (não depende de webhook)
        try {
            $detail    = $this->efi()->pixDetailCharge(['txid' => $txid]);
            $efiStatus = $detail['status'] ?? null;
        } catch (\Exception $e) {
            \Log::error('Erro ao consultar PIX na Efi: ' . $e->getMessage());
            return response()->json(['pago' => false]);
        }

        if ($efiStatus !== 'CONCLUIDA') {
            return response()->json(['pago' => false]);
        }

        // Marca PixPendente como aprovado para consistência (e para o webhook não reprocessar)
        PixPendente::where('txid', $txid)
            ->where('status', 'pending')
            ->update(['status' => 'approved']);

        // Dinheiro entrou. Se a ativação falhar, devolve a mensagem em JSON (200) em vez de 500:
        // o polling do navegador parava num laço de erros a cada 5 s (caso Amuedo).
        try {
            $this->activator()->ativarTodos($abertos);
        } catch (\Throwable $e) {
            \Log::error("Equipe: PIX {$txid} pago, ativação falhou: " . $e->getMessage());
            return response()->json([
                'pago' => false,
                'erro' => 'Pagamento recebido, mas a ativação falhou: ' . $e->getMessage() . ' Entre em contato com o suporte.',
            ]);
        }

        return response()->json(['pago' => true]);
    }

    // Cartão: processa imediatamente (síncrono)
    public function gerarCartao(Request $request)
    {
        $request->validate([
            'pending_id'   => 'required|integer',
            'paymentToken' => 'required|string',
        ]);

        $pending = PendingTeamUser::where('id', $request->pending_id)
            ->where('admin_user_id', Auth::id())
            ->where('status', 'pending')
            ->firstOrFail();

        $valorTotal = $pending->valor;

        try {
            $body = [
                'items' => [[
                    'name'   => 'Ativação de usuário - Equipe CotaFácil',
                    'amount' => 1,
                    'value'  => intval($valorTotal * 100),
                ]],
                'payment' => [
                    'credit_card' => [
                        'payment_token'   => $request->paymentToken,
                        'billing_address' => [
                            'street'       => 'Av. Não Informado',
                            'number'       => 'S/N',
                            'neighborhood' => 'Centro',
                            'zipcode'      => '74000000',
                            'city'         => 'Goiânia',
                            'state'        => 'GO',
                        ],
                        'customer' => [
                            'name'         => Auth::user()->name,
                            'cpf'          => preg_replace('/[^0-9]/', '', Auth::user()->cpf ?? '01375583174'),
                            'phone_number' => preg_replace('/[^0-9]/', '', Auth::user()->phone ?? '62999999999'),
                            'email'        => Auth::user()->email,
                            'birth'        => '1990-01-01',
                        ],
                    ],
                ],
                'metadata' => ['notification_url' => config('gerencianet.notification_url')],
            ];

            $response = $this->efi()->createOneStepCharge([], $body);

            $status = $response['data']['status'] ?? '';
            if (!in_array($status, ['paid', 'approved'])) {
                return response()->json(['success' => false, 'error' => 'Pagamento recusado pela operadora.']);
            }

            $pending->update(['payment_method' => 'cartao']);
            $this->activator()->ativarTodos(collect([$pending]));

            return response()->json(['success' => true]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'error' => $e->getMessage()], 500);
        }
    }
}
