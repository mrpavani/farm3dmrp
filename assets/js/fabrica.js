// Painel da Fábrica: aba Pedidos (cartões com itens) e aba Fabricar (visão por produto).
// Cadastro/edição de pedidos e ordens de estoque usam o modal compartilhado (FormPedido).
let itemAtualId = null;
let restanteAtual = 0;
let abaAtual = 'pedidos';
let pedidosCarregados = [];
const $ = id => document.getElementById(id);
const { esc, fmtInt } = App;

const STATUS = { aguardando_cliente: 'Aguardando cliente', aberto: 'Aberto', em_producao: 'Em produção', pronto: 'Pronto', entregue: 'Entregue', cancelado: 'Cancelado' };
const STATUS_ESTOQUE = { ...STATUS, aberto: 'Aberta', pronto: 'Pronta', entregue: 'Concluída', cancelado: 'Cancelada' };

const ehEstoque = p => p.tipo === 'estoque';
const rotuloStatus = p => (ehEstoque(p) ? STATUS_ESTOQUE : STATUS)[p.status] || p.status;
const destino = p => ehEstoque(p) ? '<span class="destino-estoque">Estoque</span>' : esc(p.cliente_nome || '—');

// ============================================================
// Abas
// ============================================================
function mostrarAba(aba) {
    if (aba === 'pecas') abaAtual = 'pecas';
    else if (aba === 'fabricar') abaAtual = 'fabricar';
    else if (aba === 'pedidos') abaAtual = 'pedidos';
    else abaAtual = 'imprimir';

    document.querySelectorAll('.aba').forEach(b => b.setAttribute('aria-selected', String(b.dataset.aba === abaAtual)));
    if ($('abaImprimir')) $('abaImprimir').hidden = abaAtual !== 'imprimir';
    if ($('abaPedidos')) $('abaPedidos').hidden = abaAtual !== 'pedidos';
    if ($('abaFabricar')) $('abaFabricar').hidden = abaAtual !== 'fabricar';
    if ($('abaPecas')) $('abaPecas').hidden = abaAtual !== 'pecas';
    history.replaceState(null, '', '#' + abaAtual);
    recarregar();
}

function recarregar() {
    atualizarContador();
    if (abaAtual === 'imprimir') return carregarFilaImpressao();
    if (abaAtual === 'pecas') return carregarPecasFabrica();
    return abaAtual === 'fabricar' ? carregarFabricar() : carregarPedidos();
}


// ============================================================
// Aba PEDIDOS
// ============================================================
async function carregarPedidos() {
    const params = new URLSearchParams();
    const filtros = { data_de: 'dataDe', data_ate: 'dataAte', status: 'statusFiltro', tipo: 'tipoFiltro' };
    Object.entries(filtros).forEach(([k, id]) => { if ($(id).value) params.set(k, $(id).value); });
    try {
        pedidosCarregados = await App.api('api/pedidos.php?' + params.toString());
    } catch (e) {
        App.toast(e.message, 'erro');
        pedidosCarregados = [];
    }
    renderizarPedidos(pedidosCarregados);
}

function acoesPedido(p) {
    const estoque = ehEstoque(p);
    const finalizado = p.status === 'entregue' || p.status === 'cancelado';
    const temProducao = p.itens.some(i => Number(i.quantidade_produzida) > 0);
    const b = [];
    if (p.status === 'pronto') {
        b.push(App.botaoIcone(estoque ? 'concluir' : 'entregar', estoque ? 'Concluir (enviar ao estoque)' : 'Marcar como entregue', `mudarStatus(${p.id}, 'entregar')`, 'sucesso'));
    }
    if (finalizado) {
        b.push(App.botaoIcone('reabrir', 'Reabrir', `mudarStatus(${p.id}, 'reabrir')`));
    } else {
        const temEstoqueParaAlocar = !estoque && p.status !== 'aguardando_cliente' && p.origem !== 'encomenda' && p.itens.some(i => {
            const falta = Number(i.quantidade) - Number(i.quantidade_produzida || 0);
            const est = Number(i.produto_estoque || 0);
            return falta > 0 && est > 0;
        });
        if (temEstoqueParaAlocar) {
            b.push(App.botaoIcone('estoque', 'Vincular produtos disponíveis no estoque a este pedido', `alocarEstoquePedidoRapidoFabrica(${p.id})`, 'primario'));
        }
        b.push(App.botaoIcone('editar', 'Editar', `editarPedido(${p.id})`, 'primario'));
        b.push(App.botaoIcone('cancelar', 'Cancelar', `mudarStatus(${p.id}, 'cancelar')`, 'alerta'));
    }
    if (!temProducao) b.push(App.botaoIcone('excluir', 'Excluir', `excluirPedido(${p.id})`, 'perigo'));
    return `<div class="acoes-icones">${b.join('')}</div>`;
}

function botaoProducao(item, restante, pedidoId, itemId, ehOrdemEstoque = false) {
    const pronto = ehOrdemEstoque ? 0 : (Number(item.produto_estoque) || 0);
    const montavel = (item.produto_montavel === null || item.produto_montavel === undefined)
        ? 'null' : Number(item.produto_montavel);
    let btns = `<button class="pequeno suave" onclick="abrirModalProducao(${itemId}, ${esc(JSON.stringify(item.produto_nome))}, ${restante}, ${pedidoId}, ${pronto}, ${montavel})">Registrar produção</button>`;
    if (pronto > 0 && restante > 0) {
        const maxV = Math.min(restante, pronto);
        btns = `<button class="pequeno sucesso" style="margin-right:6px;" onclick="alocarEstoqueItemFabrica(${pedidoId}, ${itemId}, ${restante}, ${pronto}, ${esc(JSON.stringify(item.produto_nome))})" title="Vincular ${maxV} un. disponíveis no estoque a este pedido">📦 Vincular (${maxV})</button>` + btns;
    }
    return btns;
}

async function alocarEstoqueItemFabrica(pedidoId, itemId, restante, disponivel, produtoNome) {
    await App.alocarEstoqueItem(pedidoId, itemId, restante, disponivel, produtoNome, recarregar);
}
window.alocarEstoqueItemFabrica = alocarEstoqueItemFabrica;

async function alocarEstoquePedidoRapidoFabrica(pedidoId) {
    await App.alocarEstoquePedidoRapido(pedidoId, recarregar);
}
window.alocarEstoquePedidoRapidoFabrica = alocarEstoquePedidoRapidoFabrica;

// Devolver ao livre (aba Pedidos): a janela é a mesma da tela de Pedidos
async function devolverAoLivreFabrica(pedidoId, itemId) {
    const p = pedidosCarregados.find(x => Number(x.id) === Number(pedidoId));
    const it = p && p.itens.find(i => Number(i.id) === Number(itemId));
    if (it) await App.devolverAoLivre(pedidoId, it, recarregar);
}
window.devolverAoLivreFabrica = devolverAoLivreFabrica;

// Diz, por item de pedido, de onde as unidades que faltam podem sair:
// do estoque de produto pronto, de uma montagem, ou de nenhum dos dois.
function disponibilidadeItem(i) {
    const restante = Number(i.quantidade) - Number(i.quantidade_produzida);
    const pronto = Number(i.produto_estoque) || 0;
    // NULL = produto sem ficha técnica (impresso direto, sem montagem).
    const montavel = i.produto_montavel === null || i.produto_montavel === undefined
        ? null : Number(i.produto_montavel);

    const doEstoque = Math.min(pronto, restante);
    const faltaApos = restante - doEstoque;
    const podeMontar = montavel === null ? 0 : Math.min(montavel, faltaApos);

    return { restante, pronto, montavel, doEstoque, faltaApos, podeMontar,
             cobreTudo: doEstoque + podeMontar >= restante && restante > 0 };
}

function etiquetaDisponibilidade(i) {
    const d = disponibilidadeItem(i);
    if (d.restante <= 0) return '';
    const clickAttr = i.produto_id ? `onclick="abrirModalSituacaoProduto(${i.produto_id})" style="cursor:pointer;"` : '';
    if (d.doEstoque >= d.restante) {
        return `<span class="tag-disp pronto" ${clickAttr} title="Há ${d.pronto} un. montadas no estoque · Clique para ver situação e peças">✓ ${fmtInt.format(d.doEstoque)} em estoque 🔍</span>`;
    }
    if (d.cobreTudo) {
        return `<span class="tag-disp montar" ${clickAttr} title="Peças suficientes para montar o que falta · Clique para ver situação e peças">⚒ dá para montar 🔍</span>`;
    }
    if (d.doEstoque > 0 || d.podeMontar > 0) {
        return `<span class="tag-disp parcial" ${clickAttr} title="Clique para ver a situação e quais peças faltam">${fmtInt.format(d.doEstoque + d.podeMontar)} de ${fmtInt.format(d.restante)} disp. 🔍</span>`;
    }
    return `<span class="tag-disp falta" ${clickAttr} title="Clique para ver a situação e quais peças faltam">sem peças 🔍</span>`;
}

function renderizarPedidos(pedidos) {
    const container = $('listaPedidos');
    if (!pedidos.length) {
        container.innerHTML = App.estadoVazio('📭', 'Nenhum pedido encontrado', 'Ajuste os filtros ou crie um novo pedido.');
        return;
    }

    container.innerHTML = pedidos.map(p => {
        const total = p.itens.reduce((s, i) => s + Number(i.quantidade), 0);
        const feito = p.itens.reduce((s, i) => s + Number(i.quantidade_produzida), 0);
        const pct = total ? Math.round((feito / total) * 100) : 0;
        const finalizado = p.status === 'entregue' || p.status === 'cancelado';
        const pendente = p.status === 'aberto' || p.status === 'em_producao';
        const estoque = ehEstoque(p);

        const linhas = p.itens.map(i => {
            const restante = i.quantidade - i.quantidade_produzida;
            let acao = '';
            if (restante <= 0) acao = '<span class="concluido">✓ Concluído</span>';
            else if (p.status === 'aguardando_cliente') acao = '<span class="concluido" style="color:var(--warning)">Aguardando o cliente: aprove em Pedidos</span>';
            else if (!finalizado) acao = botaoProducao(i, restante, p.id, i.id, estoque);
            if (!finalizado && Number(i.reservado) > 0) {
                acao += ` <button class="pequeno suave" onclick="devolverAoLivreFabrica(${p.id}, ${i.id})" title="Tirar da reserva: volta ao estoque livre ou passa para outro pedido">↩ Devolver ao livre (${Number(i.reservado)})</button>`;
            }
            return `
                <tr>
                    <td><strong>${esc(i.produto_nome)}</strong>${estoque || finalizado ? '' : etiquetaDisponibilidade(i)}</td>
                    <td class="num">${i.quantidade}</td>
                    <td class="num">${i.quantidade_produzida}</td>
                    <td class="num">${restante}</td>
                    <td>${i.produzido_por ? esc(i.produzido_por) : '<span class="vazio">—</span>'}</td>
                    <td style="text-align:right">${acao}</td>
                </tr>`;
        }).join('');

        const local = !estoque && p.cliente_cidade
            ? `<span>${esc(p.cliente_cidade)}${p.cliente_estado ? '/' + esc(p.cliente_estado) : ''}</span>` : '';

        return `
        <article class="pedido-bloco${estoque ? ' tipo-estoque' : ''}">
            <div class="pedido-cabecalho">
                <div>
                    <div class="pedido-titulo">
                        <span class="pedido-id">#${p.id}</span>
                        <strong>${estoque ? 'Produção para estoque' : esc(p.cliente_nome)}</strong>
                        ${estoque ? '<span class="badge estoque">Estoque</span>' : ''}
                    </div>
                    <div class="pedido-meta">
                        ${local}
                        <span>Criado em <b>${App.data(p.data_pedido)}</b></span>
                        <span>${estoque ? 'Concluir até' : 'Entrega'} <b>${App.data(p.data_entrega_prometida)}</b>${pendente ? App.etiquetaPrazo(p.data_entrega_prometida) : ''}</span>
                        <span>por <b>${p.usuario_nome ? esc(p.usuario_nome) : '—'}</b></span>
                        ${(p.tempo_futuro_formatado || (p.peso_futuro_gramas > 0)) && pendente ? `
                            <span title="Estimativa futura de tempo e filamento para produzir o que falta">⏱️ Restam <b>${p.tempo_futuro_formatado || '00:00:00'}</b> · ⚖️ <b>${(App.num ? App.num(p.peso_futuro_gramas || 0, 1) : Number(p.peso_futuro_gramas || 0).toFixed(1))}g</b></span>
                        ` : ''}
                    </div>
                </div>
                <div class="pedido-status">
                    <div class="progresso-box" title="${feito} de ${total} unidades">
                        <div class="progresso"><div style="width:${pct}%"></div></div>${pct}%
                    </div>
                    <span class="badge ${esc(p.status)}">${esc(rotuloStatus(p))}</span>
                    ${acoesPedido(p)}
                </div>
            </div>
            <div class="pedido-corpo">
                <div class="tabela-rolagem">
                    <table>
                        <thead>
                            <tr><th>Produto</th><th class="num">Qtd.</th><th class="num">Produzido</th><th class="num">Falta</th><th>Produzido por</th><th></th></tr>
                        </thead>
                        <tbody>${linhas}</tbody>
                    </table>
                </div>
                ${p.observacoes ? `<p class="pedido-obs">${esc(p.observacoes)}</p>` : ''}
            </div>
        </article>`;
    }).join('');
}

// ============================================================
// Aba FABRICAR (visão por produto)
// ============================================================
async function carregarProdutosFiltro() {
    try {
        const produtos = await App.api('api/produtos.php?todos=1');
        const sel = $('fabProduto');
        produtos.forEach(p => {
            const opt = document.createElement('option');
            opt.value = p.id;
            opt.textContent = p.nome + (Number(p.ativo) ? '' : ' (inativo)');
            sel.appendChild(opt);
        });
    } catch (e) { /* filtro opcional */ }
}

async function carregarFabricar() {
    const params = new URLSearchParams();
    if ($('fabEntregaAte').value) params.set('entrega_ate', $('fabEntregaAte').value);
    if ($('fabProduto').value) params.set('produto_id', $('fabProduto').value);
    try {
        renderizarFabricar(await App.api('api/fabricar.php?' + params.toString()));
    } catch (e) {
        App.toast(e.message, 'erro');
    }
}

