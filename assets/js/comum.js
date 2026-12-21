// ============================================================
// Carregado em todas as telas logadas (antes do conteúdo da página).
// Expõe window.App com utilitários, ícones, modais, confirmação e toasts.
// ============================================================

// Sessão expirada (401): volta ao login e retorna para a tela atual depois.
(function () {
    const fetchOriginal = window.fetch.bind(window);
    window.fetch = async (...args) => {
        const res = await fetchOriginal(...args);
        if (res.status === 401) {
            const volta = location.pathname.split('/').pop() + location.search;
            location.href = 'login.php?volta=' + encodeURIComponent(volta);
            return new Promise(() => {}); // não resolve: evita erro na tela enquanto redireciona
        }
        return res;
    };
})();

window.App = (() => {
    // ---------- Formatação ----------
    const fmtInt = new Intl.NumberFormat('pt-BR');
    const fmtMoeda = new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' });
    const num = (n, casas = 1) => new Intl.NumberFormat('pt-BR', { minimumFractionDigits: 0, maximumFractionDigits: casas }).format(Number(n) || 0);

    const esc = v => String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    function isoEmDias(n = 0) {
        const d = new Date();
        d.setDate(d.getDate() + n);
        return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
    }

    function data(iso) {
        if (!iso) return '—';
        const [y, m, d] = String(iso).slice(0, 10).split('-');
        return `${d}/${m}/${y}`;
    }

    function dataHora(s) {
        if (!s) return '—';
        const [d, h] = s.split(' ');
        return `${data(d)} ${(h || '').slice(0, 5)}`;
    }

    // Dias entre hoje e a data (negativo = atrasado)
    function diasAte(iso) {
        const [y, m, d] = iso.split('-').map(Number);
        const hoje = new Date();
        hoje.setHours(0, 0, 0, 0);
        return Math.round((new Date(y, m - 1, d) - hoje) / 86400000);
    }

    function etiquetaPrazo(iso) {
        const n = diasAte(iso);
        if (n < 0) return `<span class="prazo atrasado">atrasado ${-n} dia${n === -1 ? '' : 's'}</span>`;
        if (n === 0) return '<span class="prazo urgente">hoje</span>';
        if (n === 1) return '<span class="prazo urgente">amanhã</span>';
        if (n <= 3) return `<span class="prazo proximo">em ${n} dias</span>`;
        return `<span class="prazo">em ${n} dias</span>`;
    }

    // ---------- API ----------
    async function api(url, method = 'GET', body = null) {
        const opts = { method, headers: {} };
        if (body !== null) {
            opts.headers['Content-Type'] = 'application/json';
            opts.body = JSON.stringify(body);
        }
        const res = await fetch(url, opts);
        let dados = null;
        try { dados = await res.json(); } catch (e) { /* resposta sem JSON */ }
        if (!res.ok) throw new Error((dados && dados.erro) || `Erro ${res.status} na operação.`);
        return dados;
    }

    // ---------- Ícones (traço 2px, 24x24) ----------
    const ICONES = {
        editar:    '<path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/>',
        excluir:   '<path d="M3 6h18M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2m3 0v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6"/><path d="M10 11v6M14 11v6"/>',
        ativar:    '<circle cx="12" cy="12" r="9"/><path d="m8.5 12.5 2.5 2.5 4.5-5"/>',
        desativar: '<circle cx="12" cy="12" r="9"/><path d="M5.7 5.7l12.6 12.6"/>',
        pedido:    '<path d="M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2"/><rect x="9" y="3" width="6" height="4" rx="1"/><path d="M12 11v6M9 14h6"/>',
        entregar:  '<path d="M1 3h15v13H1zM16 8h4l3 3v5h-7z"/><circle cx="5.5" cy="18.5" r="2.5"/><circle cx="18.5" cy="18.5" r="2.5"/>',
        concluir:  '<path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/><path d="m9 12 2 2 4-4"/>',
        cancelar:  '<circle cx="12" cy="12" r="9"/><path d="m15 9-6 6M9 9l6 6"/>',
        reabrir:   '<path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5"/>',
        mais:      '<path d="M12 5v14M5 12h14"/>',
        fechar:    '<path d="M18 6 6 18M6 6l12 12"/>',
        busca:     '<circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>',
        alerta:    '<path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/><path d="M12 9v4M12 17h.01"/>',
        ficha:     '<path d="m12.83 2.18a2 2 0 0 0-1.66 0L2.6 6.08a1 1 0 0 0 0 1.83l8.58 3.9a2 2 0 0 0 1.66 0l8.58-3.9a1 1 0 0 0 0-1.83Z"/><path d="m22 12.5-9.17 4.16a2 2 0 0 1-1.66 0L2 12.5"/><path d="m22 17.5-9.17 4.16a2 2 0 0 1-1.66 0L2 17.5"/>',
        montagem:  '<path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/>',
        pecas:     '<path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/><path d="M3.3 7 12 12l8.7-5M12 22V12"/>',
        custos:    '<circle cx="12" cy="12" r="10"/><path d="M16 8h-6a2 2 0 1 0 0 4h4a2 2 0 1 1 0 4H8"/><path d="M12 18V6"/>',
        dashboard: '<rect width="7" height="9" x="3" y="3" rx="1"/><rect width="7" height="5" x="14" y="3" rx="1"/><rect width="7" height="9" x="14" y="12" rx="1"/><rect width="7" height="5" x="3" y="16" rx="1"/>',
        detalhe:   '<path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/>',
        duplicar:  '<rect width="13" height="13" x="9" y="9" rx="2" ry="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>',
        paleta:    '<circle cx="13.5" cy="6.5" r=".5" fill="currentColor"/><circle cx="17.5" cy="10.5" r=".5" fill="currentColor"/><circle cx="8.5" cy="7.5" r=".5" fill="currentColor"/><circle cx="6.5" cy="12.5" r=".5" fill="currentColor"/><path d="M12 2C6.5 2 2 6.5 2 12s4.5 10 10 10c.926 0 1.648-.746 1.648-1.688 0-.437-.18-.835-.437-1.125-.29-.289-.438-.652-.438-1.125a1.64 1.64 0 0 1 1.668-1.668h1.996c3.051 0 5.563-2.512 5.563-5.563C22 6.5 17.5 2 12 2Z"/>',
        imprimir:  '<polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect width="12" height="8" x="6" y="14"/>',
        estoque:   '<path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/><polyline points="3.27 6.96 12 12.01 20.73 6.96"/><line x1="12" y1="22.08" x2="12" y2="12"/>',
    };
    const icone = nome => `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${ICONES[nome] || ''}</svg>`;

    // Botão de ícone para listas. variante: '', 'perigo', 'sucesso', 'alerta'
    const botaoIcone = (nome, dica, onclick, variante = '') =>
        `<button type="button" class="btn-icone ${variante}" data-tip="${esc(dica)}" aria-label="${esc(dica)}" onclick="${onclick}">${icone(nome)}</button>`;

    // ---------- Modais (empilháveis) ----------
    const pilha = [];
    const modal = {
        abrir(id, focar = null) {
            const el = document.getElementById(id);
            if (!el) return;
            if (!pilha.includes(id)) pilha.push(id);
            el.style.zIndex = String(50 + pilha.length * 2);
            el.hidden = false;
            document.body.classList.add('com-modal');
            const alvo = focar ? el.querySelector(focar) : el.querySelector('input:not([type=hidden]):not([disabled]), select:not([disabled]), textarea, button');
            setTimeout(() => alvo && alvo.focus(), 40);
        },
        fechar(id) {
            const el = document.getElementById(id);
            if (!el) return;
            el.hidden = true;
            const i = pilha.indexOf(id);
            if (i >= 0) pilha.splice(i, 1);
            if (!pilha.length) document.body.classList.remove('com-modal');
            el.dispatchEvent(new CustomEvent('fechado'));
        },
        topo: () => pilha[pilha.length - 1] || null,
    };

    document.addEventListener('keydown', e => {
        if (e.key === 'Escape' && modal.topo()) {
            e.preventDefault();
            modal.fechar(modal.topo());
        }
    });
    document.addEventListener('mousedown', e => {
        if (e.target.classList && e.target.classList.contains('modal')) modal.fechar(e.target.id);
    });
    document.addEventListener('click', e => {
        const btn = e.target.closest('[data-fechar-modal]');
        if (btn) modal.fechar(btn.closest('.modal').id);
    });

    // ---------- Confirmação estilizada ----------
    function confirmar(texto, { titulo = 'Confirmar', botao = 'Confirmar', perigo = false } = {}) {
        let el = document.getElementById('modalConfirmar');
        if (!el) {
            el = document.createElement('div');
            el.id = 'modalConfirmar';
            el.className = 'modal';
            el.hidden = true;
            el.innerHTML = `
                <div class="card modal-caixa modal-pequeno" role="alertdialog" aria-modal="true" aria-labelledby="confTitulo" aria-describedby="confTexto">
                    <div class="confirmar-corpo">
                        <span class="confirmar-icone">${icone('alerta')}</span>
                        <div><h2 id="confTitulo"></h2><p id="confTexto" class="modal-sub"></p></div>
                    </div>
                    <div class="modal-rodape">
                        <button type="button" class="secundario" id="confNao">Voltar</button>
                        <button type="button" id="confSim"></button>
                    </div>
                </div>`;
            document.body.appendChild(el);
        }
        el.querySelector('#confTitulo').textContent = titulo;
        el.querySelector('#confTexto').textContent = texto;
        const sim = el.querySelector('#confSim');
        sim.textContent = botao;
        sim.className = perigo ? 'perigo' : '';
        el.classList.toggle('confirmar-perigo', perigo);

        return new Promise(resolve => {
            let resposta = false;
            const fim = () => {
                el.removeEventListener('fechado', fim);
                sim.onclick = null;
                el.querySelector('#confNao').onclick = null;
                resolve(resposta);
            };
            sim.onclick = () => { resposta = true; modal.fechar('modalConfirmar'); };
            el.querySelector('#confNao').onclick = () => modal.fechar('modalConfirmar');
            el.addEventListener('fechado', fim);
            modal.abrir('modalConfirmar', '#confSim');
        });
    }

    // ---------- Toasts ----------
    function toast(texto, tipo = 'ok') {
        let area = document.getElementById('msg');
        if (!area) {
            area = document.createElement('div');
            area.id = 'msg';
            document.body.appendChild(area);
        }
        const el = document.createElement('div');
        el.className = `msg ${tipo}`;
        el.setAttribute('role', tipo === 'erro' ? 'alert' : 'status');
        el.textContent = texto;
        el.title = 'Clique para fechar';
        el.addEventListener('click', () => el.remove());
        area.appendChild(el);
        while (area.children.length > 3) area.firstElementChild.remove();
        setTimeout(() => el.remove(), tipo === 'erro' ? 8000 : 4500);
    }

    function estadoVazio(emoji, titulo, texto, colspan = 0) {
        const html = `<div class="estado-vazio"><div class="icone">${emoji}</div><strong>${esc(titulo)}</strong>${esc(texto)}</div>`;
        return colspan ? `<tr><td colspan="${colspan}" class="sem-borda">${html}</td></tr>` : html;
    }

    // Normaliza texto para busca (sem acento, minúsculo)
    const normalizar = s => String(s ?? '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();

    // Formatação de telefone (99) 99999-9999 ou (99) 9999-9999
    function formatarTelefone(v) {
        if (!v) return '';
        const d = String(v).replace(/\D/g, '').slice(0, 11);
        if (!d) return '';
        if (d.length <= 2) return `(${d}`;
        if (d.length <= 6) return `(${d.slice(0, 2)}) ${d.slice(2)}`;
        if (d.length <= 10) return `(${d.slice(0, 2)}) ${d.slice(2, 6)}-${d.slice(6)}`;
        return `(${d.slice(0, 2)}) ${d.slice(2, 7)}-${d.slice(7, 11)}`;
    }

    // Aplica máscara contínua e impede digitação de letras em campos de telefone
    function mascaraTelefone(input) {
        if (!input || input._temMascaraTel) return;
        input._temMascaraTel = true;
        input.setAttribute('maxlength', '15');
        input.setAttribute('inputmode', 'numeric');

        // Bloqueia letras e caracteres não numéricos
        input.addEventListener('keydown', e => {
            if (e.ctrlKey || e.metaKey || e.altKey) return;
            if (['Backspace', 'Delete', 'Tab', 'ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown', 'Home', 'End', 'Enter'].includes(e.key)) {
                return;
            }
            if (!/^\d$/.test(e.key)) {
                e.preventDefault();
            }
        });

        // Aplica a máscara e posiciona o cursor adequadamente
        input.addEventListener('input', () => {
            const pos = input.selectionStart || 0;
            const anterior = input.value;
            const digitosAntes = anterior.slice(0, pos).replace(/\D/g, '').length;

            const formatado = formatarTelefone(anterior);
            input.value = formatado;

            let novoPos = 0;
            let digitosAteAgora = 0;
            for (let i = 0; i < formatado.length; i++) {
                if (/\d/.test(formatado[i])) {
                    digitosAteAgora++;
                }
                if (digitosAteAgora === digitosAntes) {
                    novoPos = i + 1;
                    break;
                }
            }
            if (novoPos === 0 && formatado.length > 0) novoPos = formatado.length;
            input.setSelectionRange(novoPos, novoPos);
        });

        // Trata colar texto removendo letras
        input.addEventListener('paste', e => {
            e.preventDefault();
            const colado = (e.clipboardData || window.clipboardData).getData('text') || '';
            const nums = colado.replace(/\D/g, '');
            input.value = formatarTelefone(nums);
        });

        // Formata valor inicial se já existir
        if (input.value) {
            input.value = formatarTelefone(input.value);
        }
    }

    // ---------- Gerenciamento Centralizado de Cores Cadastradas ----------
    let cacheCoresCadastradas = null;
    async function obterCoresCadastradas(forcar = false) {
        if (cacheCoresCadastradas && !forcar) return cacheCoresCadastradas;
        try {
            const res = await api('api/filamentos.php?cores=1');
            const mapa = new Map();
            (Array.isArray(res) ? res : []).forEach(c => {
                const nome = (c.cor || '').trim();
                if (nome) {
                    const k = nome.toLowerCase();
                    if (!mapa.has(k)) {
                        mapa.set(k, { cor: nome, cor_hex: c.cor_hex || '#6366f1' });
                    }
                }
            });
            // Cores padrão base como fallback
            ['Branco', 'Preto', 'Cinza', 'Vermelho', 'Azul', 'Amarelo', 'Verde', 'Laranja', 'Roxo', 'Rosa', 'Marrom', 'Dourado', 'Prata', 'Transparente', 'Bege'].forEach(padrao => {
                const k = padrao.toLowerCase();
                if (!mapa.has(k)) {
                    mapa.set(k, { cor: padrao, cor_hex: '#6366f1' });
                }
            });
            cacheCoresCadastradas = Array.from(mapa.values()).sort((a, b) => a.cor.localeCompare(b.cor, 'pt-BR'));
        } catch (_) {
            if (!cacheCoresCadastradas) {
                cacheCoresCadastradas = ['Branco', 'Preto', 'Cinza', 'Vermelho', 'Azul', 'Amarelo', 'Verde', 'Laranja'].map(c => ({ cor: c, cor_hex: '#6366f1' }));
            }
        }
        return cacheCoresCadastradas;
    }

    function gerarOpcoesCoresHtml(coresLista, corSelecionada = '', incluirOpcaoCustom = true) {
        const selNorm = (corSelecionada || '').trim().toLowerCase();
        let encontrou = false;
        let html = '<option value="">Selecione a cor...</option>';
        (coresLista || []).forEach(item => {
            const nome = typeof item === 'string' ? item : item.cor;
            const match = nome.trim().toLowerCase() === selNorm;
            if (match) encontrou = true;
            html += `<option value="${esc(nome)}" ${match ? 'selected' : ''}>${esc(nome)}</option>`;
        });
        if (corSelecionada && !encontrou && corSelecionada !== '_outra_' && corSelecionada !== '_custom_') {
            html += `<option value="${esc(corSelecionada)}" selected>${esc(corSelecionada)}</option>`;
        }
        if (incluirOpcaoCustom) {
            html += '<option value="_outra_">+ Digitar outra cor...</option>';
        }
        return html;
    }

    // ---------- Ações Compartilhadas de Alocação de Estoque ----------
    async function alocarEstoqueItem(pedidoId, itemId, restante, disponivel, produtoNome, aoConcluir = null) {
        const maxPossivel = Math.min(restante, disponivel);
        const resp = prompt(`Quantas unidades de "${produtoNome}" deseja vincular do estoque ao pedido #${pedidoId}?\n\n• Disponível em estoque: ${disponivel} un.\n• Faltam no pedido: ${restante} un.\n• Máximo que pode vincular agora: ${maxPossivel} un.`, maxPossivel);
        if (resp === null) return;
        const qtd = parseInt(resp, 10);
        if (isNaN(qtd) || qtd <= 0) {
            return toast('Informe uma quantidade válida maior que zero.', 'alerta');
        }
        if (qtd > maxPossivel) {
            return toast(`A quantidade não pode exceder o limite disponível (${maxPossivel} un.).`, 'alerta');
        }

        try {
            const r = await api(`api/pedidos.php?id=${pedidoId}`, 'PATCH', {
                acao: 'alocar_estoque_item',
                pedido_item_id: itemId,
                quantidade: qtd
            });
            toast(r.mensagem || `Estoque vinculado ao pedido #${pedidoId}.`);
            if (typeof aoConcluir === 'function') await aoConcluir();
        } catch(e) {
            toast(e.message, 'erro');
        }
    }

    async function desalocarEstoqueItem(pedidoId, itemId, alocado, produtoNome, aoConcluir = null) {
        const resp = prompt(`Quantas unidades de "${produtoNome}" deseja desvincular do pedido #${pedidoId} e devolver ao estoque?\n\n• Alocadas atualmente do estoque: ${alocado} un.`, alocado);
        if (resp === null) return;
        const qtd = parseInt(resp, 10);
        if (isNaN(qtd) || qtd <= 0) {
            return toast('Informe uma quantidade válida maior que zero.', 'alerta');
        }
        if (qtd > alocado) {
            return toast(`A quantidade não pode exceder as unidades alocadas (${alocado} un.).`, 'alerta');
        }

        try {
            const r = await api(`api/pedidos.php?id=${pedidoId}`, 'PATCH', {
                acao: 'desalocar_estoque_item',
                pedido_item_id: itemId,
                quantidade: qtd
            });
            toast(r.mensagem || `Estoque devolvido do pedido #${pedidoId}.`);
            if (typeof aoConcluir === 'function') await aoConcluir();
        } catch(e) {
            toast(e.message, 'erro');
        }
    }

    async function alocarEstoquePedidoRapido(pedidoId, aoConcluir = null) {
        if (!await confirmar(`Deseja vincular automaticamente todo o estoque de produtos prontos disponível aos itens pendentes do pedido #${pedidoId}?\n\nAs unidades serão baixadas do estoque e a quantidade a produzir do pedido diminuirá imediatamente.`, {
            titulo: 'Vincular Estoque',
            botao: 'Vincular Estoque',
            perigo: false
        })) return;

        try {
            const r = await api(`api/pedidos.php?id=${pedidoId}`, 'PATCH', {
                acao: 'alocar_estoque_pedido'
            });
            toast(r.mensagem || `Estoque vinculado ao pedido #${pedidoId} com sucesso!`);
            if (typeof aoConcluir === 'function') await aoConcluir();
        } catch(e) {
            toast(e.message, 'erro');
        }
    }

    // ---------- Janela com formulário (criada na hora; usada por Devolver ao livre e Trocar cor) ----------
    function janelaFormulario(id, { titulo, sub = '', corpoHtml, botao, aoConfirmar }) {
        let el = document.getElementById(id);
        if (!el) {
            el = document.createElement('div');
            el.id = id;
            el.className = 'modal';
            el.hidden = true;
            document.body.appendChild(el);
        }
        el.innerHTML = `
            <div class="card modal-caixa modal-pequeno" role="dialog" aria-modal="true" aria-labelledby="${id}Titulo">
                <div class="modal-cabecalho">
                    <div><h2 id="${id}Titulo">${esc(titulo)}</h2>${sub ? `<p class="modal-sub">${esc(sub)}</p>` : ''}</div>
                    <button type="button" class="btn-icone" data-fechar-modal aria-label="Fechar">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M18 6 6 18M6 6l12 12"/></svg>
                    </button>
                </div>
                <div class="modal-corpo" style="display:grid;gap:10px;">${corpoHtml}</div>
                <div class="modal-rodape">
                    <button type="button" class="secundario" data-fechar-modal>Cancelar</button>
                    <button type="button" class="primario" data-role="confirmar">${esc(botao)}</button>
                </div>
            </div>`;
        const btn = el.querySelector('[data-role="confirmar"]');
        btn.onclick = async () => {
            btn.disabled = true;
            try {
                if (await aoConfirmar(el) !== false) modal.fechar(id);
            } catch (e) {
                toast(e.message, 'erro');
            } finally {
                btn.disabled = false;
            }
        };
        modal.abrir(id);
        return el;
    }

    // Devolver ao livre: tira unidades da reserva deste item. Opcional: passar direto
    // para o item de outro pedido que espera a mesma cor (nunca acontece sozinho).
    async function devolverAoLivre(pedidoId, item, aoConcluir = null) {
        let it = item;
        if (!Array.isArray(it.destinos_devolver)) {
            const det = await api(`api/pedidos.php?id=${pedidoId}`);
            it = (det.itens || []).find(x => Number(x.id) === Number(item.id)) || item;
        }
        const reservado = Number(it.reservado) || 0;
        if (reservado <= 0) return toast('Este item não tem unidades reservadas.', 'alerta');
        const destinos = it.destinos_devolver || [];
        const opcoes = ['<option value="">Estoque livre (fica disponível)</option>'].concat(destinos.map(d =>
            `<option value="${d.pedido_item_id}">Pedido #${d.pedido_id} · ${esc(d.cliente || '')} · precisa ${d.necessidade} · entrega ${data(d.data_entrega_prometida)}</option>`)).join('');
        const cor = it.cor_nome ? ` ${it.cor_nome}` : '';
        janelaFormulario('modalDevolverLivre', {
            titulo: 'Devolver ao livre',
            sub: `${it.produto_nome}${cor} · pedido #${pedidoId} · reservado ${reservado}`,
            corpoHtml: `
                <div><label for="devQtd">Quantas unidades</label>
                    <input type="number" id="devQtd" min="1" max="${reservado}" value="${reservado}" inputmode="numeric"></div>
                <div><label for="devDestino">Para onde</label>
                    <select id="devDestino">${opcoes}</select>
                    ${destinos.length ? '' : '<p class="modal-sub" style="margin:4px 0 0;">Nenhum outro pedido espera esta cor agora.</p>'}</div>`,
            botao: 'Confirmar',
            aoConfirmar: async el => {
                const qtd = parseInt(el.querySelector('#devQtd').value, 10);
                if (!(qtd > 0) || qtd > reservado) { toast(`Informe de 1 a ${reservado}.`, 'alerta'); return false; }
                const corpo = { acao: 'devolver_livre', pedido_item_id: Number(it.id), quantidade: qtd };
                const destino = parseInt(el.querySelector('#devDestino').value, 10);
                if (destino) corpo.para_item_id = destino;
                const r = await api(`api/pedidos.php?id=${pedidoId}`, 'PATCH', corpo);
                toast(r.mensagem || 'Feito.');
                if (typeof aoConcluir === 'function') await aoConcluir();
            },
        });
    }

    // Trocar cor: troca, só neste item, a cor de uma peça (ex.: parafusos Azuis por Verdes).
    // Só antes de produzir; o que estava reservado da cor antiga volta ao livre.
    async function trocarCorItem(pedidoId, item, aoConcluir = null) {
        const linhas = (item.receita || []).filter(l => l.peca_id > 0);
        if (!linhas.length) return toast('Este item ainda não tem receita por cor. Escolha a cor do produto ao editar o pedido.', 'alerta');
        const prod = await api(`api/produtos.php?id=${item.produto_id}`);
        const variantes = (prod.variantes || []).filter(v => v.peca_id > 0 && v.ativo);
        const nomeCor = c => c ? c : 'Sem cor definida';
        const opcoesDe = linhas.map((l, i) => `<option value="${i}">${esc(l.nome)} · ${l.quantidade} por produto</option>`).join('');
        janelaFormulario('modalTrocarCor', {
            titulo: 'Trocar cor de uma peça',
            sub: `${item.produto_nome} · pedido #${pedidoId} · só neste pedido`,
            corpoHtml: `
                <div><label for="trcDe">Peça e cor de agora</label><select id="trcDe">${opcoesDe}</select></div>
                <div><label for="trcPara">Nova cor</label><select id="trcPara"></select></div>
                <div><label for="trcQtd">Quantas por produto <small>(vazio = todas)</small></label>
                    <input type="number" id="trcQtd" min="1" inputmode="numeric" placeholder="todas"></div>`,
            botao: 'Trocar cor',
            aoConfirmar: async el => {
                const l = linhas[parseInt(el.querySelector('#trcDe').value, 10)];
                const para = parseInt(el.querySelector('#trcPara').value, 10);
                if (!para) { toast('Escolha a nova cor.', 'alerta'); return false; }
                const corpo = { acao: 'trocar_cor_item', pedido_item_id: Number(item.id), de_variante_id: l.peca_variante_id, para_variante_id: para };
                const q = parseInt(el.querySelector('#trcQtd').value, 10);
                if (q > 0) corpo.quantidade = q;
                const r = await api(`api/pedidos.php?id=${pedidoId}`, 'PATCH', corpo);
                toast(r.mensagem || 'Cor trocada.');
                if (typeof aoConcluir === 'function') await aoConcluir();
            },
        });
        const el = document.getElementById('modalTrocarCor');
        const preencherPara = () => {
            const l = linhas[parseInt(el.querySelector('#trcDe').value, 10)];
            const outras = variantes.filter(v => v.peca_id === l.peca_id && v.variante_id !== l.peca_variante_id);
            el.querySelector('#trcPara').innerHTML = outras.length
                ? outras.map(v => `<option value="${v.variante_id}">${esc(nomeCor(v.cor))} · livre ${v.livre}</option>`).join('')
                : '<option value="">Esta peça não tem outra cor cadastrada</option>';
        };
        el.querySelector('#trcDe').addEventListener('change', preencherPara);
        preencherPara();
    }

    const STATUS = { aguardando_cliente: 'Aguardando cliente', aberto: 'Aberto', em_producao: 'Em produção', pronto: 'Pronto', entregue: 'Entregue', cancelado: 'Cancelado' };
    const STATUS_ESTOQUE = { ...STATUS, aberto: 'Aberta', pronto: 'Pronta', entregue: 'Concluída', cancelado: 'Cancelada' };

    return {
        fmtInt, fmtMoeda, moeda: v => fmtMoeda.format(Number(v) || 0), num, esc, isoEmDias, hoje: () => isoEmDias(0), data, dataHora, diasAte, etiquetaPrazo,
        api, icone, botaoIcone, modal, confirmar, toast, estadoVazio, normalizar,
        formatarTelefone, mascaraTelefone,
        obterCoresCadastradas, gerarOpcoesCoresHtml,
        alocarEstoqueItem, desalocarEstoqueItem, alocarEstoquePedidoRapido,
        devolverAoLivre, trocarCorItem, janelaFormulario,
        STATUS, STATUS_ESTOQUE,
    };
})();

window.toast = window.App.toast;

// Listas no celular: cada célula recebe o nome da coluna (data-label),
// usado pelo CSS para mostrar as linhas como cartões empilhados.
document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('.card-lista table').forEach(tabela => {
        const rotulos = [...tabela.querySelectorAll('thead th')].map(th => th.textContent.trim());
        const tbody = tabela.querySelector('tbody');
        const rotular = () => tbody.querySelectorAll('tr').forEach(tr =>
            [...tr.children].forEach((td, i) => { if (rotulos[i] && td.colSpan === 1) td.dataset.label = rotulos[i]; }));
        new MutationObserver(rotular).observe(tbody, { childList: true });
        rotular();
    });
});

