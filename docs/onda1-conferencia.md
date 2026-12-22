# Onda 1: conferência item por item contra o inventário

**Data:** 22/12/2026. **Código:** main 0563baa (no ar). **Banco:** cópia local em MariaDB 12.3.4 do backup de produção de 22/12 (14:07) com as migrações 018-021 do mesmo arquivo importado na produção, apagada no fim. O farm3d estava parado, então essa cópia é o banco de produção depois do corte.

**Como conferi:**
- **Testes automáticos:** 29 arquivos, 223 casos, verdes em MySQL 8 e em MariaDB 12.3.4 (binlog MIXED e STATEMENT). O nome do caso vem entre aspas.
- **Roteiro na cópia:** `conf22.php` chamou cada rota com login (admin e comum) e conferiu a resposta e o banco. Ele deu 156 conferências OK, e a única falha foi o aviso do AUT-02.
- **Navegador na cópia:** cada tela aberta e clicada, sem erro de JavaScript. Os únicos 404 são fotos que existem só no servidor.
- **Sem mudança:** os arquivos `login.php`, `logout.php`, `perfil.php`, `usuarios.php`, `api/usuarios.php`, `api/perfil.php`, `clientes.php`, `assets/js/clientes.js`, `api/upload_foto.php` e `migrate.php` são idênticos aos de antes da onda (`git diff prod-20261222-1709..main` vazio).
- **`api/conferencia.php`:** deu `ok` na cópia, depois de todo o roteiro, e em produção (22/12).

**Resumo:** 177 OK · 18 Corrigido · 5 Corrigido em parte · 1 Defeito antigo · 1 Quebrado como antes · 1 Fica para a onda 2 · 1 Fica para a onda que mexer no upload. Total: 204 itens.

