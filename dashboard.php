<?php
require_once __DIR__ . '/includes/auth.php';
$usuario = exigirLoginPagina();
$paginaAtual = 'dashboard.php';
$tituloPagina = 'Painel Gerencial';
$subtituloPagina = 'Visão executiva em tempo real: estoque pronto, custos médios de filamento, carteira de pedidos e decisões estratégicas.';
require __DIR__ . '/includes/header.php';
?>

<main class="dashboard-main">
    <div id="msg" aria-live="polite"></div>

    <!-- Barra de Controle Superior do Dashboard -->
    <div class="dash-topo-acoes nao-imprimir">
        <div class="dash-head-text">
            <h2>Visão Geral da Fábrica</h2>
            <p>Dados consolidados para tomada de decisões operacionais e financeiras.</p>
        </div>
        <div class="dash-botoes-topo">
            <span id="dashDataAtualizacao" class="dash-badge-tempo">Atualizado agora</span>
            <button type="button" id="btnAtualizarDash" class="botao secundario pequeno" title="Recarregar indicadores">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="width:14px;height:14px;"><path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5"/></svg>
                Atualizar
            </button>
            <a href="produtos.php" class="botao secundario pequeno">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="width:14px;height:14px;"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/><path d="M3.3 7 12 12l8.7-5M12 22V12"/></svg>
                Catálogo
            </a>
            <a href="filamentos.php" class="botao secundario pequeno">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="width:14px;height:14px;"><circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="3"/><path d="M12 3a9 9 0 0 1 9 9"/><path d="M3 12a9 9 0 0 0 9 9"/></svg>
                Filamentos
            </a>
            <a href="pedidos.php" class="botao primario pequeno">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" style="width:14px;height:14px;"><path d="M12 5v14M5 12h14"/></svg>
                Novo Pedido
            </a>
        </div>
    </div>

    <!-- Grade de 4 Grandes KPI Cards -->
    <div class="dash-kpi-grid">
        <!-- KPI 1: PRODUTOS PRONTOS -->
        <div class="card dash-kpi-card card-kpi-verde">
            <div class="kpi-topo">
                <div class="kpi-icone-box">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/><path d="M3.3 7 12 12l8.7-5M12 22V12"/></svg>
                </div>
                <span class="kpi-tag-status sucesso">Pronta-Entrega</span>
            </div>
            <div class="kpi-corpo">
                <span class="kpi-rotulo">PRODUTOS PRONTOS EM ESTOQUE</span>
                <div class="kpi-numero" id="kpiProdutosUnidades">0 <small>un</small></div>
                <div class="kpi-subinfo" id="kpiProdutosModelos">0 modelos disponíveis</div>
            </div>
            <div class="kpi-rodape-fin">
                <div><span>Valor Venda:</span> <strong id="kpiProdutosValorVenda">R$ 0,00</strong></div>
                <div><span>Custo Base:</span> <b id="kpiProdutosValorCusto">R$ 0,00</b></div>
            </div>
        </div>

        <!-- KPI 2: FILAMENTOS CADASTRADOS & VALOR MÉDIO -->
        <div class="card dash-kpi-card card-kpi-azul">
            <div class="kpi-topo">
                <div class="kpi-icone-box">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="3"/><path d="M12 3a9 9 0 0 1 9 9"/><path d="M3 12a9 9 0 0 0 9 9"/></svg>
                </div>
                <span class="kpi-tag-status neutro" id="kpiFilamentosAlertasTag">0 alertas</span>
            </div>
            <div class="kpi-corpo">
                <span class="kpi-rotulo">FILAMENTOS CADASTRADOS</span>
                <div class="kpi-numero" id="kpiFilamentosPeso">0,0 <small>kg</small></div>
                <div class="kpi-subinfo" id="kpiFilamentosQtd">0 carretéis / cores cadastradas</div>
            </div>
            <div class="kpi-rodape-fin">
                <div><span>Valor Médio:</span> <strong id="kpiFilamentosCustoMedioKg">R$ 0,00 / kg</strong></div>
                <div><span>Patrimônio:</span> <b id="kpiFilamentosValorTotal">R$ 0,00</b></div>
            </div>
        </div>

        <!-- KPI 3: CARTEIRA DE PEDIDOS -->
        <div class="card dash-kpi-card card-kpi-roxo">
            <div class="kpi-topo">
                <div class="kpi-icone-box">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2"/><rect x="9" y="3" width="6" height="4" rx="1"/><path d="M9 12h6M9 16h4"/></svg>
                </div>
                <span class="kpi-tag-status aviso" id="kpiPedidosAbertosProducaoTag">0 ativos</span>
            </div>
            <div class="kpi-corpo">
                <span class="kpi-rotulo">QUANTIDADE DE PEDIDOS</span>
                <div class="kpi-numero" id="kpiPedidosTotal">0 <small>pedidos</small></div>
                <div class="kpi-subinfo" id="kpiPedidosStatusBreakdown">0 abertos · 0 em produção · 0 prontos</div>
            </div>
            <div class="kpi-rodape-fin">
                <div><span>Em Carteira:</span> <strong id="kpiPedidosValorCarteira">R$ 0,00</strong></div>
                <div><span>Faturado:</span> <b id="kpiPedidosValorEntregue">R$ 0,00</b></div>
            </div>
        </div>

        <!-- KPI 4: SAÚDE & URGÊNCIA OPERACIONAL -->
        <div class="card dash-kpi-card card-kpi-alerta">
            <div class="kpi-topo">
                <div class="kpi-icone-box">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M13 2L3 14h9l-1 8 10-12h-9l1-8z"/></svg>
                </div>
                <span class="kpi-tag-status perigo" id="kpiPedidosAtrasadosTag">0 atrasados</span>
            </div>
            <div class="kpi-corpo">
                <span class="kpi-rotulo">ATENÇÃO IMEDIATA</span>
                <div class="kpi-numero" id="kpiPedidosUrgentes">0 <small>críticos</small></div>
                <div class="kpi-subinfo" id="kpiPedidosUrgentesTexto">Pedidos atrasados ou com entrega em até 3 dias</div>
            </div>
            <div class="kpi-rodape-fin">
                <div><span>Ticket Médio:</span> <strong id="kpiTicketMedio">R$ 0,00</strong></div>
                <div><span>Lucro Estocado:</span> <b id="kpiLucroPotencial">R$ 0,00</b></div>
            </div>
        </div>
    </div>

    <!-- Linha de Ação Rápida / Resumo da Carteira em Barra Visual -->
    <div class="card dash-barra-status-card" style="margin-bottom: 24px; padding: 16px 20px;">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:10px;">
            <div style="display:flex; align-items:center; gap:8px;">
                <strong>📊 Distribuição da Carteira de Pedidos:</strong>
                <span style="font-size:12px; color:var(--text-3);" id="dashResumoGeralPedidos">0 pedidos cadastrados</span>
            </div>
            <div id="dashLegendaPedidos" style="display:flex; gap:14px; font-size:12px; flex-wrap:wrap;"></div>
        </div>
        <div class="dash-progresso-trilho" id="dashTrilhoPedidos"></div>
    </div>

    <!-- SEÇÃO 1: PRODUTOS PRONTOS (QUAIS E QUANTIDADES) -->
    <section class="card card-lista" style="margin-bottom: 24px;">
        <div class="card-titulo" style="padding: 16px 20px 14px; border-bottom: 1px solid var(--border); margin-bottom: 0; display: flex; justify-content: space-between; align-items: center; gap: 14px; flex-wrap: wrap;">
            <div style="flex: 1; min-width: 260px;">
                <h3 style="margin: 0 0 2px 0; font-size: 16px; display: flex; align-items: center; gap: 8px;">
                    <span>📦</span> Produtos Prontos em Estoque &amp; Disponibilidade
                </h3>
                <p style="margin: 0; font-size: 12.5px; color: var(--text-3);">
                    Detalhamento dos produtos finalizados disponíveis para entrega imediata e demanda pendente.
                </p>
            </div>
            <div style="display: flex; align-items: center; gap: 8px; flex-shrink: 0;">
                <div style="position: relative; display: inline-flex; align-items: center; width: 210px;">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" style="position: absolute; left: 10px; width: 14px; height: 14px; color: var(--muted); pointer-events: none;"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                    <input type="search" id="buscaProdutosProntos" placeholder="Buscar produto…" style="width: 100%; height: 34px; padding-left: 30px; font-size: 12.5px; margin: 0;">
                </div>
                <select id="filtroModoEstoque" style="height: 34px; font-size: 12px; padding: 0 8px; width: 195px; margin: 0;">
                    <option value="apenas_prontos">Estoque Pronto (&gt; 0)</option>
                    <option value="todos">Todos os Produtos</option>
                    <option value="zerados">Sem Estoque (Zerados)</option>
                </select>
            </div>
        </div>

        <div class="tabela-rolagem">
            <table>
                <thead>
                    <tr>
                        <th>Produto</th>
                        <th>Estrutura</th>
                        <th class="num">Estoque Pronto</th>
                        <th class="num">Custo Base</th>
                        <th class="num">Preço Venda</th>
                        <th class="num">Margem Unitária</th>
                        <th class="num">Total em Estoque</th>
                        <th class="num">Demanda Aberta</th>
                        <th class="num">Ação</th>
                    </tr>
                </thead>
                <tbody id="tabelaProdutosProntos"></tbody>
            </table>
        </div>
        <div class="rodape-lista" id="rodapeProdutosProntos"></div>
    </section>

    <!-- SEÇÃO 2: FILAMENTOS CADASTRADOS & GESTÃO DE ESTOQUE/VALOR MÉDIO -->
    <div class="dash-duas-colunas" style="display: grid; grid-template-columns: 1.35fr 1fr; gap: 20px; margin-bottom: 24px;">
        <section class="card card-lista">
            <div class="card-titulo" style="padding: 16px 20px 12px; border-bottom: 1px solid var(--border);">
                <div>
                    <h3 style="margin: 0 0 2px 0; font-size: 16px; display: flex; align-items: center; gap: 8px;">
                        <span>🧵</span> Filamentos Cadastrados &amp; Custo Médio
                    </h3>
                    <p style="margin: 0; font-size: 12.5px; color: var(--text-3);">
                        Estoque por cor, carretéis disponíveis e valor médio ponderado por kg.
                    </p>
                </div>
                <a href="filamentos.php" class="botao secundario pequeno">Gerenciar Filamentos ↗</a>
            </div>

            <div class="tabela-rolagem" style="max-height: 340px; overflow-y: auto;">
                <table>
                    <thead>
                        <tr>
                            <th>Cor / Material</th>
                            <th>Marca / Tipo</th>
                            <th class="num">Estoque</th>
                            <th class="num">Preço Médio/kg</th>
                            <th class="num">Patrimônio</th>
                            <th>Situação</th>
                        </tr>
                    </thead>
                    <tbody id="tabelaFilamentosDash"></tbody>
                </table>
            </div>
            <div class="rodape-lista" id="rodapeFilamentosDash"></div>
        </section>

        <!-- SEÇÃO 3: PEDIDOS CRÍTICOS & DECISÃO IMEDIATA -->
        <section class="card card-lista">
            <div class="card-titulo" style="padding: 16px 20px 12px; border-bottom: 1px solid var(--border);">
                <div>
                    <h3 style="margin: 0 0 2px 0; font-size: 16px; display: flex; align-items: center; gap: 8px;">
                        <span>⚡</span> Fila Crítica &amp; Decisões Rápidas
                    </h3>
                    <p style="margin: 0; font-size: 12.5px; color: var(--text-3);">
                        Pedidos com prazo vencido ou entrega imediata que demandam atenção da gestão.
                    </p>
                </div>
                <a href="pedidos.php" class="botao secundario pequeno">Ver Pedidos ↗</a>
            </div>

            <div class="tabela-rolagem" style="max-height: 340px; overflow-y: auto;">
                <table>
                    <thead>
                        <tr>
                            <th>Pedido</th>
                            <th>Cliente</th>
                            <th>Prazo</th>
                            <th class="num">Valor</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody id="tabelaPedidosCriticos"></tbody>
                </table>
            </div>
            <div class="rodape-lista" id="rodapePedidosCriticos"></div>
        </section>
    </div>
</main>

<?php require __DIR__ . '/includes/modal_custos.php'; ?>

<script src="assets/js/custos-produto.js?v=<?= filemtime(__DIR__ . '/assets/js/custos-produto.js') ?>"></script>
<script src="assets/js/dashboard.js?v=<?= filemtime(__DIR__ . '/assets/js/dashboard.js') ?>"></script>
<?php require __DIR__ . '/includes/footer.php'; ?>
