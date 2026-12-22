// Cores e contagem: cadastro guiado (cores, peças, receita) e contagem por cor.
// O sistema só sugere; nada é gravado nem reservado sem um clique.
(() => {
    const $ = id => document.getElementById(id);
    const { esc } = App;
    const SEM_COR = 'Sem cor definida';
    const SITUACAO = {
        falta_cores: ['Falta dizer as cores', 'em_producao', 'cores'],
        falta_receita: ['Falta a receita', 'em_producao', 'receitas'],
        falta_contagem: ['Falta contar', 'entregue', 'contagem'],
        falta_itens: ['Pedidos sem cor', 'estoque', 'pedidos'],
        pronto: ['Pronto', 'pronto', 'cores'],
    };
    const PASSOS = [['cores', 'Cores'], ['pecas', 'Peças'], ['receitas', 'Receita'], ['contagem', 'Contagem'], ['pedidos', 'Pedidos']];

    let lista = [];
    let hexes = {};          // cor normalizada -> hex
    let materiais = [];
    let P = null;            // o que veio do servidor
    let F = null;            // o que está sendo editado
    let passo = 'cores';
    let sujo = false;        // falta gravar (inclui a sugestão que ninguém confirmou)
    let mexeu = false;       // alguém mudou algo nesta janela
    let digitado = {};       // variante_id -> texto do campo de contagem
    let fila = [];
    let seq = 0;

    const bolinha = hex => `<span class="cor-bolinha" style="background:${/^#[0-9a-f]{6}$/i.test(hex || '') ? hex : 'transparent'}" aria-hidden="true"></span>`;
    const hexDe = c => c.hex || hexes[App.normalizar(c.cor)] || '';
    const un = n => `${App.fmtInt.format(n)} un.`;

    // ---------- Lista ----------
    async function carregarLista() {
        lista = await App.api('api/cores.php');
        renderizarLista();
    }

    function renderizarLista() {
        const prontos = lista.filter(p => p.situacao === 'pronto').length;
        const pct = lista.length ? Math.round(prontos / lista.length * 100) : 0;
        $('corResumo').textContent = `${prontos} de ${lista.length} produtos prontos`;
        const semCor = lista.reduce((s, p) => s + p.sem_cor_livre, 0);
        $('corResumoSub').textContent = semCor ? `${App.fmtInt.format(semCor)} unidades ainda sem cor definida` : 'Nenhuma unidade sem cor definida';
        $('corTrilho').setAttribute('aria-valuenow', pct);
        $('corTrilho').firstElementChild.style.width = pct + '%';

        const selo = document.querySelector('.nav-selo');
        if (selo) { selo.textContent = lista.length - prontos; selo.hidden = prontos === lista.length; }

        const termo = App.normalizar($('corBusca').value.trim());
        const visiveis = lista.filter(p => (!$('corSoFaltam').checked || p.situacao !== 'pronto') && (!termo || App.normalizar(p.nome).includes(termo)));
        $('corLista').innerHTML = visiveis.map(p => {
            const [rotulo, classe] = SITUACAO[p.situacao];
            const partes = [];
            if (p.sem_cor_livre) partes.push(`${un(p.sem_cor_livre)} sem cor`);
            if (p.itens_sem_cor) partes.push(`${p.itens_sem_cor} ${p.itens_sem_cor === 1 ? 'item' : 'itens'} de pedido sem cor`);
            return `<button type="button" class="cores-produto" data-abrir="${p.produto_id}">
                <span class="cores-produto-nome"><strong>${esc(p.nome)}</strong><small>${esc(partes.join(' · ') || 'Nenhuma unidade para contar')}</small></span>
                <span class="badge ${classe}">${rotulo}</span>
            </button>`;
        }).join('') || `<div class="card cores-vazio">${lista.length && !termo ? 'Todos os produtos estão prontos.' : 'Nenhum produto encontrado.'}</div>`;
    }

    // ---------- Abrir um produto ----------
    async function abrir(id) {
        try {
            const [p, f] = await Promise.all([App.api(`api/cores.php?produto_id=${id}`), App.api('api/cores.php?fila=1')]);
            digitado = {};
            fila = f;
            receber(p);
            const s = lista.find(x => x.produto_id === Number(id));
            passo = s ? SITUACAO[s.situacao][2] : 'cores';
            if (!passosVisiveis().some(([k]) => k === passo)) passo = 'cores';
            renderizar();
            App.modal.abrir('modalCores', '#corPassos button[aria-selected="true"]');
        } catch (e) {
            App.toast(e.message, 'erro');
        }
    }

    const novaCor = (cor, extra = {}) => ({ uid: ++seq, cor, antiga: '', hex: '', material: '', ...extra });

    // O nome da composição acompanha as cores enquanto ninguém escrever outro
    const nomeAutomatico = (nome, cores) => !nome || App.normalizar(nome) === App.normalizar(cores.join(' + '));

    function receber(p) {
        P = p;
        const doServidor = c => novaCor(c.cor ?? c.nome, { antiga: c.cor ?? c.nome, hex: c.cor_hex || '', material: c.material || '', vezes: c.vezes_pedida, peso: c.peso_gramas });
        let cores = p.cores_produto;
        if (p.tipo === 'simples') {
            const cad = p.cores_cadastro || [];
            if (p.modo_produto === 'composicao' || p.gravado) cores = cad;
            else cores = cores.map(c => ({ ...(cad.find(x => App.normalizar(x.cor) === App.normalizar(c.nome)) || {}), cor: c.nome, vezes_pedida: c.vezes_pedida }));
        }
        F = {
            modo: p.modo_produto || 'variantes',
            nomeComp: p.tipo === 'simples' && p.modo_produto === 'composicao' && p.gravado ? (p.cores_produto[0]?.nome || '') : '',
            cores: cores.map(doServidor),
            pecas: p.pecas.map(pc => ({ peca_id: pc.peca_id, nome: pc.nome, quantidade: pc.quantidade, modo: pc.modo_proposto,
                nomeComp: pc.nome_composicao || '', compAuto: nomeAutomatico(pc.nome_composicao, pc.cores.map(c => c.cor)), cores: pc.cores.map(doServidor) })),
            receitas: {},
        };
        F.compAuto = nomeAutomatico(F.nomeComp, F.cores.map(c => c.cor));
        p.receitas_propostas.forEach(r => {
            const c = F.cores.find(x => App.normalizar(x.cor) === App.normalizar(r.cor_produto));
            if (!c) return;
            F.receitas[c.uid] = r.linhas.map(l => {
                const pc = F.pecas.find(x => x.peca_id === l.peca_id);
                const ref = pc.modo === 'composicao' ? 'comp' : pc.cores.find(x => App.normalizar(x.cor) === App.normalizar(l.cor))?.uid;
                return { peca_id: l.peca_id, ref, quantidade: l.quantidade };
            }).filter(l => l.ref);
        });
        sujo = !p.gravado; // sugestão ainda não gravada
        mexeu = false;
    }

    const composto = () => P.tipo === 'composto';
    function passosVisiveis() {
        return PASSOS.filter(([k]) => {
            if (k === 'pecas' || k === 'receitas') return composto();
            if (k === 'pedidos') return P.itens_em_andamento.length > 0 || filaDoProduto().length > 0;
            return true;
        });
    }
    const filaDoProduto = () => fila.filter(f => f.produto_id === P.produto_id);
    const nomeDaComp = o => o.nomeComp && !o.compAuto ? o.nomeComp : o.cores.map(c => c.cor.trim()).filter(Boolean).join(' + ');

    function mudou() {
        sujo = mexeu = true;
        rodape();
    }

    // ---------- Desenhar ----------
    function renderizar() {
        $('corTitulo').textContent = P.nome;
        $('corSub').textContent = P.gravado ? 'Cores já gravadas. Você pode ajustar quando quiser.'
            : 'Sugestão montada com o cadastro e os pedidos antigos. Confira antes de gravar.';
        $('corPassos').innerHTML = passosVisiveis().map(([k, r]) =>
            `<button type="button" class="aba" role="tab" data-passo="${k}" aria-selected="${k === passo}">${r}${pendencias(k) ? `<span class="contador">${pendencias(k)}</span>` : ''}</button>`).join('');
        $('corConteudo').innerHTML = { cores: telaCores, pecas: telaPecas, receitas: telaReceitas, contagem: telaContagem, pedidos: telaPedidos }[passo]();
        rodape();
    }

    function pendencias(k) {
        if (k === 'contagem') return P.saldos_sem_cor.produto + Object.values(P.saldos_sem_cor.pecas).reduce((a, b) => a + b, 0);
        if (k === 'pedidos') return P.itens_em_andamento.length;
        return 0;
    }

    function rodape() {
        const passos = passosVisiveis().map(([k]) => k);
        const edicao = ['cores', 'pecas', 'receitas'].includes(passo);
        const ultimoDaEdicao = composto() ? 'receitas' : 'cores';
        let botao = '';
        if (edicao && passo !== ultimoDaEdicao) botao = `<button type="button" class="primario" data-ir="${passos[passos.indexOf(passo) + 1]}">Continuar</button>`;
        else if (edicao && sujo) botao = '<button type="button" class="primario" data-gravar>Gravar cores</button>';
        else if (edicao) botao = '<button type="button" class="primario" data-ir="contagem">Ir para a contagem</button>';
        const gravarAntes = edicao && passo !== ultimoDaEdicao && sujo && P.gravado ? '<button type="button" class="secundario" data-gravar>Gravar</button>' : '';
        $('corRodape').innerHTML = `<button type="button" class="secundario" data-sair>Fechar</button>${gravarAntes}${botao}`;
    }

    const opcoesMaterial = atual => ['', ...new Set([...materiais, atual].filter(Boolean))]
        .map(m => `<option value="${esc(m)}" ${m === (atual || '') ? 'selected' : ''}>${m ? esc(m) : 'Material padrão'}</option>`).join('');

    function linhaCor(c, onde, { comMaterial, podeTirar }) {
        const vazia = !c.cor.trim();
        return `<div class="cores-linha ${vazia ? 'faltando' : ''}">
            ${bolinha(hexDe(c))}
            <input type="text" list="corSugestoes" maxlength="50" value="${esc(c.cor)}" placeholder="Nome da cor" aria-label="Nome da cor" data-cor="${onde}:${c.uid}">
            ${comMaterial ? `<select aria-label="Material" data-material="${onde}:${c.uid}">${opcoesMaterial(c.material)}</select>` : ''}
            ${c.vezes ? `<small>${c.vezes} ${c.vezes === 1 ? 'pedido' : 'pedidos'}</small>` : ''}
            <button type="button" class="btn-icone perigo" data-tirar="${onde}:${c.uid}" aria-label="Tirar a cor ${esc(c.cor)}" ${podeTirar ? '' : 'disabled'}>${App.icone('excluir')}</button>
        </div>`;
    }

    const escolhaModo = (onde, modo) => `<div class="cores-modo" role="radiogroup" aria-label="Como as cores são usadas">
        <label><input type="radio" name="modo-${onde}" value="variantes" data-modo="${onde}" ${modo === 'variantes' ? 'checked' : ''}> São opções: cada unidade é de uma cor</label>
        <label><input type="radio" name="modo-${onde}" value="composicao" data-modo="${onde}" ${modo === 'composicao' ? 'checked' : ''}> Usa todas juntas na mesma peça</label>
    </div>`;

    const nomeComposicao = (onde, o) => `<label class="cores-nome-comp">Nome no estoque
        <input type="text" maxlength="50" value="${esc(nomeDaComp(o))}" data-nomecomp="${onde}"></label>`;

    function telaCores() {
        const simples = !composto();
        const intro = simples
            ? 'As cores em que este produto é feito. Sem nenhuma cor, ele tem um estoque só.'
            : 'As cores em que o produto pronto é vendido. A sugestão usa a cor da primeira peça: troque o nome se preferir outro.';
        return `<p class="cores-intro">${intro}</p>
            ${simples && F.cores.length > 1 ? escolhaModo('produto', F.modo) : ''}
            <div class="cores-grupo">${F.cores.map(c => linhaCor(c, 'produto', { comMaterial: simples, podeTirar: simples || F.cores.length > 1 })).join('')}</div>
            ${simples && F.modo === 'composicao' && F.cores.length > 1 ? nomeComposicao('produto', F) : ''}
            <button type="button" class="suave pequeno" data-mais="produto">Acrescentar cor</button>`;
    }

    function telaPecas() {
        return `<p class="cores-intro">Confira as cores de cada peça.</p>` + F.pecas.map(pc => `
            <section class="cores-bloco">
                <h3>${esc(pc.nome)} <small>${pc.quantidade} por produto</small></h3>
                ${pc.cores.length > 1 ? escolhaModo(pc.peca_id, pc.modo) : ''}
                <div class="cores-grupo">${pc.cores.map(c => linhaCor(c, pc.peca_id, { comMaterial: true, podeTirar: pc.cores.length > 1 })).join('')
                    || '<p class="cores-falta">Esta peça precisa de uma cor.</p>'}</div>
                ${pc.modo === 'composicao' && pc.cores.length > 1 ? nomeComposicao(pc.peca_id, pc) : ''}
                <button type="button" class="suave pequeno" data-mais="${pc.peca_id}">Acrescentar cor</button>
            </section>`).join('');
    }

    function telaReceitas() {
        return `<p class="cores-intro">Quais peças montam uma unidade de cada cor.</p>` + F.cores.map(c => {
            const linhas = F.receitas[c.uid] || [];
            return `<section class="cores-bloco">
                <h3>${bolinha(hexDe(c))} ${esc(c.cor || 'Cor sem nome')}</h3>
                ${F.pecas.map(pc => {
                    const q = ref => linhas.filter(l => l.peca_id === pc.peca_id && l.ref === ref).reduce((s, l) => s + l.quantidade, 0);
                    const chave = `${c.uid}:${pc.peca_id}`;
                    if (pc.modo === 'composicao' || pc.cores.length <= 1) {
                        const nome = pc.modo === 'composicao' ? nomeDaComp(pc) : pc.cores[0]?.cor || 'sem cor';
                        return `<div class="cores-receita"><span>${esc(pc.nome)}</span><strong>${pc.quantidade}× ${esc(nome)}</strong></div>`;
                    }
                    if (pc.quantidade === 1) {
                        return `<label class="cores-receita"><span>${esc(pc.nome)}</span>
                            <select data-receita1="${chave}">${q('') || pc.cores.some(x => q(x.uid)) ? '' : '<option value="">Escolha a cor</option>'}
                            ${pc.cores.map(x => `<option value="${x.uid}" ${q(x.uid) ? 'selected' : ''}>${esc(x.cor)}</option>`).join('')}</select></label>`;
                    }
                    const total = pc.cores.reduce((s, x) => s + q(x.uid), 0);
                    return `<div class="cores-receita varias"><span>${esc(pc.nome)}
                            <small data-total="${chave}" class="${total === pc.quantidade ? 'certo' : 'errado'}">${total} de ${pc.quantidade}</small></span>
                        <span class="cores-qtds">${pc.cores.map(x => `<label>${esc(x.cor)}
                            <input type="number" inputmode="numeric" min="0" max="${pc.quantidade}" value="${q(x.uid)}" data-receitan="${chave}:${x.uid}"></label>`).join('')}</span></div>`;
                }).join('')}
            </section>`;
        }).join('');
    }

    // ---------- Contagem ----------
    function telaContagem() {
        if (sujo) return avisoGravar('Grave as cores antes de contar.');
        const blocos = [[0, composto() ? 'Produto montado' : P.nome], ...F.pecas.map(pc => [pc.peca_id, pc.nome])];
        const html = blocos.map(([pid, nome]) => {
            const vs = P.variantes.filter(v => v.peca_id === pid);
            const coloridas = vs.filter(v => v.cor);
            const semCor = vs.find(v => !v.cor);
            const falta = semCor?.livre || 0;
            if (!coloridas.length) {
                return semCor ? `<section class="cores-bloco"><h3>${esc(nome)}</h3>${linhaContagem(semCor, false, 'Estoque único')}</section>` : '';
            }
            // Uma cor só: já vem com tudo preenchido
            if (falta && coloridas.length === 1) digitado[coloridas[0].variante_id] ??= falta;
            return `<section class="cores-bloco ${falta ? 'pendente' : ''}">
                <h3>${esc(nome)} ${falta ? `<small class="errado">${SEM_COR}: ${App.fmtInt.format(falta)}</small>` : '<small class="certo">Nada sem cor</small>'}</h3>
                ${coloridas.map(v => linhaContagem(v, falta > 0)).join('')}
                ${falta ? `<div class="cores-acoes">
                    <button type="button" class="fantasma pequeno" data-inventario="${semCor.variante_id}">Tenho outra quantidade</button>
                    <button type="button" class="primario pequeno" data-contei="${pid}">Contei</button></div>` : ''}
            </section>`;
        }).join('');
        const intro = pendencias('contagem') && P.variantes.some(v => v.cor)
            ? `Escreva quantas unidades há de cada cor e toque em Contei. Elas saem de “${SEM_COR}” e passam para a cor.`
            : 'Nada falta contar. Para acertar uma quantidade, use Inventário.';
        // Um botão para gravar todas as linhas pendentes de uma vez (o servidor grava tudo ou nada)
        const pendentes = blocosPendentes().length;
        const tudo = pendentes > 1
            ? `<div class="cores-acoes"><button type="button" class="primario" data-contei-tudo="1">Contei tudo (${pendentes} partes)</button></div>`
            : '';
        return `<p class="cores-intro">${intro}</p>${tudo}${html}`;
    }

    // Partes (produto montado e peças) que ainda têm unidades em "Sem cor definida" e já têm cor
    function blocosPendentes() {
        return [0, ...F.pecas.map(pc => pc.peca_id)].filter(pid => {
            const vs = P.variantes.filter(v => v.peca_id === pid);
            return vs.some(v => v.cor) && (vs.find(v => !v.cor)?.livre || 0) > 0;
        });
    }

    async function conteiTudo() {
        const pids = blocosPendentes();
        const ids = P.variantes.filter(v => v.cor && pids.includes(v.peca_id)).map(v => v.variante_id);
        const contagens = ids.map(id => ({ variante_id: id, quantidade: parseInt(digitado[id], 10) || 0 })).filter(c => c.quantidade > 0);
        if (!contagens.length) return App.toast('Escreva quantas unidades há de cada cor.', 'erro');
        await App.api('api/cores.php', 'POST', { acao: 'contar', contagens });
        ids.forEach(id => delete digitado[id]);
        const total = contagens.reduce((s, c) => s + c.quantidade, 0);
        App.toast(`Contagem gravada: ${App.fmtInt.format(total)} unidade(s) passaram para as cores.`);
        await recarregar();
    }

    function linhaContagem(v, comCampo, nome = v.cor) {
        return `<div class="cores-conta">
            ${v.cor ? bolinha(hexes[App.normalizar(v.cor)]) : ''}
            <span class="cores-conta-nome"><strong>${esc(nome)}</strong>
                <small>${App.fmtInt.format(v.livre)} livre${v.reservado ? ` · ${App.fmtInt.format(v.reservado)} reservado` : ''}</small></span>
            ${comCampo ? `<input type="number" inputmode="numeric" min="0" placeholder="0" value="${esc(digitado[v.variante_id] ?? '')}" data-conta="${v.variante_id}" aria-label="Quantas de ${esc(nome)}">`
                : `<button type="button" class="suave pequeno" data-inventario="${v.variante_id}">Inventário</button>`}
        </div>`;
    }

    const avisoGravar = texto => `<div class="cores-vazio"><p>${texto}</p><button type="button" class="primario" data-ir="${composto() ? 'receitas' : 'cores'}">Voltar e gravar</button></div>`;

    async function contei(pid) {
        const ids = P.variantes.filter(v => v.peca_id === pid && v.cor).map(v => v.variante_id);
        const contagens = ids.map(id => ({ variante_id: id, quantidade: parseInt(digitado[id], 10) || 0 })).filter(c => c.quantidade > 0);
        if (!contagens.length) return App.toast('Escreva quantas unidades há de cada cor.', 'erro');
        const r = await App.api('api/cores.php', 'POST', { acao: 'contar', contagens });
        ids.forEach(id => delete digitado[id]);
        App.toast(r.mensagem);
        await recarregar();
    }

    function inventario(varianteId) {
        const v = P.variantes.find(x => x.variante_id === varianteId);
        const nome = v.nome;
        App.janelaFormulario('modalCoresInventario', {
            titulo: 'Acertar a quantidade',
            sub: `${nome}: o sistema tem ${un(v.livre)} livre.`,
            corpoHtml: `<label>Quantas há de verdade <input type="number" inputmode="numeric" min="0" id="invSaldo" value="${v.livre}"></label>
                <label>Motivo <input type="text" id="invMotivo" maxlength="200" placeholder="Ex.: contagem de dezembro"></label>`,
            botao: 'Acertar',
            aoConfirmar: async () => {
                const saldo = $('invSaldo').value.trim();
                const motivo = $('invMotivo').value.trim();
                if (!/^\d+$/.test(saldo)) throw new Error('Escreva a quantidade contada.');
                if (!motivo) throw new Error('Escreva o motivo do acerto.');
                const r = await App.api('api/cores.php', 'POST', { acao: 'inventario', variante_id: varianteId, novo_saldo: Number(saldo), motivo });
                App.toast(r.mensagem);
                await recarregar();
            },
        });
    }

    // ---------- Pedidos ----------
    function telaPedidos() {
        const itens = P.itens_em_andamento;
        const cores = P.variantes.filter(v => v.peca_id === 0 && v.cor);
        let html = '';
        if (itens.length) {
            html += `<p class="cores-intro">Pedidos em andamento que ainda não têm a cor definida.</p>`;
            html += sujo ? avisoGravar('Grave as cores antes de definir os pedidos.') : itens.map(i => `
                <section class="cores-bloco">
                    <h3>Pedido #${i.pedido_id}${i.cliente ? ` · ${esc(i.cliente)}` : ''} <small>${un(i.quantidade)}${i.reservado ? ` · ${i.reservado} reservado` : ''}</small></h3>
                    ${i.combinacao ? `<p class="cores-pedido-texto">${esc(i.combinacao)}</p>` : ''}
                    <div class="cores-definir">
                        <select data-itemcor="${i.pedido_item_id}" aria-label="Cor do pedido #${i.pedido_id}">
                            ${i.cor_proposta ? '' : '<option value="">Escolha a cor</option>'}
                            ${cores.map(c => `<option value="${c.variante_id}" ${App.normalizar(c.cor) === App.normalizar(i.cor_proposta) ? 'selected' : ''}>${esc(c.cor)}</option>`).join('')}
                        </select>
                        <button type="button" class="primario pequeno" data-definir="${i.pedido_item_id}">Confirmar cor</button>
                    </div>
                    ${composto() && i.combinacao ? `<label class="cores-manter"><input type="checkbox" data-itemcomb="${i.pedido_item_id}" checked>
                        <span>Manter as cores das peças que o cliente pediu${i.precisa_troca ? ' <strong>(diferem da receita)</strong>' : ''}</span></label>` : ''}
                </section>`).join('');
        }
        const esperando = filaDoProduto();
        if (esperando.length) html += `<h3 class="cores-separador">Quem está esperando</h3>${htmlFila(esperando)}`;
        return html || '<div class="cores-vazio">Nenhum pedido pendente deste produto.</div>';
    }

    const htmlFila = linhas => linhas.map(f => `
        <section class="cores-bloco">
            <h3>${esc(f.nome)} <small>${un(f.livre)} livre</small></h3>
            ${f.espera.map(e => `<div class="cores-conta">
                <span class="cores-conta-nome"><strong>Pedido #${e.pedido_id}${e.cliente ? ` · ${esc(e.cliente)}` : ''}</strong>
                    <small>precisa de ${e.necessidade} · entrega ${App.data(e.data_entrega_prometida)}</small>
                    ${e.tem_troca ? '<small class="errado">Tem peça de outra cor: confira se a unidade pronta serve</small>' : ''}</span>
                <button type="button" class="suave pequeno" data-reservar="${e.pedido_id}:${e.pedido_item_id}:${Math.min(e.necessidade, f.livre)}">Reservar ${Math.min(e.necessidade, f.livre)}</button>
            </div>`).join('')}
        </section>`).join('');

    async function definir(itemId) {
        const cor = document.querySelector(`[data-itemcor="${itemId}"]`).value;
        if (!cor) return App.toast('Escolha a cor do pedido.', 'erro');
        const comb = document.querySelector(`[data-itemcomb="${itemId}"]`);
        const r = await App.api('api/cores.php', 'POST', { acao: 'definir_item', pedido_item_id: itemId, produto_variante_id: Number(cor), usar_combinacao: !!comb?.checked });
        App.toast(r.mensagem);
        await recarregar();
    }

    async function reservar(chave) {
        const [pedido, item, qtd] = chave.split(':').map(Number);
        const r = await App.api(`api/pedidos.php?id=${pedido}`, 'PATCH', { acao: 'alocar_estoque_item', pedido_item_id: item, quantidade: qtd });
        App.toast(r.mensagem || `${qtd} un. reservada(s) para o pedido #${pedido}.`);
        fila = await App.api('api/cores.php?fila=1');
        if (!$('modalCores').hidden) await recarregar();
        else carregarLista();
        const jf = $('modalCoresFila');
        if (jf && !jf.hidden) $('corFilaCorpo').innerHTML = corpoFila();
    }

    const corpoFila = () => fila.length ? htmlFila(fila) : '<div class="cores-vazio">Nenhum pedido esperando uma cor que tenha estoque livre.</div>';
    async function abrirFila() {
        fila = await App.api('api/cores.php?fila=1');
        const el = App.janelaFormulario('modalCoresFila', {
            titulo: 'Quem está esperando', sub: 'Por data de entrega. Reservar é sempre você quem decide.',
            corpoHtml: `<div id="corFilaCorpo" class="cores-conteudo">${corpoFila()}</div>`, botao: 'Fechar', aoConfirmar: () => true,
        });
        el.querySelector('.modal-rodape [data-fechar-modal]').remove();
        el.querySelector('.modal-caixa').classList.replace('modal-pequeno', 'modal-medio');
    }

    // ---------- Gravar ----------
    async function recarregar() {
        const [p, f] = await Promise.all([App.api(`api/cores.php?produto_id=${P.produto_id}`), App.api('api/cores.php?fila=1')]);
        fila = f;
        receber(p);
        if (!passosVisiveis().some(([k]) => k === passo)) passo = 'contagem';
        renderizar();
        await carregarLista();
    }

    function problema() {
        const rep = cs => new Set(cs.map(c => App.normalizar(c.cor.trim()))).size !== cs.length;
        if (F.cores.some(c => !c.cor.trim())) return ['cores', 'Há uma cor sem nome.'];
        if (rep(F.cores)) return ['cores', 'Há uma cor repetida.'];
        if (composto() && !F.cores.length) return ['cores', 'Informe ao menos uma cor do produto.'];
        for (const pc of F.pecas) {
            if (!pc.cores.length || pc.cores.some(c => !c.cor.trim())) return ['pecas', `A peça ${pc.nome} precisa de uma cor.`];
            if (rep(pc.cores)) return ['pecas', `${pc.nome}: há uma cor repetida.`];
        }
        if (composto()) {
            for (const c of F.cores) for (const pc of F.pecas) {
                const soma = linhasDaPeca(c, pc).reduce((s, l) => s + l.quantidade, 0);
                if (soma !== pc.quantidade) return ['receitas', `${c.cor}: ${pc.nome} soma ${soma} de ${pc.quantidade}.`];
            }
        }
        return null;
    }

    // Peça de cor única ou composição não tem o que escolher: usa a quantidade da ficha
    function linhasDaPeca(c, pc) {
        if (pc.modo === 'composicao') return [{ cor: nomeDaComp(pc), quantidade: pc.quantidade }];
        if (pc.cores.length === 1) return [{ cor: pc.cores[0].cor.trim(), quantidade: pc.quantidade }];
        return (F.receitas[c.uid] || []).filter(l => l.peca_id === pc.peca_id && l.quantidade > 0)
            .map(l => ({ cor: pc.cores.find(x => x.uid === l.ref)?.cor.trim(), quantidade: l.quantidade })).filter(l => l.cor);
    }

    async function gravar() {
        F.pecas.forEach(pc => { if (pc.cores.length < 2) pc.modo = 'variantes'; });
        if (F.cores.length < 2) F.modo = 'variantes';
        const erro = problema();
        if (erro) {
            passo = erro[0];
            renderizar();
            return App.toast(erro[1], 'erro');
        }
        const cor = c => ({ cor: c.cor.trim(), cor_antiga: c.antiga, cor_hex: hexDe(c), material: c.material });
        const r = await App.api('api/cores.php', 'POST', {
            acao: 'salvar_cores', produto_id: P.produto_id, modo_produto: F.modo, nome_composicao: F.modo === 'composicao' ? nomeDaComp(F) : '',
            cores_produto: F.cores.map(cor),
            pecas: F.pecas.map(pc => ({ peca_id: pc.peca_id, modo_cores: pc.modo, nome_composicao: pc.modo === 'composicao' ? nomeDaComp(pc) : '', cores: pc.cores.map(cor) })),
            receitas: composto() ? F.cores.map(c => ({ cor_produto: c.cor.trim(),
                linhas: F.pecas.flatMap(pc => linhasDaPeca(c, pc).map(l => ({ peca_id: pc.peca_id, ...l }))) })) : [],
        });
        App.toast(r.mensagem);
        passo = 'contagem';
        await recarregar();
    }

    async function sair() {
        if (mexeu && !await App.confirmar('As mudanças que você fez ainda não foram gravadas.', { titulo: 'Sair sem gravar?', botao: 'Sair sem gravar', perigo: true })) return;
        App.modal.fechar('modalCores');
    }

    // ---------- Eventos ----------
    const dono = onde => onde === 'produto' ? F : F.pecas.find(pc => pc.peca_id === Number(onde));
    const achar = chave => {
        const [onde, uid] = chave.split(':');
        return dono(onde).cores.find(c => c.uid === Number(uid));
    };

    function acrescentar(onde) {
        const c = novaCor('');
        const d = dono(onde);
        d.cores.push(c);
        if (onde === 'produto' && composto()) receitaPadrao(c);
        mudou();
        renderizar();
        document.querySelector(`[data-cor="${onde}:${c.uid}"]`)?.focus();
    }

    // Cor nova do produto: começa com a receita da primeira cor
    function receitaPadrao(c) {
        const base = F.receitas[F.cores[0]?.uid] || [];
        F.receitas[c.uid] = base.map(l => ({ ...l }));
    }

    function tirar(chave) {
        const [onde, uid] = chave.split(':');
        const d = dono(onde);
        d.cores = d.cores.filter(c => c.uid !== Number(uid));
        if (onde === 'produto') delete F.receitas[uid];
        else Object.values(F.receitas).forEach(ls => ls.forEach(l => { if (l.ref === Number(uid)) l.ref = null; }));
        mudou();
        renderizar();
    }

    function trocarModo(onde, modo) {
        const d = dono(onde);
        d.modo = modo;
        if (modo === 'composicao') d.compAuto = true;
        if (onde !== 'produto' && modo === 'variantes') {
            // A receita precisa de uma cor: começa pela primeira
            F.cores.forEach(c => {
                F.receitas[c.uid] = (F.receitas[c.uid] || []).filter(l => l.peca_id !== d.peca_id);
                const igual = d.cores.find(x => App.normalizar(x.cor) === App.normalizar(c.cor)) || d.cores[0];
                F.receitas[c.uid].push({ peca_id: d.peca_id, ref: igual.uid, quantidade: d.quantidade });
            });
        }
        mudou();
        renderizar();
    }

    function porNaReceita(corUid, pecaId, ref, qtd, sozinha) {
        const ls = (F.receitas[corUid] || []).filter(l => !(l.peca_id === pecaId && (sozinha || l.ref === ref)));
        if (ref && qtd > 0) ls.push({ peca_id: pecaId, ref, quantidade: qtd });
        F.receitas[corUid] = ls;
        mudou();
    }

    // Um clique por vez: o botão fica travado enquanto grava
    async function rodar(btn, fn) {
        btn.disabled = true;
        try { await fn(); } catch (e) { App.toast(e.message, 'erro'); } finally { btn.disabled = false; }
    }

    document.addEventListener('click', e => {
        const b = e.target.closest('button');
        if (!b) return;
        const d = b.dataset;
        if (d.abrir) rodar(b, () => abrir(Number(d.abrir)));
        else if (d.passo || d.ir) { passo = d.passo || d.ir; renderizar(); document.querySelector('#modalCores .modal-corpo').scrollTop = 0; }
        else if ('gravar' in d) rodar(b, gravar);
        else if ('sair' in d) sair();
        else if (d.mais) acrescentar(d.mais);
        else if (d.tirar) tirar(d.tirar);
        else if (d.conteiTudo !== undefined) rodar(b, conteiTudo);
        else if (d.contei !== undefined) rodar(b, () => contei(Number(d.contei)));
        else if (d.inventario) inventario(Number(d.inventario));
        else if (d.definir) rodar(b, () => definir(Number(d.definir)));
        else if (d.reservar) rodar(b, () => reservar(d.reservar));
    });

    $('corConteudo').addEventListener('input', e => {
        const d = e.target.dataset;
        if (d.cor) {
            const c = achar(d.cor);
            c.cor = e.target.value;
            c.hex = hexes[App.normalizar(c.cor.trim())] || '';
            const linha = e.target.closest('.cores-linha');
            linha.querySelector('.cor-bolinha').style.background = c.hex || 'transparent';
            linha.classList.toggle('faltando', !c.cor.trim());
            const [onde] = d.cor.split(':');
            const nome = document.querySelector(`[data-nomecomp="${onde}"]`);
            if (nome && (dono(onde).compAuto || !dono(onde).nomeComp)) nome.value = nomeDaComp(dono(onde));
            mudou();
        } else if (d.nomecomp) {
            const o = dono(d.nomecomp);
            o.nomeComp = e.target.value.trim();
            o.compAuto = false;
            mudou();
        } else if (d.conta) {
            digitado[d.conta] = e.target.value;
        } else if (d.receitan) {
            const [cor, peca, ref] = d.receitan.split(':').map(Number);
            porNaReceita(cor, peca, ref, parseInt(e.target.value, 10) || 0, false);
            const pc = F.pecas.find(x => x.peca_id === peca);
            const total = F.receitas[cor].filter(l => l.peca_id === peca && l.ref).reduce((s, l) => s + l.quantidade, 0);
            const t = document.querySelector(`[data-total="${cor}:${peca}"]`);
            t.textContent = `${total} de ${pc.quantidade}`;
            t.className = total === pc.quantidade ? 'certo' : 'errado';
        }
    });
    $('corConteudo').addEventListener('change', e => {
        const d = e.target.dataset;
        if (d.itemcor) {
            // Mudou a cor do produto: as peças passam a seguir a receita da cor nova
            const item = P.itens_em_andamento.find(i => i.pedido_item_id === Number(d.itemcor));
            const v = P.variantes.find(x => x.variante_id === Number(e.target.value));
            const comb = document.querySelector(`[data-itemcomb="${d.itemcor}"]`);
            if (comb) comb.checked = !!v && App.normalizar(v.cor) === App.normalizar(item.cor_proposta);
        } else if (d.material) { achar(d.material).material = e.target.value; mudou(); }
        else if (d.modo) trocarModo(d.modo, e.target.value);
        else if (d.receita1) {
            const [cor, peca] = d.receita1.split(':').map(Number);
            porNaReceita(cor, peca, Number(e.target.value), 1, true);
        }
    });
    $('corFechar').addEventListener('click', sair);
    // Esc e clique fora também perguntam antes de jogar fora o que foi mudado
    document.addEventListener('keydown', e => {
        if (e.key === 'Escape' && App.modal.topo() === 'modalCores') { e.preventDefault(); e.stopPropagation(); sair(); }
    }, true);
    $('modalCores').addEventListener('mousedown', e => {
        if (e.target.id === 'modalCores') { e.stopPropagation(); sair(); }
    });
    $('corBusca').addEventListener('input', renderizarLista);
    $('corSoFaltam').addEventListener('change', renderizarLista);
    $('corBtnFila').addEventListener('click', () => abrirFila().catch(e => App.toast(e.message, 'erro')));

    // ---------- Início ----------
    (async () => {
        try {
            const [, fil] = await Promise.all([carregarLista(), App.api('api/filamentos.php').catch(() => [])]);
            fil.forEach(f => {
                const cor = (f.cor || '').trim();
                if (cor) hexes[App.normalizar(cor)] ??= f.cor_hex || '';
                if (f.tipo && !materiais.includes(f.tipo)) materiais.push(f.tipo);
            });
            $('corSugestoes').innerHTML = [...new Set(fil.map(f => (f.cor || '').trim()).filter(Boolean))].sort().map(c => `<option value="${esc(c)}">`).join('');
            const id = new URLSearchParams(location.search).get('produto_id');
            if (id) await abrir(Number(id));
        } catch (e) {
            $('corResumo').textContent = 'Não foi possível carregar os produtos';
            App.toast(e.message, 'erro');
        }
    })();
})();
