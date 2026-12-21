<?php

namespace App\Services;

use App\Models\PixPendente;
use Efi\EfiPay;

/**
 * PIX avulso: cobrança imediata de valor livre criada pelo desenvolvedor e enviada
 * à mão ao cliente. Usa a mesma conta/chave Efi das assinaturas. O webhook genérico
 * (CallbackController::pixWebhook) já marca o txid como 'approved'; aqui só fica o
 * que é específico: gerar, regerar o QR e consultar direto na Efi.
 */
class PixAvulsoService
{
    public const EXPIRACAO_PADRAO = 86400; // 24 h

    private ?EfiPay $efi;

    /** Recebe um EfiPay pronto (testes) ou cria sob demanda com as credenciais do config. */
    public function __construct(?EfiPay $efi = null)
    {
        $this->efi = $efi;
    }

    private function efi(): EfiPay
    {
        if ($this->efi === null) {
            $mode = config('gerencianet.mode');
            $this->efi = new EfiPay([
                'client_id'     => config("gerencianet.{$mode}.client_id"),
                'client_secret' => config("gerencianet.{$mode}.client_secret"),
                'certificate'   => base_path('certs/' . config("gerencianet.{$mode}.certificate_name")),
                'sandbox'       => config('gerencianet.is_sandbox'),
                'debug'         => false,
            ]);
        }

        return $this->efi;
    }

    /**
     * Cria a cobrança na Efi e grava em pix_pendentes (tipo 'avulso').
     *
     * @return array{pix: PixPendente, imagem: string}
     */
    public function gerar(float $valor, string $descricao, ?string $nome, ?string $cpf, int $userId, int $expiracao = self::EXPIRACAO_PADRAO): array
    {
        $body = [
            'calendario'         => ['expiracao' => $expiracao],
            'valor'              => ['original' => number_format($valor, 2, '.', '')],
            'chave'              => config('gerencianet.default_key_pix'),
            'solicitacaoPagador' => mb_substr($descricao, 0, 140),
        ];

        // A Efi exige cpf E nome juntos quando o devedor é informado.
        $cpf = $cpf !== null ? preg_replace('/\D/', '', $cpf) : '';
        if ($cpf !== '' && $nome !== null && trim($nome) !== '') {
            $body['devedor'] = ['cpf' => $cpf, 'nome' => trim($nome)];
        }

        $cobranca = $this->efi()->pixCreateImmediateCharge([], $body);
        $qr       = $this->efi()->pixGenerateQRCode(['id' => $cobranca['loc']['id']]);

        $pix = PixPendente::create([
            'txid'         => $cobranca['txid'],
            'status'       => 'pending',
            'tipo'         => 'avulso',
            'user_id'      => $userId,
            'valor'        => $valor,
            'descricao'    => mb_substr($descricao, 0, 140),
            'pagador_nome' => $nome !== null && trim($nome) !== '' ? trim($nome) : null,
            'loc_id'       => $cobranca['loc']['id'],
            'copia_cola'   => self::limparCopiaCola($qr['qrcode']),
            'expira_em'    => now()->addSeconds($expiracao),
        ]);

        return ['pix' => $pix, 'imagem' => $qr['imagemQrcode']];
    }

    /**
     * Em produção a Efi devolve o copia e cola com "https://" na frente (mesmo
     * tratamento do TeamUserController). O payload BR Code começa em "000201".
     */
    public static function limparCopiaCola(?string $qrcode): string
    {
        return trim(preg_replace('/^\s*https?:\/\//i', '', (string) $qrcode));
    }

    /** Imagem (data URI) do QR de uma cobrança já criada. */
    public function imagemQrcode(PixPendente $pix): string
    {
        $qr = $this->efi()->pixGenerateQRCode(['id' => (int) $pix->loc_id]);

        return $qr['imagemQrcode'];
    }

    /**
     * Consulta a cobrança na Efi e, se CONCLUIDA, marca como paga.
     * Retorna o status da Efi ('CONCLUIDA', 'ATIVA', 'REMOVIDA_PELO_USUARIO_RECEBEDOR', ...).
     */
    public function verificar(PixPendente $pix): string
    {
        if ($pix->status === 'approved') {
            return 'CONCLUIDA';
        }

        $detalhe = $this->efi()->pixDetailCharge(['txid' => $pix->txid]);
        $status  = $detalhe['status'] ?? 'DESCONHECIDO';

        if ($status === 'CONCLUIDA') {
            self::marcarPago($pix->txid);
            $pix->refresh();
        }

        return $status;
    }

    /**
     * Remove a cobrança na Efi (status REMOVIDA_PELO_USUARIO_RECEBEDOR) e marca
     * 'cancelled' aqui. Só para cobrança ainda não paga: valor digitado errado etc.
     */
    public function cancelar(PixPendente $pix): void
    {
        if ($pix->status !== 'pending') {
            throw new \RuntimeException('Só é possível cancelar uma cobrança pendente.');
        }

        // A Efi só aceita a remoção enquanto a cobrança está ATIVA. Se já foi paga
        // nesse meio-tempo, registra o pagamento em vez de cancelar.
        $detalhe = $this->efi()->pixDetailCharge(['txid' => $pix->txid]);
        if (($detalhe['status'] ?? null) === 'CONCLUIDA') {
            self::marcarPago($pix->txid);
            $pix->refresh();
            throw new \RuntimeException('Esta cobrança já foi PAGA, não dá para cancelar.');
        }

        $this->efi()->pixUpdateCharge(['txid' => $pix->txid], ['status' => 'REMOVIDA_PELO_USUARIO_RECEBEDOR']);

        $pix->update(['status' => 'cancelled']);
    }

    /** Idempotente: usado pelo polling e pelo webhook. */
    public static function marcarPago(string $txid): void
    {
        PixPendente::where('txid', $txid)->where('tipo', 'avulso')->update([
            'status' => 'approved',
        ]);
        PixPendente::where('txid', $txid)->where('tipo', 'avulso')->whereNull('pago_em')->update([
            'pago_em' => now(),
        ]);
    }
}