// Contadores das abas e Hero KPIs da Linha de Produção
let dadosFabricarCarregados = null;

async function atualizarHeroKpis() {
    try {
        const [dFab, dPecas, pedidosAbertos] = await Promise.all([
            App.api('api/fabricar.php'),
            App.api('api/fabrica_pecas.php'),
            App.api('api/pedidos.php?status=aberto,em_producao')
        ]);

        const prods = dPecas.produtos || [];
        const totalMontavel = prods.reduce((s, p) => s + (p.montavel && p.montavel !== Infinity ? p.montavel : 0), 0);
        const prodsMontaveis = prods.filter(p => p.montavel > 0).length;
        const totalAImprimir = dPecas.resumo ? dPecas.resumo.total_a_imprimir : 0;
        const totalFilaItens = dPecas.fila_impressao ? dPecas.fila_impressao.reduce((s, x) => s + (Number(x.quantidade_a_imprimir) || 0), 0) : totalAImprimir;
        const totalPedidos = Array.isArray(pedidosAbertos) ? pedidosAbertos.length : 0;
        const todosItens = (dFab.produtos || []).flatMap(g => g.itens || []);
        const atrasadas = todosItens.filter(i => App.diasAte(i.data_entrega_prometida) < 0)
            .reduce((s, i) => s + Number(i.restante), 0);
        const unidadesFabricar = dFab.resumo ? dFab.resumo.unidades : 0;

        const hero = $('fabricaHeroKpis');
        if (hero) {
            hero.innerHTML = `
                <div class="kpi kpi-hero ${totalFilaItens > 0 ? 'kpi-producao' : ''} card-kpi-clicavel" onclick="mostrarAba('imprimir');" role="button" tabindex="0" title="Clique para ver a fila prática de impressão 3D">
                    <div class="kpi-topo">
                        <span class="rotulo">O Que Imprimir</span>
                        <span class="kpi-icone">🖨️</span>
                    </div>
                    <div class="valor">${fmtInt.format(totalFilaItens)}</div>
                    <div class="sub">impressões pendentes na fila 3D</div>
                </div>
                <div class="kpi kpi-hero kpi-montavel card-kpi-clicavel" onclick="mostrarAba('pecas'); filtrarBancada('montavel');" role="button" tabindex="0" title="Clique para ver produtos que já podem ser montados">
                    <div class="kpi-topo">
                        <span class="rotulo">Montável Agora</span>
                        <span class="kpi-icone">🚀</span>
                    </div>
                    <div class="valor">${fmtInt.format(totalMontavel)}</div>
                    <div class="sub">unidades prontas · em ${fmtInt.format(prodsMontaveis)} produto(s)</div>
                </div>
                <div class="kpi kpi-hero card-kpi-clicavel" onclick="mostrarAba('pedidos');" role="button" tabindex="0" title="Clique para ver a lista de pedidos">
                    <div class="kpi-topo">
                        <span class="rotulo">Ordens na Fábrica</span>
                        <span class="kpi-icone">📋</span>
                    </div>
                    <div class="valor">${fmtInt.format(totalPedidos)}</div>
                    <div class="sub">${fmtInt.format(unidadesFabricar)} produtos a produzir</div>
                </div>
                <div class="kpi kpi-hero ${atrasadas > 0 ? 'kpi-alerta' : ''} card-kpi-clicavel" onclick="mostrarAba('fabricar');" role="button" tabindex="0" title="Clique para priorizar produtos na visão por entrega">
                    <div class="kpi-topo">
                        <span class="rotulo">Atrasadas / Urgentes</span>
                        <span class="kpi-icone">🚨</span>
                    </div>
                    <div class="valor">${fmtInt.format(atrasadas)}</div>
                    <div class="sub">${atrasadas > 0 ? 'prioridade urgente na produção' : 'nenhum pedido atrasado'}</div>
                </div>
            `;
        }

        if ($('contadorImprimir')) {
            $('contadorImprimir').textContent = fmtInt.format(totalFilaItens);
            $('contadorImprimir').hidden = !totalFilaItens;
        }
        if ($('contadorPedidos')) {
            $('contadorPedidos').textContent = fmtInt.format(totalPedidos);
            $('contadorPedidos').hidden = !totalPedidos;
        }
        if ($('contadorFabricar')) {
            $('contadorFabricar').textContent = fmtInt.format(unidadesFabricar);
            $('contadorFabricar').hidden = !unidadesFabricar;
        }
        if ($('contadorPecas')) {
            $('contadorPecas').textContent = fmtInt.format(totalAImprimir);
            $('contadorPecas').hidden = !totalAImprimir;
        }
    } catch (e) {
        console.warn('Erro ao atualizar hero KPIs:', e);
    }
}

async function atualizarContador() {
    await atualizarHeroKpis();
}

function renderizarFabricar(d) {
    dadosFabricarCarregados = d;
    aplicarFiltroFabricar();
}

function aplicarFiltroFabricar() {
    if (!dadosFabricarCarregados) return;
    const d = dadosFabricarCarregados;
    const busca = App.normalizar(($('fabProdutoBusca')?.value || '').trim());

    const todos = d.produtos.flatMap(g => g.itens);
    const soma = lista => lista.reduce((s, i) => s + Number(i.restante), 0);
    const atrasadas = soma(todos.filter(i => App.diasAte(i.data_entrega_prometida) < 0));
    const prox7 = soma(todos.filter(i => { const n = App.diasAte(i.data_entrega_prometida); return n >= 0 && n <= 7; }));

    const kpis = [
        ['Total a Fabricar', d.resumo.unidades, ''],
        ['Para Clientes', d.resumo.unidades - d.resumo.unidades_estoque, ''],
        ['Para Estoque', d.resumo.unidades_estoque, 'kpi-estoque'],
        ['Atrasadas', atrasadas, atrasadas ? 'kpi-alerta' : ''],
        ['Vencem em 7 dias', prox7, ''],
    ];
    $('fabResumo').innerHTML = kpis.map(([rot, val, cls]) =>
        `<div class="kpi ${cls}"><div class="rotulo">${rot}</div><div class="valor">${fmtInt.format(val)}</div></div>`).join('');

    const produtosFiltrados = d.produtos.filter(g => !busca || App.normalizar(g.produto_nome).includes(busca));

    if (!produtosFiltrados.length) {
        $('listaFabricar').innerHTML = App.estadoVazio('🎉', 'Nenhum produto pendente encontrado', busca ? 'Tente outro termo na busca.' : 'Não há pedidos aguardando produção para esse filtro.');
        return;
    }

    $('listaFabricar').innerHTML = produtosFiltrados.map(g => {
        const chips = g.por_data.map(x => {
            const n = App.diasAte(x.data);
            const cls = n < 0 ? 'atrasado' : (n <= 1 ? 'urgente' : (n <= 3 ? 'proximo' : ''));
            return `<span class="chip-data ${cls}"><strong>${App.data(x.data)}</strong> · ${fmtInt.format(x.quantidade)} un.</span>`;
        }).join('');

        const linhas = g.itens.map(i => `
            <tr>
                <td style="white-space:nowrap">${App.data(i.data_entrega_prometida)} ${App.etiquetaPrazo(i.data_entrega_prometida)}</td>
                <td><span class="pedido-id">#${i.pedido_id}</span></td>
                <td>${destino(i)}</td>
                <td class="num">${i.quantidade}</td>
                <td class="num">${i.quantidade_produzida}</td>
                <td class="num"><strong>${i.restante}</strong></td>
                <td>${esc(i.usuario_nome || '—')}</td>
                <td style="text-align:right">${botaoProducao(i, Number(i.restante), i.pedido_id, i.item_id)}</td>
            </tr>`).join('');

        const qtdEstoque = Number(g.restante_estoque);
        return `
        <article class="pedido-bloco">
            <div class="pedido-cabecalho">
                <div>
                    <div class="fabricar-produto">${esc(g.produto_nome)}</div>
                    <div class="pedido-meta">
                        <span><b>${g.qtd_pedidos}</b> ${g.qtd_pedidos === 1 ? 'ordem' : 'ordens'}</span>
                        ${qtdEstoque ? `<span><b class="destino-estoque">${fmtInt.format(qtdEstoque)}</b> para estoque</span>` : ''}
                        <span>próxima entrega <b>${App.data(g.proxima_entrega)}</b>${App.etiquetaPrazo(g.proxima_entrega)}</span>
                    </div>
                </div>
                <div class="fabricar-total">
                    <span class="numero">${fmtInt.format(g.total_restante)}</span>
                    <span class="rotulo">unidades a fabricar</span>
                </div>
            </div>
            <div class="pedido-corpo">
                <div class="chips-datas" aria-label="Quantidade por data de entrega">${chips}</div>
                <div class="tabela-rolagem">
                    <table>
                        <thead>
                            <tr><th>Entrega</th><th>Ordem</th><th>Destino</th><th class="num">Qtd.</th><th class="num">Produzido</th><th class="num">Falta</th><th>Criado por</th><th></th></tr>
                        </thead>
                        <tbody>${linhas}</tbody>
                    </table>
                </div>
            </div>
        </article>`;
    }).join('');
}

// ============================================================
// Registrar produção
// ============================================================
function abrirModalProducao(pedidoItemId, produtoNome, restante, pedidoId, pronto = 0, montavel = null) {
    itemAtualId = pedidoItemId;
    restanteAtual = restante;
    $('modalItemInfo').textContent = `${produtoNome} · ordem #${pedidoId} · faltam ${restante} unidade(s)`;
    $('modalData').value = App.hoje();
    $('modalQuantidade').value = restante;
    $('modalQuantidade').max = restante;
    $('modalObs').value = '';

    // Mostra de onde as unidades vão sair e, se precisar montar, deixa o
    // atalho "montar e aplicar" pronto para o operador confirmar.
    const temFicha = montavel !== null;
    const doEstoque = Math.min(pronto, restante);
    const faltaApos = restante - doEstoque;
    const podeMontar = temFicha ? Math.min(montavel, faltaApos) : 0;

    const partes = [`<b>${fmtInt.format(pronto)}</b> pronto(s) em estoque`];
    if (temFicha) partes.push(`<b>${fmtInt.format(montavel)}</b> montável(is) com as peças`);
    $('modalDisponibilidade').innerHTML = partes.join(' · ');

    const linhaMontar = $('modalLinhaMontar');
    const check = $('modalMontarSeFaltar');
    const precisaMontar = faltaApos > 0 && podeMontar > 0;
    linhaMontar.hidden = !precisaMontar;
    check.checked = precisaMontar;
    if (precisaMontar) {
        $('modalMontarTexto').innerHTML =
            `Montar <b>${fmtInt.format(podeMontar)}</b> un. agora (baixa as peças do estoque) — o estoque pronto cobre só ${fmtInt.format(doEstoque)}.`;
    }

    App.modal.abrir('modalProducao', '#modalQuantidade');
    setTimeout(() => $('modalQuantidade').select(), 60);
}

async function confirmarProducao() {
    const quantidade = parseInt($('modalQuantidade').value, 10);
    if (!quantidade || quantidade <= 0) return App.toast('Informe uma quantidade válida.', 'erro');
    if (quantidade > restanteAtual) return App.toast(`A quantidade não pode passar do que falta (${restanteAtual}).`, 'erro');

    const btn = $('btnConfirmarProducao');
    btn.disabled = true;
    try {
        const r = await App.api('api/producoes.php', 'POST', {
            pedido_item_id: itemAtualId,
            data_producao: $('modalData').value,
            quantidade,
            observacoes: $('modalObs').value,
            montar_se_faltar: $('modalMontarSeFaltar').checked,
        });
        const pronto = r.status_pedido === 'pronto' ? ' A ordem ficou PRONTA.' : '';
        const montou = r.montadas_agora > 0 ? ` ${fmtInt.format(r.montadas_agora)} un. montada(s).` : '';
        const fil = r.mensagem_filamento ? ` ${r.mensagem_filamento}` : '';
        App.toast(`Produção registrada por ${window.USUARIO.nome}.${montou}${pronto}${fil}`, r.filamento_aviso ? 'aviso' : undefined);
        App.modal.fechar('modalProducao');
        recarregar();
    } catch (e) {
        App.toast(e.message, 'erro');
    } finally {
        btn.disabled = false;
    }
}

// ============================================================
// Pedidos: editar, status e exclusão
// ============================================================
const editarPedido = id => FormPedido.abrir({ id, aoSalvar: recarregar });

function nomeRegistro(id) {
    const p = pedidosCarregados.find(x => x.id === id);
    const estoque = !!p && ehEstoque(p);
    return { estoque, nome: estoque ? `a ordem de estoque #${id}` : `o pedido #${id}` };
}

async function mudarStatus(id, acao) {
    const { estoque, nome } = nomeRegistro(id);
    const t = {
        entregar: estoque
            ? ['Concluir ordem', `Concluir ${nome}? As peças são consideradas enviadas ao estoque.`, 'Concluir', false]
            : ['Marcar como entregue', `Confirmar a entrega do pedido #${id}?`, 'Confirmar entrega', false],
        cancelar: ['Cancelar', `Cancelar ${nome}? A produção já registrada continua nos relatórios.`, estoque ? 'Cancelar ordem' : 'Cancelar pedido', true],
        reabrir: ['Reabrir', `Reabrir ${nome}? O status volta a refletir a produção.`, 'Reabrir', false],
    }[acao];
    if (!await App.confirmar(t[1], { titulo: t[0], botao: t[2], perigo: t[3] })) return;
    try {
        const r = await App.api(`api/pedidos.php?id=${id}`, 'PATCH', { acao });
        App.toast(`${estoque ? 'Ordem' : 'Pedido'} #${id}: ${(estoque ? STATUS_ESTOQUE : STATUS)[r.status]}.`);
        recarregar();
    } catch (e) {
        App.toast(e.message, 'erro');
    }
}

async function excluirPedido(id) {
    const { estoque, nome } = nomeRegistro(id);
    if (!await App.confirmar(`Excluir definitivamente ${nome}? Esta ação não pode ser desfeita.`, { titulo: 'Excluir', botao: 'Excluir', perigo: true })) return;
    try {
        await App.api(`api/pedidos.php?id=${id}`, 'DELETE');
        App.toast(`${estoque ? 'Ordem' : 'Pedido'} #${id} excluído.`);
        recarregar();
    } catch (e) {
        App.toast(e.message, 'erro');
    }
}

