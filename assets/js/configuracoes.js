// Configurações: parâmetros de custo e impressoras. Nada aqui troca preço já gravado.
(function () {
    const $ = id => document.getElementById(id);
    const CHAVES = ['taxa_mp_pct', 'taxa_maquininha_pct', 'margem_falhas_pct', 'valor_hora_trabalho', 'revenda_pct', 'rateio_feira_padrao'];
    const numBR = v => String(v).replace('.', ',');

    function preencher(p) {
        CHAVES.forEach(c => { $('cfg_' + c).value = numBR(p[c]); });
        $('cfg_arredondar_revenda').value = p.arredondar_revenda;
    }

    function linhaHtml(i) {
        const id = i ? i.id : '';
        const v = k => App.esc(i && i[k] != null ? String(i[k]) : '');
        return `<div class="cfg-imp" data-id="${id}">
            <div><label>Nome</label><input type="text" data-k="nome" maxlength="60" value="${v('nome')}"></div>
            <div><label>Modelo</label><input type="text" data-k="modelo" maxlength="60" value="${v('modelo')}"></div>
            <div><label>Mesa</label><input type="text" data-k="mesa" maxlength="40" placeholder="Ex.: 256 x 256" value="${v('mesa')}"></div>
            <div class="cfg-curto"><label>Cores</label><input type="text" inputmode="numeric" data-k="cores" value="${i ? i.cores : 1}"></div>
            <div class="cfg-curto"><label>Custo/hora (R$)</label><input type="text" inputmode="decimal" data-k="custo_hora" value="${i ? numBR(i.custo_hora) : '0'}"></div>
            <label class="cfg-ativa"><input type="checkbox" data-k="ativa" ${!i || i.ativa ? 'checked' : ''}> Ativa</label>
            <button type="button" class="primario" data-salvar-imp>Salvar</button>
        </div>`;
    }

    function desenharImpressoras(lista) {
        $('cfgImpressoras').innerHTML = lista.map(linhaHtml).join('');
    }

    async function carregar() {
        try {
            const r = await App.api('api/configuracoes.php');
            preencher(r.parametros);
            desenharImpressoras(r.impressoras);
        } catch (e) {
            App.toast(e.message, 'erro');
        }
    }

    async function comBotao(botao, fn) {
        if (botao.disabled) return;
        botao.disabled = true;
        try {
            await fn();
        } catch (e) {
            App.toast(e.message, 'erro');
        } finally {
            botao.disabled = false;
        }
    }

    function salvarParametros(botao) {
        return comBotao(botao, async () => {
            const corpo = { acao: 'parametros', arredondar_revenda: $('cfg_arredondar_revenda').value };
            CHAVES.forEach(c => { corpo[c] = $('cfg_' + c).value.trim(); });
            const r = await App.api('api/configuracoes.php', 'POST', corpo);
            preencher(r.parametros);
            App.toast('Configurações salvas.');
        });
    }

    function salvarImpressora(botao) {
        const linha = botao.closest('.cfg-imp');
        return comBotao(botao, async () => {
            const corpo = { acao: 'impressora' };
            if (linha.dataset.id) corpo.id = Number(linha.dataset.id);
            linha.querySelectorAll('[data-k]').forEach(el => { corpo[el.dataset.k] = el.type === 'checkbox' ? el.checked : el.value.trim(); });
            const r = await App.api('api/configuracoes.php', 'POST', corpo);
            desenharImpressoras(r.impressoras);
            App.toast('Impressora salva.');
        });
    }

    document.addEventListener('click', e => {
        const b = e.target.closest('button');
        if (!b) return;
        if (b.id === 'cfgSalvarParametros') return salvarParametros(b);
        if (b.id === 'cfgNovaImpressora') return $('cfgImpressoras').insertAdjacentHTML('beforeend', linhaHtml(null));
        if (b.dataset.salvarImp !== undefined) return salvarImpressora(b);
    });

    carregar();
})();
