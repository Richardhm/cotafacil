<?php

namespace App\Http\Controllers;

use App\Models\HapvidaImportacao;
use App\Models\Plano;
use App\Models\TabelaOrigens;
use App\Services\HapvidaImportacao\ImportacaoService;
use App\Services\HapvidaImportacao\PaginaParser;
use App\Services\HapvidaImportacao\PdfTexto;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Importação automática das tabelas de preço Hapvida (PDFs Individual, Super Simples e Ambulatorial).
 * Fluxo: upload → análise (itens por cidade/plano) → conferência → gravar no banco local → SQL para produção.
 */
class HapvidaImportacaoController extends Controller
{
    public function __construct(private readonly ImportacaoService $service)
    {
    }

    public function index(): View
    {
        $importacoes = HapvidaImportacao::withCount([
            'itens as prontos_count'   => fn ($q) => $q->where('status', 'pronto'),
            'itens as pendentes_count' => fn ($q) => $q->where('status', 'pendente'),
            'itens as gravados_count'  => fn ($q) => $q->where('status', 'gravado'),
        ])->orderByDesc('id')->limit(40)->get();

        return view('hapvida-importacao.index', [
            'importacoes'       => $importacoes,
            'pdftotextOk'       => (new PdfTexto())->disponivel(),
            'pdftotextBinario'  => (new PdfTexto())->binario(),
        ]);
    }

    public function upload(Request $request): RedirectResponse
    {
        $request->validate([
            'arquivos'   => ['required', 'array', 'min:1', 'max:6'],
            'arquivos.*' => ['required', 'file', 'mimes:pdf', 'max:40960'],
        ], [], ['arquivos' => 'arquivos PDF']);

        $criadas = [];
        $erros = [];
        foreach ($request->file('arquivos') as $arquivo) {
            try {
                $criadas[] = $this->service->processarArquivo($arquivo, $request->user()?->id);
            } catch (\Throwable $e) {
                $erros[] = $arquivo->getClientOriginalName() . ': ' . $e->getMessage();
            }
        }

        if (count($criadas) === 1 && !$erros) {
            return redirect()->route('hapvida-importacao.show', $criadas[0])
                ->with('sucesso', 'Arquivo analisado. Confira os valores antes de gravar.');
        }

        return redirect()->route('hapvida-importacao.index')
            ->with('sucesso', count($criadas) ? count($criadas) . ' arquivo(s) analisado(s).' : null)
            ->with('erro', $erros ? implode(' | ', $erros) : null);
    }

    public function show(HapvidaImportacao $importacao): View
    {
        $peso = ['pendente' => 0, 'pronto' => 1, 'gravado' => 2, 'desfeito' => 3, 'ignorado' => 4];
        $itens = $importacao->itens()->get()
            ->sortBy(fn ($i) => sprintf('%03d|%d|%03d|%s', $i->pagina, $peso[$i->status] ?? 9, $i->plano_id ?? 999, $i->tipo_item === 'tabelas' ? 'a' : 'b'))
            ->values();
        $planos = Plano::whereIn('id', $itens->pluck('plano_id')->filter()->unique())->pluck('nome', 'id');
        $faixas = DB::table('faixa_etarias')->orderBy('id')->pluck('nome', 'id');
        $cidadesBanco = TabelaOrigens::orderBy('uf')->orderBy('nome')->get(['id', 'nome', 'uf']);
        $nomeCidade = $cidadesBanco->mapWithKeys(fn ($c) => [$c->id => $c->nome . ' - ' . $c->uf]);
        $parser = new PaginaParser();

        // agrupa por página (uma cidade por página)
        $paginas = [];
        foreach ($itens as $item) {
            $p = $item->pagina;
            $paginas[$p] ??= [
                'pagina'     => $p,
                'cidade_pdf' => trim(($item->cidade_pdf ?? '?') . ' - ' . ($item->uf_pdf ?? '')),
                'cidade_id'  => $item->tabela_origens_id,
                'cidade'     => $item->tabela_origens_id ? ($nomeCidade[$item->tabela_origens_id] ?? '#' . $item->tabela_origens_id) : null,
                'itens'      => [],
                'pendente'   => false,
            ];
            $paginas[$p]['itens'][] = $this->prepararItem($item, $planos, $parser, $importacao);
            if ($item->status === 'pendente') {
                $paginas[$p]['pendente'] = true;
            }
        }
        // páginas com pendência primeiro
        uasort($paginas, fn ($a, $b) => [$b['pendente'], $a['pagina']] <=> [$a['pendente'], $b['pagina']]);

        $resumo = [
            'pronto'   => $itens->where('status', 'pronto')->count(),
            'pendente' => $itens->where('status', 'pendente')->count(),
            'ignorado' => $itens->where('status', 'ignorado')->count(),
            'gravado'  => $itens->where('status', 'gravado')->count(),
            'desfeito' => $itens->where('status', 'desfeito')->count(),
        ];

        return view('hapvida-importacao.show', compact('importacao', 'paginas', 'faixas', 'cidadesBanco', 'resumo'));
    }