// ============================================================
// Aba PEÇAS PARA IMPRIMIR / BANCADA (visão com fotos, estoque e fila)
//
// Uma peça pode ter mais de uma cor cadastrada (ex.: Chave de Fenda em
// Cinza e em Laranja), cada cor com seu próprio saldo — qualquer uma
// serve para montar. Uma peça cuja cor não importa (ex.: Suporte) tem
// uma única linha "Qualquer cor".
// ============================================================
let dadosPecasCarregados = null;
let corProduzirAtualId = null;
let corUploadFotoAtualId = null;
let pecaNovaCorAtualId = null;

function corHex(cor) {
    const c = String(cor || '').toLowerCase().trim();
    const map = {
        'preto': '#1e293b', 'black': '#1e293b',
        'branco': '#f8fafc', 'white': '#f8fafc',
        'cinza': '#94a3b8', 'gray': '#94a3b8', 'grey': '#94a3b8',
        'vermelho': '#ef4444', 'red': '#ef4444',
        'azul': '#3b82f6', 'blue': '#3b82f6',
        'amarelo': '#eab308', 'yellow': '#eab308',
        'verde': '#22c55e', 'green': '#22c55e',
        'laranja': '#f97316', 'orange': '#f97316',
        'roxo': '#a855f7', 'purple': '#a855f7',
        'rosa': '#ec4899', 'pink': '#ec4899',
        'marrom': '#78350f', 'brown': '#78350f',
        'ouro': '#d97706', 'gold': '#d97706',
        'prata': '#cbd5e1', 'silver': '#cbd5e1',
        'cobre': '#b45309', 'copper': '#b45309'
    };
    return map[c] || '#64748b';
}

let produtosVisiveis = [];
let produtoAtualGerenciarPecasId = null;
let produtoAtualMontarId = null;

async function carregarPecasFabrica() {
    try {
        dadosPecasCarregados = await App.api('api/fabrica_pecas.php');
        renderizarPecasFabrica();
        if (produtoAtualGerenciarPecasId) {
            const p = (dadosPecasCarregados.produtos || []).find(x => x.id === produtoAtualGerenciarPecasId);
            if (p) {
                recalcularProduto(p);
                renderizarModalGerenciarPecas(p);
            }
        }
    } catch (e) {
        App.toast(e.message, 'erro');
    }
}

// Recalcula no cliente tudo o que depende do saldo das peças, para a tela
// responder na hora ao [+] sem precisar recarregar o servidor.
//   estoque  = saldo da própria peça física (produto_pecas.estoque)
//   rende    = quantos produtos esta peça sozinha permite montar
//   montavel = o menor rendimento entre as peças (o gargalo manda)
function recalcularProduto(p) {
    if (!p.pecas) p.pecas = [];
    if (p.is_simples) {
        p.montavel = 0;
        p.gargalos = [];
        p.demanda_liquida = Math.max(0, (Number(p.em_producao) || 0) - (Number(p.estoque) || 0));
        p.total_a_imprimir = p.demanda_liquida;
        return p;
    }
    let montavel = Infinity;
    p.pecas.forEach(peca => {
        const vars = variantesDaPeca(peca);
        if (vars.length && vars[0].variante_id) {
            peca.estoque = vars.reduce((s, v) => s + Math.max(0, Number(v.livre) || 0) + (Number(v.reservado) || 0), 0);
        } else if (vars.length) {
            peca.estoque = Math.max(0, Number(vars[0].livre) || 0);
        }
        peca.estoque = Math.max(0, Number(peca.estoque) || 0);
        peca.rende = Math.floor(peca.estoque / Math.max(1, peca.por_unidade));
        peca.necessario_pedidos = (Number(p.demanda_liquida) || 0) * peca.por_unidade;
        peca.a_imprimir = Math.max(0, peca.necessario_pedidos - peca.estoque);
        montavel = Math.min(montavel, peca.rende);
    });
    p.montavel = montavel === Infinity ? 0 : montavel;
    p.gargalos = p.pecas.filter(x => x.rende === p.montavel).map(x => x.nome);
    p.total_a_imprimir = p.pecas.reduce((s, x) => s + x.a_imprimir, 0);
    // Com cores no produto, quem manda é a receita de cada cor (calculada no servidor)
    if (p.cores_montagem && p.cores_montagem.length) {
        const melhor = p.cores_montagem.reduce((a, c) => (a === null || c.capacidade > a.capacidade) ? c : a, null);
        p.montavel = melhor.capacidade;
        p.gargalos = melhor.gargalos || [];
    }
    return p;
}

// Cores (variantes) de uma peça para a bancada. Peça ainda sem cor de estoque
// vira uma linha "Sem cor definida" que fala com a API pelo peca_id.
function variantesDaPeca(peca) {
    if (!Array.isArray(peca.variantes) || !peca.variantes.length) {
        peca.variantes = [{ variante_id: null, cor: null, livre: Math.max(0, Number(peca.estoque) || 0), reservado: 0, a_imprimir: peca.a_imprimir || 0 }];
    }
    peca.variantes.forEach(v => { v.chave = v.variante_id ? `v${v.variante_id}` : `p${peca.peca_id}`; });
    return peca.variantes;
}
function nomeCor(cor) { return cor ? cor : 'Sem cor definida'; }

function filtrarBancada(status) {
    $('pecaFiltroStatus').value = status;
    document.querySelectorAll('#pillsFiltrosFabrica .pill-filtro').forEach(btn => {
        btn.classList.toggle('ativo', btn.dataset.filtro === status);
    });
    renderizarPecasFabrica();
}

// ---------- Linha da Tabela de Linha de Produção / Bancada ----------
function linhaTabelaBancada(p) {
    const fotoProd = p.foto
        ? `<img src="${esc(p.foto)}" alt="${esc(p.nome)}" loading="lazy">`
        : `<div class="bancada-thumb-placeholder">Sem foto</div>`;

    const todosGargalos = p.gargalos && p.gargalos.length ? p.gargalos.map(esc).join(', ') : '';

    let tagStatus = '';
    if (p.is_simples) {
        if (p.demanda_liquida <= 0) {
            tagStatus = `<span class="badge-status-montagem pronto clicavel-situacao" onclick="abrirModalSituacaoProduto(${p.id})" title="Produto simples · Estoque pronto cobre toda a demanda · Clique para ver detalhes">✓ Pronto (Estoque)</span>`;
        } else {
            tagStatus = `<span class="badge-status-montagem gargalo clicavel-situacao" onclick="abrirModalSituacaoProduto(${p.id})" title="Produto simples · Faltam imprimir ${fmtInt.format(p.demanda_liquida)} un · Clique para ver detalhes">🖨️ Faltam ${fmtInt.format(p.demanda_liquida)} un</span>`;
        }
    } else if (p.demanda_liquida > 0 && p.montavel >= p.demanda_liquida) {
        tagStatus = `<span class="badge-status-montagem pronto clicavel-situacao" onclick="abrirModalSituacaoProduto(${p.id})" title="Peças suficientes para montar toda a demanda aberta (${fmtInt.format(p.demanda_liquida)} un) · Clique para ver detalhes e peças">✓ Montável (${fmtInt.format(p.montavel)}) 🔍</span>`;
    } else if (p.gargalos && p.gargalos.length) {
        const extra = p.gargalos.length > 1 ? `<small>+${p.gargalos.length - 1}</small>` : '';
        tagStatus = `<span class="badge-status-montagem gargalo clicavel-situacao" onclick="abrirModalSituacaoProduto(${p.id})" title="Peça(s) limitando a montagem: ${todosGargalos} · Clique para ver detalhes e peças">⚠️ Gargalo ${extra} 🔍</span>`;
    } else if (!p.pecas || !p.pecas.length) {
        tagStatus = `<span class="badge-status-montagem vazio clicavel-situacao" onclick="abrirModalSituacaoProduto(${p.id})" title="Sem ficha técnica cadastrada · Clique para ver detalhes">— 🔍</span>`;
    } else {
        tagStatus = `<span class="badge-status-montagem ok clicavel-situacao" onclick="abrirModalSituacaoProduto(${p.id})" title="Estoque de peças balanceado · Clique para ver detalhes">✓ OK 🔍</span>`;
    }

    const prazo = p.proxima_entrega
        ? `<span class="chip-prazo-produto"><span class="prazo-data">${App.data(p.proxima_entrega)}</span>${App.etiquetaPrazo(p.proxima_entrega)}</span>`
        : '<span class="vazio">Sem pedidos</span>';

    const pedidosQtd = p.qtd_pedidos
        ? `<span class="tag-pedidos-count">📋 ${p.qtd_pedidos} pedido${p.qtd_pedidos > 1 ? 's' : ''}</span>`
        : '';

    const filaDetalhe = (p.tempo_fila_segundos > 0)
        ? `<span class="tag-fila-detalhe" title="Fila de impressão pendente: ${p.tempo_fila_formatado} (${(App.num ? App.num(p.peso_fila_gramas || 0, 1) : Number(p.peso_fila_gramas || 0).toFixed(1))}g)">⏱️ ${p.tempo_fila_formatado}</span>`
        : '';

    const badgeMontavel = p.is_simples
        ? `<span class="badge-bancada-montavel zero" title="Produto simples não possui montagem de peças">—</span>`
        : (p.montavel > 0
            ? `<span class="badge-bancada-montavel pronto" title="${p.montavel} unidades que já podem ser montadas agora">🚀 ${fmtInt.format(p.montavel)}</span>`
            : `<span class="badge-bancada-montavel zero" title="Saldo insuficiente de peças">0</span>`);

    const aFabricar = `<span class="bancada-num-normal" title="${p.em_producao} unidades em pedidos pendentes">${fmtInt.format(p.em_producao)}</span>`;
    const estoque = `<span class="bancada-num-normal" title="${p.estoque} unidades montadas em estoque">${fmtInt.format(p.estoque)}</span>`;

    let botoesAcao = '';
    if (p.is_simples) {
        const varsSimples = variantesDoSimples(p);
        const acaoMaisUm = varsSimples.length > 1
            ? `abrirModalProduzirSimples(${p.id})`
            : `produzirSimplesRapido(${p.id}, 1, ${varsSimples[0].variante_id || 'null'})`;
        const btnMaisUm = `<button type="button" class="btn-icone sucesso" onclick="${acaoMaisUm}" title="${varsSimples.length > 1 ? 'Registrar impressão (escolha a cor)' : 'Registrar +1 impresso no estoque livre'}" aria-label="+1 Impresso"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg></button>`;
        const btnVerDet = `<button type="button" class="btn-icone primario" onclick="abrirModalSituacaoProduto(${p.id})" title="Ver situação e detalhes" aria-label="Situação"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg></button>`;
        botoesAcao = `${btnMaisUm}${btnVerDet}`;
    } else {
        const btnPecas = App.botaoIcone('pecas', 'Peças: atualizar fabricação e saldo', `abrirModalGerenciarPecas(${p.id})`, 'primario');
        const btnMontar = p.montavel > 0
            ? App.botaoIcone('montagem', 'Montar unidades acabadas', `abrirModalMontarProduto(${p.id})`, 'sucesso')
            : `<button type="button" class="btn-icone desativado" disabled data-tip="Sem peças suficientes para montagem" aria-label="Montar (indisponível)"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/></svg></button>`;
        botoesAcao = `${btnPecas}${btnMontar}`;
    }

    const subTexto = p.is_simples
        ? `Produto simples (1 impressão direta)${p.tempo_un_formatado ? ` · ⏱️ ${p.tempo_un_formatado}/un` : ''}${p.peso_un_gramas > 0 ? ` · ⚖️ ${(App.num ? App.num(p.peso_un_gramas, 1) : Number(p.peso_un_gramas).toFixed(1))}g` : ''}`
        : `${p.pecas.length} peças · ${fmtInt.format(p.total_pecas_por_unidade)} un por montagem${p.tempo_un_formatado ? ` · ⏱️ ${p.tempo_un_formatado}/un` : ''}${p.peso_un_gramas > 0 ? ` · ⚖️ ${(App.num ? App.num(p.peso_un_gramas, 1) : Number(p.peso_un_gramas).toFixed(1))}g` : ''}`;

    return `
        <tr class="linha-bancada-produto ${p.montavel > 0 ? 'produto-pode-montar' : ''}" data-produto-id="${p.id}">
            <td>
                <div class="bancada-produto-celula">
                    <div class="bancada-thumb clicavel" onclick="abrirUploadFotoProduto(${p.id})" title="Clique para adicionar ou trocar a foto deste produto" style="cursor:pointer;">${fotoProd}</div>
                    <div class="bancada-prod-info">
                        <span class="bancada-prod-nome">${esc(p.nome)}</span>
                        <span class="bancada-prod-sub">${subTexto}</span>
                    </div>
                </div>
            </td>
            <td>
                <div class="bancada-prazo-wrap">
                    ${prazo}
                    ${pedidosQtd || filaDetalhe ? `
                        <div class="bancada-detalhe-pedidos">
                            ${pedidosQtd}
                            ${pedidosQtd && filaDetalhe ? '<span class="ponto-sep">·</span>' : ''}
                            ${filaDetalhe}
                        </div>
                    ` : ''}
                </div>
            </td>
            <td style="text-align: center; cursor: pointer;" onclick="abrirModalSituacaoProduto(${p.id})" title="Clique para ver o detalhamento da situação">${tagStatus}</td>
            <td class="num">${badgeMontavel}</td>
            <td class="num">${aFabricar}</td>
            <td class="num">${estoque}</td>
            <td class="num">
                <div class="acoes-icones" style="justify-content: flex-end;">
                    ${botoesAcao}
                </div>
            </td>
        </tr>
    `;
}

// Redesenha só a linha do produto mexido, sem perder a posição do scroll.
function atualizarLinhaProduto(p) {
    const tr = document.querySelector(`tr.linha-bancada-produto[data-produto-id="${p.id}"]`);
    if (tr) {
        tr.outerHTML = linhaTabelaBancada(p);
    }
    if (produtoAtualGerenciarPecasId === p.id) {
        atualizarMetricasModalPecas(p);
    }
}
function atualizarCardProduto(p) {
    atualizarLinhaProduto(p);
}

