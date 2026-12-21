<?php
require_once __DIR__ . '/includes/auth.php';
$usuario = exigirLoginPagina();
$paginaAtual = 'produtos.php';
$tituloPagina = 'Produtos';
$subtituloPagina = 'Catálogo de produtos disponíveis para pedidos e fabricação.';
require __DIR__ . '/includes/header.php';
?>

<main>
    <div id="msg" aria-live="polite"></div>

    <div class="barra-lista">
        <label class="busca">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
            <input type="search" id="busca" placeholder="Buscar por nome ou descrição…" aria-label="Buscar produtos">
        </label>

        <select id="filtroTipo" aria-label="Filtrar por tipo de produto" style="min-width: 220px;">
            <option value="">Todos os tipos</option>
            <option value="simples">🔹 Simples (peça única)</option>
            <option value="composto">🧩 Composto (montagem de peças)</option>
            <option value="componente">⚙️ Peça Avulsa / Componente</option>
        </select>

        <a href="relatorios.php#planejador" class="botao secundario" style="text-decoration:none;white-space:nowrap;" title="Planejar grandes quantidades com múltiplos produtos e ver consumo total de filamento por cor">
            <span style="font-size:15px;">🎪</span> Planejar Lote / Evento
        </a>

        <a href="dashboard.php" class="botao secundario" style="text-decoration:none;white-space:nowrap;" title="Ver visão geral de produtos prontos, filamentos e pedidos para tomada de decisões">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="width:16px;height:16px;"><rect width="7" height="9" x="3" y="3" rx="1"/><rect width="7" height="5" x="14" y="3" rx="1"/><rect width="7" height="9" x="14" y="12" rx="1"/><rect width="7" height="5" x="3" y="16" rx="1"/></svg>
            Painel Gerencial
        </a>

        <button type="button" id="btnNovo">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M12 5v14M5 12h14"/></svg>
            Novo produto
        </button>
    </div>

    <section class="card card-lista">
        <div class="tabela-rolagem">
            <table>
                <thead>
                    <tr>
                        <th style="width: 48px; text-align: center;">Foto</th>
                        <th>Produto</th>
                        <th class="num">Estoque</th>
                        <th class="num">Pedidos</th>
                        <th class="num">Ações</th>
                    </tr>
                </thead>
                <tbody id="tabelaProdutos"></tbody>
            </table>
        </div>
        <div class="rodape-lista" id="rodape"></div>
    </section>
</main>