    /** Linhas prontas para a tela: comparação atual → novo por (copart, odonto, acomodação). */
    private function prepararItem($item, $planos, PaginaParser $parser, HapvidaImportacao $importacao): array
    {
        $dados = [
            'item'        => $item,
            'plano'       => $item->plano_id ? ($planos[$item->plano_id] ?? '#' . $item->plano_id) : null,
            'linhas'      => [],
            'pdf'         => null,
            'fator_sugerido' => null,
        ];
        foreach ($item->alertas ?? [] as $a) {
            if (preg_match('/PDF × ([\d,]+)/u', $a, $m)) {
                $dados['fator_sugerido'] = $m[1];
            }
        }

        if ($item->tipo_item === 'tabelas') {
            $atuais = [];
            foreach ($item->dados_atuais ?? [] as $a) {
                $atuais[$a['acomodacao_id'] . '|' . $a['faixa_etaria_id'] . '|' . $a['coparticipacao'] . '|' . $a['odonto']] = $a['valor'];
            }
            $gravados = [];
            foreach ($item->dados_anteriores ?? [] as $a) {
                $gravados[$a['acomodacao_id'] . '|' . $a['faixa_etaria_id'] . '|' . $a['coparticipacao'] . '|' . $a['odonto']] = $a;
            }
            $linhas = [];
            foreach ($item->dados_novos ?? [] as $r) {
                $k = $r['coparticipacao'] . '|' . $r['odonto'] . '|' . $r['acomodacao_id'];
                $linhas[$k] ??= [
                    'copart'  => $r['coparticipacao'] ? 'Copart Total' : 'Copart Parcial',
                    'odonto'  => $r['odonto'] ? 'Com odonto' : 'Sem odonto',
                    'acom'    => $parser->nomeAcom((int) $r['acomodacao_id']),
                    'celulas' => [],
                ];
                $chave = $r['acomodacao_id'] . '|' . $r['faixa_etaria_id'] . '|' . $r['coparticipacao'] . '|' . $r['odonto'];
                $atual = $atuais[$chave] ?? null;
                $novo = (float) $r['valor'];
                if (isset($gravados[$chave])) { // já gravado: mostra o que foi gravado (com fator)
                    $atual = $gravados[$chave]['valor'];
                    $novo = (float) $gravados[$chave]['novo'];
                }
                $var = ($atual !== null && $atual > 0) ? ($novo - $atual) / $atual * 100 : null;
                $linhas[$k]['celulas'][(int) $r['faixa_etaria_id']] = [
                    'atual' => $atual,
                    'novo'  => $novo,
                    'var'   => $var,
                    'classe' => $var === null ? 'novo' : ($var < -5 || $var > 40 ? 'fora' : ($var == 0 ? 'igual' : 'ok')),
                ];
            }
            $dados['linhas'] = array_values($linhas);
        } else {
            $campos = $item->dados_novos['campos'] ?? [];
            $atual = $item->dados_atuais;
            $pdf = [];
            foreach ($campos as $campo => $v) {
                $pdf[] = [
                    'chave'          => $campo,
                    'campo'          => ucfirst(str_replace('_', ' ', $campo)),
                    'parcial_atual'  => $atual[$campo . '_parcial'] ?? null,
                    'parcial_novo'   => $v['parcial'],
                    'total_atual'    => $atual[$campo . '_total'] ?? null,
                    'total_novo'     => $v['total'],
                ];
            }
            $dados['pdf'] = [
                'campos'       => $pdf,
                'linha02_atual' => $atual['linha02'] ?? null,
                'linha03_atual' => $atual['linha03'] ?? null,
                'novos'        => $this->service->valoresPdf($item, $importacao),
                'existe'       => $atual !== null,
            ];
        }

        return $dados;
    }

