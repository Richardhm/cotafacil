<x-app-layout>
<style>
    .hi-wrap { max-width: 1500px; margin: 0 auto; padding: 16px; color: #fff; }
    .hi-titulo { margin-bottom: 12px; padding: 8px; border-radius: 6px; background: rgba(254,254,254,0.18); backdrop-filter: blur(15px); border: 1px solid #fff; text-align: center; font-weight: 700; font-size: 13px; text-transform: uppercase; }
    .hi-titulo small { display: block; font-weight: 400; opacity: .75; text-transform: none; font-size: 11px; margin-top: 2px; }
    .hi-painel { border-radius: 12px; background: rgba(255,255,255,0.12); backdrop-filter: blur(15px); border: 1px solid rgba(255,255,255,0.2); padding: 14px 16px; margin-bottom: 14px; }
    .hi-painel h2 { font-size: 13px; text-transform: uppercase; letter-spacing: .05em; font-weight: 600; margin-bottom: 10px; }
    .hi-msg { padding: 10px 14px; border-radius: 8px; margin-bottom: 12px; font-size: 13px; }
    .hi-msg.ok { background: rgba(34,197,94,0.25); border: 1px solid rgba(34,197,94,0.6); }
    .hi-msg.erro { background: rgba(239,68,68,0.25); border: 1px solid rgba(239,68,68,0.6); }
    .hi-btn { display: inline-block; padding: 7px 14px; border-radius: 8px; font-size: 12px; font-weight: 600; color: #fff; background: rgba(59,130,246,0.8); border: 0; cursor: pointer; text-decoration: none; }
    .hi-btn:hover { background: rgba(59,130,246,1); }
    .hi-btn.verde { background: rgba(34,197,94,0.75); }
    .hi-btn.cinza { background: rgba(255,255,255,0.15); }
    .hi-btn.laranja { background: rgba(245,158,11,0.75); }
    .hi-btn.vermelho { background: rgba(239,68,68,0.6); }
    .hi-barra { position: sticky; top: 0; z-index: 20; display: flex; gap: 10px; align-items: center; flex-wrap: wrap; padding: 10px 14px; border-radius: 10px; background: rgba(30,41,59,0.92); border: 1px solid rgba(255,255,255,0.25); margin-bottom: 14px; font-size: 12px; }
    .hi-barra label { display: inline-flex; align-items: center; gap: 4px; margin-right: 8px; }
    .hi-badge { display: inline-block; padding: 2px 8px; border-radius: 999px; font-size: 11px; font-weight: 600; white-space: nowrap; }
    .hi-badge.pronto { background: rgba(59,130,246,0.6); }
    .hi-badge.pendente { background: rgba(239,68,68,0.7); }
    .hi-badge.ignorado { background: rgba(255,255,255,0.2); }
    .hi-badge.gravado { background: rgba(34,197,94,0.7); }
    .hi-badge.desfeito { background: rgba(255,255,255,0.3); }
    .hi-pagina { border-left: 4px solid rgba(59,130,246,0.7); }
    .hi-pagina.pendente { border-left-color: rgba(239,68,68,0.9); }
    .hi-pagina-cab { display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; margin-bottom: 8px; }
    .hi-pagina-cab h3 { font-size: 15px; font-weight: 700; }
    .hi-pagina-cab h3 small { font-weight: 400; opacity: .7; font-size: 12px; margin-left: 8px; }
    .hi-item { border: 1px solid rgba(255,255,255,0.15); border-radius: 8px; padding: 10px 12px; margin-bottom: 8px; background: rgba(0,0,0,0.12); }
    .hi-item-cab { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; font-size: 13px; }
    .hi-item-cab .nome { font-weight: 700; }
    .hi-item-cab .tipo { opacity: .7; font-size: 11px; text-transform: uppercase; }
    .hi-item-cab .fator { margin-left: auto; display: inline-flex; align-items: center; gap: 6px; font-size: 12px; }
    .hi-item-cab .fator input { width: 64px; border-radius: 6px; background: rgba(255,255,255,0.1); border: 1px solid rgba(255,255,255,0.25); color: #fff; font-size: 12px; padding: 3px 6px; text-align: center; }
    .hi-lista { font-size: 12px; margin-top: 6px; padding-left: 16px; list-style: disc; }
    .hi-lista.pend li { color: #fecaca; }
    .hi-lista.alerta li { color: #fde68a; }
    .hi-lista.obs li { opacity: .75; }
    .hi-tabela { width: 100%; border-collapse: collapse; font-size: 11px; margin-top: 8px; }
    .hi-tabela th, .hi-tabela td { padding: 3px 5px; border-bottom: 1px solid rgba(255,255,255,0.1); text-align: right; white-space: nowrap; }
    .hi-tabela th { font-size: 10px; text-transform: uppercase; opacity: .7; }
    .hi-tabela td:first-child, .hi-tabela td:nth-child(2), .hi-tabela td:nth-child(3), .hi-tabela th:first-child, .hi-tabela th:nth-child(2), .hi-tabela th:nth-child(3) { text-align: left; }
    .hi-cel .atual { opacity: .6; }
    .hi-cel .novo { font-weight: 600; }
    .hi-cel .var { font-size: 10px; margin-left: 3px; }
    .hi-cel.ok .var { color: #86efac; }
    .hi-cel.igual .var { color: #cbd5e1; }
    .hi-cel.fora .var { color: #fca5a5; font-weight: 700; }
    .hi-cel.novo .var { color: #93c5fd; }
    details > summary { cursor: pointer; font-size: 12px; opacity: .85; margin-top: 6px; user-select: none; }
    .hi-select { border-radius: 6px; background: rgba(255,255,255,0.1); border: 1px solid rgba(255,255,255,0.25); color: #fff; font-size: 12px; padding: 4px 8px; max-width: 280px; }
    .hi-select option { color: #000; }
    .hi-resumo span { margin-right: 14px; }
    .hi-pdf-tab td, .hi-pdf-tab th { text-align: left; }
</style>
<div class="hi-wrap">
    <div class="hi-titulo">
        Conferência da importação #{{ $importacao->id }} &mdash; {{ $importacao->arquivo_nome }}
        <small>{{ str_replace('_', ' ', (string) $importacao->tipo) }} · {{ $importacao->paginas }} páginas · enviado em {{ $importacao->created_at?->format('d/m/Y H:i') }} · status: <strong>{{ $importacao->status }}</strong>@if ($importacao->gravado_em) · gravado em {{ $importacao->gravado_em->format('d/m/Y H:i') }}@endif</small>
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
    @foreach ($importacao->avisos ?? [] as $aviso)
        <div class="hi-msg erro">{{ $aviso }}</div>
    @endforeach

    <form method="POST" action="{{ route('hapvida-importacao.gravar', $importacao) }}" id="form-gravar" onsubmit="return confirmarGravar();">
        @csrf
        <div class="hi-barra">
            <span class="hi-resumo">
                <span class="hi-badge pronto">{{ $resumo['pronto'] }} prontos</span>
                <span class="hi-badge pendente">{{ $resumo['pendente'] }} pendentes</span>
                <span class="hi-badge gravado">{{ $resumo['gravado'] }} gravados</span>
                <span class="hi-badge ignorado">{{ $resumo['ignorado'] }} ignorados</span>
                @if ($resumo['desfeito'])<span class="hi-badge desfeito">{{ $resumo['desfeito'] }} desfeitos</span>@endif
            </span>
            <span style="border-left:1px solid rgba(255,255,255,.3); height:22px;"></span>
            <span>
                Tabela pdf:
                <label><input type="radio" name="formato_valor" value="sem_rs" {{ $importacao->opcao('formato_valor', 'sem_rs') === 'sem_rs' ? 'checked' : '' }}> 45,79</label>
                <label><input type="radio" name="formato_valor" value="com_rs" {{ $importacao->opcao('formato_valor', 'sem_rs') === 'com_rs' ? 'checked' : '' }}> R$ 45,79</label>
                &nbsp; isento:
                <label title="Mantém o que a linha atual da cidade usa (Isento ou -); linha nova recebe Isento"><input type="radio" name="formato_isento" value="auto" {{ $importacao->opcao('formato_isento', 'auto') === 'auto' ? 'checked' : '' }}> como está</label>
                <label><input type="radio" name="formato_isento" value="Isento" {{ $importacao->opcao('formato_isento', 'auto') === 'Isento' ? 'checked' : '' }}> Isento</label>
                <label><input type="radio" name="formato_isento" value="-" {{ $importacao->opcao('formato_isento', 'auto') === '-' ? 'checked' : '' }}> -</label>
            </span>
            <span style="margin-left:auto; display:flex; gap:8px; flex-wrap:wrap;">
                <button type="button" class="hi-btn cinza" onclick="marcarTodos(true)">Marcar prontos</button>
                <button type="button" class="hi-btn cinza" onclick="marcarTodos(false)">Desmarcar</button>
                <button type="submit" class="hi-btn verde">Gravar selecionados no banco local</button>
                @if ($resumo['gravado'] > 0)
                    <a class="hi-btn" href="{{ route('hapvida-importacao.sql', $importacao) }}">SQL APLICAR (produção)</a>
                    <a class="hi-btn laranja" href="{{ route('hapvida-importacao.sql-reversao', $importacao) }}">SQL REVERSÃO</a>
                @endif
                <a class="hi-btn cinza" href="{{ route('hapvida-importacao.index') }}">Voltar</a>
            </span>
        </div>

        @foreach ($paginas as $pag)
            <div class="hi-painel hi-pagina {{ $pag['pendente'] ? 'pendente' : '' }}" id="pagina-{{ $pag['pagina'] }}">
                <div class="hi-pagina-cab">
                    <h3>
                        {{ $pag['cidade_pdf'] }}
                        <small>página {{ $pag['pagina'] }}</small>
                        @if ($pag['cidade'])
                            <small>→ banco: <strong>{{ $pag['cidade'] }}</strong> (#{{ $pag['cidade_id'] }})</small>
                        @else
                            <small style="color:#fca5a5;">→ cidade não encontrada no banco</small>
                        @endif
                    </h3>
                    <div class="js-cidade" data-pagina="{{ $pag['pagina'] }}" style="display:flex; gap:6px; align-items:center;">
                        <select class="hi-select js-cidade-select" data-vazio="{{ $pag['cidade'] ? 'Trocar a cidade…' : 'Escolher a cidade do banco…' }}">
                            <option value="">{{ $pag['cidade'] ? 'Trocar a cidade…' : 'Escolher a cidade do banco…' }}</option>
                        </select>
                        <button type="button" class="hi-btn cinza js-cidade-ok">Definir</button>
                        <button type="button" class="hi-btn vermelho js-cidade-ignorar" title="Marca todos os itens desta página como ignorados">Ignorar página</button>
                    </div>
                </div>

                @foreach ($pag['itens'] as $d)
                    @php($item = $d['item'])
                    <div class="hi-item">
                        <div class="hi-item-cab">
                            @if (in_array($item->status, ['pronto', 'pendente'], true) && $item->podeGravar())
                                <input type="checkbox" name="itens[]" value="{{ $item->id }}" class="js-item" data-status="{{ $item->status }}" {{ $item->status === 'pronto' ? 'checked' : '' }}>
                            @endif
                            <span class="hi-badge {{ $item->status }}">{{ $item->status }}</span>
                            <span class="tipo">{{ $item->tipo_item === 'pdf' ? 'grade copart (tabela pdf)' : 'tabelas' }}</span>
                            <span class="nome">{{ $d['plano'] ?? '(plano não importável)' }}@if ($item->plano_id) <span style="opacity:.6; font-weight:400;">#{{ $item->plano_id }}</span>@endif</span>
                            <span style="opacity:.7;">PDF: {{ $item->titulo_pdf ?? $item->titulo }}</span>
                            @if ($item->ambulatorial)<span class="hi-badge" style="background:rgba(168,85,247,.6);">ambulatorial</span>@endif
                            @if ($item->promo !== null)<span style="opacity:.7;">odonto promo R$ {{ number_format((float) $item->promo, 2, ',', '.') }}</span>@endif
                            @if ($item->tipo_item === 'tabelas' && in_array($item->status, ['pronto', 'pendente'], true))
                                <span class="fator" title="Multiplica a parte médica dos valores do PDF antes de gravar (ex.: 1,02). O acréscimo do odonto não é multiplicado.">
                                    fator <input type="text" name="fator[{{ $item->id }}]" value="1" inputmode="decimal">
                                    @if ($d['fator_sugerido'])<span style="color:#fde68a;">banco atual ≈ ×{{ $d['fator_sugerido'] }}</span>@endif
                                </span>
                            @elseif ($item->status === 'gravado' && (float) $item->fator != 1)
                                <span class="fator">gravado com fator {{ number_format((float) $item->fator, 4, ',', '.') }}</span>
                            @endif
                        </div>

                        @if ($item->pendencias)
                            <ul class="hi-lista pend">@foreach ($item->pendencias as $p)<li>{{ $p }}</li>@endforeach</ul>
                        @endif
                        @if ($item->alertas)
                            <ul class="hi-lista alerta">@foreach ($item->alertas as $a)<li>{{ $a }}</li>@endforeach</ul>
                        @endif
                        @if ($item->obs)
                            <ul class="hi-lista obs">@foreach ($item->obs as $o)<li>{{ $o }}</li>@endforeach</ul>
                        @endif

                        @if ($item->tipo_item === 'tabelas' && $d['linhas'])
                            <details {{ $item->status === 'pendente' || $pag['pendente'] ? 'open' : '' }}>
                                <summary>{{ count($item->dados_novos ?? []) }} valores (atual → novo)</summary>
                                <table class="hi-tabela">
                                    <thead>
                                        <tr>
                                            <th>Copart</th><th>Odonto</th><th>Acom.</th>
                                            @foreach ($faixas as $fid => $fnome)<th>{{ $fnome }}</th>@endforeach
                                        </tr>
                                    </thead>
                                    <tbody>
                                    @foreach ($d['linhas'] as $l)
                                        <tr>
                                            <td>{{ $l['copart'] }}</td><td>{{ $l['odonto'] }}</td><td>{{ $l['acom'] }}</td>
                                            @foreach ($faixas as $fid => $fnome)
                                                @php($c = $l['celulas'][$fid] ?? null)
                                                <td class="hi-cel {{ $c['classe'] ?? '' }}">
                                                    @if ($c)
                                                        <span class="atual">{{ $c['atual'] === null ? '—' : number_format($c['atual'], 2, ',', '.') }}</span>
                                                        → <span class="novo">{{ number_format($c['novo'], 2, ',', '.') }}</span>
                                                        <span class="var">{{ $c['var'] === null ? 'novo' : ($c['var'] > 0 ? '+' : '') . number_format($c['var'], 1, ',', '.') . '%' }}</span>
                                                    @else
                                                        <span style="opacity:.4;">—</span>
                                                    @endif
                                                </td>
                                            @endforeach
                                        </tr>
                                    @endforeach
                                    </tbody>
                                </table>
                            </details>
                        @elseif ($item->tipo_item === 'pdf' && $d['pdf'])
                            <details>
                                <summary>Grade de coparticipação {{ $d['pdf']['existe'] ? '(atualiza a linha existente)' : '(linha nova na tabela pdf)' }}</summary>
                                <table class="hi-tabela hi-pdf-tab">
                                    <thead><tr><th>Procedimento</th><th>Parcial atual</th><th>Parcial novo</th><th>Total atual</th><th>Total novo</th></tr></thead>
                                    <tbody>
                                    @foreach ($d['pdf']['campos'] as $c)
                                        <tr>
                                            <td>{{ $c['campo'] }}</td>
                                            <td style="opacity:.6;">{{ $c['parcial_atual'] ?? '—' }}</td>
                                            <td><strong>{{ $c['parcial_novo'] === null ? ($d['pdf']['novos'][$c['chave'] . '_parcial'] ?? 'Isento') : number_format($c['parcial_novo'], 2, ',', '.') }}</strong></td>
                                            <td style="opacity:.6;">{{ $c['total_atual'] ?? '—' }}</td>
                                            <td><strong>{{ $c['total_novo'] === null ? ($d['pdf']['novos'][$c['chave'] . '_total'] ?? 'Isento') : number_format($c['total_novo'], 2, ',', '.') }}</strong></td>
                                        </tr>
                                    @endforeach
                                        <tr><td>linha02</td><td colspan="2" style="opacity:.6;">{{ $d['pdf']['linha02_atual'] ?? '—' }}</td><td colspan="2"><strong>{{ $d['pdf']['novos']['linha02'] ?? '(mantém)' }}</strong></td></tr>
                                        <tr><td>linha03</td><td colspan="2" style="opacity:.6;">{{ $d['pdf']['linha03_atual'] ?? '—' }}</td><td colspan="2"><strong>{{ $d['pdf']['novos']['linha03'] ?? '(mantém)' }}</strong></td></tr>
                                    </tbody>
                                </table>
                            </details>
                        @endif
                    </div>
                @endforeach
            </div>
        @endforeach
    </form>

    @if ($resumo['gravado'] > 0)
        <div class="hi-painel" style="border-color: rgba(245,158,11,0.6);">
            <h2>Desfazer no banco local</h2>
            <p style="font-size:12px; opacity:.85; margin-bottom:8px;">Devolve os valores anteriores e apaga as linhas inseridas por esta importação ({{ $resumo['gravado'] }} itens). Não mexe em produção: para produção use o SQL REVERSÃO.</p>
            <form method="POST" action="{{ route('hapvida-importacao.desfazer', $importacao) }}" onsubmit="return confirm('Desfazer os {{ $resumo['gravado'] }} itens gravados desta importação no banco LOCAL?');">
                @csrf
                <button type="submit" class="hi-btn laranja">Desfazer importação #{{ $importacao->id }}</button>
            </form>
        </div>
    @endif

    {{-- formulário auxiliar para definir/ignorar cidade --}}
    <form method="POST" action="{{ route('hapvida-importacao.cidade', $importacao) }}" id="form-cidade" style="display:none;">
        @csrf
        <input type="hidden" name="pagina" id="cidade-pagina">
        <input type="hidden" name="cidade_id" id="cidade-id">
        <input type="hidden" name="ignorar" id="cidade-ignorar" value="0">
    </form>
</div>
<script>
    // lista de cidades do banco uma vez só; cada select é preenchido no primeiro clique
    var cidadesBanco = @json($cidadesBanco->map(fn ($c) => ['id' => $c->id, 'nome' => $c->uf . ' - ' . $c->nome])->values());
    document.querySelectorAll('.js-cidade-select').forEach(function (sel) {
        var preencher = function () {
            if (sel.dataset.pronto) return;
            sel.dataset.pronto = '1';
            cidadesBanco.forEach(function (c) {
                var o = document.createElement('option');
                o.value = c.id; o.textContent = c.nome;
                sel.appendChild(o);
            });
        };
        sel.addEventListener('focus', preencher);
        sel.addEventListener('mousedown', preencher);
    });
    function marcarTodos(marcar) {
        document.querySelectorAll('.js-item').forEach(function (cb) {
            cb.checked = marcar && cb.dataset.status === 'pronto';
        });
    }
    function confirmarGravar() {
        var n = document.querySelectorAll('.js-item:checked').length;
        if (n === 0) { alert('Nenhum item selecionado.'); return false; }
        var pend = Array.prototype.filter.call(document.querySelectorAll('.js-item:checked'), function (cb) { return cb.dataset.status === 'pendente'; }).length;
        var msg = 'Gravar ' + n + ' item(ns) no banco LOCAL?';
        if (pend > 0) { msg += '\n\nATENÇÃO: ' + pend + ' item(ns) PENDENTE(S) marcado(s). Os valores pendentes serão gravados como estão (os que faltam não serão inventados).'; }
        return confirm(msg);
    }
    document.querySelectorAll('.js-cidade').forEach(function (box) {
        var pagina = box.dataset.pagina;
        box.querySelector('.js-cidade-ok').addEventListener('click', function () {
            var sel = box.querySelector('.js-cidade-select').value;
            if (!sel) { alert('Escolha a cidade na lista.'); return; }
            document.getElementById('cidade-pagina').value = pagina;
            document.getElementById('cidade-id').value = sel;
            document.getElementById('cidade-ignorar').value = 0;
            document.getElementById('form-cidade').submit();
        });
        box.querySelector('.js-cidade-ignorar').addEventListener('click', function () {
            if (!confirm('Ignorar todos os itens da página ' + pagina + '?')) return;
            document.getElementById('cidade-pagina').value = pagina;
            document.getElementById('cidade-id').value = '';
            document.getElementById('cidade-ignorar').value = 1;
            document.getElementById('form-cidade').submit();
        });
    });
</script>
</x-app-layout>
