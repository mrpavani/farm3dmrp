<?php
require_once __DIR__ . '/includes/auth.php';
$usuario = exigirLoginPagina();
$paginaAtual = 'orcamento.php';
$tituloPagina = 'Orçamento';
$subtituloPagina = 'Quanto custa e quanto cobrar, sem guardar nada.';
require __DIR__ . '/includes/header.php';
?>

<main class="orc">
    <div id="msg" aria-live="polite"></div>

    <div class="card orc-entrada">
        <div class="linha">
            <div>
                <label for="orcProduto">Produto</label>
                <select id="orcProduto"><option value="">Peça nova (digitar)</option></select>
            </div>
            <div class="orc-curto">
                <label for="orcQtd">Quantidade</label>
                <input type="text" inputmode="numeric" id="orcQtd" value="1">
            </div>
        </div>

        <h3 class="orc-titulo">Cores (gramas de 1 unidade)</h3>
        <div id="orcLinhas" class="orc-linhas"></div>
        <button type="button" class="secundario" id="orcMaisCor">+ cor</button>
        <datalist id="orcCores"></datalist>

        <div class="linha">
            <div class="orc-curto">
                <label for="orcHoras">Tempo de 1 un. (horas)</label>
                <input type="text" inputmode="numeric" id="orcHoras" value="0">
            </div>
            <div class="orc-curto">
                <label for="orcMin">minutos</label>
                <input type="text" inputmode="numeric" id="orcMin" value="0">
            </div>
        </div>

        <div class="linha">
            <div class="orc-curto">
                <label for="orcMargem">Margem %</label>
                <input type="text" inputmode="decimal" id="orcMargem" value="100">
            </div>
            <div>
                <label for="orcTaxa">Taxa %</label>
                <div class="orc-taxa">
                    <input type="text" inputmode="decimal" id="orcTaxa" value="4,99">
                    <div class="orc-atalhos" id="orcAtalhos" role="group" aria-label="Atalhos de taxa"></div>
                </div>
            </div>
        </div>

        <div class="linha">
            <div class="orc-curto">
                <label for="orcEmbalagem">Embalagem R$</label>
                <input type="text" inputmode="decimal" id="orcEmbalagem" value="0">
            </div>
            <div class="orc-curto">
                <label for="orcOutros">Outros R$</label>
                <input type="text" inputmode="decimal" id="orcOutros" value="0">
            </div>
            <div class="orc-curto">
                <label for="orcHora">Impressora R$/hora</label>
                <input type="text" inputmode="decimal" id="orcHora" value="0">
            </div>
        </div>
    </div>

    <div class="card orc-resultado" id="orcResultado" aria-live="polite">
        <p class="sub-linha">Preencha as gramas para ver o orçamento.</p>
    </div>
</main>

<script src="assets/js/orcamento.js?v=<?= @filemtime(__DIR__ . '/assets/js/orcamento.js') ?>"></script>
<?php require __DIR__ . '/includes/footer.php'; ?>