<div id="modalProduto" class="modal" hidden>
    <div class="card modal-caixa modal-produto-eng" role="dialog" aria-modal="true" aria-labelledby="prodTituloModal">
        <form id="formProduto" autocomplete="off" novalidate>
            <!-- Cabeçalho Fixo -->
            <div class="modal-cabecalho">
                <div class="prod-modal-head-info">
                    <div class="prod-icone-circulo">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/><path d="M3.3 7 12 12l8.7-5M12 22V12"/></svg>
                    </div>
                    <div>
                        <h2 id="prodTituloModal">Novo produto</h2>
                        <p class="modal-sub" id="prodSubModal">Cadastre especificações técnicas, filamento, cores e precificação dinâmica.</p>
                    </div>
                </div>
                <button type="button" class="btn-icone" data-fechar-modal aria-label="Fechar">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M18 6 6 18M6 6l12 12"/></svg>
                </button>
            </div>

            <!-- Corpo Rolável com Grid Inteligente -->
            <div class="modal-corpo prod-modal-corpo">
                <!-- Seção 1: Identificação & Parâmetros Base -->
                <div class="prod-form-secao">
                    <div class="prod-secao-titulo">
                        <span>1</span>
                        <h3>Identificação do Produto</h3>
                    </div>

                    <div class="prod-foto-e-nome-wrap" style="display: flex; gap: 14px; align-items: flex-start; margin-bottom: 12px;">
                        <div style="flex: none; display: flex; flex-direction: column; align-items: center; gap: 4px;">
                            <label style="margin: 0; font-size: 12px; font-weight: 600;">Foto</label>
                            <div id="prodFotoPreview" class="prod-foto-preview" style="width: 72px; height: 72px; border-radius: 10px; background: var(--surface-3); border: 1px dashed var(--border); display: flex; align-items: center; justify-content: center; overflow: hidden; cursor: pointer; position: relative;" title="Clique para enviar a foto do produto">
                                <span style="font-size: 22px; color: var(--text-3);">📷</span>
                            </div>
                            <input type="hidden" id="prodFoto" value="">
                            <div style="display: flex; gap: 4px; justify-content: center;">
                                <button type="button" class="secundario pequeno" id="btnUploadFotoProdModal" style="padding: 2px 8px; font-size: 11px;">Enviar</button>
                                <button type="button" class="secundario pequeno perigo" id="btnRemoverFotoProdModal" style="padding: 2px 6px; font-size: 11px; display: none;" title="Remover foto">✕</button>
                            </div>
                        </div>
                        <div style="flex: 1; display: flex; flex-direction: column; gap: 8px;">
                            <div class="prod-grid-topo" style="margin: 0;">
                                <div class="campo-nome">
                                    <label for="prodNome">Nome do Produto <span class="obrigatorio">*</span></label>
                                    <input type="text" id="prodNome" maxlength="150" required placeholder="Ex.: Helicóptero, Suporte Articulado, Vaso...">
                                </div>
                                <div class="campo-tipo">
                                    <label for="prodTipo">Estrutura do Produto <span class="obrigatorio">*</span></label>
                                    <select id="prodTipo">
                                        <option value="simples" selected>🔹 Produto Simples (Peça única, monocor ou multicor)</option>
                                        <option value="composto">🧩 Produto Composto (Montagem de Peças / Componentes)</option>
                                        <option value="componente">⚙️ Peça Avulsa / Reposição</option>
                                    </select>
                                    <div id="prodTipoExplicacao" class="prod-tipo-dica"></div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="prod-grid-status">
                        <div id="blocoEstoqueInicial">
                            <label for="prodEstoque">Estoque Inicial (un)</label>
                            <input type="number" id="prodEstoque" min="0" step="1" placeholder="0" inputmode="numeric">
                        </div>
                        <div id="blocoAjustarEstoque" hidden>
                            <label>Estoque pronto (livre)</label>
                            <div id="ajEstoqueResumo" class="prod-tipo-dica">Carregando…</div>
                            <button type="button" class="secundario" id="btnAbrirAjuste">Ajustar estoque</button>
                            <div id="ajEstoqueForm" hidden style="margin-top:8px;display:grid;gap:6px">
                                <select id="ajVariante" aria-label="Cor"></select>
                                <input type="number" id="ajSaldo" min="0" step="1" inputmode="numeric" placeholder="Saldo contado" aria-label="Novo saldo livre">
                                <input type="text" id="ajMotivo" maxlength="200" placeholder="Motivo (ex.: contagem de dezembro)" aria-label="Motivo do ajuste">
                                <button type="button" class="primario" id="btnConfirmarAjuste">Gravar ajuste</button>
                            </div>
                        </div>
                        <div>
                            <label for="prodAtivo">Status</label>
                            <select id="prodAtivo">
                                <option value="1">Ativo (visível para pedidos)</option>
                                <option value="0">Inativo</option>
                            </select>
                        </div>
                        <div>
                            <div class="rotulo-com-badge">
                                <label for="prodPeso">Filamento Total (g) <span class="obrigatorio">*</span></label>
                                <span id="tagOrigemPeso" class="badge-origem-soma">🔒 Soma</span>
                            </div>
                            <div class="input-com-unidade">
                                <input type="number" id="prodPeso" min="0" step="0.1" placeholder="45.0" inputmode="decimal">
                                <span class="unidade">g</span>
                            </div>
                            <small id="dicaProdPeso" class="prod-dica-campo"></small>
                        </div>
                        <div>
                            <div class="rotulo-com-badge">
                                <label for="prodTempo">Tempo de Impressão (1 un)</label>
                                <span id="tagOrigemTempo" class="badge-origem-soma">🔒 Soma</span>
                            </div>
                            <input type="text" id="prodTempo" placeholder="HH:mm:ss (ex.: 01:30:00)">
                            <small id="dicaProdTempo" class="prod-dica-campo"></small>
                        </div>
                    </div>
                </div>

                <!-- Seção 2A: Cores / Multicor (Simples) -->
                <div id="boxMulticorProduto" class="prod-card-multicor">
                    <div class="prod-multicor-header">
                        <label class="prod-toggle-label">
                            <input type="checkbox" id="checkProdMulticor">
                            <span class="prod-toggle-texto">
                                <strong>🎨 Produto Multicor (troca de cor na impressão / AMS)</strong>
                                <small>Habilite para cadastrar o consumo de filamento por cada cor.</small>
                            </span>
                        </label>
                        <span id="resumoCoresProdBadge" class="prod-badge-resumo"></span>
                    </div>
                    <div id="conteudoMulticorProd" class="prod-multicor-corpo" style="display:none;">
                        <p class="prod-ajuda-texto">
                            💡 Cadastre cada cor utilizada e seu peso. O filamento total será calculado automaticamente (o tempo de impressão da peça é único e definido no campo acima):
                        </p>
                        <div id="listaCoresProduto" class="prod-lista-cores"></div>
                        <button type="button" id="btnAdicionarCorProd" class="secundario pequeno">+ Adicionar Cor</button>
                    </div>
                </div>

                <!-- Seção 2B: Peças do Produto (Composto) -->
                <div id="boxPecasProduto" class="prod-card-pecas" style="display:none;">
                    <div class="prod-pecas-header">
                        <div>
                            <strong>🧩 Composição de Peças (Ficha Técnica)</strong>
                            <span id="resumoPecasProdBadge" class="prod-badge-resumo">0 peça(s)</span>
                        </div>
                        <button type="button" id="btnAbrirFichaCompletaModalProd" class="secundario pequeno" style="display:none;" title="Abrir Ficha Técnica completa">Abrir Ficha Completa ↗</button>
                    </div>
                    <p class="prod-ajuda-texto">
                        O tempo de impressão e o filamento gasto deste produto são a <b>soma das peças cadastradas</b> abaixo:
                    </p>
                    <div id="listaPecasModalProd" class="prod-lista-pecas"></div>
                    <button type="button" id="btnAdicionarPecaModalProd" class="secundario pequeno">+ Adicionar Peça</button>
                </div>

                <!-- Seção 2: Precificação & Custos -->
                <div class="prod-form-secao">
                    <div class="prod-secao-titulo">
                        <span>2</span>
                        <h3>Precificação &amp; Valores</h3>
                    </div>
                    <div style="display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap;background:var(--surface-2);border:1px solid var(--border);border-radius:var(--radius-sm);padding:12px 16px;">
                        <div style="flex:1;min-width:180px;">
                            <label for="prodPreco" style="margin:0 0 4px 0;font-weight:600;">Preço de Venda (R$) <span class="obrigatorio">*</span></label>
                            <div class="input-com-unidade">
                                <span class="moeda">R$</span>
                                <input type="number" id="prodPreco" class="com-moeda" min="0" step="0.01" placeholder="0,00" inputmode="decimal" required style="font-weight:700;font-size:15px;">
                            </div>
                            <div id="prodPrecoSugeridoCaixa" hidden style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-top:6px;font-size:12px;color:var(--text-2);">
                                <span>Sugerido pelo custo: <b id="prodPrecoSugerido">R$ 0,00</b></span>
                                <button type="button" id="btnRecalcularPreco" class="secundario pequeno" title="Trocar o preço pelo sugerido (custo x margem)">Usar sugerido</button>
                            </div>
                        </div>
                        <div style="display:flex;flex-direction:column;gap:6px;flex:1.8;min-width:240px;">
                            <div id="resumoRapidoCustos" style="font-size:12px;color:var(--text-2);line-height:1.4;">
                                Custo Filamento: <b id="prodResumoRapidoFil">R$ 0,00</b> · Custo Base: <b id="prodResumoRapidoTotal">R$ 0,00</b> · Margem: <b id="prodResumoRapidoMargem">100%</b>
                            </div>
                            <button type="button" id="btnAbrirCustosDoProduto" class="secundario pequeno" style="align-self:flex-start;display:inline-flex;align-items:center;gap:6px;font-weight:600;">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="width:14px;height:14px;"><circle cx="12" cy="12" r="10"/><path d="M16 8h-6a2 2 0 1 0 0 4h4a2 2 0 1 1 0 4H8"/><path d="M12 18V6"/></svg>
                                Abrir Calculadora de Custos &amp; Margem ↗
                            </button>
                        </div>
                    </div>

                    <!-- Campos ocultos mantidos para compatibilidade de submit no cadastro -->
                    <input type="hidden" id="prodTemEmbalagem" value="0">
                    <input type="hidden" id="prodValorEmbalagem" value="0.00">
                    <input type="hidden" id="prodValorOutros" value="0.00">
                    <input type="hidden" id="prodMargemLucro" value="100">
                    <input type="hidden" id="prodCustoFilamento" value="0.00">
                </div>

                <!-- Seção 3: Descrição Técnica -->
                <div class="prod-form-secao" style="margin-bottom: 0;">
                    <label for="prodDescricao" style="margin-top: 0;">Descrição Técnica &amp; Observações</label>
                    <textarea id="prodDescricao" rows="2" placeholder="Material recomendado, bico 0.4mm, preenchimento, instruções de acabamento..."></textarea>
                </div>
            </div>

            <!-- Rodapé Fixo -->
            <div class="modal-rodape">
                <button type="button" class="secundario" data-fechar-modal>Cancelar</button>
                <button type="submit" id="btnSalvarProduto" class="primario" style="font-weight: 700; padding: 0 20px;">Salvar Produto</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal Exclusivo: Custos & Formação de Preço de Venda -->
