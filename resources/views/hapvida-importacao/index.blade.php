<x-app-layout>
<style>
    .hi-wrap { max-width: 1100px; margin: 0 auto; padding: 16px; color: #fff; }
    .hi-titulo { margin-bottom: 16px; padding: 8px; border-radius: 6px; background: rgba(254,254,254,0.18); backdrop-filter: blur(15px); border: 1px solid #fff; text-align: center; font-weight: 700; font-size: 13px; text-transform: uppercase; }
    .hi-titulo small { display: block; font-weight: 400; opacity: .75; text-transform: none; font-size: 11px; margin-top: 2px; }
    .hi-painel { border-radius: 12px; background: rgba(255,255,255,0.12); backdrop-filter: blur(15px); border: 1px solid rgba(255,255,255,0.2); padding: 16px; margin-bottom: 16px; }
    .hi-painel h2 { font-size: 13px; text-transform: uppercase; letter-spacing: .05em; font-weight: 600; margin-bottom: 12px; }
    .hi-msg { padding: 10px 14px; border-radius: 8px; margin-bottom: 12px; font-size: 13px; }
    .hi-msg.ok { background: rgba(34,197,94,0.25); border: 1px solid rgba(34,197,94,0.6); }
    .hi-msg.erro { background: rgba(239,68,68,0.25); border: 1px solid rgba(239,68,68,0.6); }
    .hi-input { width: 100%; border-radius: 8px; background: rgba(255,255,255,0.1); border: 1px solid rgba(255,255,255,0.2); color: #fff; font-size: 13px; padding: 8px 12px; }
    .hi-btn { display: inline-block; padding: 8px 16px; border-radius: 8px; font-size: 13px; font-weight: 600; color: #fff; background: rgba(59,130,246,0.8); border: 0; cursor: pointer; text-decoration: none; }
    .hi-btn:hover { background: rgba(59,130,246,1); }
    .hi-btn.cinza { background: rgba(255,255,255,0.15); }
    .hi-btn.vermelho { background: rgba(239,68,68,0.6); }
    .hi-tabela { width: 100%; border-collapse: collapse; font-size: 12px; }
    .hi-tabela th, .hi-tabela td { padding: 6px 8px; border-bottom: 1px solid rgba(255,255,255,0.12); text-align: left; vertical-align: middle; }
    .hi-tabela th { font-size: 11px; text-transform: uppercase; opacity: .7; }
    .hi-badge { display: inline-block; padding: 2px 8px; border-radius: 999px; font-size: 11px; font-weight: 600; }
    .hi-badge.analisado { background: rgba(59,130,246,0.5); }
    .hi-badge.parcial { background: rgba(245,158,11,0.6); }
    .hi-badge.gravado { background: rgba(34,197,94,0.6); }
    .hi-badge.desfeito { background: rgba(255,255,255,0.25); }
    .hi-dica { font-size: 12px; opacity: .8; line-height: 1.5; }
    .hi-dica li { margin-bottom: 4px; }
</style>
<div class="hi-wrap">
    <div class="hi-titulo">
        Importação automática das tabelas Hapvida
        <small>Envie os PDFs de preço (Individual, Super Simples, Ambulatorial). Nada é gravado antes da conferência.</small>
    </div>

    @if (session('sucesso'))
        <div class="hi-msg ok">{{ session('sucesso') }}</div>
    @endif
    @if (session('erro'))
        <div class="hi-msg erro">{{ session('erro') }}</div>
    @endif
    @if ($errors->any())
        <div class="hi-msg erro">{{ implode(' | ', $errors->all()) }}</div>
    @endif
    @unless ($pdftotextOk)
        <div class="hi-msg erro">O programa <strong>pdftotext</strong> não foi encontrado em <code>{{ $pdftotextBinario }}</code>. Defina HAPVIDA_PDFTOTEXT no .env com o caminho do executável.</div>
    @endunless

    <div class="hi-painel">
        <h2>1. Enviar PDFs</h2>
        <form method="POST" action="{{ route('hapvida-importacao.upload') }}" enctype="multipart/form-data" style="display:flex; gap:12px; align-items:center; flex-wrap:wrap;">
            @csrf
            <input class="hi-input" style="flex:1; min-width:280px;" type="file" name="arquivos[]" accept="application/pdf,.pdf" multiple required>
            <button class="hi-btn" type="submit">Analisar</button>
        </form>
        <ul class="hi-dica" style="margin-top:12px; padding-left:18px; list-style: disc;">
            <li>Pode enviar os 3 PDFs de uma vez. Envie o <strong>Individual antes do Ambulatorial</strong>: a página do Ambulatorial de algumas cidades (Uberaba) não traz o valor do odonto e ele é lido do Individual.</li>
            <li>Cada página vira itens por plano (Nosso Plano, Nosso Médico, Integrado, Pleno) + a grade de coparticipação (tabela pdf). MIX é ignorado.</li>
            <li>Cidade não encontrada, valor ilegível ou coluna que não casa com o cabeçalho ficam <strong>pendentes</strong> e não são gravados.</li>
            <li>Depois de gravar no banco local, baixe o SQL "APLICAR" para rodar em produção e guarde o SQL "REVERSÃO".</li>
        </ul>
    </div>

    <div class="hi-painel">
        <h2>2. Importações</h2>
        @if ($importacoes->isEmpty())
            <p class="hi-dica">Nenhum arquivo analisado ainda.</p>
        @else
            <table class="hi-tabela">
                <thead>
                    <tr><th>#</th><th>Arquivo</th><th>Tipo</th><th>Págs.</th><th>Prontos</th><th>Pendentes</th><th>Gravados</th><th>Status</th><th>Enviado em</th><th></th></tr>
                </thead>
                <tbody>
                @foreach ($importacoes as $imp)
                    <tr>
                        <td>{{ $imp->id }}</td>
                        <td><a href="{{ route('hapvida-importacao.show', $imp) }}" style="text-decoration:underline;">{{ $imp->arquivo_nome }}</a></td>
                        <td>{{ str_replace('_', ' ', (string) $imp->tipo) }}</td>
                        <td>{{ $imp->paginas }}</td>
                        <td>{{ $imp->prontos_count }}</td>
                        <td>{{ $imp->pendentes_count }}</td>
                        <td>{{ $imp->gravados_count }}</td>
                        <td><span class="hi-badge {{ $imp->status }}">{{ $imp->status }}</span></td>
                        <td>{{ $imp->created_at?->format('d/m/Y H:i') }}</td>
                        <td style="white-space:nowrap;">
                            <a class="hi-btn cinza" href="{{ route('hapvida-importacao.show', $imp) }}">Conferir</a>
                            @if ($imp->gravados_count == 0)
                                <form method="POST" action="{{ route('hapvida-importacao.destroy', $imp) }}" style="display:inline" onsubmit="return confirm('Apagar a análise #{{ $imp->id }}? (nada foi gravado)');">
                                    @csrf @method('DELETE')
                                    <button class="hi-btn vermelho" type="submit">Apagar</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
    </div>
</div>
</x-app-layout>
