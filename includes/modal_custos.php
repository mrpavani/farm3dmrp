<?php // Janela de custos e preços do produto (onda 2). Usada por produtos.php e dashboard.php; o JS é assets/js/custos-produto.js. ?>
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

                        <div class="campo-custo">
                            <label for="custosProdMinutos" title="Montagem, lixa, pintura: tempo de mão por unidade">Montagem e acabamento (min)</label>
                            <div class="input-com-unidade">
                                <input type="number" id="custosProdMinutos" min="0" step="1" placeholder="0" value="0" inputmode="numeric">
                                <span class="unidade">min</span>
                            </div>
                        </div>

                        <div class="campo-custo">
                            <label for="custosProdRevendaPct">Revenda sobre o custo (%)</label>
                            <div class="input-com-unidade">
                                <input type="number" id="custosProdRevendaPct" min="0" step="1" placeholder="padrão" inputmode="decimal">
                                <span class="unidade">%</span>
                            </div>
                            <small id="custosDicaRevenda" class="prod-dica-campo" style="display:block;font-size:11px;color:var(--text-3);margin-top:3px;">Vazio usa o padrão das Configurações.</small>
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
                                <span>🖨️ Máquina:</span>
                                <b id="custosResumoMaquina">R$ 0,00</b>
                            </div>
                            <div class="resumo-linha">
                                <span>✋ Mão de obra:</span>
                                <b id="custosResumoMaoObra">R$ 0,00</b>
                            </div>
                            <div class="resumo-linha">
                                <span>📦 Embalagem:</span>
                                <b id="custosResumoEmbalagem">R$ 0,00</b>
                            </div>
                            <div class="resumo-linha">
                                <span>⚡ Outros Custos:</span>
                                <b id="custosResumoOutros">R$ 0,00</b>
                            </div>
                            <div class="resumo-linha">
                                <span id="custosRotuloFalhas">🧯 Falhas:</span>
                                <b id="custosResumoFalhas">R$ 0,00</b>
                            </div>
                            <div class="resumo-linha destaque-custo">
                                <span>💼 Custo:</span>
                                <b id="custosResumoCustoTotal">R$ 0,00</b>
                            </div>
                            <div class="resumo-linha destaque-margem">
                                <span>📈 Lucro Estimado:</span>
                                <b id="custosResumoValorMargem">+ R$ 0,00</b>
                            </div>
                        </div>

                        <div class="prod-bloco-preco-final cus-preco">
                            <label for="custosProdPreco">PREÇO ONLINE <small>(os pedidos usam este)</small></label>
                            <div class="input-preco-destaque">
                                <span class="moeda-grande">R$</span>
                                <input type="number" id="custosProdPreco" min="0" step="0.01" placeholder="0,00" inputmode="decimal">
                            </div>
                            <div class="cus-sugerido">Sugerido <b id="custosSugOnline">R$ 0,00</b>
                                <button type="button" id="btnCustosRecalcular" class="secundario pequeno" data-usar="online">Usar sugerido</button>
                            </div>
                        </div>
                        <div class="cus-precos-extra">
                            <div class="cus-preco">
                                <label for="custosProdPrecoFeira">Feira</label>
                                <input type="number" id="custosProdPrecoFeira" min="0" step="0.01" placeholder="vazio usa o sugerido" inputmode="decimal">
                                <div class="cus-sugerido">Sugerido <b id="custosSugFeira">R$ 0,00</b>
                                    <button type="button" class="secundario pequeno" data-usar="feira">Usar sugerido</button>
                                </div>
                            </div>
                            <div class="cus-preco">
                                <label for="custosProdPrecoRevenda">Revenda</label>
                                <input type="number" id="custosProdPrecoRevenda" min="0" step="0.01" placeholder="vazio usa o sugerido" inputmode="decimal">
                                <div class="cus-sugerido">Sugerido <b id="custosSugRevenda">R$ 0,00</b>
                                    <button type="button" class="secundario pequeno" data-usar="revenda">Usar sugerido</button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div id="custosAvisos" class="cus-avisos" hidden></div>
                <div class="cus-bloco">
                    <h4>Máquina</h4>
                    <ul id="custosMaquinaLinhas" class="cus-linhas"></ul>
                </div>
                <div class="cus-bloco">
                    <h4>Só cabe em</h4>
                    <p class="sub-linha">Nada marcado = cabe em todas as impressoras ativas. A máquina recalcula depois de salvar.</p>
                    <div id="custosSoCabe" class="cus-socabe"></div>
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

