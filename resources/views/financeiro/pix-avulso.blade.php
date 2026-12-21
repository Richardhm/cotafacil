<x-app-layout>
    @section('css')
    {{-- qrcode-generator 1.4.4 (MIT, Kazuhiko Arase) servido do próprio projeto: sem depender de CDN --}}
    <script src="{{ asset('js/qrcode-generator-1.4.4.min.js') }}?v=1"></script>
    <style>
        .px-card { background: rgba(0,0,0,0.25); border: 1px solid rgba(255,255,255,0.15); border-radius: 12px; padding: 1.25rem 1.5rem; }
        .px-label { display:block; font-size: 0.78rem; font-weight: 600; color: rgba(255,255,255,0.75); margin-bottom: 4px; }
        .px-input { width:100%; background: rgba(255,255,255,0.1); color:#fff; border:1px solid rgba(255,255,255,0.2); border-radius: 8px; padding: 0.55rem 0.75rem; font-size: 0.9rem; outline:none; }
        .px-input:focus { border-color: #60a5fa; }
        .px-input::placeholder { color: rgba(255,255,255,0.4); }
        .px-btn { display:inline-flex; align-items:center; gap:6px; font-size:0.85rem; font-weight:600; padding:0.55rem 1rem; border-radius:8px; color:#fff; transition: background .15s; cursor:pointer; }
        .px-btn:disabled { opacity:.5; cursor:not-allowed; }
        .px-btn-azul { background:#2563eb; } .px-btn-azul:hover { background:#1d4ed8; }
        .px-btn-verde { background:#16a34a; } .px-btn-verde:hover { background:#15803d; }
        .px-btn-cinza { background:rgba(255,255,255,0.15); } .px-btn-cinza:hover { background:rgba(255,255,255,0.25); }
        .px-btn-vermelho { background:rgba(239,68,68,0.75); } .px-btn-vermelho:hover { background:#dc2626; }
        .px-btn-xs { font-size:0.72rem; padding:0.3rem 0.6rem; }
        .px-badge { font-size:0.72rem; padding:2px 8px; border-radius:20px; font-weight:600; white-space:nowrap; }
        .px-badge-pago     { background:#10b981; color:#fff; }
        .px-badge-pendente { background:#f59e0b; color:#fff; }
        .px-badge-expirado { background:#6b7280; color:#fff; }
        .px-badge-cancelado { background:#7f1d1d; color:#fecaca; }
        table thead th { font-size: 0.72rem; text-transform: uppercase; letter-spacing: 0.05em; color: rgba(255,255,255,0.85); font-weight: 700; }
        table tbody td { color: #fff; font-size: 0.85rem; }
        .px-copia { width:100%; background: rgba(0,0,0,0.35); color:#fff; border:1px solid rgba(255,255,255,0.2); border-radius:8px; padding:0.6rem 0.75rem; font-family: monospace; font-size:0.75rem; word-break: break-all; resize:none; }
        .px-qr { background:#fff; border-radius:12px; padding:10px; display:inline-block; }
        .px-qr img { width:240px; height:240px; display:block; }
        .px-erro { background: rgba(239,68,68,0.15); border:1px solid rgba(239,68,68,0.5); color:#fca5a5; border-radius:8px; padding:0.6rem 0.9rem; font-size:0.85rem; }
        .px-ok { background: rgba(16,185,129,0.15); border:1px solid rgba(16,185,129,0.5); color:#6ee7b7; border-radius:8px; padding:0.6rem 0.9rem; font-size:0.85rem; }
        .modal-overlay { display:none; position:fixed; inset:0; z-index:9999; background:rgba(0,0,0,0.7); align-items:center; justify-content:center; }
        .modal-overlay.aberto { display:flex; }
        .modal-box { background:#1e293b; border-radius:16px; width:100%; max-width:560px; max-height:90vh; display:flex; flex-direction:column; overflow:hidden; }
        .modal-header { padding:1rem 1.25rem; border-bottom:1px solid rgba(255,255,255,0.1); display:flex; align-items:center; justify-content:space-between; }
        .modal-body { padding:1.25rem; overflow-y:auto; }
    </style>
    @endsection

    <div class="py-8 px-4 max-w-6xl mx-auto bg-[rgba(254,254,254,0.18)] backdrop-blur-[15px] rounded-lg mt-5">

        {{-- Cabeçalho --}}
        <div class="flex items-center justify-between mb-6 flex-wrap gap-3">
            <div>
                <h1 class="text-2xl font-bold text-white">PIX Avulso</h1>
                <p class="text-sm text-white/70 mt-1">Gere um QR Code / copia e cola de valor livre pela Efi e envie manualmente ao cliente.</p>
            </div>
            <a href="{{ route('financeiro.index') }}" class="px-btn px-btn-cinza">← Voltar ao Financeiro</a>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-8">

            {{-- Formulário --}}
            <div class="px-card">
                <h2 class="text-white font-bold mb-4">Nova cobrança</h2>
                <form id="form-avulso" onsubmit="return false;">
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div>
                            <label class="px-label" for="valor">Valor (R$) *</label>
                            <input id="valor" name="valor" type="text" inputmode="numeric" class="px-input text-lg font-bold" placeholder="0,00" autocomplete="off" oninput="mascaraValor(this)">
                            <p class="text-white/50 text-xs mt-1">Digite só os números, como no app do banco: <b>2990</b> vira <b>29,90</b>; <b>50000</b> vira <b>500,00</b>.</p>
                        </div>
                        <div>
                            <label class="px-label" for="cpf">CPF do pagador (opcional)</label>
                            <input id="cpf" name="cpf" type="text" inputmode="numeric" class="px-input" placeholder="000.000.000-00" autocomplete="off">
                        </div>
                    </div>
                    <div class="mt-4">
                        <label class="px-label" for="nome">Nome do pagador (opcional, obrigatório se informar CPF)</label>
                        <input id="nome" name="nome" type="text" class="px-input" placeholder="Nome completo" autocomplete="off">
                    </div>
                    <div class="mt-4">
                        <label class="px-label" for="descricao">Descrição (aparece para quem paga, máx. 140) *</label>
                        <input id="descricao" name="descricao" type="text" maxlength="140" class="px-input" placeholder="Ex.: CotaFácil - plano anual" autocomplete="off" value="CotaFácil">
                    </div>
                    <p class="text-white/50 text-xs mt-3">Código PIX estático (chave da conta Efi das assinaturas), igual ao do app da Efi: o WhatsApp reconhece e mostra "Copiar código Pix". Não expira; se não for usar, clique em Descartar.</p>
                    <div id="form-erro" class="px-erro mt-4 hidden"></div>
                    <div class="mt-4">
                        <button id="btn-gerar" type="button" class="px-btn px-btn-azul" onclick="gerarPix()">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
                            <span id="btn-gerar-texto">Gerar QR Code</span>
                        </button>
                    </div>
                </form>
            </div>

            {{-- Resultado --}}
            <div class="px-card" id="resultado" style="display:none;">
                <div class="flex items-center justify-between mb-3">
                    <h2 class="text-white font-bold">QR gerado</h2>
                    <span id="res-status" class="px-badge px-badge-pendente">Aguardando pagamento</span>
                </div>
                <p class="text-white text-xl font-bold" id="res-valor"></p>
                <p class="text-white/60 text-xs mb-3" id="res-meta"></p>
                <div class="flex flex-col items-center gap-3">
                    <div class="px-qr"><img id="res-img" src="" alt="QR Code PIX"></div>
                    <textarea id="res-copia" class="px-copia" rows="4" readonly></textarea>
                    <div class="flex flex-wrap gap-2 justify-center">
                        <button type="button" class="px-btn px-btn-azul" onclick="copiar('res-copia', this)">Copiar código</button>
                        <a id="res-wa" href="#" target="_blank" rel="noopener" class="px-btn px-btn-verde">Enviar no WhatsApp</a>
                        <button type="button" class="px-btn px-btn-cinza" id="res-verificar" onclick="verificarAtual()">Verificar agora</button>
                        <button type="button" class="px-btn px-btn-vermelho" id="res-cancelar" onclick="cancelar(atualId, this)">Descartar</button>
                    </div>
                    <div id="res-msg" class="hidden w-full"></div>
                </div>
            </div>
        </div>

        {{-- Lista --}}
        <div class="bg-black/20 border border-white/10 rounded-2xl p-5">
            <h2 class="text-white font-bold mb-4">Últimos PIX avulsos</h2>
            <div class="overflow-x-auto">
                <table class="w-full text-left" id="tabela-avulsos">
                    <thead>
                        <tr class="border-b border-white/10">
                            <th class="py-2 pr-3">#</th>
                            <th class="py-2 pr-3">Criado</th>
                            <th class="py-2 pr-3">Valor</th>
                            <th class="py-2 pr-3">Descrição</th>
                            <th class="py-2 pr-3">Pagador</th>
                            <th class="py-2 pr-3">Status</th>
                            <th class="py-2 pr-3">Pago em</th>
                            <th class="py-2">Ações</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($avulsos as $pix)
                            @php
                                $expirado = $pix->status === 'pending' && $pix->expira_em && $pix->expira_em->isPast();
                                $aberto   = $pix->status === 'pending' && !$expirado;
                            @endphp
                            <tr class="border-b border-white/5" id="linha-{{ $pix->id }}" data-txid="{{ $pix->txid }}">
                                <td class="py-2 pr-3 text-white/60">{{ $pix->id }}</td>
                                <td class="py-2 pr-3">{{ $pix->created_at->format('d/m/Y H:i') }}</td>
                                <td class="py-2 pr-3 font-semibold">R$ {{ number_format((float) $pix->valor, 2, ',', '.') }}</td>
                                <td class="py-2 pr-3">{{ $pix->descricao }}</td>
                                <td class="py-2 pr-3 text-white/80">{{ $pix->pagador_nome ?: '—' }}</td>
                                <td class="py-2 pr-3">
                                    @if($pix->status === 'approved')
                                        <span class="px-badge px-badge-pago js-status">Pago</span>
                                    @elseif($pix->status === 'cancelled')
                                        <span class="px-badge px-badge-cancelado js-status">Descartado</span>
                                    @elseif($expirado)
                                        <span class="px-badge px-badge-expirado js-status">Expirado</span>
                                    @else
                                        <span class="px-badge px-badge-pendente js-status">Pendente</span>
                                    @endif
                                </td>
                                <td class="py-2 pr-3 js-pago-em">{{ $pix->pago_em?->format('d/m/Y H:i') ?? '—' }}</td>
                                <td class="py-2">
                                    <div class="flex flex-wrap gap-1">
                                        @if($pix->status === 'pending')
                                            <button type="button" class="px-btn px-btn-cinza px-btn-xs" onclick="verificar({{ $pix->id }}, this)">Verificar</button>
                                        @endif
                                        @if($pix->copia_cola && $aberto)
                                            <button type="button" class="px-btn px-btn-azul px-btn-xs" onclick="abrirQr({{ $pix->id }})">QR / Copiar</button>
                                        @endif
                                        @if($aberto)
                                            <button type="button" class="px-btn px-btn-vermelho px-btn-xs" onclick="cancelar({{ $pix->id }}, this)">Descartar</button>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr id="linha-vazia"><td colspan="8" class="py-6 text-center text-white/60">Nenhum PIX avulso gerado ainda.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    {{-- Modal QR de cobrança antiga --}}
    <div class="modal-overlay" id="modal-qr" onclick="if(event.target===this) fecharQr()">
        <div class="modal-box">
            <div class="modal-header">
                <h3 class="text-white font-bold" id="modal-titulo">QR Code</h3>
                <button type="button" class="text-white/70 hover:text-white text-xl" onclick="fecharQr()">&times;</button>
            </div>
            <div class="modal-body flex flex-col items-center gap-3">
                <p class="text-white/70 text-sm" id="modal-desc"></p>
                <div class="px-qr"><img id="modal-img" src="" alt="QR Code PIX"></div>
                <textarea id="modal-copia" class="px-copia" rows="4" readonly></textarea>
                <div class="flex flex-wrap gap-2 justify-center">
                    <button type="button" class="px-btn px-btn-azul" onclick="copiar('modal-copia', this)">Copiar código</button>
                    <a id="modal-wa" href="#" target="_blank" rel="noopener" class="px-btn px-btn-verde">Enviar no WhatsApp</a>
                </div>
            </div>
        </div>
    </div>

    @section('scripts')
    <script>
        const CSRF = '{{ csrf_token() }}';
        const URL_GERAR = '{{ route('financeiro.pix-avulso.gerar') }}';
        const URL_BASE  = '{{ url('/financeiro/pix-avulso') }}';
        let atualId = null;
        let pollTimer = null;

        const el = id => document.getElementById(id);

        // QR desenhado no navegador a partir do copia e cola (PIX estático)
        function desenharQr(imgId, payload) {
            try {
                const qr = qrcode(0, 'M');   // 0 = tamanho automático
                qr.addData(payload, 'Byte');
                qr.make();
                el(imgId).src = qr.createDataURL(6, 2);
            } catch (e) {
                console.error(e);
                el(imgId).alt = 'Erro ao desenhar o QR: ' + e.message;
            }
        }

        // ---- Máscara de centavos (igual app de banco): "2990" -> "29,90"
        function centavos() {
            return parseInt((el('valor').value || '').replace(/\D/g, '') || '0', 10);
        }
        function fmtBRL(cents) {
            return (cents / 100).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        }
        function mascaraValor(input) {
            const c = parseInt((input.value || '').replace(/\D/g, '') || '0', 10);
            input.value = c ? fmtBRL(c) : '';
            el('btn-gerar-texto').textContent = c ? `Gerar QR Code de R$ ${fmtBRL(c)}` : 'Gerar QR Code';
        }

        function mostrarErro(msg) {
            const e = el('form-erro');
            e.textContent = msg;
            e.classList.remove('hidden');
        }

        function textoWhatsApp(valorFmt, descricao, copia) {
            return encodeURIComponent(
                `Olá! Segue o PIX de ${valorFmt} (${descricao}).\n\n` +
                `Copia e cola:\n${copia}\n\n` +
                `Depois de pagar, me avisa por aqui. Obrigado!`
            );
        }

        function copiar(idTextarea, btn) {
            const texto = el(idTextarea).value;
            const ok = () => { const t = btn.textContent; btn.textContent = 'Copiado!'; setTimeout(() => btn.textContent = t, 2000); };
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(texto).then(ok);
            } else {
                el(idTextarea).select(); document.execCommand('copy'); ok();
            }
        }

        async function gerarPix() {
            el('form-erro').classList.add('hidden');
            const cents = centavos();
            if (cents < 100) { mostrarErro('Informe um valor de pelo menos R$ 1,00.'); return; }
            const valorFmt = 'R$ ' + fmtBRL(cents);
            if (!confirm(`Gerar um PIX de ${valorFmt}?\n\nDescrição: ${el('descricao').value.trim()}`)) return;

            const btn = el('btn-gerar');
            btn.disabled = true; el('btn-gerar-texto').textContent = 'Gerando...';
            const valor = (cents / 100).toFixed(2);

            try {
                const r = await fetch(URL_GERAR, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF },
                    body: JSON.stringify({
                        valor,
                        descricao: el('descricao').value.trim(),
                        nome: el('nome').value.trim() || null,
                        cpf: el('cpf').value.trim() || null,
                    }),
                });
                const d = await r.json();
                if (!r.ok || !d.success) {
                    const msg = d.error || (d.errors ? Object.values(d.errors).flat().join(' ') : 'Erro ao gerar o PIX.');
                    mostrarErro(msg);
                    return;
                }
                mostrarResultado(d);
            } catch (e) {
                mostrarErro('Falha de rede: ' + e.message);
            } finally {
                btn.disabled = false; mascaraValor(el('valor'));
            }
        }

        function mostrarResultado(d) {
            atualId = d.id;
            el('res-valor').textContent = d.valor_fmt;
            el('res-meta').textContent  = `txid ${d.txid}`;
            desenharQr('res-img', d.copiacola);
            el('res-copia').value       = d.copiacola;
            el('res-wa').href           = 'https://wa.me/?text=' + textoWhatsApp(d.valor_fmt, el('descricao').value.trim(), d.copiacola);
            el('res-status').className  = 'px-badge px-badge-pendente';
            el('res-status').textContent = 'Aguardando pagamento';
            el('res-msg').className = 'hidden w-full';
            el('res-cancelar').style.display = '';
            el('res-cancelar').disabled = false;
            inserirLinha(d);
            el('resultado').style.display = 'block';
            el('resultado').scrollIntoView({ behavior: 'smooth', block: 'start' });

            // Polling leve a cada 10 s enquanto a página estiver aberta (webhook continua sendo o principal)
            clearInterval(pollTimer);
            pollTimer = setInterval(() => verificarAtual(true), 10000);
        }

        async function consultar(id) {
            const r = await fetch(`${URL_BASE}/${id}/verificar`, {
                method: 'POST',
                headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF },
            });
            return r.json();
        }

        async function verificarAtual(silencioso = false) {
            if (!atualId) return;
            const btn = el('res-verificar');
            if (!silencioso) { btn.disabled = true; btn.textContent = 'Consultando...'; }
            try {
                const d = await consultar(atualId);
                if (d.pago) {
                    clearInterval(pollTimer);
                    el('res-status').className = 'px-badge px-badge-pago';
                    el('res-status').textContent = 'PAGO' + (d.pago_em ? ' em ' + d.pago_em : '');
                    el('res-msg').className = 'px-ok w-full text-center';
                    el('res-msg').textContent = 'Pagamento confirmado pela Efi.';
                    el('res-cancelar').style.display = 'none';
                    atualizarLinha(atualId, d);
                } else if (!silencioso) {
                    el('res-msg').className = 'px-erro w-full text-center';
                    el('res-msg').textContent = d.erro || `Ainda não pago (Efi: ${d.status_efi || '?'}).`;
                }
            } catch (e) {
                if (!silencioso) { el('res-msg').className = 'px-erro w-full text-center'; el('res-msg').textContent = 'Falha de rede: ' + e.message; }
            } finally {
                if (!silencioso) { btn.disabled = false; btn.textContent = 'Verificar agora'; }
            }
        }

        async function verificar(id, btn) {
            btn.disabled = true; const t = btn.textContent; btn.textContent = '...';
            try {
                const d = await consultar(id);
                if (d.pago) {
                    atualizarLinha(id, d);
                } else {
                    btn.textContent = d.erro ? 'Erro' : (d.cancelado ? 'Cancelado' : `Não pago (${d.status_efi || '?'})`);
                    setTimeout(() => { btn.textContent = t; btn.disabled = false; }, 3000);
                }
            } catch (e) {
                btn.textContent = 'Erro'; setTimeout(() => { btn.textContent = t; btn.disabled = false; }, 3000);
            }
        }

        function atualizarLinha(id, d) {
            const linha = el('linha-' + id);
            if (!linha) { location.reload(); return; }
            const st = linha.querySelector('.js-status');
            st.className = 'px-badge px-badge-pago js-status'; st.textContent = 'Pago';
            linha.querySelector('.js-pago-em').textContent = d.pago_em || '—';
            linha.querySelector('td:last-child').innerHTML = '';
        }

        function inserirLinha(d) {
            const vazia = el('linha-vazia'); if (vazia) vazia.remove();
            const tbody = document.querySelector('#tabela-avulsos tbody');
            const tr = document.createElement('tr');
            tr.className = 'border-b border-white/5'; tr.id = 'linha-' + d.id; tr.dataset.txid = d.txid;
            const esc = t => String(t ?? '').replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
            tr.innerHTML = `
                <td class="py-2 pr-3 text-white/60">${d.id}</td>
                <td class="py-2 pr-3">agora</td>
                <td class="py-2 pr-3 font-semibold">${esc(d.valor_fmt)}</td>
                <td class="py-2 pr-3">${esc(el('descricao').value.trim())}</td>
                <td class="py-2 pr-3 text-white/80">${esc(el('nome').value.trim() || '—')}</td>
                <td class="py-2 pr-3"><span class="px-badge px-badge-pendente js-status">Pendente</span></td>
                <td class="py-2 pr-3 js-pago-em">—</td>
                <td class="py-2"><div class="flex flex-wrap gap-1">
                    <button type="button" class="px-btn px-btn-cinza px-btn-xs" onclick="verificar(${d.id}, this)">Verificar</button>
                    <button type="button" class="px-btn px-btn-azul px-btn-xs" onclick="abrirQr(${d.id})">QR / Copiar</button>
                    <button type="button" class="px-btn px-btn-vermelho px-btn-xs" onclick="cancelar(${d.id}, this)">Descartar</button>
                </div></td>`;
            tbody.prepend(tr);
        }

        async function cancelar(id, btn) {
            if (!id) return;
            if (!confirm('Descartar esta cobrança? Ela some da lista de pendentes. Se o cliente ainda pagar por este código, o pagamento é registrado mesmo assim.')) return;
            btn.disabled = true; const t = btn.textContent; btn.textContent = 'Cancelando...';
            try {
                const r = await fetch(`${URL_BASE}/${id}/cancelar`, {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF },
                });
                const d = await r.json();
                if (!d.success) {
                    alert(d.error || 'Não foi possível descartar.');
                    if (d.pago) { atualizarLinha(id, {}); if (id === atualId) verificarAtual(); }
                    btn.textContent = t; btn.disabled = false;
                    return;
                }
                const linha = el('linha-' + id);
                if (linha) {
                    const st = linha.querySelector('.js-status');
                    st.className = 'px-badge px-badge-cancelado js-status'; st.textContent = 'Descartado';
                    linha.querySelector('td:last-child').innerHTML = '';
                }
                if (id === atualId) {
                    clearInterval(pollTimer);
                    el('res-status').className = 'px-badge px-badge-cancelado';
                    el('res-status').textContent = 'Descartado';
                    el('res-msg').className = 'px-erro w-full text-center';
                    el('res-msg').textContent = 'Cobrança descartada.';
                    el('res-cancelar').style.display = 'none';
                }
            } catch (e) {
                alert('Falha de rede: ' + e.message);
                btn.textContent = t; btn.disabled = false;
            }
        }

        async function abrirQr(id) {
            try {
                const r = await fetch(`${URL_BASE}/${id}/qrcode`, { headers: { 'Accept': 'application/json' } });
                const d = await r.json();
                if (!d.success) { alert(d.error || 'Erro ao carregar o QR.'); return; }
                el('modal-titulo').textContent = 'QR Code · ' + d.valor_fmt;
                el('modal-desc').textContent   = d.descricao || '';
                desenharQr('modal-img', d.copiacola);
                el('modal-copia').value        = d.copiacola;
                el('modal-wa').href            = 'https://wa.me/?text=' + textoWhatsApp(d.valor_fmt, d.descricao || '', d.copiacola);
                el('modal-qr').classList.add('aberto');
            } catch (e) {
                alert('Falha de rede: ' + e.message);
            }
        }
        function fecharQr() { el('modal-qr').classList.remove('aberto'); }
    </script>
    @endsection
</x-app-layout>
