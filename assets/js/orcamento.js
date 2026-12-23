// Orçamento: só calcula; nada é gravado. Preferências ficam no navegador.
(function () {
    const $ = id => document.getElementById(id);
    const CHAVE = 'farm3d_orcamento_prefs';
    const ATALHOS = [
        { nome: 'Online (Mercado Pago)', taxa: 4.99 },
        { nome: 'Feira (maquininha)', taxa: 3.5 },
        { nome: 'Sem taxa', taxa: 0 },
    ];
    let nomeProduto = '';
    let ultimo = null;
    let entradaDoUltimo = '';
    let espera = null;
    let pedido = 0;

    // "1,5" -> 1.5; vazio -> 0; texto que não é número fica como veio (o servidor recusa com mensagem).
    const numero = v => {
        let t = String(v ?? '').trim();
        if (t.includes(',')) t = t.replace(/\./g, '').replace(',', '.'); // "1.234,5" -> "1234.5"
        else if (/^\d{1,3}(\.\d{3})+$/.test(t)) t = t.replace(/\./g, ''); // "1.000" -> "1000"
        if (t === '') return 0;
        return /^-?\d+(\.\d+)?$/.test(t) ? Number(t) : t;
    };
    window.OrcamentoNumero = numero;
    const br = n => String(n).replace('.', ',');

    function linhaHtml(l = { cor: '', gramas: '', material: '' }) {
        return `<div class="orc-linha" data-material="${App.esc(l.material || '')}">
            <input type="text" class="orc-cor" list="orcCores" placeholder="Cor (vazio = média geral)" aria-label="Cor" value="${App.esc(l.cor)}">
            <input type="text" class="orc-gramas" inputmode="decimal" placeholder="Gramas" aria-label="Gramas" value="${App.esc(l.gramas === '' ? '' : br(l.gramas))}">
            <span class="orc-aviso sub-linha"></span>
            <button type="button" class="btn-icone" data-remover aria-label="Remover cor">×</button>
        </div>`;
    }
    function porLinhas(linhas) {
        $('orcLinhas').innerHTML = (linhas.length ? linhas : [{ cor: '', gramas: '' }]).map(linhaHtml).join('');
    }

    function entrada() {
        const linhas = [...document.querySelectorAll('.orc-linha')]
            .map(el => ({ cor: el.querySelector('.orc-cor').value.trim(), material: el.dataset.material || null, gramas: numero(el.querySelector('.orc-gramas').value) }))
            .filter(l => l.cor !== '' || l.gramas !== 0);
        const h = numero($('orcHoras').value), m = numero($('orcMin').value);
        return {
            quantidade: numero($('orcQtd').value),
            linhas,
            tempo_segundos_1un: (typeof h === 'number' && typeof m === 'number') ? Math.round(h * 3600 + m * 60) : 'x',
            margem_pct: numero($('orcMargem').value),
            taxa_pct: numero($('orcTaxa').value),
            embalagem: numero($('orcEmbalagem').value),
            outros: numero($('orcOutros').value),
            valor_hora: numero($('orcHora').value),
        };
    }

    function guardarPrefs() {
        const p = {};
        for (const k of ['orcMargem', 'orcTaxa', 'orcEmbalagem', 'orcOutros', 'orcHora']) p[k] = $(k).value;
        try { localStorage.setItem(CHAVE, JSON.stringify(p)); } catch (e) { /* navegador sem espaço: segue sem lembrar */ }
    }
    function lerPrefs() {
        try {
            const p = JSON.parse(localStorage.getItem(CHAVE) || '{}');
            for (const k of Object.keys(p)) if ($(k)) $(k).value = p[k];
        } catch (e) { /* preferências estragadas: ficam os padrões */ }
    }

    function marcarAtalho() {
        const t = numero($('orcTaxa').value);
        document.querySelectorAll('#orcAtalhos button').forEach(b => b.classList.toggle('ativo', Number(b.dataset.taxa) === t));
    }

    function textoDoResumo(r, nome) {
        const usar = r.linhas.some(l => l.cor !== '') ? r.apurado : r.rapido;
        const qtd = App.fmtInt.format(r.quantidade);
        const quem = nome || 'peça personalizada';
        const horas = Math.ceil(r.horas_total);
        let t = `Orçamento: ${qtd} un. de ${quem} — ${App.moeda(usar.preco_1un)} cada, total ${App.moeda(usar.preco_total)}.`;
        if (horas > 0) t += ` Prazo de impressão: cerca de ${App.fmtInt.format(horas)} horas.`;
        return t;
    }

    function coluna(titulo, x) {
        return `<div class="orc-coluna">
            <h3>${titulo}</h3>
            <dl>
                <dt>Filamento 1 un.</dt><dd>${App.moeda(x.filamento_1un)}</dd>
                <dt>Custo 1 un.</dt><dd>${App.moeda(x.custo_1un)}</dd>
                <dt>Preço 1 un.</dt><dd class="orc-destaque">${App.moeda(x.preco_1un)}</dd>
                <dt>Custo total</dt><dd>${App.moeda(x.custo_total)}</dd>
                <dt>Preço total</dt><dd class="orc-destaque">${App.moeda(x.preco_total)}</dd>
                <dt>Lucro estimado</dt><dd>${App.moeda(x.lucro_total)}</dd>
            </dl>
        </div>`;
    }

    function mostrar(r) {
        ultimo = r;
        const linhasEl = [...document.querySelectorAll('.orc-linha')].filter(el => el.querySelector('.orc-cor').value.trim() !== '' || numero(el.querySelector('.orc-gramas').value) !== 0);
        linhasEl.forEach((el, i) => {
            const l = r.linhas[i];
            el.querySelector('.orc-aviso').textContent = !l ? '' : (l.estimado
                ? 'sem preço cadastrado, usei a média geral'
                : `${l.material ? App.esc(l.material) + ' · ' : ''}${App.moeda(l.preco_kg)}/kg`);
        });
        $('orcResultado').innerHTML = `
            <div class="orc-colunas">${coluna('Rápido (média geral)', r.rapido)}${coluna('Apurado (por cor)', r.apurado)}</div>
            <p class="sub-linha">${App.fmtInt.format(r.quantidade)} un. · ${br(r.gramas_1un)} g cada · Impressão: ${br(r.horas_total)} horas · Média geral do filamento: ${App.moeda(r.preco_medio_geral_kg)}/kg</p>
            <button type="button" class="primario" id="orcCopiar">Copiar resumo</button>`;
    }

    async function calcular() {
        const n = ++pedido;
        const e = entrada();
        try {
            const r = await App.api('api/orcamento.php', 'POST', e);
            if (n !== pedido) return;
            $('msg').innerHTML = '';
            entradaDoUltimo = JSON.stringify(e);
            mostrar(r);
        } catch (e) {
            if (n !== pedido) return;
            $('msg').innerHTML = `<div class="orc-erro" role="alert">${App.esc(e.message)}</div>`;
        }
    }
    function agendar() {
        marcarAtalho();
        clearTimeout(espera);
        espera = setTimeout(calcular, 300);
    }

    async function escolherProduto(id) {
        if (!id) { nomeProduto = ''; return agendar(); }
        try {
            const p = await App.api(`api/orcamento.php?produto_id=${encodeURIComponent(id)}`);
            nomeProduto = p.nome;
            porLinhas(p.linhas);
            $('orcHoras').value = Math.floor(p.tempo_segundos_1un / 3600);
            $('orcMin').value = Math.round((p.tempo_segundos_1un % 3600) / 60);
            $('orcEmbalagem').value = br(p.embalagem);
            $('orcOutros').value = br(p.outros);
            $('orcMargem').value = br(p.margem_pct);
            if (p.cores_sao_opcoes) App.toast('Este produto tem cores alternativas: usei a primeira. Troque a cor se precisar.');
            agendar();
        } catch (e) {
            App.toast(e.message, 'erro');
        }
    }

    async function iniciar() {
        $('orcAtalhos').innerHTML = ATALHOS.map(a =>
            `<button type="button" class="secundario" data-taxa="${a.taxa}">${App.esc(a.nome)} ${br(a.taxa)}%</button>`).join('');
        lerPrefs();
        porLinhas([]);
        marcarAtalho();
        try {
            const [d, fil] = await Promise.all([App.api('api/orcamento.php'), App.api('api/filamentos.php').catch(() => [])]);
            $('orcProduto').innerHTML += d.produtos.map(p => `<option value="${p.id}">${App.esc(p.nome)}</option>`).join('');
            const cores = [...new Set((Array.isArray(fil) ? fil : []).map(f => f.cor).filter(Boolean))].sort();
            $('orcCores').innerHTML = cores.map(c => `<option value="${App.esc(c)}">`).join('');
        } catch (e) {
            App.toast(e.message, 'erro');
        }
    }

    const PREFS = ['orcMargem', 'orcTaxa', 'orcEmbalagem', 'orcOutros', 'orcHora'];
    document.addEventListener('input', e => {
        if (!e.target.closest('.orc-entrada') || e.target.id === 'orcProduto') return;
        if (PREFS.includes(e.target.id)) guardarPrefs();
        agendar();
    });
    document.addEventListener('change', e => { if (e.target.id === 'orcProduto') escolherProduto(e.target.value); });
    document.addEventListener('click', async e => {
        const b = e.target.closest('button');
        if (!b) return;
        if (b.id === 'orcMaisCor') { $('orcLinhas').insertAdjacentHTML('beforeend', linhaHtml()); return; }
        if (b.dataset.remover !== undefined) {
            b.closest('.orc-linha').remove();
            if (!document.querySelector('.orc-linha')) porLinhas([]);
            return agendar();
        }
        if (b.dataset.taxa !== undefined) { $('orcTaxa').value = br(Number(b.dataset.taxa)); guardarPrefs(); return agendar(); }
        if (b.id === 'orcCopiar' && ultimo) {
            if (JSON.stringify(entrada()) !== entradaDoUltimo) {
                App.toast('O orçamento mudou e ainda não foi recalculado. Confira os números e copie de novo.', 'erro');
                return calcular();
            }
            const t = textoDoResumo(ultimo, nomeProduto);
            try { await navigator.clipboard.writeText(t); App.toast('Resumo copiado.'); }
            catch (err) { window.prompt('Copie o resumo:', t); }
        }
    });

    iniciar();
})();
