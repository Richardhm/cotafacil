<?php

namespace App\Services;

use App\Models\PixPendente;
use Carbon\Carbon;
use Efi\EfiPay;
use Illuminate\Support\Str;

/**
 * PIX avulso: cobrança de valor livre criada pelo desenvolvedor e enviada à mão ao
 * cliente, na mesma chave Efi das assinaturas.
 *
 * O código é um PIX ESTÁTICO (BR Code EMV montado aqui: chave + valor + nome +
 * cidade + txid), igual ao que o app da Efi gera. A cobrança dinâmica da API
 * (pixCreateImmediateCharge) carrega o domínio qrcodespix.sejaefi.com.br dentro do
 * payload e o WhatsApp a trata como link, sem o botão "Copiar código Pix" (21/12/2026).
 *
 * Confirmação de pagamento: webhook da Efi (pix recebido com txid) ou consulta
 * direta em pixReceivedList filtrando pelo txid.
 */
class PixAvulsoService
{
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
     * Monta o código estático e grava em pix_pendentes (tipo 'avulso').
     *
     * @return array{pix: PixPendente}
     */
    public function gerar(float $valor, string $descricao, ?string $nome, ?string $cpf, int $userId): array
    {
        $txid    = self::gerarTxid();
        $payload = self::montarPayloadEstatico(
            (string) config('gerencianet.default_key_pix'),
            $valor,
            $txid,
            (string) config('gerencianet.pix_merchant_name'),
            (string) config('gerencianet.pix_merchant_city'),
            $descricao
        );

        $pix = PixPendente::create([
            'txid'         => $txid,
            'status'       => 'pending',
            'tipo'         => 'avulso',
            'user_id'      => $userId,
            'valor'        => $valor,
            'descricao'    => mb_substr($descricao, 0, 140),
            'pagador_nome' => $nome !== null && trim($nome) !== '' ? trim($nome) : null,
            'loc_id'       => null,       // estático: não há cobrança (loc) na Efi
            'copia_cola'   => $payload,
            'expira_em'    => null,       // estático não expira
        ]);

        return ['pix' => $pix];
    }

    /**
     * Consulta na Efi os Pix recebidos pela chave com este txid. Se houver, marca pago.
     * Retorna 'CONCLUIDA' ou 'ATIVA' (mesmo vocabulário das cobranças, que a tela já entende).
     */
    public function verificar(PixPendente $pix): string
    {
        if ($pix->status === 'approved') {
            return 'CONCLUIDA';
        }

        $inicio = Carbon::parse($pix->created_at)->subMinutes(5)->utc()->format('Y-m-d\TH:i:s\Z');
        $fim    = now()->addMinute()->utc()->format('Y-m-d\TH:i:s\Z');

        $lista     = $this->efi()->pixReceivedList(['inicio' => $inicio, 'fim' => $fim, 'txid' => $pix->txid]);
        $recebidos = $lista['pix'] ?? [];

        foreach ($recebidos as $recebido) {
            if (($recebido['txid'] ?? null) === $pix->txid) {
                self::marcarPago($pix->txid);
                $pix->refresh();

                return 'CONCLUIDA';
            }
        }

        return 'ATIVA';
    }

    /**
     * Descarta a cobrança aqui (status 'cancelled'). Um código estático não tem como ser
     * revogado na Efi: se alguém ainda pagar, o webhook registra o pagamento normalmente.
     * Antes de descartar, confere se já não foi pago.
     */
    public function cancelar(PixPendente $pix): void
    {
        if ($pix->status !== 'pending') {
            throw new \RuntimeException('Só é possível descartar uma cobrança pendente.');
        }

        if ($this->verificar($pix) === 'CONCLUIDA') {
            throw new \RuntimeException('Esta cobrança já foi PAGA, não dá para descartar.');
        }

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

    /** Cobranças dinâmicas antigas vinham com "https://" na frente do payload. */
    public static function limparCopiaCola(?string $qrcode): string
    {
        return trim(preg_replace('/^\s*https?:\/\//i', '', (string) $qrcode));
    }

    /** txid de QR estático: [A-Za-z0-9]{1,25}. "CF" + data/hora + aleatório = 25 chars. */
    public static function gerarTxid(): string
    {
        return 'CF' . now()->format('ymdHis') . strtoupper(Str::random(11));
    }

    /**
     * BR Code EMV de PIX estático com valor fixo e txid. Mesmo formato que o app da Efi
     * produz (validado contra um código real: CRC F879 em 21/12/2026).
     */
    public static function montarPayloadEstatico(string $chave, float $valor, string $txid, string $nome, string $cidade, ?string $descricao = null): string
    {
        $campo = fn (string $id, string $v) => $id . str_pad((string) strlen($v), 2, '0', STR_PAD_LEFT) . $v;

        $mai = $campo('00', 'BR.GOV.BCB.PIX') . $campo('01', $chave);
        $descricao = self::ascii((string) $descricao, 99 - strlen($mai) - 4);
        if ($descricao !== '') {
            $mai .= $campo('02', $descricao);
        }

        $payload = $campo('00', '01')
            . $campo('26', $mai)
            . $campo('52', '0000')
            . $campo('53', '986')
            . $campo('54', number_format($valor, 2, '.', ''))
            . $campo('58', 'BR')
            . $campo('59', self::ascii($nome, 25))
            . $campo('60', self::ascii($cidade, 15))
            . $campo('62', $campo('05', substr($txid, 0, 25)))
            . '6304';

        return $payload . strtoupper(str_pad(dechex(self::crc16($payload)), 4, '0', STR_PAD_LEFT));
    }

    /** Só ASCII imprimível (sem acento), limitado ao tamanho do campo EMV. */
    private static function ascii(string $texto, int $max): string
    {
        $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $texto) ?: $texto;
        $t = preg_replace('/[^A-Za-z0-9 .,\-\/]/', '', $t);
        $t = trim(preg_replace('/\s+/', ' ', $t));

        return substr($t, 0, max(0, $max));
    }

    /** CRC-16/CCITT-FALSE (poly 0x1021, init 0xFFFF), exigido pelo BR Code. */
    private static function crc16(string $dados): int
    {
        $crc = 0xFFFF;
        foreach (str_split($dados) as $byte) {
            $crc ^= ord($byte) << 8;
            for ($i = 0; $i < 8; $i++) {
                $crc = ($crc & 0x8000) ? (($crc << 1) ^ 0x1021) : ($crc << 1);
                $crc &= 0xFFFF;
            }
        }

        return $crc;
    }
}
