<?php
require_once __DIR__ . '/includes/auth.php';
$usuario = exigirAdminPagina();
$paginaAtual = 'configuracoes.php';
$tituloPagina = 'Configurações';
$subtituloPagina = 'Taxas, hora de trabalho e impressoras que entram no custo.';
require __DIR__ . '/includes/header.php';
?>

<main class="cfg">
    <div class="card cfg-cartao">
        <h3 class="cfg-titulo">Custos e taxas</h3>
        <div class="cfg-campos">
            <div><label for="cfg_taxa_mp_pct">Taxa do Mercado Pago (%)</label><input type="text" inputmode="decimal" id="cfg_taxa_mp_pct"></div>
            <div><label for="cfg_taxa_maquininha_pct">Taxa da maquininha (%)</label><input type="text" inputmode="decimal" id="cfg_taxa_maquininha_pct"></div>
            <div><label for="cfg_margem_falhas_pct">Margem de falhas (%)</label><input type="text" inputmode="decimal" id="cfg_margem_falhas_pct"></div>
            <div><label for="cfg_valor_hora_trabalho">Valor da hora de trabalho (R$)</label><input type="text" inputmode="decimal" id="cfg_valor_hora_trabalho"></div>
            <div><label for="cfg_revenda_pct">Revenda sobre o custo (%)</label><input type="text" inputmode="decimal" id="cfg_revenda_pct"></div>
            <div><label for="cfg_rateio_feira_padrao">Rateio da feira por peça (R$)</label><input type="text" inputmode="decimal" id="cfg_rateio_feira_padrao"></div>
            <div>
                <label for="cfg_arredondar_revenda">Arredondar revenda</label>
                <select id="cfg_arredondar_revenda">
                    <option value="nenhum">Não arredondar</option>
                    <option value="inteiro">Para cima, inteiro</option>
                    <option value="meio">Para cima, R$ 0,50</option>
                    <option value="noventa">Para cima, final ,90</option>
                </select>
            </div>
        </div>
        <p class="sub-linha">Mudar estes valores não troca nenhum preço já gravado.</p>
        <div class="cfg-acoes"><button type="button" class="primario" id="cfgSalvarParametros">Salvar</button></div>
    </div>

    <div class="card cfg-cartao">
        <h3 class="cfg-titulo">Impressoras</h3>
        <p class="sub-linha">O custo por hora soma energia e desgaste. Quando uma peça cabe em mais de uma impressora, o custo usa a mais cara.</p>
        <div id="cfgImpressoras" class="cfg-impressoras"></div>
        <div class="cfg-acoes"><button type="button" class="secundario" id="cfgNovaImpressora">+ Nova impressora</button></div>
    </div>
</main>

<script src="assets/js/configuracoes.js?v=<?= @filemtime(__DIR__ . '/assets/js/configuracoes.js') ?>"></script>
<?php require __DIR__ . '/includes/footer.php'; ?>
