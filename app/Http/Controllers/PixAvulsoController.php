<?php

namespace App\Http\Controllers;

use App\Models\PixPendente;
use App\Services\PixAvulsoService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * PIX avulso (apenas desenvolvedores): gera QR Code + copia e cola de valor livre
 * pela API da Efi e acompanha o pagamento, sem abrir o app do banco.
 */
class PixAvulsoController extends Controller
{
    public function __construct(private PixAvulsoService $service)
    {
    }

    public function index()
    {
        $avulsos = PixPendente::where('tipo', 'avulso')
            ->orderByDesc('id')
            ->limit(100)
            ->get();

        return view('financeiro.pix-avulso', compact('avulsos'));
    }

    public function gerar(Request $request)
    {
        $dados = $request->validate([
            'valor'     => 'required|numeric|min:1|max:99999.99',
            'descricao' => 'required|string|max:140',
            'nome'      => 'nullable|string|max:200',
            'cpf'       => 'nullable|string|max:18',
        ], [
            'valor.required'     => 'Informe o valor.',
            'valor.min'          => 'O valor mínimo é R$ 1,00.',
            'descricao.required' => 'Informe uma descrição (aparece para quem paga).',
            'descricao.max'      => 'A descrição pode ter no máximo 140 caracteres.',
        ]);

        $cpf = isset($dados['cpf']) ? preg_replace('/\D/', '', $dados['cpf']) : '';
        if ($cpf !== '' && strlen($cpf) !== 11) {
            return response()->json(['success' => false, 'error' => 'CPF deve ter 11 dígitos (ou deixe em branco).'], 422);
        }

        try {
            $resultado = $this->service->gerar(
                (float) $dados['valor'],
                $dados['descricao'],
                $dados['nome'] ?? null,
                $cpf !== '' ? $cpf : null,
                Auth::id()
            );
        } catch (\Throwable $e) {
            Log::error('PIX avulso: erro ao gerar cobrança: ' . $e->getMessage());
            return response()->json(['success' => false, 'error' => 'Efi recusou a cobrança: ' . $e->getMessage()], 500);
        }

        return response()->json([
            'success'   => true,
            'id'        => $resultado['pix']->id,
            'txid'      => $resultado['pix']->txid,
            'imagem'    => $resultado['imagem'],
            'copiacola' => PixAvulsoService::limparCopiaCola($resultado['pix']->copia_cola),
            'valor_fmt' => 'R$ ' . number_format((float) $resultado['pix']->valor, 2, ',', '.'),
            'expira_em' => $resultado['pix']->expira_em?->format('d/m/Y H:i'),
        ]);
    }

    public function verificar(PixPendente $pix)
    {
        abort_unless($pix->tipo === 'avulso', 404);

        if ($pix->status === 'cancelled') {
            return response()->json(['pago' => false, 'status_efi' => 'REMOVIDA_PELO_USUARIO_RECEBEDOR', 'cancelado' => true]);
        }

        try {
            $statusEfi = $this->service->verificar($pix);
        } catch (\Throwable $e) {
            Log::error("PIX avulso {$pix->txid}: erro ao consultar Efi: " . $e->getMessage());
            return response()->json(['pago' => false, 'erro' => 'Não foi possível consultar a Efi: ' . $e->getMessage()], 500);
        }

        return response()->json([
            'pago'       => $pix->status === 'approved',
            'status_efi' => $statusEfi,
            'pago_em'    => $pix->pago_em?->format('d/m/Y H:i'),
        ]);
    }

    public function cancelar(PixPendente $pix)
    {
        abort_unless($pix->tipo === 'avulso', 404);

        try {
            $this->service->cancelar($pix);
        } catch (\Throwable $e) {
            Log::warning("PIX avulso {$pix->txid}: cancelamento recusado: " . $e->getMessage());
            return response()->json(['success' => false, 'error' => $e->getMessage(), 'pago' => $pix->status === 'approved'], 422);
        }

        return response()->json(['success' => true, 'status' => 'cancelled']);
    }

    public function qrcode(PixPendente $pix)
    {
        abort_unless($pix->tipo === 'avulso' && $pix->loc_id, 404);

        try {
            $imagem = $this->service->imagemQrcode($pix);
        } catch (\Throwable $e) {
            Log::error("PIX avulso {$pix->txid}: erro ao regerar QR: " . $e->getMessage());
            return response()->json(['success' => false, 'error' => $e->getMessage()], 500);
        }

        return response()->json([
            'success'   => true,
            'imagem'    => $imagem,
            'copiacola' => PixAvulsoService::limparCopiaCola($pix->copia_cola), // cobranças antigas podem ter o https:// gravado
            'valor_fmt' => 'R$ ' . number_format((float) $pix->valor, 2, ',', '.'),
            'descricao' => $pix->descricao,
        ]);
    }
}
