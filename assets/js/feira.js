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

    function desenharListas() {
        $('feiAbertas').innerHTML = dados.abertas.length ? dados.abertas.map((f, i) => `
            <div class="card fei-feira">
                <div class="fei-cab">
                    <strong>${dataBR(f.data)}${f.nome ? ' · ' + App.esc(f.nome) : ''}</strong>
                    <button type="button" class="primario" data-volta="${i}">Registrar volta</button>
                </div>
                <p class="sub-linha">${f.itens.map(it => `${App.esc(it.nome)} ${it.quantidade}`).join(' · ')}</p>
            </div>`).join('') : '<p class="sub-linha">Nenhuma feira aberta.</p>';
        $('feiPassadas').innerHTML = dados.passadas.length ? dados.passadas.map(f => `
            <div class="fei-passada">
                <strong>${dataBR(f.data)}${f.nome ? ' · ' + App.esc(f.nome) : ''}</strong>
                <span class="sub-linha">${f.vendidas.length ? 'vendeu: ' + f.vendidas.map(v => `${App.esc(v.nome)} ${v.quantidade}`).join(', ') : 'tudo voltou'}</span>
            </div>`).join('') : '<p class="sub-linha">Nenhuma feira registrada ainda.</p>';
    }

    async function carregar() {
        try {
            dados = await App.api('api/feira.php');
        } catch (e) {
            App.toast(e.message, 'erro');
        }
        itensVazios();
        desenharListas();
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
            const r = await App.api('api/feira.php', 'POST', { acao: 'levar', data: $('feiData').value, nome: $('feiNome').value, itens });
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
    });

    $('feiData').value = hojeIso();
    carregar();
})();