<div id="modalCustosProduto" class="modal" hidden>
    <div class="card modal-caixa modal-custos-eng" role="dialog" aria-modal="true" aria-labelledby="custosTituloModal">
        <!-- Cabeçalho -->
        <div class="modal-cabecalho">
            <div class="prod-modal-head-info">
                <div class="prod-icone-circulo" style="background: rgba(16, 185, 129, 0.1); color: #059669; border-color: rgba(16, 185, 129, 0.25);">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="12" cy="12" r="10"/><path d="M16 8h-6a2 2 0 1 0 0 4h4a2 2 0 1 1 0 4H8"/><path d="M12 18V6"/></svg>
                </div>
                <div>
                    <h2 id="custosTituloModal">Custos &amp; Formação de Preço de Venda</h2>
                    <p class="modal-sub" id="custosSubModal">Simule despesas, filamento pelo custo médio, embalagem e defina a margem de lucro.</p>
                </div>
            </div>
            <button type="button" class="btn-icone" data-fechar-modal aria-label="Fechar">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M18 6 6 18M6 6l12 12"/></svg>
            </button>
        </div>

        <!-- Corpo do Modal -->
        <div class="modal-corpo" style="padding: 16px 20px;">
            <div class="prod-card-precificacao" style="margin: 0; box-shadow: none;">
                <div class="prod-prec-topo">
                    <div class="prod-secao-titulo" style="margin: 0;">
                        <span style="background:var(--primary);color:#fff;">$</span>
                        <h3 id="custosProdNomeDestaque">Precificação do Produto</h3>
                    </div>
                    <span class="prod-tag-peps" id="custosTagOrigem">Calculadora pelo custo médio</span>
                </div>

                <div class="prod-prec-layout">
                    <!-- Lado Esquerdo: Parâmetros de Custo -->
                    <div class="prod-custos-grid">
                        <div class="campo-custo">
                            <div class="rotulo-com-badge">
                                <label for="custosProdPeso">Filamento Total (g) <span class="obrigatorio">*</span></label>
                                <span id="custosTagOrigemPeso" class="badge-origem-soma">🔒 Calculado</span>
                            </div>
                            <div class="input-com-unidade">
                                <input type="number" id="custosProdPeso" min="0" step="0.1" placeholder="0.0" inputmode="decimal">
                                <span class="unidade">g</span>
                            </div>
                            <small id="custosDicaProdPeso" class="prod-dica-campo" style="display:block;font-size:11px;color:var(--text-3);margin-top:3px;"></small>
                        </div>

                        <div class="campo-custo">
                            <label for="custosProdCustoFilamento">Custo Filamento (R$)</label>
                            <div class="input-com-unidade">
                                <span class="moeda">R$</span>
                                <input type="number" id="custosProdCustoFilamento" class="com-moeda" step="0.01" min="0" placeholder="0,00">
                            </div>
                        </div>

                        <div class="campo-custo">
                            <label for="custosProdTemEmbalagem">Embalagem?</label>
                            <div class="grupo-embalagem">
                                <select id="custosProdTemEmbalagem">
                                    <option value="0">Não</option>
                                    <option value="1">Sim</option>
                                </select>
                                <div id="custosBoxValorEmbalagem" style="display:none;" class="input-com-unidade">
                                    <span class="moeda">R$</span>
                                    <input type="number" id="custosProdValorEmbalagem" class="com-moeda" min="0" step="0.01" placeholder="2,50" value="0.00" inputmode="decimal">
                                </div>
                            </div>
                        </div>

                        <div class="campo-custo">
                            <label for="custosProdValorOutros" title="Gastos extras: energia, acabamento, fitas...">Outros Custos (R$)</label>
                            <div class="input-com-unidade">
                                <span class="moeda">R$</span>
                                <input type="number" id="custosProdValorOutros" class="com-moeda" min="0" step="0.01" placeholder="0,00" value="0.00" inputmode="decimal">
                            </div>
                        </div>

                        <div class="campo-custo campo-margem-inteira">
                            <div class="rotulo-margem">
                                <label for="custosProdMargemLucro">Margem de Lucro (%)</label>
                                <div class="atalhos-margem">
                                    <button type="button" onclick="definirMargemCustos(50)">50%</button>
                                    <button type="button" onclick="definirMargemCustos(100)">100%</button>
                                    <button type="button" onclick="definirMargemCustos(150)">150%</button>
                                    <button type="button" onclick="definirMargemCustos(200)">200%</button>
                                </div>
                            </div>
                            <div class="input-com-unidade">
                                <input type="number" id="custosProdMargemLucro" min="0" step="1" placeholder="100" value="100" inputmode="numeric">
                                <span class="unidade">%</span>
                            </div>
                        </div>
                    </div>

                    <!-- Lado Direito: Painel Financeiro & Preço de Venda -->
                    <div class="prod-painel-venda">
                        <div class="prod-resumo-financeiro">
                            <div class="resumo-linha">
                                <span>🧵 Filamento:</span>
                                <b id="custosResumoFilamento">R$ 0,00</b>
                            </div>
                            <div class="resumo-linha">
                                <span>📦 Embalagem:</span>
                                <b id="custosResumoEmbalagem">R$ 0,00</b>
                            </div>
                            <div class="resumo-linha">
                                <span>⚡ Outros Custos:</span>
                                <b id="custosResumoOutros">R$ 0,00</b>
                            </div>
                            <div class="resumo-linha destaque-custo">
                                <span>💼 Custo Total Base:</span>
                                <b id="custosResumoCustoTotal">R$ 0,00</b>
                            </div>
                            <div class="resumo-linha destaque-margem">
                                <span>📈 Lucro Estimado:</span>
                                <b id="custosResumoValorMargem">+ R$ 0,00</b>
                            </div>
                        </div>

                        <div class="prod-bloco-preco-final">
                            <label for="custosProdPreco">PREÇO FINAL DE VENDA SUGERIDO</label>
                            <div class="input-preco-destaque">
                                <span class="moeda-grande">R$</span>
                                <input type="number" id="custosProdPreco" min="0" step="0.01" placeholder="0,00" inputmode="decimal">
                            </div>
                            <button type="button" id="btnCustosRecalcular" class="btn-recalcular">
                                🔄 Recalcular Preço Sugerido
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Detalhamento de Filamento por Cor (Memória de Cálculo) -->
                <div id="custosBoxDetalhamentoPeps" style="margin-top:14px;border-top:1px solid var(--border);padding-top:10px;display:none;">
                    <details>
                        <summary style="font-size:12px;font-weight:700;color:var(--primary);cursor:pointer;user-select:none;">
                            🔍 Ver Memória de Cálculo por Cor
                        </summary>
                        <div class="tabela-rolagem" style="margin-top:8px;max-height:160px;overflow-y:auto;">
                            <table style="font-size:11.5px;">
                                <thead>
                                    <tr>
                                        <th>Cor</th>
                                        <th class="num">Consumo (g)</th>
                                        <th>Filamento Vinculado</th>
                                        <th class="num">Preço/kg</th>
                                        <th class="num">Custo Parcial</th>
                                    </tr>
                                </thead>
                                <tbody id="custosTabelaCorPeps"></tbody>
                            </table>
                        </div>
                    </details>
                </div>
            </div>
        </div>

        <!-- Rodapé do Modal de Custos -->
        <div class="modal-rodape">
            <button type="button" class="secundario" data-fechar-modal>Fechar</button>
            <button type="button" id="btnSalvarCustosModal" class="primario" style="font-weight:700;padding:0 22px;">
                💾 Salvar Precificação
            </button>
        </div>
    </div>
