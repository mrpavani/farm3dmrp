// Feira: levar produtos prontos e registrar a volta. Nunca reserva nada para pedido.
(function () {
    const $ = id => document.getElementById(id);
    let dados = { disponiveis: [], abertas: [], passadas: [] };

    const dataBR = iso => iso.split('-').reverse().join('/');
    const hojeIso = () => {
        const d = new Date();
        return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
    };

    function itemHtml() {
        const opcoes = dados.disponiveis.map(d =>
            `<option value="${d.variante_id}">${App.esc(d.nome)} (${d.livre} disp.)</option>`).join('');
        return `<div class="fei-item">
            <select class="fei-variante" aria-label="Produto e cor"><option value="">Escolha produto e cor…</option>${opcoes}</select>
            <input type="number" class="fei-qtd" min="1" step="1" inputmode="numeric" placeholder="Qtd." aria-label="Quantidade">
            <button type="button" class="btn-icone" data-remover aria-label="Remover item">×</button>
        </div>`;
    }

    function itensVazios() {
        $('feiItens').innerHTML = itemHtml();
        $('feiSemDisp').hidden = dados.disponiveis.length > 0;
    }

    const reais = v => App.fmtMoeda ? App.fmtMoeda.format(Number(v) || 0) : 'R$ ' + (Number(v) || 0).toFixed(2).replace('.', ',');
    // Mesma regra do servidor: "1.500,00" e "1.500" = 1500; "12.5" continua decimal.
    const numero = t => {
        let s = String(t).trim();
        if (s === '') return null;
        if (s.includes(',')) s = s.replace(/\./g, '').replace(',', '.');
        else if (/^\d{1,3}(\.\d{3})+$/.test(s)) s = s.replace(/\./g, '');
        const n = Number(s);
        return isFinite(n) ? n : null;
    };

    function custoLinhaHtml(c = { descricao: '', valor: '' }) {
        return `<div class="fei-custo">
            <input type="text" maxlength="100" data-desc placeholder="Ex.: Inscrição" value="${App.esc(c.descricao)}" aria-label="Descrição do custo">
            <input type="text" inputmode="decimal" data-valor placeholder="R$" value="${c.valor === '' ? '' : String(c.valor).replace('.', ',')}" aria-label="Valor do custo">
            <button type="button" class="btn-icone" data-remover-custo aria-label="Remover custo">×</button>
        </div>`;
    }

    // Formulário "Custos e resultado" de uma feira (aberta ou passada).
    function cadastroHtml(c, passada) {
        return `<details class="fei-cadastro" data-feira="${c.data}" data-passada="${passada ? 1 : 0}">
            <summary>Custos e resultado</summary>
            <div class="fei-cad-corpo">
                <div class="linha">
                    <div><label>Local</label><input type="text" maxlength="200" data-campo="local" value="${App.esc(c.local)}" placeholder="Ex.: Praça Benedito Calixto"></div>
                    <div class="fei-curto"><label>Peças esperadas</label><input type="number" min="0" step="1" inputmode="numeric" data-campo="pecas_esperadas" value="${c.pecas_esperadas || ''}" placeholder="${c.levadas}"></div>
                    ${passada ? `<div class="fei-curto"><label>Faturamento (R$)</label><input type="text" inputmode="decimal" data-campo="faturamento" value="${c.faturamento === null ? '' : String(c.faturamento).replace('.', ',')}" placeholder="quanto entrou"></div>` : ''}
                </div>
                <div class="fei-custos" data-custos>${(c.custos.length ? c.custos : [{ descricao: '', valor: '' }]).map(custoLinhaHtml).join('')}</div>
                <button type="button" class="secundario" data-mais-custo>+ custo</button>
                <div class="fei-totais" data-totais></div>
                <div class="fei-acoes">
                    <button type="button" class="primario" data-salvar-feira>Salvar</button>
                    ${window.USUARIO && window.USUARIO.admin ? '<button type="button" class="secundario" data-usar-rateio hidden></button>' : ''}
                </div>
            </div>
        </details>`;
    }

    function cadastroDe(data) {
        return [...dados.abertas, ...dados.passadas].map(f => f.cadastro).find(c => c && c.data === data);
    }

    function lerCustos(el) {
        return [...el.querySelectorAll('.fei-custo')]
            .map(l => ({ descricao: l.querySelector('[data-desc]').value.trim(), valor: l.querySelector('[data-valor]').value.trim() }))
            .filter(c => c.descricao !== '' || c.valor !== '');
    }

    // Recalcula na tela, enquanto digita, com os números que o servidor mandou.
    function atualizarTotais(el) {
        const c = cadastroDe(el.dataset.feira);
        if (!c) return;
        const total = lerCustos(el).reduce((s, x) => s + (numero(x.valor) || 0), 0);
        const esperadas = numero(el.querySelector('[data-campo="pecas_esperadas"]').value) || 0;
        const base = esperadas > 0 ? esperadas : c.levadas;
        const rateio = base > 0 ? Math.round(total / base * 100) / 100 : 0;
        const campoFat = el.querySelector('[data-campo="faturamento"]');
        const fat = campoFat ? numero(campoFat.value) : null;
        const linhas = [`Custos da feira: <strong>${reais(total)}</strong>`,
            `Rateio estimado: <strong>${reais(rateio)}</strong> por peça (${base} peça(s))`];
        if (c.vendidas > 0) {
            linhas.push(`Rateio real: <strong>${reais(total / c.vendidas)}</strong> por peça vendida (${c.vendidas})`);
            linhas.push(`Custo das peças vendidas: <strong>${reais(c.custo_pecas_vendidas)}</strong>`);
        }
        if (c.vendidas > 0 || fat !== null) {
            const entrou = fat !== null ? fat : c.faturamento_estimado;
            linhas.push(fat !== null ? `Faturamento: <strong>${reais(fat)}</strong>` : `Faturamento estimado: <strong>${reais(entrou)}</strong> <span class="sub-linha" style="display:inline">(estimado pelo preço de feira)</span>`);
            const r = entrou - c.custo_pecas_vendidas - total;
            linhas.push(`Resultado: <strong class="${r < 0 ? 'fei-neg' : ''}">${reais(r)}</strong>`);
        }
        el.querySelector('[data-totais]').innerHTML = linhas.map(l => `<div>${l}</div>`).join('');
        const usar = el.querySelector('[data-usar-rateio]');
        if (usar) {
            // Feira que já voltou com vendas: oferece o rateio real (custos ÷ vendidas).
            const padrao = c.vendidas > 0 ? Math.round(total / c.vendidas * 100) / 100 : rateio;
            usar.hidden = !(padrao > 0);
            usar.dataset.valor = padrao;
            usar.textContent = `Usar ${reais(padrao)} por peça como rateio padrão`;
        }
    }

    async function salvarFeira(b) {
        if (b.disabled) return;
        const el = b.closest('.fei-cadastro');
        const corpo = {
            acao: 'salvar', data: el.dataset.feira,
            local: el.querySelector('[data-campo="local"]').value,
            pecas_esperadas: el.querySelector('[data-campo="pecas_esperadas"]').value.trim() || '0',
            custos: lerCustos(el),
        };
        const campoFat = el.querySelector('[data-campo="faturamento"]');
        if (campoFat) corpo.faturamento = campoFat.value.trim();
        b.disabled = true;
        try {
            await App.api('api/feira.php', 'POST', corpo);
            App.toast('Custos da feira salvos.');
            await carregar(el.dataset.feira);
        } catch (e) {
            App.toast(e.message, 'erro');
        } finally {
            b.disabled = false;
        }
    }

    async function usarRateio(b) {
        if (b.disabled) return;
        b.disabled = true;
        try {
            await App.api('api/configuracoes.php', 'POST', { acao: 'parametros', rateio_feira_padrao: Number(b.dataset.valor) });
            dados.rateio_feira_padrao = Number(b.dataset.valor);
            App.toast(`Rateio padrão da feira agora é ${reais(b.dataset.valor)} por peça.`);
        } catch (e) {
            App.toast(e.message, 'erro');
        } finally {
            b.disabled = false;
        }
    }

    function desenharListas() {
        $('feiAbertas').innerHTML = dados.abertas.length ? dados.abertas.map((f, i) => `
            <div class="card fei-feira">
                <div class="fei-cab">
                    <strong>${dataBR(f.data)}${f.nome ? ' · ' + App.esc(f.nome) : ''}</strong>
                    <button type="button" class="primario" data-volta="${i}">Registrar volta</button>
                </div>
                <p class="sub-linha">${f.itens.map(it => `${App.esc(it.nome)} ${it.quantidade}`).join(' · ')}</p>
                ${f.cadastro ? cadastroHtml(f.cadastro, false) : ''}
            </div>`).join('') : '<p class="sub-linha">Nenhuma feira aberta.</p>';
        $('feiPassadas').innerHTML = dados.passadas.length ? dados.passadas.map(f => `
            <div class="fei-passada">
                <strong>${dataBR(f.data)}${f.nome ? ' · ' + App.esc(f.nome) : ''}</strong>
                <span class="sub-linha">${f.vendidas.length ? 'vendeu: ' + f.vendidas.map(v => `${App.esc(v.nome)} ${v.quantidade}`).join(', ') : 'tudo voltou'}</span>
                ${f.cadastro ? cadastroHtml(f.cadastro, true) : ''}
            </div>`).join('') : '<p class="sub-linha">Nenhuma feira registrada ainda.</p>';
        document.querySelectorAll('.fei-cadastro').forEach(atualizarTotais);
    }

    async function carregar(abrir) {
        try {
            dados = await App.api('api/feira.php');
        } catch (e) {
            App.toast(e.message, 'erro');
        }
        itensVazios();
        desenharListas();
        if (abrir) {
            const el = document.querySelector(`.fei-cadastro[data-feira="${abrir}"]`);
            if (el) el.open = true;
        }
    }

    async function levar() {
        const botao = $('feiLevar');
        if (botao.disabled) return;
        const itens = [...document.querySelectorAll('.fei-item')]
            .map(el => ({ variante_id: Number(el.querySelector('.fei-variante').value), qtd: el.querySelector('.fei-qtd').value.trim() }))
            .filter(i => i.variante_id);
        if (!itens.length) return App.toast('Escolha pelo menos um item para levar.', 'erro');
        botao.disabled = true;
        try {
            const r = await App.api('api/feira.php', 'POST', { acao: 'levar', data: $('feiData').value, nome: $('feiNome').value, local: $('feiLocal').value, itens });
            App.toast(`Levado para a feira: ${App.fmtInt.format(r.levados)} unidade(s).`);
            await carregar();
        } catch (e) {
            App.toast(e.message, 'erro');
        } finally {
            botao.disabled = false;
        }
    }

    function registrarVolta(f) {
        const corpo = f.itens.map(it => `
            <label class="fei-volta">${App.esc(it.nome)} <span class="sub-linha">levou ${it.quantidade}</span>
                <input type="number" min="0" max="${it.quantidade}" step="1" value="0" data-variante="${it.variante_id}" data-levou="${it.quantidade}" aria-label="Voltou de ${App.esc(it.nome)}">
            </label>`).join('') + '<p class="fei-resumo" data-resumo></p>';
        App.janelaFormulario('modalFeiraVolta', {
            titulo: 'Registrar volta',
            sub: `${dataBR(f.data)}${f.nome ? ' · ' + f.nome : ''}. Escreva quanto voltou de cada item.`,
            corpoHtml: corpo,
            botao: 'Registrar volta',
            aoConfirmar: async el => {
                const voltaram = [...el.querySelectorAll('[data-variante]')].map(i => ({ variante_id: Number(i.dataset.variante), qtd: i.value.trim() }));
                const r = await App.api('api/feira.php', 'POST', { acao: 'devolver', data: f.data, voltaram });
                App.toast(`Volta registrada: ${r.voltaram} voltaram, ${r.vendidas_total} vendidas.`);
                await carregar();
            },
        });
        const el = $('modalFeiraVolta');
        const resumo = () => {
            let vendidas = 0;
            el.querySelectorAll('[data-variante]').forEach(i => { vendidas += Math.max(0, Number(i.dataset.levou) - (Number(i.value) || 0)); });
            el.querySelector('[data-resumo]').textContent = `Vão contar como vendidas ${vendidas} unidade(s).`;
        };
        el.oninput = resumo;
        resumo();
    }

    document.addEventListener('click', e => {
        const b = e.target.closest('button');
        if (!b) return;
        if (b.id === 'feiMaisItem') return $('feiItens').insertAdjacentHTML('beforeend', itemHtml());
        if (b.id === 'feiLevar') return levar();
        if (b.dataset.remover !== undefined) {
            b.closest('.fei-item').remove();
            if (!document.querySelector('.fei-item')) itensVazios();
            return;
        }
        if (b.dataset.volta !== undefined) return registrarVolta(dados.abertas[Number(b.dataset.volta)]);
        if (b.dataset.maisCusto !== undefined) {
            const lista = b.closest('.fei-cadastro').querySelector('[data-custos]');
            if (lista.children.length >= 30) return App.toast('No máximo 30 custos por feira.', 'erro');
            return lista.insertAdjacentHTML('beforeend', custoLinhaHtml());
        }
        if (b.dataset.removerCusto !== undefined) {
            const el = b.closest('.fei-cadastro');
            b.closest('.fei-custo').remove();
            return atualizarTotais(el);
        }
        if (b.dataset.salvarFeira !== undefined) return salvarFeira(b);
        if (b.dataset.usarRateio !== undefined) return usarRateio(b);
    });

    document.addEventListener('input', e => {
        const el = e.target.closest('.fei-cadastro');
        if (el) atualizarTotais(el);
    });

    $('feiData').value = hojeIso();
    carregar();
})();