// Menu lateral no celular (abre/fecha)
document.addEventListener('DOMContentLoaded', () => {
    const btn = document.getElementById('btnMenu');
    const fundo = document.getElementById('sidebarFundo');
    if (!btn) return;
    const alternar = abrir => {
        document.body.classList.toggle('menu-aberto', abrir);
        btn.setAttribute('aria-expanded', String(abrir));
    };
    btn.addEventListener('click', () => alternar(!document.body.classList.contains('menu-aberto')));
    fundo.addEventListener('click', () => alternar(false));
    document.addEventListener('keydown', e => { if (e.key === 'Escape' && !window.App.modal.topo()) alternar(false); });
});

// Ativação automática de máscara de telefone em inputs tel
document.addEventListener('DOMContentLoaded', () => {
    const ativarMascaras = (ctx = document) => {
        ctx.querySelectorAll('input[type="tel"], input.mascara-telefone').forEach(App.mascaraTelefone);
    };
    ativarMascaras();
    if (document.body) {
        new MutationObserver(mutations => {
            mutations.forEach(m => {
                m.addedNodes.forEach(node => {
                    if (node.nodeType === 1) {
                        if (node.matches && node.matches('input[type="tel"], input.mascara-telefone')) {
                            App.mascaraTelefone(node);
                        }
                        if (node.querySelectorAll) ativarMascaras(node);
                    }
                });
            });
        }).observe(document.body, { childList: true, subtree: true });
    }
});
