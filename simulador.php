<?php
require_once __DIR__ . '/includes/auth.php';
$usuario = exigirLoginPagina();
$paginaAtual = 'simulador.php';
$tituloPagina = 'Simulador';
$subtituloPagina = 'Quando cada pedido fica pronto, repartindo entre as impressoras. Nada é gravado.';
require __DIR__ . '/includes/header.php';
?>

<main class="sim">
    <div class="card sim-entrada">
        <div class="linha">
            <div class="sim-curto">
                <label for="simInicio">Começo impressões a partir de</label>
                <input type="time" id="simInicio" value="08:00">
            </div>
            <div class="sim-curto">
                <label for="simFim">até</label>
                <input type="time" id="simFim" value="22:00">
            </div>
        </div>
        <p class="sub-linha">Uma impressão só começa nesse horário, mas pode terminar de madrugada.</p>

        <h3 class="sim-titulo">E se eu aceitar…</h3>
        <div class="linha">
            <div>
                <label for="simProduto">Produto</label>
                <select id="simProduto"><option value="">Nenhum (só os pedidos de agora)</option></select>
            </div>
            <div class="sim-curto">
                <label for="simQtd">Quantidade</label>
                <input type="text" inputmode="numeric" id="simQtd" value="1">
            </div>
            <div class="sim-curto">
                <label for="simEntrega">Para o dia (opcional)</label>
                <input type="date" id="simEntrega">
            </div>
        </div>
        <div class="sim-acoes"><button type="button" class="primario" id="simRodar">Simular</button></div>
    </div>

    <div id="simAvisos"></div>

    <section>
        <h3 class="sim-titulo">Pedidos</h3>
        <div id="simPedidos" class="sim-lista"><p class="sub-linha">Clique em Simular.</p></div>
    </section>

    <section>
        <h3 class="sim-titulo">Impressoras</h3>
        <div id="simImpressoras" class="sim-imps"></div>
    </section>
</main>

<script src="assets/js/simulador.js?v=<?= @filemtime(__DIR__ . '/assets/js/simulador.js') ?>"></script>
<?php require __DIR__ . '/includes/footer.php'; ?>
