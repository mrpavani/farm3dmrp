<?php
require_once __DIR__ . '/includes/auth.php';
$usuario = exigirLoginPagina();
$paginaAtual = 'cores.php';
$tituloPagina = 'Cores e contagem';
$subtituloPagina = 'Diga as cores de cada produto, a receita de cada cor e quantas unidades há de cada uma.';
require __DIR__ . '/includes/header.php';
?>

<main>
    <div id="msg" aria-live="polite"></div>

    <div class="card cores-progresso">
        <div>
            <strong id="corResumo">Carregando…</strong>
            <span class="sub-linha" id="corResumoSub"></span>
        </div>
        <div class="cores-trilho" role="progressbar" aria-label="Produtos prontos" aria-valuemin="0" aria-valuemax="100" id="corTrilho"><span></span></div>
    </div>

    <div class="barra-lista">
        <input type="search" id="corBusca" class="busca" placeholder="Buscar produto…" aria-label="Buscar produto">
        <label class="cores-so-faltam"><input type="checkbox" id="corSoFaltam" checked> Só os que faltam</label>
        <button type="button" class="secundario" id="corBtnFila">Quem está esperando</button>
    </div>

    <div id="corLista" class="cores-lista"></div>
</main>

<div class="modal" id="modalCores" hidden>
    <div class="card modal-caixa modal-largo" role="dialog" aria-modal="true" aria-labelledby="corTitulo">
        <div class="modal-cabecalho">
            <div>
                <h2 id="corTitulo"></h2>
                <p class="modal-sub" id="corSub"></p>
            </div>
            <button type="button" class="btn-icone" id="corFechar" aria-label="Fechar">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M18 6 6 18M6 6l12 12"/></svg>
            </button>
        </div>
        <div class="modal-corpo">
            <div class="abas" id="corPassos" role="tablist"></div>
            <div id="corConteudo" class="cores-conteudo"></div>
        </div>
        <div class="modal-rodape" id="corRodape"></div>
    </div>
</div>

<datalist id="corSugestoes"></datalist>

<script src="assets/js/cores.js?v=<?= @filemtime(__DIR__ . '/assets/js/cores.js') ?>"></script>
<?php require __DIR__ . '/includes/footer.php'; ?>
