# Onda 4: cadastro da feira e rateio no preço de feira (desenho)

Data: 2026-12-23. O dono pediu para seguir com a sugestão do agente ("segue com a sua sugestão"). Tudo abaixo é escolha do agente, salvo onde diz "dono" ou "regra do ecossistema".

## Intenção

Regra do ecossistema: "o preço de feira inclui o rateio dos custos da feira e a taxa da maquininha". Hoje a feira não tem cadastro (é só uma data, com o nome numa anotação do livro de estoque), então não há onde pôr os custos. Esta onda:

1. dá à feira um cadastro com local, custos (estande, transporte, alimentação…), peças esperadas e quanto faturou;
2. mostra, em cada feira, o rateio (custos ÷ peças) e, depois da volta, o resultado (faturamento − custo das peças vendidas − custos da feira);
3. põe um **rateio padrão por peça** no preço de feira sugerido de todos os produtos.

## Metas, não-metas, fracasso

- **Meta:** tudo dentro da tela Feira que já existe; o rateio padrão fica em Configurações.
- **Meta:** nenhum preço gravado muda. O preço de feira manual continua manual; o automático (vazio) passa a somar o rateio padrão, que começa em R$ 0, então nada muda até o dono preencher.
- **Não-meta:** integrar com a feira da Frente (encomendas) ou com a Google Agenda; pagamento por tipo (Pix, cartão, dinheiro); custos fixos mensais.
- **Fracasso:** mexer em estoque ao salvar custos; perder o nome das feiras antigas; mudar preço gravado sem o dono mandar.

## Abordagens consideradas

1. **Tabela `feiras` ligada pela data (escolhida).** A data já é a chave da feira no livro de estoque (referência AAAAMMDD). O cadastro nasce quando o dono leva peças ou edita os custos daquela data; feiras antigas continuam aparecendo e ganham cadastro ao editar.
2. **Custos guardados como anotação no livro de estoque.** Sem migração, mas sem como somar, editar ou consultar direito.
3. **Rateio calculado sozinho pela média das últimas feiras.** Mais "automático", mas muda o preço sugerido sem o dono perceber. Fica como sugestão de um clique ("usar este rateio como padrão"), não automático.

## Como funciona

**Banco (migração 023, só somando, com desfazer):**
- `feiras`: id, data (única), nome, local, pecas_esperadas (0), faturamento (vazio = não informado), criado_em.
- `feira_custos`: id, feira_id (apaga junto com a feira), descricao, valor.
- `configuracoes`: `rateio_feira_padrao` = 0 (R$ por peça).
- `versao_banco` = 23 só com tudo no lugar.

**Levar:** o formulário ganha "Local". Levar cria (ou atualiza) o cadastro daquela data com nome e local. Continua gravando o nome na anotação do livro, como hoje.

**Cartão de cada feira (aberta ou passada):** botão "Custos e resultado" abre um formulário com local, peças esperadas, linhas de custo (descrição + valor, + linha / × remover) e, nas passadas, "Quanto faturou (R$)". Mostra ao vivo:
- custos da feira (soma);
- rateio por peça = custos ÷ peças esperadas (sem peças esperadas: usa as levadas);
- nas passadas: vendidas, rateio real = custos ÷ vendidas, custo das peças vendidas (custo do produto × quantidade), faturamento (digitado ou, se vazio, estimado pelo preço de feira de cada produto, marcado "estimado"), resultado = faturamento − custo das peças − custos da feira.
- botão (só administrador) "Usar R$ X por peça como rateio padrão", que grava em Configurações.

**Preço de feira sugerido:** (custo + rateio padrão) × (1 + margem) ÷ (1 − taxa da maquininha). Aparece na janela de custos do produto e no Simulador não muda nada.

**Configurações:** campo novo "Rateio da feira por peça (R$)".

## O que fica com quem constrói

Nomes de funções, formato do JSON, visual dentro do padrão da tela Feira. Validação: valores ≥ 0, descrição até 100 letras, até 30 linhas de custo, peças esperadas inteiro ≥ 0; erros em português com 400.