</div>

<!-- Modal de Ficha Técnica (BOM) & Diagnóstico de Montagem -->
<div id="modalComposicao" class="modal" hidden>
    <div class="card modal-caixa modal-extra-largo" role="dialog" aria-modal="true" aria-labelledby="bomTituloModal">
        <div class="modal-cabecalho">
            <div>
                <h2 id="bomTituloModal">Ficha Técnica & Montagem</h2>
                <p class="modal-sub" id="bomSubModal">Receita de componentes e cálculo de capacidade imediata.</p>
            </div>
            <button type="button" class="btn-icone" data-fechar-modal aria-label="Fechar">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M18 6 6 18M6 6l12 12"/></svg>
            </button>
        </div>

        <!-- Faixa de KPIs em Linha Compacta -->
        <div class="bom-kpi-strip" id="bomKpiStrip">
            <div class="bom-kpi-item destaque-verde" id="kpiCapacidadeBox">
                <span class="lbl">Capacidade Imediata</span>
                <div class="val" id="kpiCapacidadeQtd">0</div>
                <span id="kpiCapacidadeGargalo" style="font-size:11px;color:var(--text-3);">Estoque de peças</span>
            </div>
            <div class="bom-kpi-item">
                <span class="lbl">Estoque Pronto</span>
                <div class="val" id="kpiEstoquePronto">0</div>
                <span id="kpiEstoqueProntoSub" style="font-size:11px;color:var(--text-3);">Unidades finalizadas</span>
            </div>
            <div class="bom-kpi-item">
                <span class="lbl">Filamento / un</span>
                <div class="val" id="kpiPeso1un">0 g</div>
                <span id="kpiCores1un" style="font-size:11px;color:var(--text-3);">Soma das peças</span>
            </div>
            <div class="bom-kpi-item">
                <span class="lbl">Tempo / un</span>
                <div class="val" id="kpiTempo1un">00:00:00</div>
                <span style="font-size:11px;color:var(--text-3);">Produção de 1 un</span>
            </div>
        </div>

        <div class="modal-corpo">
            <!-- Aviso quando o produto for Simples (sem peças/BOM) -->
            <div id="bomAvisoProdutoSimples" style="display:none;margin-bottom:12px;"></div>

            <!-- Ações Rápidas: Montagem e Simulação em Linha Única -->
            <div class="bom-acoes-linha" id="bomSecaoMontarLinha">
                <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                    <strong>Montar agora:</strong>
                    <input type="number" id="qtdMontagemExecutar" min="1" value="1" style="width: 70px; height: 30px; text-align: center; margin: 0;">
                    <span style="color: var(--text-3); font-size: 12px;">un.</span>
                    <button type="button" id="btnExecutarMontagem" class="sucesso pequeno" style="min-height: 30px; padding: 0 12px; font-size: 12px;">
                        ⚒️ Montar e Baixar Peças
                    </button>
                </div>
                <div style="display: flex; align-items: center; gap: 8px;">
                    <span style="color: var(--text-2); font-size: 12.5px;">Simular meta:</span>
                    <input type="number" id="metaSimulacao" min="1" value="1" style="width: 64px; height: 30px; padding: 0 6px; text-align: center; margin: 0;">
                    <button type="button" id="btnRecalcularMeta" class="secundario pequeno" style="min-height: 30px; padding: 0 10px; font-size: 12px;">Simular</button>
                </div>
            </div>

            <!-- Painel de Previsão Futura da Meta -->
            <div id="painelPrevisaoMeta" style="background: var(--surface-2); border: 1px solid var(--border); border-radius: var(--radius-sm); padding: 8px 12px; margin-bottom: 10px; font-size: 12.5px; display: flex; flex-direction: column; gap: 4px;"></div>

            <!-- Tabela de Diagnóstico / Peças -->
            <div id="bomContainerTabelaPecas" class="tabela-rolagem" style="margin-bottom: 14px; max-height: 200px; overflow-y: auto; border: 1px solid var(--border); border-radius: var(--radius-sm);">
                <table>
                    <thead style="position: sticky; top: 0; z-index: 2;">
                        <tr>
                            <th style="width: 36px; text-align: center;">Foto</th>
                            <th>Peça / Componente</th>
                            <th>Cores e Filamento</th>
                            <th class="num">Qtd / un</th>
                            <th class="num">Peso (1 un)</th>
                            <th class="num">Tempo (1 un)</th>
                            <th class="num">Estoque</th>
                            <th class="num">Meta</th>
                            <th>Situação</th>
                        </tr>
                    </thead>
                    <tbody id="tabelaDiagnosticoBOM"></tbody>
                </table>
            </div>

            <!-- Editor da Ficha Técnica -->
            <details id="detalhesConfigurarBOM" style="border-top: 1px solid var(--border); padding-top: 10px; margin-top: 6px;" open>
                <summary id="sumarioConfigurarBOM" style="font-weight: 700; cursor: pointer; color: var(--primary); padding: 4px 0; font-size: 13px;">
                    ⚙️ Configurar Peças e Ficha Técnica
                </summary>
                <div style="margin-top: 8px;">
                    <!-- Barra com o Totalizador em Tempo Real -->
                    <div id="editorBOMResumoInstantaneo" style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;background:var(--surface-3);border:1px solid var(--border);padding:6px 12px;border-radius:var(--radius-sm);margin-bottom:8px;font-size:12px;">
                        <div>⏱️ <b>Tempo Total (1 un):</b> <span id="editorTempoTotal" style="font-weight:700;color:var(--primary);">00:00:00</span></div>
                        <div>⚖️ <b>Filamento Total (1 un):</b> <span id="editorPesoTotal" style="font-weight:700;color:var(--primary);">0 g</span></div>
                        <div id="editorCoresBadges" style="display:flex;gap:4px;flex-wrap:wrap;"></div>
                    </div>

                    <div class="lista-editor-bom" id="listaEditorBOM"></div>

                    <div style="display: flex; justify-content: space-between; align-items: center; margin-top: 10px;">
                        <button type="button" id="btnAdicionarLinhaBOM" class="secundario pequeno">
                            + Adicionar Peça
                        </button>
                        <button type="button" id="btnSalvarBOM" class="primario pequeno">
                            Salvar Ficha Técnica
                        </button>
                    </div>
                </div>
            </details>
        </div>

        <div class="modal-rodape">
            <button type="button" class="secundario" data-fechar-modal>Fechar</button>
        </div>
    </div>
</div>

<input type="file" id="inputFotoProdutoCadastro" accept="image/png,image/jpeg,image/webp" style="display:none;">
<input type="file" id="inputFotoPecaProdutos" accept="image/png,image/jpeg,image/webp" style="display:none;">
<datalist id="listaCoresFilamentosSugestoes"></datalist>

<script src="assets/js/produtos.js?v=<?= filemtime(__DIR__ . '/assets/js/produtos.js') ?>"></script>
<?php require __DIR__ . '/includes/footer.php'; ?>