| ID | Como conferi | Resultado | Observação |
|---|---|---|---|
| AUT-01 Entrar com login e senha | roteiro: login com senha certa abre sessão e grava ultimo_acesso | OK |  |
| AUT-02 "Lembrar de mim" | roteiro: lembrar de mim dá cookie com validade | Corrigido em 8beff4a (sai com a onda 2) | Cookie de 30 dias sai certo, mas `fazerLogin` chama `ini_set(session.gc_maxlifetime)` com a sessão já aberta: o PHP ignora e avisa no log. O servidor pode apagar a sessão antes dos 30 dias. Já era assim antes da onda (auth.php sem mudança nessa parte). Dono decidiu corrigir já e publicar com a onda 2; teste tests/sessao_lembrar_test.php. |
| AUT-03 Freio contra adivinhação | roteiro: senha errada espera ≥0,4 s e não abre sessão; usuário inativo é barrado | OK |  |
| AUT-04 Atualização automática do hash da senha | roteiro: hash fraco é atualizado no login | OK |  |
| AUT-05 Volta para a página pedida depois do login | roteiro: volta para página interna; destino externo é ignorado | OK |  |
| AUT-06 Mostrar ou ocultar a senha | roteiro + navegador na cópia: o olho troca o campo para texto | OK |  |
| AUT-07 Sair | roteiro: sair derruba a sessão (API depois dá 401) | OK |  |
| AUT-08 Revalidação a cada requisição | roteiro: usuário desativado perde a sessão na hora | OK |  |
| AUT-09 Guardas | roteiro: página sem login vai ao login; API sem login 401; API de admin para comum 403 | OK |  |
| AUT-10 Sessão expirada no meio do uso | roteiro: App.api leva ao login no 401 | OK |  |
| AUT-11 Menu por papel | roteiro: menu: Usuários só para admin; window.USUARIO exposto | OK |  |
| AUT-12 Lista de usuários | roteiro: lista de usuários (admin) com login e situação | OK |  |
| AUT-13 Criar ou editar usuário (admin) | roteiro: criar e editar usuário; login repetido recusado | OK |  |
| AUT-14 Ativar ou desativar usuário (admin), com travas | roteiro: não desativa a si mesmo; desativa outro; nunca apaga | OK |  |
| AUT-15 Lista reduzida para quem não é admin | roteiro: comum recebe só id, nome e ativo | OK |  |
| AUT-16 Trocar a própria senha | roteiro: trocar senha: atual errada e curta recusadas; certa grava | OK |  |
| AUT-17 Links antigos continuam funcionando | roteiro: index.php leva a pedidos.php com ?editar e ?cliente | OK |  |
| CLI-01 Lista com busca | roteiro: busca de clientes traz total de pedidos e último pedido | OK |  |
| CLI-02 Cadastrar ou editar cliente em janela | roteiro: cadastrar e editar cliente (e-mail minúsculo, UF maiúscula) | OK |  |
| CLI-03 Telefone formatado e com máscara | roteiro: telefone gravado formatado | OK |  |
| CLI-04 Excluir cliente só se ele não tiver pedidos | roteiro: excluir: com pedidos recusa; sem pedidos apaga | OK |  |
| CLI-05 Novo pedido a partir do cliente | roteiro: Novo pedido a partir do cliente (clientes.js inalterado) | OK |  |
| CLI-06 Cliente novo criado de dentro do pedido | roteiro: cliente novo criado de dentro do pedido | OK |  |
| PED-01 Lista de pedidos | roteiro: lista com filtros de período, status e tipo; itens com consumo | OK |  |
| PED-02 Cartões de números clicáveis | roteiro + navegador na cópia: cartões e filtro "Aguardando cliente" | OK |  |
| PED-03 Busca sem acento, filtros de origem (cliente ou estoque) e de situação | navegador na cópia: "HELICOPTERO" sem acento acha 3 pedidos | OK |  |
| PED-04 Linha do pedido | navegador na cópia: "Recolher 8 produtos" e 12 barras de progresso | OK |  |
| PED-05 Detalhes do pedido | navegador na cópia: Pedido #13 com cores por peça, progresso, preço e "1 do estoque" | OK |  |
| PED-06 Imprimir a folha de conferência | roteiro: imprimir a folha (código da tela) | OK |  |
| PED-07 Criar pedido de venda | roteiro: pedido de venda criado com preço congelado | OK |  |
| PED-08 Criar ordem de estoque | roteiro: ordem de estoque sem cliente; a tela sugere entrega em +7 dias | OK |  |
| PED-09 Cores por item | navegador na cópia: janela "Personalizar Cores: Trem" com Restaurar padrão | OK |  |
| PED-10 Cores padrão preenchidas pelo servidor quando o item chega sem cor | roteiro: cor padrão preenchida pelo servidor quando o item chega sem cor | OK |  |
| PED-11 Itens do pedido | navegador na cópia: duplicar e remover em cada linha do item | OK |  |
| PED-12 Resumo enquanto digita | navegador na cópia: 3 Trens = R$ 209,70, 856,1 g, 40:46:45 | OK |  |
| PED-13 Editar pedido | roteiro: editar pedido (quantidade e observação) | OK |  |
| PED-14 Entregar ou concluir | roteiro: entregar só quando pronto (aberto é recusado) | OK |  |
| PED-15 Cancelar | roteiro: cancelar; pedido cancelado não pode ser editado | OK |  |
| PED-16 Reabrir | roteiro: reabrir cancelado recalcula o status | OK |  |
| PED-17 Vincular estoque pronto a um item | reservas_test "alocar usa só o livre da mesma cor…"; rotas_pedidos_test "alocar, devolver ao livre e transferir" | OK | Agora é reserva por cor, sempre pelo clique |
| PED-18 Devolver ao estoque o que estava vinculado a um item | reservas_test "desalocar devolve só o que veio do estoque"; rotas_pedidos_test "alocar, devolver ao livre…" | OK | Ganhou também "Devolver ao livre" |
| PED-19 Vincular estoque ao pedido inteiro de uma vez | reservas_test "alocar o pedido inteiro" | OK |  |
| PED-20 Excluir pedido | roteiro: excluir sem produção apaga; com produção é recusado | OK |  |
| PED-21 Atalhos de endereço: | roteiro: atalhos ?novo, ?editar, ?detalhe (código da tela) | OK |  |
| PED-22 Tempo, peso e filamento por cor de cada item e do pedido | roteiro: tempo, peso e filamento por cor no pedido | OK |  |
| PED-23 Status automático | roteiro: status automático: pedido novo nasce aberto | OK |  |
| FAB-01 Abas: | roteiro + navegador na cópia: as quatro abas abrem com os dados reais | OK |  |
| FAB-02 Números do topo | roteiro: números do topo: Ordens na Fábrica conta aberto + em produção | OK |  |
| FAB-03 Aba Pedidos: | roteiro: aba Pedidos (código da tela) | OK |  |
| FAB-04 Selo de disponibilidade por item: | roteiro: selo de disponibilidade por item (código da tela) | OK |  |
| FAB-05 Registrar produção de um item | rotas_fabrica_test "produção de item de venda pela rota não passa pelo livre"; producao_test "produzir mais que o restante…" | OK |  |
| FAB-06 Vincular estoque pela Fábrica | roteiro: vincular/reservar pela Fábrica (código da tela) | OK |  |
| FAB-07 Editar, mudar status e excluir pedido pela Fábrica | roteiro: editar, mudar status e excluir pela Fábrica (código da tela) | OK |  |
| FAB-08 Botão "Produzir para estoque" | roteiro: Produzir para estoque (código da tela) | OK |  |
| FAB-09 Visão por Produto: | roteiro: Visão por Produto (api/fabricar.php) com resumo | OK |  |
| FAB-10 Bancada: | roteiro: bancada: produtos com peças, saldos e cores | OK |  |
| FAB-11 Foto do produto pela bancada | roteiro: foto do produto pela bancada (código da tela) | OK |  |
| FAB-12 "+1" de produto simples na bancada | roteiro: "+1" de produto simples vai ao livre | OK |  |
| FAB-13 Janela de peças do produto | roteiro: janela de peças do produto (código da tela) | OK |  |
| FAB-14 Botões + e − por peça, enviados em lote | roteiro: + imprime peça (livre +2) e − / saldo digitado ajustam pelo livro | OK |  |
| FAB-15 Digitar o saldo de uma peça | roteiro: digitar o saldo de uma peça (código da tela) | OK |  |
| FAB-16 Inventário da peça com motivo e diferença calculada | roteiro: inventário com motivo (código da tela) | OK |  |
| FAB-17 Produzir um lote de peças | roteiro: lote de peças com prévia (código da tela) | OK |  |
| FAB-18 Adicionar cor a uma peça | roteiro: adicionar cor a uma peça | OK |  |
| FAB-19 Remover cor de uma peça | roteiro: remover cor de uma peça | OK |  |
| FAB-20 Foto da peça | roteiro: foto da peça (código da tela) | OK |  |
| FAB-21 Montar produto a partir das peças | producao_test "montar 2 Placas Rosa…", "montar sem peças nomeia o que falta"; rotas_fabrica_test "montar pede a cor…" | OK |  |
| FAB-22 Situação do produto: | navegador na cópia: Chave Philips com demanda, estoque pronto e falta | OK |  |
| FAB-23 Fila "O que imprimir" | roteiro: fila "O que imprimir" com urgência, tempo e peso | OK |  |
| FAB-24 Imprimir a ficha da fila | roteiro: imprimir a ficha da fila (código da tela) | OK |  |
| FAB-25 "+1 Feito" na fila | telas_test "fabrica.js publicado manda a cor…"; rotas_fabrica_test "fila traz dias_para_entrega…" | OK | Era quebrado (DEF-04); corrigido |
| FAB-26 "+ Lote" na fila | telas_test "pílulas da fila têm contadores…"; rotas_fabrica_test | OK | Era quebrado (DEF-04); corrigido |
| FAB-27 Contador de pendências | roteiro: contador de pendências (código da tela) | OK |  |
| PRO-01 Lista de produtos | roteiro: tela produtos.php abre com produtos.js; lista de produtos pela API | OK |  |
| PRO-02 Cadastrar produto | roteiro: cadastrar produto simples (preço sugerido quando vazio) | OK |  |
| PRO-03 Editar produto | roteiro: editar produto mantém preço digitado | OK |  |
| PRO-04 Três formas de produto: | roteiro: três formas (simples, multicor, composto) existem nos dados | OK |  |
| PRO-05 Editor de cores do multicor | roteiro: editor de cores do multicor com "outra cor" (código da tela) | OK |  |
| PRO-06 Editor de peças do composto no cadastro | roteiro: editor de peças do composto, sugestão 70/30 (código da tela) | OK |  |
| PRO-07 Tempo em HH:mm:ss | roteiro: tempo HH:mm:ss gravado em segundos | OK |  |
| PRO-08 Preço sugerido no cadastro | roteiro: preço sugerido no cadastro (código da tela) | OK |  |
| PRO-09 Calculadora de custos: | navegador na cópia: calculadora abre com o preço real (R$ 69,90); atalho 150% recalcula na tela e só grava no Salvar | OK |  |
| PRO-10 Memória de cálculo PEPS por cor | roteiro: memória de cálculo por cor no GET do produto | OK |  |
| PRO-11 Ativar ou desativar | roteiro: ativar/desativar | OK |  |
| PRO-12 Excluir | roteiro: excluir: usado em pedido recusa; sem uso apaga | OK |  |
| PRO-13 Foto do produto | roteiro: foto do produto (código da tela) | OK |  |
| PRO-14 Abrir a ficha técnica | navegador na cópia: ficha do Trem com capacidade 7, montar e simular meta | OK |  |
| PRO-15 Diagnóstico de montagem: | roteiro: diagnóstico de montagem com capacidade e gargalos | OK |  |
| PRO-16 Simular uma meta | roteiro: simular uma meta de N unidades | OK |  |
| PRO-17 Montar pela ficha | roteiro: montar pela ficha (código da tela) | OK |  |
| PRO-18 Editor da ficha técnica | roteiro: editor da ficha técnica (código da tela) | OK |  |
| PRO-19 Foto da peça pela ficha | roteiro: foto da peça pela ficha (código da tela) | OK |  |
| PRO-20 Lista de cores sugeridas | roteiro: lista de cores sugeridas pelos filamentos | OK |  |
| PRO-21 Nome de produto único | roteiro: nome de produto repetido recusado | OK |  |
| PRO-22 Listas para seleção: | roteiro: lista para seleção api/produtos.php?para_composicao=1; lista para seleção api/produtos.php?tipo=composto; lista para seleção api/produtos.php?todos=1 | OK |  |
| PRO-23 Atalhos | roteiro: tela produtos.php abre com relatorios.php#planejador, dashboard.php | OK |  |
| FIL-01 Números do topo: | roteiro: tela filamentos.php abre com filamentos.js; números do topo (resumo) | OK |  |
| FIL-02 Estoque somado por cor | roteiro: estoque somado por cor com status | OK |  |
| FIL-03 Lista de carretéis | roteiro: lista de carretéis | OK |  |
| FIL-04 Cadastrar filamento | roteiro: cadastrar filamento com lote inicial | OK |  |
| FIL-05 Editar filamento | roteiro: editar filamento | OK |  |
| FIL-06 Entrada de rolos (lote de compra): | roteiro: entrada de rolos (lote) | OK |  |
| FIL-07 Ajuste pela balança: | roteiro: ajuste pela balança | OK |  |
| FIL-08 Detalhes do filamento: | navegador na cópia: Amarelo com saldo, custo médio, compras e movimentações | OK | Cosmético: o selo "AJUSTE" sai em pé por falta de largura da coluna |
| FIL-09 Extrato por API | roteiro: extrato por API | OK |  |
| FIL-10 Excluir filamento: | roteiro: excluir filamento com movimento só desativa | OK |  |
| FIL-11 Baixa automática de filamento | producao_test "imprimir baixa filamento pela composição…"; filamento_test "multicor baixa cada cor…" | OK | Baixa aparece na mensagem |
| FIL-12 Resumo completo de um filamento | rotas_filamento_test "histórico completo do carretel…", "totais do resumo vêm dos saldos" | OK |  |
| DAS-01 Produtos prontos: | roteiro: tela dashboard.php abre com dashboard.js; Painel: produtos prontos, filamento, pedidos, atenção | OK |  |
| DAS-02 Filamento: | roteiro: Painel traz "filamento" | OK |  |
| DAS-03 Pedidos: | roteiro: Painel traz "pedidos" | OK |  |
| DAS-04 Atenção: | roteiro: Painel traz "atrasad" | OK |  |
| DAS-05 Barra de distribuição por status | roteiro: barra de distribuição por status | OK |  |
| DAS-06 Tabela de produtos | roteiro: Painel traz "produtos" | OK |  |
| DAS-07 Tabela de filamento | roteiro: Painel traz "cor" | OK |  |
| DAS-08 Pedidos críticos | roteiro: Painel traz "critic" | OK |  |
| DAS-09 Calculadora de custos dentro do painel | navegador na cópia: "custosProdutoAtualDados is not defined" | Quebrado como antes | DEF-06: fica para a onda 2 (custos e preços) |
| DAS-10 Botão Atualizar | roteiro: botão Atualizar com hora | OK |  |
| REL-01 Filtros | roteiro: tela relatorios.php abre com relatorios.js; relatório com base pedido; relatório com base entrega | OK |  |
| REL-02 Números do período: | roteiro: relatório traz "resumo" | OK |  |
| REL-03 Agenda de entregas | roteiro: relatório traz "agenda" | OK |  |
| REL-04 O que falta fabricar | roteiro: relatório traz "por_produto" | OK |  |
| REL-05 Filamento necessário para a carteira x estoque | roteiro: relatório traz "filamento" | OK |  |
| REL-06 Inventário de filamento | roteiro: inventário de filamento (código da tela) | OK |  |
| REL-07 Planejador de evento ou lote grande: | roteiro + navegador na cópia: 20 Trens = 271:51:40, 5,71 kg, R$ 501,19, 6 rolos e diagnóstico por cor | OK |  |
| REL-08 Por pedido | roteiro: relatório traz "por_pedido" | OK |  |
| REL-09 Por produto | roteiro: por produto com preço praticado x hoje (código da tela) | OK |  |
| REL-10 Por cliente | roteiro: relatório traz "por_cliente" | OK |  |
| REL-11 Produção por dia e por usuário | roteiro: relatório traz "produc" | OK |  |
| REL-12 Exportar CSV | roteiro: exportar CSV com BOM (código da tela) | OK |  |
| REL-13 Imprimir | roteiro: imprimir (código da tela) | OK |  |
| REL-14 Abas, com âncora no endereço | navegador na cópia: relatorios.php#planejador abre na aba do planejador | OK | Clicar na aba não muda o endereço (como antes) |
| REL-15 Filtro por usuário | roteiro (API) + navegador: campo "Usuário" na tela | OK | Ganhou tela (DEF-25) |
| IMP-01 Cabeçalho: | roteiro: cabeçalho PEDIDO # e emissão; ordem de estoque sai como ORDEM # e Estoque Interno | OK |  |
| IMP-02 Dados do cliente | roteiro: dados do cliente | OK |  |
| IMP-03 Observações do pedido | roteiro: observações do pedido | OK |  |
| IMP-04 Tabela de itens: | roteiro: tabela de itens com conferência | OK |  |
| IMP-05 Resumo técnico: | roteiro: resumo técnico com distribuição por cor (DEF-07/10) | OK |  |
| IMP-06 Totais: | roteiro: totais | OK |  |
| IMP-07 Lista de expedição | roteiro: expedição e assinaturas | OK |  |
| IMP-08 Opções de tela: | roteiro: opções de tela (mostrar/esconder) | OK |  |
| IMP-09 Impressão automática | roteiro: impressão automática com ?auto=1 | OK |  |
| SIS-01 Upload de foto | roteiro: upload de foto (base64) devolve o caminho | OK |  |
| SIS-02 `migrate.php` | roteiro: migrate.php só admin, com confirmação | OK |  |
| SIS-03 Livro de movimentos de estoque | roteiro: livro de movimentos: produção de hoje registrada; conferência do estoque ok depois de todo o roteiro | OK |  |
| SIS-04 Componentes de tela comuns: | roteiro: componentes comuns (janelas, confirmação, toast, prazo) | OK |  |
| SIS-05 Conexão com o banco e respostas JSON padronizadas | roteiro: 404 com {erro} em JSON; log do servidor sem erro além do aviso do AUT-02 | OK | O único aviso no log é o do AUT-02 |
| SIS-06 Configuração fora do Git | roteiro: config fora do Git (config.php exige config.local.php) | OK |  |
| SIS-07 Verificação de segurança publicada | `php tools/verificar.php https://farm3d.mrplabs.com.br` na publicação de 22/12 | OK |  |
| SIS-08 Ferramentas de limpeza | roteiro: ferramentas de limpeza fora do ar (zerar_banco.php não existe) | OK |  |
| REG-01 Status do pedido | reservas_test "entregar baixa a reserva", "reabrir entregue e reabrir cancelado…"; roteiro PED-14/15/16 | OK | Novo status aguardando_cliente (encomenda_test) |
| REG-02 Tipos de pedido | reservas_test "alocar em ordem de estoque é recusado"; roteiro PED-08 e IMP-01 (ORDEM #) | OK |  |
| REG-03 Preço congelado | roteiro PED-07 (preço congelado) | OK |  |
| REG-04 Vincular estoque (alocação manual) | reservas_test (7 casos); rotas_pedidos_test "criar pedido NÃO reserva nada…" | OK | Mudou de propósito: reserva por cor, só pelo clique (regra do dono) |
| REG-05 Registrar produção de um item | rotas_fabrica_test "produção de item de venda pela rota…"; producao_test | OK |  |
| REG-06 Produção rápida de produto simples | producao_test "+1 de produto simples num item de venda não conta duas vezes", "produção rápida vai toda para o livre…" | OK | Mudou de propósito: vai para o livre, nunca para pedido sozinho |
| REG-07 Fila "O que imprimir" | rotas_fabrica_test "fila de parafusos é separada por cor…"; peso_unidade_test "fila: 2 placas…"; rotas_pedidos_test "Fabricar não pede o que já está reservado" | OK |  |
| REG-08 Editar itens devolve estoque | reservas_test "reduzir venda de 5 para 3…", "reduzir ordem de estoque não duplica o livre", "remover item devolve a reserva…" | OK | DEF-02 corrigido |
| REG-09 Cancelar e excluir | reservas_test "cancelar devolve exatamente o reservado…", "excluir pedido sem produção…" | OK | DEF-07 corrigido |
| REG-10 Montagem por ficha (BOM) | producao_test (montar); receitas_test "capacidade de montagem por cor…" | OK | Agora por cor |
| REG-11 Consumo de um produto | peso_unidade_test "consumo de 1 placa…"; receitas_test "consumo do item usa as cores trocadas" | OK |  |
| REG-12 Consumo do pedido | peso_unidade_test "pedido antigo…"; roteiro PED-22 | OK |  |
| REG-13 Baixa de filamento ao imprimir | filamento_test "multicor baixa cada cor…", "produto de uma cor baixa na cor escolhida…"; producao_test | OK | DEF-03 corrigido; sem filamento inventado |
| REG-14 Escolha do filamento pela cor | filamento_test "Azul não baixa de Azul Bebê" | OK | DEF-14 corrigido |
| REG-15 Custo e preço | preco_manual_test (5 casos); navegador PRO-09 | OK | Mudou de propósito (opção 1A): preço só muda quando o usuário manda |
| REG-16 Lote de filamento | filamento_test "custo médio pondera a compra nova…"; roteiro FIL-06 | OK | Custo médio no lugar do PEPS (desenho) |
| REG-17 Custos de um filamento | rotas_filamento_test "custo médio aparece e custo_peps continua existindo…" | OK |  |
| REG-18 Ajuste pela balança | filamento_test "ajustar troca o saldo…", "ajuste para cima sem lote…"; roteiro FIL-07 | OK | DEF-16 corrigido |
| REG-19 Alerta por cor | rotas_filamento_test "totais do resumo vêm dos saldos…"; navegador: "7 cores em alerta" | OK | Agora por cor + material |
| REG-20 Planejamento de filamento | roteiro REL-05 e REL-07; navegador (planejador) | OK |  |
| REG-21 Prazos e urgência (cada tela usa um limite) | navegador: cartão Atrasados e etiquetas de prazo | OK | Os limites ainda mudam de tela para tela; fica para a onda 6 (relatórios) |
| REG-22 Números do Painel Gerencial | rotas_pedidos_test "carteira e ticket médio do Painel não somam ordem de estoque", "Painel: estoque de produtos é o livre…"; navegador | OK | DEF-17 corrigido na carteira |
| REG-23 Relatórios | revisao_t20_test "M5: contador de aguardando no relatório…"; roteiro REL-01 a REL-11 | OK | Cancelado e aguardando fora do total |
| REG-24 Permissões | roteiro AUT-09, AUT-11, AUT-15; encomenda_test (aprovar grava quem e quando) | OK |  |
| REG-25 Exclusões permitidas | roteiro CLI-04, PRO-12, PED-20, FIL-10, AUT-14 | OK |  |
| REG-26 Validações de cadastro | roteiro CLI-02, AUT-13, PRO-21, FIL-04; encomenda_test "e-mail repetido devolve aviso e grava" | OK | E-mail repetido agora avisa (DEF-22) |
| REG-27 Peso da peça e das cores | peso_unidade_test; revisao_t19_test I3 e I8 | OK |  |
| REG-28 Saldo da peça × cores | estoque_base_test "produto_pecas.estoque é a soma de todos os locais da peça"; receitas_test "cada cor da peça vira uma variante…" | OK | Substituído de propósito: cada cor tem saldo próprio |
| REG-29 Impressão do pedido | telas_test "pedidos.php e a folha impressa respondem; a folha mostra a distribuição por cor"; roteiro IMP-04 | OK |  |
| DEF-01 "+1" de produto simples conta duas vezes | producao_test "+1 de produto simples num item de venda não conta duas vezes" | Corrigido |  |
| DEF-02 Ordem de estoque duplica unidades ao ser editada | reservas_test "reduzir ordem de estoque não duplica o livre" | Corrigido |  |
| DEF-03 Produto multicor simples cria filamento fantasma e consome no negativo | filamento_test "multicor baixa cada cor do cadastro e não cria filamento"; filamento_fantasma_test | Corrigido | Os fantasmas antigos aparecem para juntar |
| DEF-04 "+1 Feito" e "+ Lote" da fila de impressão não funcionam | telas_test e rotas_fabrica_test (fila) | Corrigido |  |
| DEF-05 Salvar o produto regrava o estoque pronto com o número do formulário | rotas_produtos_test "editar o produto não mexe no estoque (DEF-05)" | Corrigido |  |
| DEF-06 A calculadora de custos do Painel Gerencial não abre | navegador na cópia: erro continua igual | Fica para a onda 2 | Previsto no desenho (custos e preços) |
| DEF-07 Cancelar e remover item tratam a produção de jeitos diferentes | reservas_test "cancelar … mantém as produções"; rotas_pedidos_test "produção de item removido continua no relatório…" | Corrigido |  |
| DEF-08 Peso da peça lido de dois jeitos | peso_unidade_test (8 casos) | Corrigido | Peso guardado por unidade (migração 019) |
| DEF-09 A ficha técnica grava baixa falsa no livro | rotas_produtos_test "remover cor com saldo pela ficha zera pelo livro… (DEF-09)" | Corrigido |  |
| DEF-10 A folha impressa nunca mostra a distribuição por cor | telas_test "…a folha mostra a distribuição por cor"; código: nomes escapados | Corrigido |  |
| DEF-11 Os detalhes do pedido não mostram o filamento que falta | código: pedidos.js lê consumo_cores_futuro e não usa multicor_ams.cores | Corrigido |  |
| DEF-12 Números quebrados | rotas_pedidos_test "status=aberto,em_producao devolve os dois"; cartão Atrasados filtra prazo vencido | Corrigido |  |
| DEF-13 `filamento_cadastrado` sempre falso no planejamento | código: `$fil` definido antes de `filamento_cadastrado` (estoque.php) | Corrigido |  |
| DEF-14 A busca de filamento por cor é frouxa | filamento_test "Azul não baixa de Azul Bebê" | Corrigido |  |
| DEF-15 Três regras diferentes de recálculo de preço | preco_manual_test (5 casos) | Corrigido em parte | Regra única "só muda quando o usuário manda" (1A); o resto dos custos fica para a onda 2 |
| DEF-16 Saldo de filamento e soma dos lotes se desalinham | filamento_test "ajuste para cima sem lote soma ao saldo pelo livro", "baixa acima do saldo deixa negativo e avisa" | Corrigido |  |
| DEF-17 Ordens de estoque somadas como venda | rotas_pedidos_test "carteira e ticket médio do Painel não somam ordem de estoque" | Corrigido em parte | Limites de urgência por tela ficam para a onda 6 |
| DEF-18 A API aceita vincular estoque a ordem de estoque | reservas_test "alocar em ordem de estoque é recusado" | Corrigido |  |
| DEF-19 `remover_cor` não confere se a cor é da peça informada | rotas_fabrica_test "remover cor de outra peça dá 400 (DEF-19)" | Corrigido |  |
| DEF-20 Editar filamento pela API sem mandar `ativo` reativa o filamento | filamento_test "PUT sem ativo não reativa" | Corrigido |  |
| DEF-21 Upload em base64 sem limite de tamanho | código: api/upload_foto.php sem mudança (base64 sem limite, pasta 0777) | Fica para a onda que mexer no upload | Arquivo não foi tocado nesta onda |
| DEF-22 E-mail de cliente não é único | encomenda_test "e-mail repetido devolve aviso e grava" | Corrigido | Aviso, não bloqueio (decisão do desenho) |
| DEF-23 Código morto: | telas_test "…não tem código morto"; código: sem $updEstoque, sem $varData morto e sem o comentário das fichas | Corrigido em parte | A tabela antiga produto_composicao continua no banco (vazia de uso); sai numa limpeza futura |
| DEF-24 Comentários e textos desatualizados: | código | Corrigido em parte | relatorios.php e produtos.php (UTF-8) ok; o cabeçalho de includes/estoque.php ainda descreve o saldo nas cores |
| DEF-25 Rotas sem tela: | navegador: "Ver histórico completo" no filamento e campo Usuário nos Relatórios | Corrigido em parte | Faltam a tela de excluir filamento e a lista de produções (fica para a onda 6) |