// ---------- Modal: Gerenciar / Atualizar Peças Fabricadas ----------
function abrirModalGerenciarPecas(prodId) {
    produtoAtualGerenciarPecasId = prodId;
    const p = (dadosPecasCarregados.produtos || []).find(x => x.id === prodId);
    if (!p) return;
    recalcularProduto(p);
    renderizarModalGerenciarPecas(p);
    App.modal.abrir('modalGerenciarPecas');
}

function renderizarModalGerenciarPecas(p) {
    if (!p) return;

    const fotoProd = p.foto
        ? `<img src="${esc(p.foto)}" alt="${esc(p.nome)}">`
        : `<div class="bancada-thumb-placeholder">Sem foto</div>`;

    $('modalGerenciarPecasFoto').innerHTML = fotoProd;
    $('modalGerenciarPecasFoto').onclick = () => abrirUploadFotoProduto(p.id);
    $('modalGerenciarPecasFoto').title = 'Clique para adicionar ou trocar a foto deste produto';
    $('modalGerenciarPecasFoto').style.cursor = 'pointer';
    $('modalGerenciarPecasTitulo').textContent = `Peças: ${p.nome}`;
    $('modalGerenciarPecasSub').textContent = `${p.pecas.length} tipos de peça cadastrados · Total ${fmtInt.format(p.total_pecas_por_unidade)} un por montagem`;

    atualizarMetricasModalPecas(p);

    if (!p.pecas.length) {
        $('modalGerenciarPecasLista').innerHTML = `<p class="vazio" style="padding: 24px; text-align: center;">Este produto ainda não possui peças cadastradas na ficha técnica.</p>`;
        return;
    }

    $('modalGerenciarPecasLista').innerHTML = p.pecas.map(peca => {
        const situacao = peca.a_imprimir > 0
            ? `<span class="tag-peca-situacao alerta">Faltam ${fmtInt.format(peca.a_imprimir)} un</span>`
            : `<span class="tag-peca-situacao ok">✓ Estoque OK</span>`;

        const fotoPeca = peca.foto
            ? `<img src="${esc(peca.foto)}" alt="${esc(peca.nome)}" loading="lazy">`
            : `<span style="font-size: 15px;">🧩</span>`;

        const chipsCores = peca.cores && peca.cores.length
            ? peca.cores.map(cor => `
                <div class="chip-cor-peca" data-cor="${cor.cor_id}">
                    <span class="badge-cor-min" style="background:${corHex(cor.cor)};"></span>
                    <span class="nome-cor-chip">${esc(cor.cor || 'Padrão')}</span>
                    <span class="peso-cor-chip">${cor.peso_gramas > 0 ? (App.num ? App.num(cor.peso_gramas, 1) : Number(cor.peso_gramas).toFixed(1)) + 'g' : '—'}</span>
                    ${cor.tempo_formatado ? `<span class="tempo-cor-chip">⏱️ ${cor.tempo_formatado}</span>` : ''}
                    <button type="button" class="btn-excluir-cor-peca" onclick="removerCorDaPeca(${cor.cor_id}, ${peca.peca_id}, ${p.id})" title="Remover cor">×</button>
                </div>
            `).join('')
            : `<span style="color:var(--text-3);font-size:11.5px;font-style:italic;">Sem cores cadastradas. Clique em <b>+ Cor</b>.</span>`;

        return `
        <div class="modal-peca-card" data-peca="${peca.peca_id}">
            <div class="peca-card-topo">
                <div class="peca-card-info">
                    <div class="peca-card-foto" onclick="abrirUploadFotoPecaDirect(${peca.peca_id})" title="Trocar foto desta peça">${fotoPeca}</div>
                    <div class="peca-card-textos">
                        <div class="peca-card-nome-linha">
                            <strong>${esc(peca.nome)}</strong>
                            ${situacao}
                        </div>
                        <div class="peca-card-meta">
                            <span><b>${peca.por_unidade}</b> un/prod</span>
                            <span class="sep">·</span>
                            <span class="destaque-rende">rende <b>${fmtInt.format(peca.rende)}</b> prod</span>
                            ${peca.tempo_producao_formatado ? `<span class="sep">·</span><span>⏱️ ${peca.tempo_producao_formatado}</span>` : ''}
                            ${peca.peso_gramas > 0 ? `<span class="sep">·</span><span>⚖️ ${(App.num ? App.num(peca.peso_gramas, 1) : Number(peca.peso_gramas).toFixed(1))}g cada</span>` : ''}
                        </div>
                    </div>
                </div>
                <div class="peca-card-acoes">
                    <button type="button" class="btn-peca-acao" onclick="abrirModalNovaCor(${peca.peca_id}, ${p.id})" title="Adicionar cor/filamento">+ Cor</button>
                </div>
            </div>
            <div class="peca-variantes">
                ${variantesDaPeca(peca).map(v => linhaVariantePeca(peca, p, v)).join('')}
            </div>
            <div class="peca-card-cores-linha">
                <span class="rotulo-cores-inline">Cores:</span>
                <div class="modal-peca-cores-chips">
                    ${chipsCores}
                </div>
            </div>
        </div>`;
    }).join('');
}

// Linha de uma cor da peça: livre (o que o − / + mexe), reservado para pedidos e o que falta imprimir.
function linhaVariantePeca(peca, p, v) {
    const hex = v.cor_hex || (v.cor ? corHex(v.cor) : 'var(--surface-3)');
    const falta = Number(v.a_imprimir) || 0;
    return `
        <div class="linha-variante-peca" data-chave="${v.chave}">
            <span class="badge-cor-min" style="background:${hex};"></span>
            <span class="nome-variante">${esc(nomeCor(v.cor))}</span>
            <span class="saldos-variante">
                livre <b class="livre-num">${fmtInt.format(Math.max(0, Number(v.livre) || 0))}</b>
                ${Number(v.reservado) > 0 ? ` · reservado p/ pedidos <b>${fmtInt.format(v.reservado)}</b>` : ''}
                ${falta > 0 ? ` · <span class="falta">faltam ${fmtInt.format(falta)}</span>` : ''}
            </span>
            <div class="acoes-variante">
                <div class="stepper-peca-compacto">
                    <button type="button" class="btn-step" onclick="ajustarVariante('${v.chave}', -1)" title="Tirar 1 do livre" aria-label="Tirar 1 de ${esc(nomeCor(v.cor))}">−</button>
                    <input type="number" class="saldo-peca" min="0" value="${Math.max(0, Number(v.livre) || 0)}"
                           onchange="definirSaldoVariante('${v.chave}', this.value)"
                           title="Estoque livre desta cor" aria-label="Livre de ${esc(nomeCor(v.cor))}">
                    <button type="button" class="btn-step mais" onclick="ajustarVariante('${v.chave}', 1)" title="Imprimiu +1 (desconta o filamento)" aria-label="Mais 1 de ${esc(nomeCor(v.cor))}">+</button>
                </div>
                <button type="button" class="btn-peca-acao" onclick="abrirModalAjusteInventarioPeca(${peca.peca_id}, ${p.id}, '${v.chave}')" title="Contagem física desta cor">⚖️ Inventário</button>
                <button type="button" class="btn-peca-acao" onclick="abrirModalProduzirPeca(${peca.peca_id}, ${p.id}, '${v.chave}')" title="Registrar lote impresso desta cor">+ Lote</button>
            </div>
        </div>`;
}

function atualizarMetricasModalPecas(p) {
    const resumoEl = $('modalGerenciarPecasResumo');
    if (!resumoEl) return;

    const nomesGargalo = p.gargalos.slice(0, 2).map(esc).join(' e ')
        + (p.gargalos.length > 2 ? ` +${p.gargalos.length - 2}` : '');

    resumoEl.innerHTML = `
        <div class="modal-kpi-pill ${p.montavel > 0 ? 'pill-sucesso' : ''}" title="Unidades que podem ser montadas agora">
            <span class="kpi-pill-rotulo">🚀 Montável:</span>
            <span class="kpi-pill-valor">${fmtInt.format(p.montavel)}</span>
        </div>
        <div class="modal-kpi-pill" title="Demanda total em ordens abertas">
            <span class="kpi-pill-rotulo">📋 Pedidos:</span>
            <span class="kpi-pill-valor">${fmtInt.format(p.em_producao)}</span>
        </div>
        <div class="modal-kpi-pill" title="Unidades acabadas em estoque">
            <span class="kpi-pill-rotulo">📦 Estoque:</span>
            <span class="kpi-pill-valor">${fmtInt.format(p.estoque)}</span>
        </div>
        <div class="modal-kpi-pill ${p.gargalos.length ? 'pill-alerta' : 'pill-sucesso'}" title="${nomesGargalo || 'Equilibrado'}">
            <span class="kpi-pill-rotulo">⚠️ Gargalo:</span>
            <span class="kpi-pill-valor">${nomesGargalo || 'Equilibrado'}</span>
        </div>
    `;

    p.pecas.forEach(peca => {
        const cardPeca = document.querySelector(`.modal-peca-card[data-peca="${peca.peca_id}"]`);
        if (cardPeca) {
            const metaEl = cardPeca.querySelector('.peca-card-meta');
            if (metaEl) {
                metaEl.innerHTML = `<span><b>${peca.por_unidade}</b> un/prod</span><span class="sep">·</span><span class="destaque-rende">rende <b>${fmtInt.format(peca.rende)}</b> prod</span>${peca.tempo_producao_formatado ? `<span class="sep">·</span><span>⏱️ ${peca.tempo_producao_formatado}</span>` : ''}${peca.peso_gramas > 0 ? `<span class="sep">·</span><span>⚖️ ${(App.num ? App.num(peca.peso_gramas, 1) : Number(peca.peso_gramas).toFixed(1))}g cada</span>` : ''}`;
            }
            variantesDaPeca(peca).forEach(v => {
                const linha = cardPeca.querySelector(`.linha-variante-peca[data-chave="${v.chave}"]`);
                if (!linha) return;
                const livre = Math.max(0, Number(v.livre) || 0);
                const inp = linha.querySelector('.saldo-peca');
                if (inp && document.activeElement !== inp) inp.value = livre;
                const num = linha.querySelector('.livre-num');
                if (num) num.textContent = fmtInt.format(livre);
            });

            const badge = cardPeca.querySelector('.tag-peca-situacao');
            if (badge) {
                if (peca.a_imprimir > 0) {
                    badge.className = 'tag-peca-situacao alerta';
                    badge.textContent = `Faltam ${fmtInt.format(peca.a_imprimir)} un`;
                } else {
                    badge.className = 'tag-peca-situacao ok';
                    badge.textContent = '✓ Estoque OK';
                }
            }
        }
    });
}

// ---------- Modal: Montagem de Produto Acabado (por cor do produto) ----------
// A cor escolhida define a receita: só as peças daquela cor saem do livre.
function corMontagemSelecionada(p) {
    const cores = p.cores_montagem || [];
    if (!cores.length) return null;
    const id = parseInt($('modalMontarCor').value, 10);
    return cores.find(c => c.variante_id === id) || cores[0];
}

function abrirModalMontarProduto(prodId) {
    produtoAtualMontarId = prodId;
    const p = (dadosPecasCarregados.produtos || []).find(x => x.id === prodId);
    if (!p) return;
    recalcularProduto(p);
    if (p.montavel <= 0) {
        App.toast('Não há peças suficientes para montar este produto em nenhuma cor.', 'aviso');
        return;
    }

    $('modalMontarTitulo').textContent = `Montar: ${p.nome}`;
    $('modalMontarSub').textContent = 'As peças saem do estoque livre e o produto montado entra no estoque livre';

    const cores = p.cores_montagem || [];
    $('modalMontarCorWrap').hidden = !cores.length;
    if (cores.length) {
        const melhor = cores.reduce((a, c) => (a === null || c.capacidade > a.capacidade) ? c : a, null);
        $('modalMontarCor').innerHTML = cores.map(c =>
            `<option value="${c.variante_id}" ${c === melhor ? 'selected' : ''}>${esc(nomeCor(c.cor))} · dá para montar ${fmtInt.format(c.capacidade)}</option>`).join('');
    }
    preencherMontagemDaCor(p);
    App.modal.abrir('modalMontarProduto', '#modalMontarQtd');
}

function preencherMontagemDaCor(p) {
    const cor = corMontagemSelecionada(p);
    const montavel = cor ? cor.capacidade : p.montavel;
    const estoqueCor = cor ? Math.max(0, Number(cor.livre) || 0) : p.estoque;
    $('modalMontarGargalo').textContent = cor
        ? (cor.capacidade > 0
            ? (cor.tem_receita ? '' : 'Esta cor ainda não tem receita: usa qualquer cor das peças.')
            : `Falta peça: ${(cor.gargalos || []).join(', ') || '—'}`)
        : '';

    $('modalMontarResumo').innerHTML = `
        <div class="modal-resumo-card destaque-montavel">
            <span class="lbl">Montável agora</span>
            <span class="val">${fmtInt.format(montavel)}</span>
        </div>
        <div class="modal-resumo-card">
            <span class="lbl">Demanda aberta</span>
            <span class="val">${fmtInt.format(p.em_producao)}</span>
        </div>
        <div class="modal-resumo-card">
            <span class="lbl">${cor ? 'Livre desta cor' : 'Estoque atual'}</span>
            <span class="val">${fmtInt.format(estoqueCor)}</span>
        </div>
    `;

    const inputQtd = $('modalMontarQtd');
    inputQtd.max = montavel;
    const sugestao = p.demanda_liquida > 0 ? Math.min(montavel, p.demanda_liquida) : montavel;
    inputQtd.value = sugestao > 0 ? sugestao : (montavel > 0 ? 1 : 0);

    const atalhos = [];
    if (montavel >= 1) atalhos.push(1);
    if (montavel >= 5) atalhos.push(5);
    if (montavel >= 10) atalhos.push(10);
    atalhos.sort((a, b) => a - b);
    let html = atalhos.map(qtd => `
        <button type="button" class="secundario" style="padding: 2px 10px; font-size: 12px; min-height: 28px;" onclick="$('modalMontarQtd').value = ${qtd}">+${qtd}</button>
    `).join('');
    if (montavel > 0) {
        html += `<button type="button" class="secundario" style="padding: 2px 10px; font-size: 12px; min-height: 28px; font-weight: 700;" onclick="$('modalMontarQtd').value = ${montavel}">Máximo (${montavel})</button>`;
    }
    $('atalhosMontarQtd').innerHTML = html;
    $('btnConfirmarMontarModal').disabled = montavel <= 0;
}

