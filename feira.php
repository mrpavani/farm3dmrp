<?php
require_once __DIR__ . '/includes/auth.php';
$usuario = exigirLoginPagina();
$paginaAtual = 'feira.php';
$tituloPagina = 'Feira';
$subtituloPagina = 'O que vai para a feira e o que voltou.';
require __DIR__ . '/includes/header.php';
?>

<main class="fei">
    <div class="card fei-levar">
        <h3 class="fei-titulo">Levar para a feira</h3>
        <div class="linha">
            <div class="fei-curto">
                <label for="feiData">Data</label>
                <input type="date" id="feiData">
            </div>
            <div>
                <label for="feiNome">Nome da feira</label>
                <input type="text" id="feiNome" maxlength="200" placeholder="Ex.: Benedito Calixto">
            </div>
            <div>
                <label for="feiLocal">Local</label>
                <input type="text" id="feiLocal" maxlength="200" placeholder="Ex.: Praça Benedito Calixto, Pinheiros">
            </div>
        </div>
        <div id="feiItens" class="fei-itens"></div>
        <div class="fei-acoes">
            <button type="button" class="secundario" id="feiMaisItem">+ item</button>
            <button type="button" class="primario" id="feiLevar">Levar</button>
        </div>
        <p class="sub-linha" id="feiSemDisp" hidden>Nada disponível para levar. Conte o estoque em Cores e contagem.</p>
    </div>

    <section>
        <h3 class="fei-titulo">Feiras abertas</h3>
        <div id="feiAbertas" class="fei-lista"></div>
    </section>

    <section>
        <h3 class="fei-titulo">Feiras passadas</h3>
        <div id="feiPassadas" class="fei-lista"></div>
    </section>
</main>

<script src="assets/js/feira.js?v=<?= @filemtime(__DIR__ . '/assets/js/feira.js') ?>"></script>
<?php require __DIR__ . '/includes/footer.php'; ?>
