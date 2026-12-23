// Simulador: reparte o que falta imprimir entre as impressoras e mostra quando cada pedido fica pronto. Só leitura.
(function () {
    const $ = id => document.getElementById(id);
    const PREF = 'farm3d.simulador';

    const dataBR = iso => iso ? iso.slice(0, 10).split('-').reverse().join('/') : '';
    const quando = s => s ? `${dataBR(s)} ${s.slice(11, 16)}` : '—';
    const horas = seg => {
        const m = Math.round(seg / 60);
        return `${Math.floor(m / 60)}h${String(m % 60).padStart(2, '0')}`;
    };

    function situacao(p) {
        if (p.cortado) return '<span class="sim-tag sim-ruim">Conta incompleta (fila grande demais)</span>';
        if (p.sem_tempo) return '<span class="sim-tag sim-ruim">Falta tempo de impressão no cadastro</span>';
        if (p.atraso_antes !== undefined && p.atraso_dias > p.atraso_antes) {
            return `<span class="sim-tag sim-ruim">Passa a atrasar ${p.atraso_dias - p.atraso_antes} dia${p.atraso_dias - p.atraso_antes > 1 ? 's' : ''} se aceitar</span>`;
        }
        if (p.sem_lugar > 0) return `<span class="sim-tag sim-ruim">${p.sem_lugar} peça(s) sem impressora</span>`;
        if (!p.pronto) return '<span class="sim-tag">Nada a imprimir</span>';
        if (!p.entrega) return '<span class="sim-tag">Sem data</span>';
        return p.atraso_dias > 0
            ? `<span class="sim-tag sim-ruim">Atrasa ${p.atraso_dias} dia${p.atraso_dias > 1 ? 's' : ''}</span>`
            : '<span class="sim-tag sim-bom">No prazo</span>';
    }

    function desenhar(r) {
        const avisos = [...r.avisos];
        if (r.nao_cabe.length) avisos.push('Não cabe em nenhuma impressora ativa: ' + r.nao_cabe.map(n => `${n.titulo} · ${n.peca}`).join('; '));
        $('simAvisos').innerHTML = avisos.map(a => `<p class="aviso">${App.esc(a)}</p>`).join('');

        $('simPedidos').innerHTML = r.pedidos.length ? r.pedidos.map(p => `
            <div class="card sim-pedido${p.pedido_id === 0 ? ' sim-destaque' : ''}">
                <div class="sim-cab"><strong>${App.esc(p.titulo)}</strong>${situacao(p)}</div>
                <p class="sub-linha">${p.entrega ? 'Prometido ' + dataBR(p.entrega) + ' · ' : ''}Pronto previsto ${quando(p.pronto)} · ${p.trabalhos} impressão(ões)</p>
            </div>`).join('') : '<p class="sub-linha">Nenhum pedido com impressão pendente.</p>';

        $('simImpressoras').innerHTML = r.impressoras.map(i => `
            <div class="card sim-imp">
                <div class="sim-cab"><strong>${App.esc(i.nome)}</strong><span class="sub-linha">${horas(i.ocupado_segundos)} ocupada${i.fila.length ? ' · livre ' + quando(i.fila[i.fila.length - 1].fim) : ''}</span></div>
                ${i.fila.length ? `<ol class="sim-fila">${i.fila.map(f => `
                    <li${f.pedido_id === 0 ? ' class="sim-destaque"' : ''}><span>${quando(f.inicio)} → ${quando(f.fim)}</span> <span>${App.esc(f.peca)}</span> <span class="sub-linha">${App.esc(f.titulo)}</span></li>`).join('')}</ol>`
                    : '<p class="sub-linha">Livre.</p>'}
            </div>`).join('') || '<p class="sub-linha">Nenhuma impressora ativa.</p>';
    }

    async function rodar() {
        const botao = $('simRodar');
        if (botao.disabled) return;
        const corpo = { inicio: $('simInicio').value || '08:00', fim: $('simFim').value || '22:00' };
        localStorage.setItem(PREF, JSON.stringify({ inicio: corpo.inicio, fim: corpo.fim }));
        if ($('simProduto').value) {
            corpo.extra = { produto_id: Number($('simProduto').value), quantidade: $('simQtd').value.trim(), entrega: $('simEntrega').value };
        }
        botao.disabled = true;
        try {
            desenhar(await App.api('api/simulador.php', 'POST', corpo));
        } catch (e) {
            App.toast(e.message, 'erro');
        } finally {
            botao.disabled = false;
        }
    }

    async function iniciar() {
        try {
            const pref = JSON.parse(localStorage.getItem(PREF) || '{}');
            if (pref.inicio) $('simInicio').value = pref.inicio;
            if (pref.fim) $('simFim').value = pref.fim;
        } catch (_) {}
        try {
            const d = await App.api('api/simulador.php');
            $('simProduto').innerHTML += d.produtos.map(p => `<option value="${p.id}">${App.esc(p.nome)}</option>`).join('');
        } catch (e) {
            App.toast(e.message, 'erro');
        }
        $('simRodar').addEventListener('click', rodar);
        rodar();
    }

    iniciar();
})();