async function confirmarMontarModal() {
    if (!produtoAtualMontarId) return;
    const p = (dadosPecasCarregados.produtos || []).find(x => x.id === produtoAtualMontarId);
    if (!p) return;
    const cor = corMontagemSelecionada(p);
    const montavel = cor ? cor.capacidade : p.montavel;

    const qtd = parseInt($('modalMontarQtd').value, 10) || 0;
    if (qtd <= 0) return App.toast('Informe quantas unidades montar.', 'erro');
    if (qtd > montavel) return App.toast(`Só é possível montar até ${montavel} unidades nesta cor agora.`, 'erro');

    const btn = $('btnConfirmarMontarModal');
    btn.disabled = true;
    try {
        const corpo = { produto_id: produtoAtualMontarId, quantidade: qtd };
        if (cor) corpo.produto_variante_id = cor.variante_id;
        const r = await App.api('api/fabrica_pecas.php?acao=montar', 'POST', corpo);
        App.toast(r.mensagem || `Montagem de ${qtd} un. concluída.`);
        App.modal.fechar('modalMontarProduto');
        await carregarPecasFabrica();
        atualizarContador();
    } catch (e) {
        App.toast(e.message, 'erro');
    } finally {
        btn.disabled = false;
    }
}

function atualizarResumoPecas() {
    const totalAImprimir = produtosVisiveis.reduce((s, p) => s + p.total_a_imprimir, 0);
    const totalEstoque = produtosVisiveis.reduce((s, p) => s + p.pecas.reduce((a, x) => a + x.estoque, 0), 0);
    const comFila = produtosVisiveis.reduce((s, p) => s + p.pecas.filter(x => x.a_imprimir > 0).length, 0);
    const totalMontavel = produtosVisiveis.reduce((s, p) => s + p.montavel, 0);
    const produtosMontaveis = produtosVisiveis.filter(p => p.montavel > 0).length;

    const pillMontavel = $('countPillMontavel');
    if (pillMontavel) pillMontavel.textContent = fmtInt.format(produtosMontaveis);
    const pillImprimir = $('countPillImprimir');
    if (pillImprimir) pillImprimir.textContent = fmtInt.format(comFila);

    $('pecasResumo').innerHTML = `
        <div class="kpi kpi-montavel card-kpi-clicavel" onclick="filtrarBancada('montavel')" role="button" tabindex="0" title="Clique para filtrar produtos montáveis">
            <div class="kpi-topo">
                <span class="rotulo">Montável Agora</span>
                <span class="kpi-icone">🚀</span>
            </div>
            <div class="valor">${fmtInt.format(totalMontavel)}</div>
            <div class="sub">em ${fmtInt.format(produtosMontaveis)} produto(s) prontos</div>
        </div>
        <div class="kpi ${totalAImprimir > 0 ? 'kpi-producao' : ''} card-kpi-clicavel" onclick="filtrarBancada('imprimir')" role="button" tabindex="0" title="Clique para filtrar produtos precisando de impressão">
            <div class="kpi-topo">
                <span class="rotulo">Total a Imprimir</span>
                <span class="kpi-icone">🖨️</span>
            </div>
            <div class="valor">${fmtInt.format(totalAImprimir)}</div>
            <div class="sub">peças pendentes na fila 3D</div>
        </div>
        <div class="kpi">
            <div class="kpi-topo">
                <span class="rotulo">Peças com Fila</span>
                <span class="kpi-icone">⚡</span>
            </div>
            <div class="valor">${fmtInt.format(comFila)}</div>
            <div class="sub">modelos aguardando produção</div>
        </div>
        <div class="kpi">
            <div class="kpi-topo">
                <span class="rotulo">Estoque de Peças</span>
                <span class="kpi-icone">📦</span>
            </div>
            <div class="valor">${fmtInt.format(totalEstoque)}</div>
            <div class="sub">peças soltas prontas na bancada</div>
        </div>
    `;
}

function renderizarPecasFabrica() {
    if (!dadosPecasCarregados) return;

    const termo = App.normalizar($('pecaBusca').value.trim());
    const statusFiltro = $('pecaFiltroStatus').value;

    produtosVisiveis = (dadosPecasCarregados.produtos || [])
        .map(recalcularProduto)
        .filter(p => {
            if (termo && !App.normalizar(p.nome).includes(termo)) return false;
            if (statusFiltro === 'imprimir' && p.total_a_imprimir <= 0) return false;
            if (statusFiltro === 'ok' && p.total_a_imprimir > 0) return false;
            if (statusFiltro === 'montavel' && p.montavel <= 0) return false;
            return true;
        });

    atualizarResumoPecas();

    const container = $('gridPecasFabrica');
    if (!container) return;

    if (!produtosVisiveis.length) {
        container.innerHTML = `<tr><td colspan="7">${App.estadoVazio('📦', 'Nenhum produto encontrado', 'Ajuste os termos de busca ou filtros rápidos.')}</td></tr>`;
        if ($('rodapePecas')) $('rodapePecas').innerHTML = '';
        return;
    }

    container.innerHTML = produtosVisiveis.map(linhaTabelaBancada).join('');
    if ($('rodapePecas')) {
        $('rodapePecas').innerHTML = `Mostrando <strong>${produtosVisiveis.length}</strong> produto(s) na bancada de montagem.`;
    }
}

// ---------- Ações de saldo por cor (variante). O saldo vive na cor da peça; o livro registra tudo ----------
function variantePorChave(chave) {
    for (const p of (dadosPecasCarregados?.produtos || [])) {
        for (const peca of (p.pecas || [])) {
            const v = variantesDaPeca(peca).find(x => x.chave === chave);
            if (v) return { produto: p, peca, variante: v };
        }
    }
    return null;
}
// Como a API identifica a cor: variante_id; peça sem cor de estoque, pelo peca_id.
function corpoDaVariante(info) {
    return info.variante.variante_id ? { variante_id: info.variante.variante_id } : { peca_id: info.peca.peca_id };
}

// Contadores das abas: agrupa requisições
let timerContador = null;
function agendarContador() {
    clearTimeout(timerContador);
    timerContador = setTimeout(atualizarContador, 700);
}

// Depois de mexer no saldo, recarrega a bancada (montável por cor vem do servidor),
// mas só quando não há cliques ainda a enviar.
let timerRecargaBancada = null;
function agendarRecargaBancada() {
    clearTimeout(timerRecargaBancada);
    timerRecargaBancada = setTimeout(() => {
        if (pendentesVariante.size) return agendarRecargaBancada();
        carregarPecasFabrica();
        agendarContador();
    }, 900);
}

function redesenharVariante(info) {
    recalcularProduto(info.produto);
    atualizarLinhaProduto(info.produto);
    atualizarResumoPecas();
}

// Toast da produção: a baixa de filamento aparece; saldo negativo vem em destaque.
function avisarProducao(r, padrao) {
    const msg = r.mensagem || padrao;
    if (r.filamento_aviso) App.toast(msg, 'aviso');
    else App.toast(msg);
}

// Cliques rápidos no [+] somam na tela na hora e vão ao servidor agrupados
const pendentesVariante = new Map(); // chave -> { delta, timer }

function ajustarVariante(chave, delta) {
    const info = variantePorChave(chave);
    if (!info) return;
    const livre = Math.max(0, Number(info.variante.livre) || 0);
    if (livre + delta < 0) {
        App.toast(`${nomeCor(info.variante.cor)}: não há peça livre para tirar. As reservadas saem pelo pedido.`, 'aviso');
        return;
    }
    info.variante.livre = livre + delta;
    redesenharVariante(info);

    const pend = pendentesVariante.get(chave) || { delta: 0, timer: null };
    pend.delta += delta;
    clearTimeout(pend.timer);
    pend.timer = setTimeout(() => enviarPendenteVariante(chave), 500);
    pendentesVariante.set(chave, pend);
}

// [+] entra no livro como "impressão" (desconta filamento); [−] como ajuste do livre
async function enviarPendenteVariante(chave) {
    const pend = pendentesVariante.get(chave);
    pendentesVariante.delete(chave);
    if (!pend || !pend.delta) return;
    const info = variantePorChave(chave);
    if (!info) return;
    try {
        if (pend.delta > 0) {
            const r = await App.api('api/fabrica_pecas.php?acao=registrar_producao_peca', 'POST',
                { ...corpoDaVariante(info), quantidade: pend.delta });
            avisarProducao(r, `+${pend.delta} registrada(s).`);
        } else {
            await App.api('api/fabrica_pecas.php?acao=ajustar_saldo_peca', 'POST',
                { ...corpoDaVariante(info), delta: pend.delta });
        }
    } catch (e) {
        App.toast(e.message, 'erro');
    }
    agendarRecargaBancada();
}

// Garante que nada pendente se perca ao trocar de aba ou sair da página
function enviarTodosPendentes() {
    [...pendentesVariante.keys()].forEach(chave => {
        clearTimeout(pendentesVariante.get(chave).timer);
        enviarPendenteVariante(chave);
    });
}
window.addEventListener('beforeunload', enviarTodosPendentes);
document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'hidden') enviarTodosPendentes();
});

// Digitou o livre desta cor: vira ajuste (não é impressão, não desconta filamento)
async function definirSaldoVariante(chave, valor) {
    const info = variantePorChave(chave);
    if (!info) return;
    const novo = Math.max(0, parseInt(valor, 10) || 0);
    const pend = pendentesVariante.get(chave);
    const naoEnviado = pend ? pend.delta : 0;
    if (pend) { clearTimeout(pend.timer); pendentesVariante.delete(chave); }
    const livreNoServidor = Math.max(0, Number(info.variante.livre) || 0) - naoEnviado;
    const delta = novo - livreNoServidor;
    if (!delta) { info.variante.livre = novo; redesenharVariante(info); return; }
    try {
        await App.api('api/fabrica_pecas.php?acao=ajustar_saldo_peca', 'POST',
            { ...corpoDaVariante(info), delta, motivo: 'Saldo digitado na bancada' });
        info.variante.livre = novo;
        redesenharVariante(info);
        App.toast(`${info.peca.nome} ${nomeCor(info.variante.cor)}: livre agora ${novo}.`);
    } catch (e) {
        App.toast(e.message, 'erro');
    }
    agendarRecargaBancada();
}

// Upload de fotos
let pecaUploadFotoAtualId = null;

function abrirUploadFotoPecaDirect(pecaId) {
    pecaUploadFotoAtualId = pecaId;
    corUploadFotoAtualId = null;
    const input = $('inputUploadFotoPeca');
    input.value = '';
    input.click();
}

$('inputUploadFotoPeca').addEventListener('change', async function(e) {
    const file = e.target.files && e.target.files[0];
    if (!file || (!corUploadFotoAtualId && !pecaUploadFotoAtualId)) return;

    const formData = new FormData();
    formData.append('foto', file);
    if (corUploadFotoAtualId) formData.append('cor_id', corUploadFotoAtualId);
    if (pecaUploadFotoAtualId) formData.append('peca_id', pecaUploadFotoAtualId);

    try {
        App.toast('Enviando foto...');
        const res = await fetch('api/upload_foto.php', {
            method: 'POST',
            body: formData
        });
        const json = await res.json();
        if (!res.ok || !json.ok) throw new Error(json.erro || 'Falha ao salvar foto.');
        App.toast('Foto atualizada com sucesso!');
        carregarPecasFabrica();
    } catch (err) {
        App.toast(err.message, 'erro');
    }
});

// Upload de foto do produto principal
let produtoUploadFotoAtualId = null;

function abrirUploadFotoProduto(prodId) {
    if (!prodId) return;
    produtoUploadFotoAtualId = prodId;
    const input = $('inputUploadFotoProduto');
    if (input) {
        input.value = '';
        input.click();
    }
}

$('inputUploadFotoProduto')?.addEventListener('change', async function(e) {
    const file = e.target.files && e.target.files[0];
    if (!file || !produtoUploadFotoAtualId) return;

    const formData = new FormData();
    formData.append('foto', file);
    formData.append('produto_id', produtoUploadFotoAtualId);

    try {
        App.toast('Enviando foto do produto...');
        const res = await fetch('api/upload_foto.php', {
            method: 'POST',
            body: formData
        });
        const json = await res.json();
        if (!res.ok || !json.ok) throw new Error(json.erro || 'Falha ao salvar foto do produto.');
        App.toast('Foto do produto atualizada com sucesso!');
        
        const p = (dadosPecasCarregados?.produtos || []).find(x => x.id === produtoUploadFotoAtualId);
        if (p) {
            p.foto = json.foto;
            atualizarLinhaProduto(p);
            if (produtoAtualGerenciarPecasId === p.id) {
                $('modalGerenciarPecasFoto').innerHTML = `<img src="${esc(json.foto)}" alt="${esc(p.nome)}">`;
            }
        } else {
            carregarPecasFabrica();
        }
    } catch (err) {
        App.toast(err.message, 'erro');
    }
});

// ---------- Modal: Ajuste de Inventário (contagem física) de uma cor da peça ----------
let inventarioChave = null;

function saldoTotalVariante(v) {
    return Math.max(0, Number(v.livre) || 0) + (Number(v.reservado) || 0);
}

function abrirModalAjusteInventarioPeca(pecaId, prodId, chave = null) {
    const p = (dadosPecasCarregados?.produtos || []).find(x => x.id === prodId);
    const peca = p ? p.pecas.find(x => x.peca_id === pecaId) : null;
    if (!peca) return;
    const vars = variantesDaPeca(peca);
    const v = vars.find(x => x.chave === chave) || vars[0];
    inventarioChave = v.chave;

    $('ajustePecaId').value = pecaId;
    $('ajustePecaProdutoId').value = prodId;
    $('modalAjustePecaTitulo').textContent = `Inventário: ${peca.nome} ${nomeCor(v.cor)}`;
    $('modalAjustePecaSub').textContent = `Produto: ${p.nome} · conte as peças desta cor na prateleira`;
    const total = saldoTotalVariante(v);
    $('ajustePecaSaldoAtualTexto').textContent = Number(v.reservado) > 0
        ? `${fmtInt.format(total)} un. (livre ${fmtInt.format(v.livre)} + reservado p/ pedidos ${fmtInt.format(v.reservado)})`
        : `${fmtInt.format(total)} un.`;

    $('ajustePecaNovoSaldo').value = total;
    atualizarDiferencaAjustePeca(total);
    App.modal.abrir('modalAjusteInventarioPeca', '#ajustePecaNovoSaldo');
}

