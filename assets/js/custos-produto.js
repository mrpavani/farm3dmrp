// Janela de custos e preços do produto (onda 2). Uma só, usada pela tela de Produtos e pelo Painel Gerencial.
// O custo completo vem da API (includes/custos.php); aqui só refazemos a conta ao vivo enquanto o usuário digita.
// Nenhum preço muda sozinho: os campos de preço só mudam com "Usar sugerido".
(function () {
    const $ = id => document.getElementById(id);
    const r2 = n => Math.round((Number(n) + Number.EPSILON) * 100) / 100;
    const num = id => { const v = parseFloat($(id)?.value); return isNaN(v) ? 0 : v; };
    const vazioOuNumero = id => { const t = ($(id)?.value || '').trim(); return t === '' ? null : Number(t); };
    const horas = s => { const m = Math.round(Number(s) / 60); return `${Math.floor(m / 60)}h${String(m % 60).padStart(2, '0')}`; };

    let produtoId = null;
    let dadosCustos = null;   // resposta do GET api/produtos.php?id=N
    let sugeridos = { online: 0, feira: 0, revenda: 0 };

    window.CustosProduto = { aoSalvar: null };

    function arredondarRevenda(v, modo) {
        v = r2(v);
        if (modo === 'inteiro') return Math.ceil(v - 1e-9);
        if (modo === 'meio') return Math.ceil(v * 2 - 1e-9) / 2;
        if (modo === 'noventa') { const c = Math.floor(v) + 0.9; return r2(c + 1e-9 < v ? c + 1 : c); }
        return v;
    }

    function preencherTravaPeso(d) {
        const bloqueado = (d.tem_pecas && d.pecas && d.pecas.length > 0) || (d.cores && d.cores.length > 0);
        const peso = $('custosProdPeso');
        peso.readOnly = bloqueado;
        peso.classList.toggle('input-bloqueado-soma', bloqueado);
        $('custosTagOrigemPeso').style.display = bloqueado ? 'inline-block' : 'none';
        if (bloqueado) $('custosTagOrigemPeso').textContent = d.tem_pecas ? '🔒 Soma das peças' : '🔒 Soma das cores';
        $('custosDicaProdPeso').textContent = bloqueado ? 'Calculado automaticamente pela soma das peças/cores.' : 'Filamento total estimado para 1 unidade deste produto.';
    }

    function preencherMemoria(d) {
        const cFil = d.calculo_custo_filamento;
        if (cFil && cFil.cores && cFil.cores.length > 0) {
            $('custosTagOrigem').textContent = `Custo médio (${cFil.cores.length} cor/cores)`;
            $('custosTabelaCorPeps').innerHTML = cFil.cores.map(c => `
                <tr>
                    <td><strong>${App.esc(c.cor || 'Padrão')}</strong></td>
                    <td class="num">${Number(c.gramas).toFixed(1)}g</td>
                    <td>${App.esc(c.filamento_nome || 'Estimado')}</td>
                    <td class="num">${App.moeda(c.preco_por_kg || 0)}/kg</td>
                    <td class="num" style="font-weight:700;">${App.moeda(c.custo_total || 0)}</td>
                </tr>`).join('');
            $('custosBoxDetalhamentoPeps').style.display = 'block';
        } else {
            $('custosTagOrigem').textContent = 'Calculadora dinâmica';
            $('custosBoxDetalhamentoPeps').style.display = 'none';
        }
    }

    function preencherMaquinaELimites(d) {
        const c = d.custos;
        $('custosMaquinaLinhas').innerHTML = c.maquina_linhas.length
            ? c.maquina_linhas.map(l => `<li>${App.esc(l.peca)} · ${horas(l.segundos)}${l.impressora ? ` na ${App.esc(l.impressora)} × ${App.moeda(l.custo_hora)}/h` : ' (sem impressora ativa)'} = <b>${App.moeda(l.valor)}</b></li>`).join('')
            : '<li class="sub-linha">Sem tempo de impressão cadastrado.</li>';
        const avisos = c.avisos || [];
        $('custosAvisos').hidden = !avisos.length;
        $('custosAvisos').innerHTML = avisos.map(a => `<p>⚠️ ${App.esc(a)}</p>`).join('');
        const ativas = d.impressoras.filter(i => i.ativa);
        const limites = d.limites || {};
        $('custosSoCabe').innerHTML = d.pecas_custo.map(p => {
            const marcadas = (limites[p.peca_id] || []).map(Number);
            return `<div class="cus-socabe-linha" data-peca="${p.peca_id}"><span>${App.esc(p.nome)}</span>${ativas.map(i => `
                <label><input type="checkbox" value="${i.id}" ${marcadas.includes(i.id) ? 'checked' : ''}> ${App.esc(i.nome)}</label>`).join('')}</div>`;
        }).join('');
    }

    async function abrir(id) {
        produtoId = id;
        try {
            const d = await App.api(`api/produtos.php?id=${id}`);
            if (!d) return;
            dadosCustos = d;
            sugeridos = { ...d.precos_sugeridos };   // a conta do servidor; recalcular() refaz ao vivo com os campos
            const rotuloTipo = d.tipo === 'composto' ? '🧩 Composto' : (d.tipo === 'componente' ? '⚙️ Peça Avulsa' : '🔹 Simples');
            $('custosProdNomeDestaque').textContent = `${d.nome} · ${rotuloTipo}`;
            $('custosSubModal').textContent = `Custo completo e os três preços de ${d.nome}.`;
            const peso = Number(d.peso_gramas) || 0;
            $('custosProdPeso').value = peso > 0 ? peso : '';
            preencherTravaPeso(d);

            const cFil = d.calculo_custo_filamento;
            let filamento = Number(d.custo_filamento) || 0;
            if (cFil && Number(cFil.custo_filamento) > 0 && (filamento <= 0 || (peso > 50 && filamento < 1.0))) filamento = Number(cFil.custo_filamento);
            $('custosProdCustoFilamento').value = filamento > 0 ? filamento.toFixed(2) : '';
            $('custosProdTemEmbalagem').value = Number(d.tem_embalagem) === 1 ? '1' : '0';
            $('custosProdValorEmbalagem').value = d.valor_embalagem ? Number(d.valor_embalagem).toFixed(2) : '0.00';
            $('custosProdValorOutros').value = d.valor_outros ? Number(d.valor_outros).toFixed(2) : '0.00';
            $('custosProdMargemLucro').value = d.margem_lucro !== undefined && d.margem_lucro !== null ? Number(d.margem_lucro) : 100;
            $('custosProdMinutos').value = Number(d.minutos_montagem) || 0;
            $('custosProdRevendaPct').value = d.revenda_pct !== null && d.revenda_pct !== undefined ? Number(d.revenda_pct) : '';
            $('custosProdRevendaPct').placeholder = `padrão ${String(d.parametros.revenda_pct).replace('.', ',')}%`;
            $('custosProdPreco').value = d.preco ? Number(d.preco).toFixed(2) : '';
            $('custosProdPrecoFeira').value = d.preco_feira !== null && d.preco_feira !== undefined ? Number(d.preco_feira).toFixed(2) : '';
            $('custosProdPrecoRevenda').value = d.preco_revenda !== null && d.preco_revenda !== undefined ? Number(d.preco_revenda).toFixed(2) : '';
            $('custosRotuloFalhas').textContent = `🧯 Falhas (${String(d.parametros.margem_falhas_pct).replace('.', ',')}%):`;

            preencherMemoria(d);
            preencherMaquinaELimites(d);
            recalcular();
            App.modal.abrir('modalCustosProduto', '#custosProdPreco');
        } catch (e) {
            App.toast('Erro ao abrir custos do produto: ' + e.message, 'erro');
        }
    }

    // Refaz a conta com o que está nos campos. Parte que não tem campo (máquina, componentes) vem da API.
    function recalcular() {
        const d = dadosCustos;
        if (!d) return;
        const c = d.custos, p = d.parametros;
        let fil = parseFloat($('custosProdCustoFilamento').value);
        const peso = num('custosProdPeso');
        if ((isNaN(fil) || fil === 0) && peso > 0) {
            const cFil = d.calculo_custo_filamento;
            fil = cFil && Number(cFil.custo_filamento) > 0 ? Number(cFil.custo_filamento) : r2(peso * 0.09);
            $('custosProdCustoFilamento').value = fil.toFixed(2);
        } else if (isNaN(fil) || fil < 0) fil = 0;

        const temEmb = $('custosProdTemEmbalagem').value === '1';
        $('custosBoxValorEmbalagem').style.display = temEmb ? 'flex' : 'none';
        const embCampo = temEmb ? num('custosProdValorEmbalagem') : 0;
        const embGravada = Number(d.tem_embalagem) === 1 ? Number(d.valor_embalagem) || 0 : 0;
        const vh = Number(p.valor_hora_trabalho) || 0;
        const mao = Math.max(0, c.mao_de_obra - (Number(d.minutos_montagem) || 0) / 60 * vh + num('custosProdMinutos') / 60 * vh);
        const emb = Math.max(0, c.embalagem - embGravada + embCampo);
        const outros = Math.max(0, c.outros - (Number(d.valor_outros) || 0) + num('custosProdValorOutros'));
        const base = fil + c.maquina + mao + emb + outros;
        const falhas = base * (Number(p.margem_falhas_pct) || 0) / 100;
        const custo = r2(base + falhas);
        const margem = num('custosProdMargemLucro');
        const revPct = vazioOuNumero('custosProdRevendaPct') ?? Number(p.revenda_pct);
        sugeridos = {
            online: r2(custo * (1 + margem / 100) / (1 - p.taxa_mp_pct / 100)),
            feira: r2((custo + (Number(p.rateio_feira_padrao) || 0)) * (1 + margem / 100) / (1 - p.taxa_maquininha_pct / 100)),
            revenda: arredondarRevenda(custo * (1 + revPct / 100), p.arredondar_revenda),
        };

        $('custosResumoFilamento').textContent = App.moeda(fil);
        $('custosResumoMaquina').textContent = App.moeda(c.maquina);
        $('custosResumoMaoObra').textContent = App.moeda(mao);
        $('custosResumoEmbalagem').textContent = App.moeda(emb);
        $('custosResumoOutros').textContent = App.moeda(outros);
        $('custosResumoFalhas').textContent = App.moeda(falhas);
        $('custosResumoCustoTotal').textContent = App.moeda(custo);
        const online = num('custosProdPreco');
        $('custosResumoValorMargem').textContent = (online > 0 ? '+ ' + App.moeda(online * (1 - p.taxa_mp_pct / 100) - custo) : '—') + ' (online, já sem a taxa)';
        $('custosSugOnline').textContent = App.moeda(sugeridos.online);
        $('custosSugFeira').textContent = App.moeda(sugeridos.feira);
        $('custosSugRevenda').textContent = App.moeda(sugeridos.revenda);
    }

    function usarSugerido(qual) {
        if (qual === 'online') {
            // Como o antigo "Recalcular": traz o filamento pelo custo médio atual e aplica o preço sugerido
            const cFil = dadosCustos?.calculo_custo_filamento;
            if (cFil && Number(cFil.custo_filamento) > 0) $('custosProdCustoFilamento').value = Number(cFil.custo_filamento).toFixed(2);
            recalcular();
        }
        const campo = { online: 'custosProdPreco', feira: 'custosProdPrecoFeira', revenda: 'custosProdPrecoRevenda' }[qual];
        $(campo).value = sugeridos[qual] > 0 ? sugeridos[qual].toFixed(2) : '0.00';
        recalcular();
    }

    function limitesDosCampos() {
        const m = {};
        document.querySelectorAll('#custosSoCabe .cus-socabe-linha').forEach(l => {
            m[l.dataset.peca] = [...l.querySelectorAll('input:checked')].map(i => Number(i.value));
        });
        return m;
    }

    async function salvar() {
        const botao = $('btnSalvarCustosModal');
        if (!produtoId || botao.disabled) return;
        const preco = parseFloat($('custosProdPreco').value);
        if (isNaN(preco) || preco < 0) {
            App.toast('Informe um preço online válido.', 'erro');
            $('custosProdPreco').focus();
            return;
        }
        const temEmb = $('custosProdTemEmbalagem').value === '1';
        const payload = {
            custo_filamento: num('custosProdCustoFilamento'),
            tem_embalagem: temEmb ? 1 : 0,
            valor_embalagem: temEmb ? num('custosProdValorEmbalagem') : 0,
            valor_outros: num('custosProdValorOutros'),
            margem_lucro: num('custosProdMargemLucro'),
            preco,
            peso_gramas: num('custosProdPeso'),
            minutos_montagem: $('custosProdMinutos').value.trim() === '' ? 0 : $('custosProdMinutos').value.trim(),
            revenda_pct: vazioOuNumero('custosProdRevendaPct'),
            preco_feira: vazioOuNumero('custosProdPrecoFeira'),
            preco_revenda: vazioOuNumero('custosProdPrecoRevenda'),
            limites: limitesDosCampos(),
        };
        botao.disabled = true;
        try {
            await App.api(`api/produtos.php?id=${produtoId}&apenas_custos=1`, 'PUT', payload);
            App.toast('Custos e preços salvos.', 'sucesso');
            App.modal.fechar('modalCustosProduto');
            if (typeof window.CustosProduto.aoSalvar === 'function') window.CustosProduto.aoSalvar(produtoId, payload);
        } catch (e) {
            App.toast('Erro ao salvar: ' + e.message, 'erro');
        } finally {
            botao.disabled = false;
        }
    }

    function definirMargem(valor) {
        $('custosProdMargemLucro').value = valor;
        recalcular();
    }

    ['custosProdPeso', 'custosProdCustoFilamento', 'custosProdValorEmbalagem', 'custosProdValorOutros', 'custosProdMargemLucro',
        'custosProdMinutos', 'custosProdRevendaPct', 'custosProdPreco'].forEach(id => $(id)?.addEventListener('input', recalcular));
    $('custosProdTemEmbalagem')?.addEventListener('change', recalcular);
    $('modalCustosProduto')?.addEventListener('click', e => {
        const b = e.target.closest('[data-usar]');
        if (b) usarSugerido(b.dataset.usar);
    });
    $('btnSalvarCustosModal')?.addEventListener('click', salvar);

    window.abrirCustosProduto = abrir;
    window.definirMargemCustos = definirMargem;
})();