    public function cidade(Request $request, HapvidaImportacao $importacao): RedirectResponse
    {
        $dados = $request->validate([
            'pagina'    => ['required', 'integer', 'min:1'],
            'cidade_id' => ['nullable', 'integer', 'exists:tabela_origens,id'],
            'ignorar'   => ['nullable', 'boolean'],
        ]);
        if (empty($dados['ignorar']) && empty($dados['cidade_id'])) {
            return back()->with('erro', 'Escolha a cidade ou marque "ignorar esta página".');
        }
        $this->service->definirCidade($importacao, (int) $dados['pagina'], empty($dados['ignorar']) ? (int) $dados['cidade_id'] : null);

        return redirect()->route('hapvida-importacao.show', $importacao)->withFragment('pagina-' . $dados['pagina'])
            ->with('sucesso', empty($dados['ignorar']) ? 'Cidade definida e valores recomparados com o banco.' : 'Página ignorada.');
    }

    public function gravar(Request $request, HapvidaImportacao $importacao): RedirectResponse
    {
        $dados = $request->validate([
            'itens'          => ['required', 'array', 'min:1'],
            'itens.*'        => ['integer'],
            'fator'          => ['nullable', 'array'],
            'fator.*'        => ['nullable', 'string', 'max:10'],
            'formato_valor'  => ['required', 'in:sem_rs,com_rs'],
            'formato_isento' => ['required', 'in:auto,Isento,-'],
        ], [], ['itens' => 'itens']);

        $fatores = [];
        foreach ($dados['fator'] ?? [] as $id => $f) {
            $f = trim((string) $f);
            if ($f === '' || $f === '1') {
                continue;
            }
            $valor = (float) str_replace(',', '.', $f);
            if ($valor <= 0 || $valor > 5) {
                return back()->with('erro', 'Fator inválido ("' . $f . '") no item #' . $id . '. Use algo como 1 ou 1,02.');
            }
            $fatores[(int) $id] = $valor;
        }

        $res = $this->service->gravar($importacao, array_map('intval', $dados['itens']), $fatores, [
            'formato_valor'  => $dados['formato_valor'],
            'formato_isento' => $dados['formato_isento'],
        ]);

        $msg = $res['gravados'] . ' item(ns) gravado(s) no banco local.';
        if ($res['gravados'] > 0) {
            $msg .= ' Baixe o SQL para produção quando terminar a conferência.';
        }

        return redirect()->route('hapvida-importacao.show', $importacao)
            ->with('sucesso', $msg)
            ->with('erro', $res['erros'] ? implode(' | ', $res['erros']) : null);
    }

    public function desfazer(HapvidaImportacao $importacao): RedirectResponse
    {
        $n = $this->service->desfazer($importacao);

        return redirect()->route('hapvida-importacao.show', $importacao)
            ->with('sucesso', $n . ' item(ns) desfeito(s): o banco local voltou aos valores anteriores.');
    }

    public function sql(HapvidaImportacao $importacao): Response
    {
        return $this->download($this->service->sqlProducao($importacao), 'hapvida-importacao-' . $importacao->id . '-APLICAR.sql');
    }

    public function sqlReversao(HapvidaImportacao $importacao): Response
    {
        return $this->download($this->service->sqlReversao($importacao), 'hapvida-importacao-' . $importacao->id . '-REVERSAO.sql');
    }

    public function destroy(HapvidaImportacao $importacao): RedirectResponse
    {
        if ($importacao->itens()->where('status', 'gravado')->exists()) {
            return back()->with('erro', 'Esta importação tem itens gravados. Desfaça antes de apagar.');
        }
        if ($importacao->arquivo_caminho && is_file($importacao->arquivo_caminho)) {
            @unlink($importacao->arquivo_caminho);
        }
        $importacao->delete();

        return redirect()->route('hapvida-importacao.index')->with('sucesso', 'Importação apagada.');
    }

    private function download(string $conteudo, string $nome): Response
    {
        return response($conteudo, 200, [
            'Content-Type'        => 'application/sql; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $nome . '"',
        ]);
    }
}