function atualizarDiferencaAjustePeca(saldoAtual) {
    const inputNovo = $('ajustePecaNovoSaldo');
    const difInput = $('ajustePecaDiferenca');
    if (!inputNovo || !difInput) return;

    const novo = parseInt(inputNovo.value, 10);
    if (isNaN(novo) || novo < 0) {
        difInput.value = '—';
        difInput.style.color = 'var(--text)';
        return;
    }
    const delta = novo - saldoAtual;
    if (delta > 0) {
        difInput.value = `+${delta} un. (sobra / ajuste positivo)`;
        difInput.style.color = '#059669';
    } else if (delta < 0) {
        difInput.value = `${delta} un. (falta / perda / descarte)`;
        difInput.style.color = '#dc2626';
    } else {
        difInput.value = '0 un. (sem alteração)';
        difInput.style.color = 'var(--text-3)';
    }
}

$('ajustePecaNovoSaldo')?.addEventListener('input', () => {
    const info = variantePorChave(inventarioChave);
    if (info) atualizarDiferencaAjustePeca(saldoTotalVariante(info.variante));
});

$('formAjusteInventarioPeca')?.addEventListener('submit', async function(e) {
    e.preventDefault();
    const info = variantePorChave(inventarioChave);
    if (!info) return;

    const novo = parseInt($('ajustePecaNovoSaldo').value, 10);
    if (isNaN(novo) || novo < 0) {
        App.toast('Informe um saldo válido (maior ou igual a 0).', 'erro');
        $('ajustePecaNovoSaldo').focus();
        return;
    }

    const motivo = $('ajustePecaMotivo').value.trim() || 'Conferência de inventário físico';
    const btn = $('btnSalvarAjustePeca');
    btn.disabled = true;
    try {
        const r = await App.api('api/fabrica_pecas.php?acao=ajustar_saldo_peca', 'POST', {
            ...corpoDaVariante(info),
            estoque: novo,
            motivo
        });
        App.toast(r.mensagem || 'Ajuste de inventário gravado.');
        App.modal.fechar('modalAjusteInventarioPeca');
        await carregarPecasFabrica();
        agendarContador();
    } catch (err) {
        App.toast(err.message, 'erro');
    } finally {
        btn.disabled = false;
    }
});

// ---------- Modal: registrar lote impresso (peça de produto composto OU produto simples), por cor ----------
// modo 'peca'    -> registrar_producao_peca   (vai ao livre da cor da peça)
// modo 'simples' -> registrar_producao_simples (vai ao livre da cor do produto)
// Nada vai a pedido sozinho: a reserva é sempre um clique no pedido.
let loteAtual = null; // { modo, produto, peca, variantes }

function variantesDoSimples(p) {
    if (!Array.isArray(p.variantes) || !p.variantes.length) {
        p.variantes = [{ variante_id: null, cor: null, livre: Math.max(0, Number(p.estoque) || 0), reservado: 0 }];
    }
    p.variantes.forEach(v => { v.chave = v.variante_id ? `v${v.variante_id}` : `s${p.id}`; });
    return p.variantes;
}

function abrirModalProduzirPeca(pecaId, prodId, chave = null, qtdSugerida = null) {
    const p = (dadosPecasCarregados?.produtos || []).find(x => x.id === prodId);
    const peca = p ? p.pecas.find(x => x.peca_id === pecaId) : null;
    if (!peca) return;
    abrirModalLote({ modo: 'peca', produto: p, peca, variantes: variantesDaPeca(peca) }, chave, qtdSugerida);
}

function abrirModalProduzirSimples(prodId, chave = null, qtdSugerida = null) {
    const p = (dadosPecasCarregados?.produtos || []).find(x => x.id === prodId);
    if (!p) return;
    abrirModalLote({ modo: 'simples', produto: p, peca: null, variantes: variantesDoSimples(p) }, chave, qtdSugerida);
}

function abrirModalLote(ctx, chave, qtdSugerida) {
    loteAtual = ctx;
    const nome = ctx.modo === 'peca' ? ctx.peca.nome : ctx.produto.nome;
    // Cor padrão: a pedida; senão a que mais falta imprimir; senão a primeira
    const inicial = ctx.variantes.find(v => v.chave === chave)
        || [...ctx.variantes].sort((a, b) => (Number(b.a_imprimir) || 0) - (Number(a.a_imprimir) || 0))[0];

    $('modalPecaTitulo').textContent = `Registrar impressão: ${nome}`;
    $('modalPecaSub').textContent = ctx.modo === 'peca'
        ? `Peça do produto ${ctx.produto.nome} · entra no estoque livre da cor`
        : 'Produto simples · entra no estoque livre da cor';

    const opcoes = ctx.variantes.map(v =>
        `<option value="${v.chave}" ${v.chave === inicial.chave ? 'selected' : ''}>${esc(nomeCor(v.cor))} · livre ${fmtInt.format(Math.max(0, Number(v.livre) || 0))}${Number(v.a_imprimir) > 0 ? ` · faltam ${fmtInt.format(v.a_imprimir)}` : ''}</option>`).join('');
    $('modalPecaInfoCard').innerHTML = ctx.variantes.length > 1
        ? `<label for="modalPecaVariante" style="font-weight:600;">Cor impressa</label><select id="modalPecaVariante">${opcoes}</select>`
        : `<div style="font-weight:700;">🎨 ${esc(nomeCor(inicial.cor))}</div>`;
    $('modalPecaVariante')?.addEventListener('change', () => { preencherQtdLote(); atualizarPreviewProducaoPeca(); });

    preencherQtdLote(qtdSugerida);
    atualizarPreviewProducaoPeca();
    App.modal.abrir('modalProduzirPeca', '#modalPecaQtd');
}

function varianteDoLote() {
    if (!loteAtual) return null;
    const chave = $('modalPecaVariante')?.value;
    return loteAtual.variantes.find(v => v.chave === chave) || loteAtual.variantes[0];
}

function preencherQtdLote(qtdSugerida = null) {
    const v = varianteDoLote();
    const falta = Number(v?.a_imprimir) || 0;
    $('modalPecaQtd').value = qtdSugerida || (falta > 0 ? falta : 1);
    const atalhos = [1, 2, 4, 8];
    if (falta > 0 && !atalhos.includes(falta)) atalhos.push(falta);
    atalhos.sort((a, b) => a - b);
    $('atalhosQtdPeca').innerHTML = atalhos.map(qtd => `
        <button type="button" class="secundario" style="padding: 3px 12px; font-size: 12px; min-height: 30px; font-weight: 600;" onclick="definirQtdModalProduzirPeca(${qtd})">
            ${qtd === falta ? `Falta (${qtd})` : `+${qtd}`}
        </button>
    `).join('');
}

function definirQtdModalProduzirPeca(qtd) {
    const input = $('modalPecaQtd');
    if (input) {
        input.value = qtd;
        atualizarPreviewProducaoPeca();
    }
}
window.definirQtdModalProduzirPeca = definirQtdModalProduzirPeca;

// Prévia: filamento estimado pela cor escolhida e o livre novo. A baixa real aparece ao confirmar.
function atualizarPreviewProducaoPeca() {
    const v = varianteDoLote();
    if (!v) return;
    const qtd = Math.max(0, parseInt($('modalPecaQtd')?.value, 10) || 0);
    const base = loteAtual.modo === 'peca' ? loteAtual.peca : loteAtual.produto;
    const pesoUn = Number(loteAtual.modo === 'peca' ? base.peso_gramas : base.peso_un_gramas) || 0;
    const totalGramas = pesoUn * qtd;
    const livre = Math.max(0, Number(v.livre) || 0);

    $('modalPecaPrevisaoConsumo').innerHTML = `
        <span>⚖️ Filamento estimado: <b>${totalGramas > 0 ? (App.num ? App.num(totalGramas, 1) : totalGramas.toFixed(1)) + 'g' : '—'}</b></span>
        <span>📦 Livre de ${esc(nomeCor(v.cor))}: <b>${livre}</b> ➔ <b style="color:var(--success, #059669);">${livre + qtd} un.</b></span>
    `;
    const btn = $('btnConfirmarProducaoPeca');
    if (btn) btn.textContent = qtd > 0 ? `Adicionar ao Estoque (+${qtd} un)` : 'Adicionar ao Estoque';
}
window.atualizarPreviewProducaoPeca = atualizarPreviewProducaoPeca;

async function confirmarProducaoPeca() {
    const v = varianteDoLote();
    if (!v) return;
    const qtd = parseInt($('modalPecaQtd').value, 10) || 0;
    if (qtd <= 0) {
        App.toast('Informe uma quantidade válida maior que zero.', 'erro');
        $('modalPecaQtd').focus();
        return;
    }

    const btn = $('btnConfirmarProducaoPeca');
    btn.disabled = true;
    try {
        let r;
        if (loteAtual.modo === 'peca') {
            const corpo = v.variante_id ? { variante_id: v.variante_id } : { peca_id: loteAtual.peca.peca_id };
            r = await App.api('api/fabrica_pecas.php?acao=registrar_producao_peca', 'POST', { ...corpo, quantidade: qtd });
        } else {
            const corpo = { produto_id: loteAtual.produto.id };
            if (v.variante_id) corpo.produto_variante_id = v.variante_id;
            r = await App.api('api/fabrica_pecas.php?acao=registrar_producao_simples', 'POST', { ...corpo, quantidade: qtd });
        }
        avisarProducao(r, `+${qtd} un. no estoque livre.`);
        App.modal.fechar('modalProduzirPeca');
        await recarregarFabricaEFila();
    } catch (e) {
        App.toast(e.message, 'erro');
    } finally {
        btn.disabled = false;
    }
}

// Recarrega a bancada e, se a fila estiver aberta, a fila também.
async function recarregarFabricaEFila() {
    await carregarPecasFabrica();
    if (abaAtual === 'imprimir') {
        filaImpressaoCarregada = dadosPecasCarregados.fila_impressao || [];
        popularFiltroCoresImprimir();
        renderizarFilaImpressao();
        atualizarPillsFila();
    }
    atualizarContador();
}

// Modal: adicionar cor à peça (com gramas de filamento por cor)
async function abrirModalNovaCor(pecaId, prodId) {
    pecaNovaCorAtualId = pecaId;
    const p = (dadosPecasCarregados.produtos || []).find(x => x.id === prodId);
    const peca = p ? p.pecas.find(x => x.peca_id === pecaId) : null;
    $('modalNovaCorSub').textContent = peca ? `Peça: ${peca.nome}` : '';

    const cores = await App.obterCoresCadastradas();
    const sel = $('modalNovaCorNome');
    if (sel) {
        sel.innerHTML = App.gerarOpcoesCoresHtml(cores, '', true);
        sel.value = (cores && cores.length) ? cores[0].cor : '';
    }
    const inpCustom = $('modalNovaCorCustom');
    if (inpCustom) {
        inpCustom.value = '';
        inpCustom.style.display = 'none';
    }
    if ($('modalNovaCorPeso')) $('modalNovaCorPeso').value = '';
    App.modal.abrir('modalNovaCor', '#modalNovaCorNome');
}

async function confirmarNovaCor() {
    if (!pecaNovaCorAtualId) return;
    const sel = $('modalNovaCorNome');
    let cor = sel ? sel.value.trim() : '';
    if (cor === '_outra_') {
        cor = ($('modalNovaCorCustom')?.value || '').trim();
    }
    if (!cor) {
        App.toast('Informe ou selecione a cor.', 'erro');
        if (sel && sel.value === '_outra_') $('modalNovaCorCustom')?.focus();
        else sel?.focus();
        return;
    }
    const peso = parseFloat($('modalNovaCorPeso')?.value) || 0;

    const btn = $('btnConfirmarNovaCor');
    btn.disabled = true;
    try {
        const r = await App.api('api/fabrica_pecas.php?acao=adicionar_cor', 'POST', {
            peca_id: pecaNovaCorAtualId,
            cor,
            peso_gramas: peso,
        });
        App.toast(r.mensagem);
        App.modal.fechar('modalNovaCor');
        await carregarPecasFabrica();
        atualizarContador();
    } catch (e) {
        App.toast(e.message, 'erro');
    } finally {
        btn.disabled = false;
    }
}

async function removerCorDaPeca(corId, pecaId, prodId) {
    if (!await App.confirmar('Remover esta cor/filamento desta peça?', { titulo: 'Remover cor', botao: 'Remover', perigo: true })) return;
    try {
        const r = await App.api('api/fabrica_pecas.php?acao=remover_cor', 'POST', {
            cor_id: corId,
            peca_id: pecaId
        });
        App.toast(r.mensagem || 'Cor removida com sucesso.');
        await carregarPecasFabrica();
        atualizarContador();
    } catch (e) {
        App.toast(e.message, 'erro');
    }
}

// ============================================================
// Modal: Detalhe da Situação do Produto (o que e quanto falta)
// ============================================================
async function abrirModalSituacaoProduto(prodId) {
    if (!dadosPecasCarregados || !dadosPecasCarregados.produtos) {
        await carregarPecasFabrica();
    }
    const p = (dadosPecasCarregados.produtos || []).find(x => x.id === prodId);
    if (!p) {
        App.toast('Produto não encontrado na fábrica.', 'aviso');
        return;
    }
    recalcularProduto(p);

    const fotoProd = p.foto
        ? `<img src="${esc(p.foto)}" alt="${esc(p.nome)}">`
        : `<div class="bancada-thumb-placeholder">Sem foto</div>`;

    if ($('modalSituacaoFoto')) $('modalSituacaoFoto').innerHTML = fotoProd;
    if ($('modalSituacaoTitulo')) $('modalSituacaoTitulo').textContent = p.nome;
    if ($('modalSituacaoSub')) {
        $('modalSituacaoSub').textContent = p.is_simples
            ? 'Produto simples (impresso diretamente sem montagem)'
            : `${p.pecas.length} tipo(s) de peça na estrutura · ${p.total_pecas_por_unidade} un/montagem`;
    }

    const faltaTotal = Math.max(0, (p.em_producao || 0) - (p.estoque || 0));

    // KPIs do modal
    if ($('modalSituacaoKpis')) {
        $('modalSituacaoKpis').innerHTML = `
            <div class="modal-kpi-pill" title="Demanda total em pedidos e ordens abertas">
                <span class="kpi-pill-rotulo">📋 Demanda Aberta:</span>
                <span class="kpi-pill-valor">${fmtInt.format(p.em_producao)} un</span>
            </div>
            <div class="modal-kpi-pill" title="Unidades prontas no estoque">
                <span class="kpi-pill-rotulo">📦 Estoque Pronto:</span>
                <span class="kpi-pill-valor">${fmtInt.format(p.estoque)} un</span>
            </div>
            <div class="modal-kpi-pill ${faltaTotal > 0 ? 'pill-alerta' : 'pill-sucesso'}" title="Falta para atender os pedidos">
                <span class="kpi-pill-rotulo">🎯 Falta Produzir:</span>
                <span class="kpi-pill-valor">${fmtInt.format(faltaTotal)} un</span>
            </div>
            ${!p.is_simples ? `
                <div class="modal-kpi-pill ${p.montavel > 0 ? 'pill-sucesso' : ''}" title="Unidades que já podem ser montadas agora com o saldo de peças atual">
                    <span class="kpi-pill-rotulo">🚀 Dá p/ Montar:</span>
                    <span class="kpi-pill-valor">${fmtInt.format(p.montavel)} un</span>
                </div>
            ` : ''}
            ${p.tempo_fila_segundos > 0 ? `
                <div class="modal-kpi-pill" title="Tempo total estimado para imprimir o que falta">
                    <span class="kpi-pill-rotulo">⏱️ Tempo Fila:</span>
                    <span class="kpi-pill-valor">${esc(p.tempo_fila_formatado)}</span>
                </div>
            ` : ''}
        `;
    }

    // Diagnóstico
    if ($('modalSituacaoDiagnosticoAlerta')) {
        let diagHtml = '';
        if (p.is_simples) {
            if (faltaTotal <= 0) {
                diagHtml = `<div class="alerta sucesso" style="margin:0;">✅ <b>Demanda Coberta:</b> O estoque atual (${fmtInt.format(p.estoque)} un) já cobre todos os pedidos abertos. Nenhuma impressão pendente.</div>`;
            } else {
                diagHtml = `<div class="alerta aviso" style="margin:0;">🖨️ <b>Impressão Pendente:</b> Faltam imprimir <b>${fmtInt.format(faltaTotal)} unidades</b> deste produto para atender as ordens em aberto.</div>`;
            }
        } else {
            if (faltaTotal <= 0) {
                diagHtml = `<div class="alerta sucesso" style="margin:0;">✅ <b>Estoque Suficiente:</b> Já existem produtos montados suficientes para atender todos os pedidos abertos.</div>`;
            } else if (p.montavel >= p.demanda_liquida && p.demanda_liquida > 0) {
                diagHtml = `<div class="alerta sucesso" style="margin:0;">🚀 <b>Pronto para Montagem:</b> Todas as peças necessárias já estão impressas no estoque! Você pode montar as <b>${fmtInt.format(p.demanda_liquida)} unidades</b> restantes imediatamente na bancada.</div>`;
            } else if (p.gargalos && p.gargalos.length) {
                diagHtml = `<div class="alerta perigo" style="margin:0;">⚠️ <b>Gargalo de Produção:</b> A montagem está travada por falta das seguintes peças: <b>${p.gargalos.map(esc).join(', ')}</b>. Imprima as peças em falta listadas abaixo para destravar a montagem.</div>`;
            } else {
                diagHtml = `<div class="alerta info" style="margin:0;">ℹ️ Faltam peças para completar a produção. Consulte os saldos e o que falta na tabela abaixo.</div>`;
            }
        }
        $('modalSituacaoDiagnosticoAlerta').innerHTML = diagHtml;
    }

    // Tabela detalhada
    if ($('modalSituacaoTabelaCorpo')) {
        if (p.is_simples) {
            const statusTag = faltaTotal <= 0
                ? `<span class="tag-peca-situacao ok">✓ Coberto</span>`
                : `<span class="tag-peca-situacao alerta"><b>Faltam ${fmtInt.format(faltaTotal)} un</b></span>`;

            $('modalSituacaoTabelaCorpo').innerHTML = `
                <tr>
                    <td>
                        <div style="font-weight:600;">${esc(p.nome)}</div>
                        <small style="color:var(--text-3);">Produto completo (impressão única direta)</small>
                    </td>
                    <td class="num">1 un</td>
                    <td class="num"><strong>${fmtInt.format(p.estoque)}</strong> un</td>
                    <td class="num">${fmtInt.format(p.em_producao)} un</td>
                    <td style="text-align:center;">${statusTag}</td>
                    <td class="num">
                        <button type="button" class="btn-step mais" style="width:auto;padding:3px 10px;font-size:12px;" onclick="produzirSimplesRapido(${p.id}, 1); setTimeout(() => abrirModalSituacaoProduto(${p.id}), 300);" title="Registrar +1 produto impresso no estoque">+1 Impresso</button>
                    </td>
                </tr>
            `;
        } else if (!p.pecas || !p.pecas.length) {
            $('modalSituacaoTabelaCorpo').innerHTML = `
                <tr>
                    <td colspan="6" style="text-align:center;padding:24px;color:var(--text-3);">
                        Este produto ainda não possui peças cadastradas na ficha técnica.
                    </td>
                </tr>
            `;
        } else {
            $('modalSituacaoTabelaCorpo').innerHTML = p.pecas.map(peca => {
                const faltaImprimir = peca.a_imprimir || 0;
                const statusTag = faltaImprimir <= 0
                    ? `<span class="tag-peca-situacao ok">✓ Suficiente (rende ${fmtInt.format(peca.rende)})</span>`
                    : `<span class="tag-peca-situacao alerta"><b>Faltam ${fmtInt.format(faltaImprimir)} un</b></span>`;

                const fotoThumb = peca.foto
                    ? `<img src="${esc(peca.foto)}" alt="" style="width:28px;height:28px;border-radius:4px;object-fit:cover;vertical-align:middle;margin-right:6px;">`
                    : '';

                const cores = peca.cores && peca.cores.length
                    ? `<div style="display:flex;gap:4px;margin-top:2px;">${peca.cores.map(c => `<span class="badge-cor-min" style="background:${corHex(c.cor)};" title="${esc(c.cor)}"></span>`).join('')}</div>`
                    : '';

                return `
                    <tr class="${faltaImprimir > 0 ? 'linha-peca-em-falta' : ''}">
                        <td>
                            <div style="display:flex;align-items:center;">
                                ${fotoThumb}
                                <div>
                                    <div style="font-weight:600;">${esc(peca.nome)}</div>
                                    ${cores}
                                </div>
                            </div>
                        </td>
                        <td class="num">${fmtInt.format(peca.por_unidade)} un</td>
                        <td class="num"><strong>${fmtInt.format(peca.estoque)}</strong> un <small style="color:var(--text-3);">(rende ${fmtInt.format(peca.rende)})</small></td>
                        <td class="num">${fmtInt.format(peca.necessario_pedidos)} un</td>
                        <td style="text-align:center;">${statusTag}</td>
                        <td class="num">
                            <div style="display:flex;gap:4px;justify-content:flex-end;">
                                <button type="button" class="btn-step mais" style="width:auto;padding:3px 10px;font-size:12px;" onclick="produzirItemFilaRapido('peca', ${peca.peca_id}, 1); setTimeout(() => abrirModalSituacaoProduto(${p.id}), 300);" title="Registrar +1 peça impressa">+1 Feito</button>
                                <button type="button" class="btn-peca-acao" style="padding:3px 8px;font-size:12px;" onclick="App.modal.fechar('modalDetalheSituacao'); abrirModalProduzirPeca(${peca.peca_id}, ${p.id});" title="Registrar lote maior">+ Lote</button>
                            </div>
                        </td>
                    </tr>
                `;
            }).join('');
        }
    }

    if ($('modalSituacaoBtnIrFila')) {
        $('modalSituacaoBtnIrFila').onclick = () => {
            App.modal.fechar('modalDetalheSituacao');
            mostrarAba('imprimir');
            if ($('imprimirBusca')) {
                $('imprimirBusca').value = p.nome;
                renderizarFilaImpressao();
            }
        };
    }

    App.modal.abrir('modalDetalheSituacao');
}

// ============================================================
// Aba O QUE IMPRIMIR (Fila Prática da Impressora 3D)
// ============================================================
let filaImpressaoCarregada = [];
let filtroFilaPill = ''; // '', 'urgentes', 'pecas', 'simples' (pílulas data-filtro-fila)

async function carregarFilaImpressao() {
    try {
        dadosPecasCarregados = await App.api('api/fabrica_pecas.php');
        filaImpressaoCarregada = dadosPecasCarregados.fila_impressao || [];
        popularFiltroCoresImprimir();
        renderizarFilaImpressao();
        atualizarPillsFila();
    } catch (e) {
        App.toast(e.message, 'erro');
    }
}

function popularFiltroCoresImprimir() {
    const sel = $('imprimirFiltroCor');
    if (!sel) return;
    const corSelecionada = sel.value;
    const coresSet = new Set();
    filaImpressaoCarregada.forEach(item => {
        if (item.cor) coresSet.add(item.cor);
    });

    const opcoes = ['<option value="">Todas as cores</option>'];
    Array.from(coresSet).sort().forEach(cor => {
        opcoes.push(`<option value="${esc(cor)}">${esc(cor)}</option>`);
    });
    sel.innerHTML = opcoes.join('');
    if (coresSet.has(corSelecionada)) sel.value = corSelecionada;
}

function passaPill(item, pill) {
    if (pill === 'urgentes') return item.urgencia_tag === 'atrasado' || item.urgencia_tag === 'hoje';
    if (pill === 'pecas') return item.tipo === 'peca';
    if (pill === 'simples') return item.tipo === 'simples';
    return true;
}

function atualizarPillsFila() {
    const contar = pill => filaImpressaoCarregada.filter(x => passaPill(x, pill)).length;
    const pares = [['countPillFilaTodas', ''], ['countPillFilaUrgentes', 'urgentes'], ['countPillFilaPecas', 'pecas'], ['countPillFilaSimples', 'simples']];
    pares.forEach(([id, pill]) => { if ($(id)) $(id).textContent = fmtInt.format(contar(pill)); });
}

function filtrarFilaPill(pill) {
    filtroFilaPill = pill || '';
    document.querySelectorAll('#pillsFiltrosImprimir .pill-filtro').forEach(btn => {
        btn.classList.toggle('ativo', (btn.dataset.filtroFila || '') === filtroFilaPill);
    });
    renderizarFilaImpressao();
}

// O select "Prioridade / Prazo" filtra pela urgência exata
function filtrarFilaUrgencia(tag) {
    if ($('imprimirFiltroUrgencia')) $('imprimirFiltroUrgencia').value = tag || '';
    renderizarFilaImpressao();
}

function textoPrazo(item) {
    const d = item.dias_para_entrega;
    if (item.urgencia_tag === 'atrasado') {
        return `<span class="chip-prioridade atrasado" title="Entrega vencida">🚨 Atrasado${d !== null && d !== undefined ? ` (${Math.abs(d)}d)` : ''}</span>`;
    }
    if (item.urgencia_tag === 'hoje') {
        return `<span class="chip-prioridade hoje" title="Entrega hoje ou amanhã">⚡ ${d === 0 ? 'Hoje' : 'Amanhã'}</span>`;
    }
    if (item.urgencia_tag === 'proximo' && d !== null && d !== undefined) {
        return `<span class="chip-prioridade proximo" title="Dias até a entrega">📅 ${d} dia${d === 1 ? '' : 's'}</span>`;
    }
    return `<span class="chip-prioridade normal" title="Sem data de entrega (produção para estoque)">📦 Estoque</span>`;
}

function renderizarFilaImpressao() {
    const busca = App.normalizar(($('imprimirBusca')?.value || '').trim());
    const corFiltro = ($('imprimirFiltroCor')?.value || '').trim().toLowerCase();
    const urgFiltro = ($('imprimirFiltroUrgencia')?.value || '').trim();
    const tipoFiltro = ($('imprimirFiltroTipo')?.value || '').trim();

    const itensFiltrados = filaImpressaoCarregada.filter(item => {
        if (busca) {
            const texto = App.normalizar(`${item.peca_nome} ${item.produto_nome} ${item.cor || ''}`);
            if (!texto.includes(busca)) return false;
        }
        if (corFiltro && String(item.cor || '').toLowerCase() !== corFiltro) return false;
        if (urgFiltro && item.urgencia_tag !== urgFiltro) return false;
        if (tipoFiltro && item.tipo !== tipoFiltro) return false;
        if (!passaPill(item, filtroFilaPill)) return false;
        return true;
    });

    const grid = $('gridFilaImpressao');
    if (!grid) return;

    const totalItens = itensFiltrados.length;
    const totalPecas = itensFiltrados.reduce((s, x) => s + (Number(x.quantidade_a_imprimir) || 0), 0);
    const totalSegundos = itensFiltrados.reduce((s, x) => s + (Number(x.tempo_total_segundos) || 0), 0);
    const totalPeso = itensFiltrados.reduce((s, x) => s + (Number(x.peso_total_gramas) || 0), 0);
    const tempoFmt = totalSegundos > 0 ? `${Math.floor(totalSegundos / 3600)}h ${Math.floor((totalSegundos % 3600) / 60)}m` : '';

    if ($('imprimirResumo')) {
        $('imprimirResumo').innerHTML = `
            <span>📋 <b>${fmtInt.format(totalItens)}</b> linha(s) na fila (peça + cor)</span>
            <span class="ponto-sep">·</span>
            <span>🖨️ <b>${fmtInt.format(totalPecas)}</b> impressões</span>
            ${tempoFmt ? `<span class="ponto-sep">·</span><span>⏱️ <b>${tempoFmt}</b> de máquina</span>` : ''}
            ${totalPeso > 0 ? `<span class="ponto-sep">·</span><span>⚖️ <b>${(App.num ? App.num(totalPeso, 1) : totalPeso.toFixed(1))}g</b> de filamento</span>` : ''}
        `;
    }

    if (!itensFiltrados.length) {
        grid.innerHTML = `<tr><td colspan="7">${App.estadoVazio('🎉', 'Fila de impressão vazia!', 'Não há peças ou produtos pendentes de impressão para os filtros selecionados.')}</td></tr>`;
        return;
    }

    // Colunas na ordem do cabeçalho: Item · O que imprimir · Cor · Prazo & pedidos · Tempo · A imprimir · Ação
    grid.innerHTML = itensFiltrados.map((item, idx) => {
        const fotoThumb = item.foto
            ? `<img src="${esc(item.foto)}" alt="" class="bancada-thumb" style="width:42px;height:42px;border-radius:6px;object-fit:cover;cursor:pointer;" onclick="${item.tipo === 'simples' ? `abrirUploadFotoProduto(${item.produto_id})` : `abrirUploadFotoPecaDirect(${item.peca_id})`}">`
            : `<div class="bancada-thumb-placeholder" style="width:42px;height:42px;border-radius:6px;font-size:16px;">${item.tipo === 'simples' ? '📦' : '🧩'}</div>`;

        const chipCor = `<div class="chip-cor-peca" style="margin:0;display:inline-flex;">
                 <span class="badge-cor-min" style="background:${item.cor ? corHex(item.cor) : 'var(--surface-3)'};"></span>
                 <span class="nome-cor-chip"><b>${esc(nomeCor(item.cor))}</b></span>
                 ${item.peso_unitario_gramas > 0 ? `<span class="peso-cor-chip">${(App.num ? App.num(item.peso_unitario_gramas, 1) : Number(item.peso_unitario_gramas).toFixed(1))}g/un</span>` : ''}
               </div>`;
        const pesoTotal = item.peso_total_gramas > 0 ? `<div style="font-size:11px;color:var(--text-3);">⚖️ ${(App.num ? App.num(item.peso_total_gramas, 1) : Number(item.peso_total_gramas).toFixed(1))}g no total</div>` : '';

        const subItem = item.tipo === 'simples'
            ? `<span style="color:var(--primary);font-weight:600;">Produto simples (1 impressão direta)</span>`
            : `<span>Peça de: <b>${esc(item.produto_nome)}</b> (${item.unidades_por_produto} un/produto)</span>`;

        const nPedidos = Array.isArray(item.pedidos) ? new Set(item.pedidos.map(x => x.pedido_id)).size : 0;
        const pedidosTxt = nPedidos ? `<div style="font-size:11.5px;color:var(--text-2);margin-top:2px;">📋 ${nPedidos} pedido${nPedidos > 1 ? 's' : ''} · precisa ${fmtInt.format(item.necessario_pedidos)} · livre ${fmtInt.format(item.estoque_atual)}</div>` : '';

        return `
            <tr class="linha-fila-item ${item.urgencia_tag === 'atrasado' ? 'linha-urgente' : ''}">
                <td style="text-align: center;">
                    <div style="font-size: 13px; font-weight:700; color:var(--text-3);">#${idx + 1}</div>
                </td>
                <td>
                    <div style="display:flex;gap:10px;align-items:center;">
                        ${fotoThumb}
                        <div>
                            <div style="font-weight:700;font-size:14px;color:var(--text-1);cursor:pointer;" onclick="abrirModalSituacaoProduto(${item.produto_id})">${esc(item.peca_nome)}</div>
                            <div style="font-size:12px;color:var(--text-2);margin-top:2px;">${subItem}</div>
                        </div>
                    </div>
                </td>
                <td>${chipCor}${pesoTotal}</td>
                <td>
                    ${textoPrazo(item)}
                    <div style="font-size:11px;color:var(--text-3);margin-top:2px;">${item.proxima_entrega ? App.data(item.proxima_entrega) : 'sem data'}</div>
                    ${pedidosTxt}
                </td>
                <td class="num">
                    ${item.tempo_total_formatado ? `<div style="font-size:12px;color:var(--text-2);">⏱️ <b>${item.tempo_total_formatado}</b></div>` : '—'}
                    ${item.tempo_unitario_formatado ? `<div style="font-size:11px;color:var(--text-3);">${item.tempo_unitario_formatado}/un</div>` : ''}
                </td>
                <td style="text-align:center;">
                    <span class="badge-falta-imprimir-grande" title="Quantidade que precisa ser impressa">${fmtInt.format(item.quantidade_a_imprimir)}</span>
                </td>
                <td class="num nao-imprimir" style="white-space:nowrap;">
                    <div style="display:flex;gap:6px;justify-content:flex-end;align-items:center;">
                        <button type="button" class="btn-step mais" style="width:auto;padding:5px 12px;font-size:13px;font-weight:700;border-radius:6px;" onclick="produzirItemFilaRapido('${esc(item.id)}', 1)" title="Saiu +1 da impressora (vai ao estoque livre desta cor)">+1 Feito</button>
                        <button type="button" class="secundario pequeno" style="padding:4px 8px;font-size:11.5px;min-height:30px;" onclick="produzirItemFilaLote('${esc(item.id)}')" title="Registrar um lote desta cor">+ Lote</button>
                    </div>
                </td>
            </tr>
        `;
    }).join('');
}

function itemDaFila(id) {
    return filaImpressaoCarregada.find(x => x.id === id) || null;
}

// +1 Feito: vai ao estoque livre da cor da linha (nunca a um pedido sozinho)
async function produzirItemFilaRapido(id, delta) {
    const item = itemDaFila(id);
    if (!item) return;
    try {
        let r;
        if (item.tipo === 'simples') {
            r = await App.api('api/fabrica_pecas.php?acao=registrar_producao_simples', 'POST', {
                produto_id: item.produto_id,
                produto_variante_id: item.variante_id,
                quantidade: delta
            });
        } else {
            r = await App.api('api/fabrica_pecas.php?acao=registrar_producao_peca', 'POST', {
                variante_id: item.variante_id,
                quantidade: delta
            });
        }
        avisarProducao(r, `+${delta} de ${item.peca_nome} ${nomeCor(item.cor)}.`);
        await recarregarFabricaEFila();
    } catch (e) {
        App.toast(e.message, 'erro');
    }
}

async function produzirSimplesRapido(prodId, qtd, varianteId = null) {
    try {
        const corpo = { produto_id: prodId, quantidade: qtd };
        if (varianteId) corpo.produto_variante_id = varianteId;
        const r = await App.api('api/fabrica_pecas.php?acao=registrar_producao_simples', 'POST', corpo);
        avisarProducao(r, `+${qtd} unidade(s) no estoque livre.`);
        await recarregarFabricaEFila();
    } catch (e) {
        App.toast(e.message, 'erro');
    }
}

function produzirItemFilaLote(id) {
    const item = itemDaFila(id);
    if (!item) return;
    const chave = `v${item.variante_id}`;
    if (item.tipo === 'simples') abrirModalProduzirSimples(item.produto_id, chave, item.quantidade_a_imprimir);
    else abrirModalProduzirPeca(item.peca_id, item.produto_id, chave, item.quantidade_a_imprimir);
}

// ============================================================
// Eventos
// ============================================================
document.querySelectorAll('.aba').forEach(b => b.addEventListener('click', () => mostrarAba(b.dataset.aba)));
['tipoFiltro', 'statusFiltro', 'dataDe', 'dataAte'].forEach(id => $(id).addEventListener('change', carregarPedidos));
$('btnLimparPedidos').addEventListener('click', () => {
    ['tipoFiltro', 'statusFiltro', 'dataDe', 'dataAte'].forEach(id => { $(id).value = ''; });
    carregarPedidos();
});
$('fabProduto').addEventListener('change', carregarFabricar);
$('fabEntregaAte').addEventListener('change', carregarFabricar);
if ($('fabProdutoBusca')) $('fabProdutoBusca').addEventListener('input', aplicarFiltroFabricar);
$('btnFabAtualizar').addEventListener('click', carregarFabricar);
$('btnFabLimpar').addEventListener('click', () => {
    $('fabEntregaAte').value = '';
    $('fabProduto').value = '';
    if ($('fabProdutoBusca')) $('fabProdutoBusca').value = '';
    carregarFabricar();
});
$('btnConfirmarProducao').addEventListener('click', confirmarProducao);
$('modalQuantidade').addEventListener('keydown', e => { if (e.key === 'Enter') confirmarProducao(); });
$('btnNovaOrdemEstoque').addEventListener('click', () => FormPedido.abrir({
    tipo: 'estoque',
    aoSalvar: () => mostrarAba('fabricar'),
}));

// Eventos da aba O Que Imprimir
if ($('imprimirBusca')) $('imprimirBusca').addEventListener('input', renderizarFilaImpressao);
if ($('imprimirFiltroCor')) $('imprimirFiltroCor').addEventListener('change', renderizarFilaImpressao);
if ($('imprimirFiltroUrgencia')) $('imprimirFiltroUrgencia').addEventListener('change', e => filtrarFilaUrgencia(e.target.value));
if ($('imprimirFiltroTipo')) $('imprimirFiltroTipo').addEventListener('change', renderizarFilaImpressao);
if ($('btnImprimirLimparFiltros')) {
    $('btnImprimirLimparFiltros').addEventListener('click', () => {
        if ($('imprimirBusca')) $('imprimirBusca').value = '';
        if ($('imprimirFiltroCor')) $('imprimirFiltroCor').value = '';
        if ($('imprimirFiltroTipo')) $('imprimirFiltroTipo').value = '';
        if ($('imprimirFiltroUrgencia')) $('imprimirFiltroUrgencia').value = '';
        filtrarFilaPill('');
    });
}
if ($('btnImprimirAtualizar')) $('btnImprimirAtualizar').addEventListener('click', carregarFilaImpressao);
if ($('btnImprimirGuiaFila')) $('btnImprimirGuiaFila').addEventListener('click', () => window.print());

document.querySelectorAll('#pillsFiltrosImprimir .pill-filtro').forEach(btn => {
    btn.addEventListener('click', () => filtrarFilaPill(btn.dataset.filtroFila || ''));
});

// Eventos da aba de Peças
$('pecaBusca').addEventListener('input', renderizarPecasFabrica);
$('pecaFiltroStatus').addEventListener('change', () => {
    const v = $('pecaFiltroStatus').value;
    document.querySelectorAll('#pillsFiltrosFabrica .pill-filtro').forEach(btn => {
        btn.classList.toggle('ativo', btn.dataset.filtro === v);
    });
    renderizarPecasFabrica();
});

document.querySelectorAll('#pillsFiltrosFabrica .pill-filtro').forEach(btn => {
    btn.addEventListener('click', () => filtrarBancada(btn.dataset.filtro));
});

$('btnPecasAtualizar').addEventListener('click', carregarPecasFabrica);
$('btnPecasLimpar').addEventListener('click', () => {
    $('pecaBusca').value = '';
    filtrarBancada('');
});
$('btnConfirmarProducaoPeca').addEventListener('click', confirmarProducaoPeca);
$('modalPecaQtd').addEventListener('keydown', e => { if (e.key === 'Enter') confirmarProducaoPeca(); });
$('modalPecaQtd')?.addEventListener('input', atualizarPreviewProducaoPeca);
$('btnConfirmarNovaCor').addEventListener('click', confirmarNovaCor);
$('modalNovaCorNome')?.addEventListener('change', e => {
    const inp = $('modalNovaCorCustom');
    if (inp) {
        if (e.target.value === '_outra_') {
            inp.style.display = 'block';
            inp.focus();
        } else {
            inp.style.display = 'none';
        }
    }
});
$('modalNovaCorCustom')?.addEventListener('keydown', e => { if (e.key === 'Enter') confirmarNovaCor(); });
if ($('modalNovaCorPeso')) {
    $('modalNovaCorPeso').addEventListener('keydown', e => { if (e.key === 'Enter') confirmarNovaCor(); });
}

if ($('btnConfirmarMontarModal')) {
    $('btnConfirmarMontarModal').addEventListener('click', confirmarMontarModal);
}
$('modalMontarCor')?.addEventListener('change', () => {
    const p = (dadosPecasCarregados?.produtos || []).find(x => x.id === produtoAtualMontarId);
    if (p) preencherMontagemDaCor(p);
});
if ($('modalMontarQtd')) {
    $('modalMontarQtd').addEventListener('keydown', e => { if (e.key === 'Enter') confirmarMontarModal(); });
}
if ($('modalGerenciarPecas')) {
    $('modalGerenciarPecas').addEventListener('fechado', () => {
        produtoAtualGerenciarPecasId = null;
    });
}
if ($('modalMontarProduto')) {
    $('modalMontarProduto').addEventListener('fechado', () => {
        produtoAtualMontarId = null;
    });
}

// Tornar funções globais para onclick nos botões da tabela e modais
window.abrirUploadFotoPecaDirect = abrirUploadFotoPecaDirect;
window.abrirUploadFotoProduto = abrirUploadFotoProduto;
window.abrirModalAjusteInventarioPeca = abrirModalAjusteInventarioPeca;
window.abrirModalProduzirPeca = abrirModalProduzirPeca;
window.abrirModalNovaCor = abrirModalNovaCor;
window.removerCorDaPeca = removerCorDaPeca;
window.abrirModalGerenciarPecas = abrirModalGerenciarPecas;
window.abrirModalMontarProduto = abrirModalMontarProduto;
window.confirmarMontarModal = confirmarMontarModal;
window.ajustarVariante = ajustarVariante;
window.definirSaldoVariante = definirSaldoVariante;
window.abrirModalProduzirSimples = abrirModalProduzirSimples;
window.filtrarBancada = filtrarBancada;

// Novas funções da fila e situação
window.abrirModalSituacaoProduto = abrirModalSituacaoProduto;
window.carregarFilaImpressao = carregarFilaImpressao;
window.renderizarFilaImpressao = renderizarFilaImpressao;
window.filtrarFilaUrgencia = filtrarFilaUrgencia;
window.filtrarFilaPill = filtrarFilaPill;
window.produzirItemFilaRapido = produzirItemFilaRapido;
window.produzirSimplesRapido = produzirSimplesRapido;
window.produzirItemFilaLote = produzirItemFilaLote;

carregarProdutosFiltro();
const hash = (location.hash || '').replace('#', '');
const abaInicial = ['imprimir', 'pecas', 'fabricar', 'pedidos'].includes(hash) ? hash : 'imprimir';
mostrarAba(abaInicial);
atualizarHeroKpis();


