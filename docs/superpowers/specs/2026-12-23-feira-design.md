# Tela da Feira: levar e devolver sobras (farm3d)

Data: 2026-12-23. Pedido do dono.

## Por quê

O dono separa e anota o que leva antes de sair para a feira. Na volta, precisa pôr de volta no disponível o que sobrou, e saber o que vendeu, sem recontar tudo. O sistema já faz isso por dentro (`levarParaFeira`, `devolverDaFeira` em `includes/reservas.php`, testados em `tests/mes_feira_test.php`), mas não tem tela.

## Objetivo

Tela nova **Feira** no menu (Operação):

1. **Antes de sair:** data da feira + nome (texto livre) + itens: produto pronto, cor, quantidade. Gravar tira do disponível e põe "na feira" (local `feira`, referência = data `AAAAMMDD`).
2. **Feiras abertas:** lista do que está "na feira" agora, agrupado por feira (data + nome), com produto, cor e quantidade.
3. **Na volta:** abrir a feira, digitar quanto voltou de cada item (padrão 0), confirmar. Voltou → disponível; diferença → venda de feira (já é o que `devolverDaFeira` faz). Mostra o resumo do que vendeu.
4. **Feiras passadas:** lista curta das últimas feiras devolvidas com o que vendeu em cada uma, lida do histórico (`estoque_livro`, motivo `venda_feira`).

## Regras

- **Falta disponível: avisa e não deixa** (decisão do dono). Mensagem: "Só há N disponíveis de {produto} {cor}. Conte antes em Cores e contagem." Nada é gravado se um item faltar (tudo ou nada).
- Só **produtos prontos** (variantes de produto, peça 0), por cor. Peça solta não vai à feira.
- **Uma feira por dia** (identificação pela data). Levar de novo na mesma data **acrescenta** à feira aberta daquela data.
- Voltar mais do que foi levado: erro (já existe).
- Devolver fecha a feira inteira de uma vez (o que não foi digitado conta como vendido); a tela pede confirmação mostrando quanto vai contar como vendido.
- Nunca reserva nada para pedido; não mexe em pedidos.

## Fora do escopo

- Cadastro próprio de feiras, mudança de banco, duas feiras no mesmo dia (escolha do dono: sem mudar o banco).
- Vendas de feira nos Relatórios e no Painel (fica para quando os relatórios forem refeitos).
- Rateio de custos de feira e preço de feira.

## Abordagens consideradas

1. **Tela nova sem mudar o banco (escolhida pelo dono).**
2. Tela com cadastro próprio de feiras (migração): mais completo, mais demorado.
3. Aba dentro de Cores e contagem: tela já cheia.

## Decisões do agente (corrija se quiser)

- **Nome da feira** gravado nas observações dos movimentos de ida ("Feira: {nome}"); a tela lê o nome daí. Sem nome, mostra só a data.
- Data padrão: hoje; aceita datas futuras e passadas.
- Itens escolhidos por produto + cor com sugestão do disponível ao lado; só aparecem cores com disponível > 0.
- Feiras passadas: as 10 mais recentes.
- Acesso: usuários logados.

## Para o construtor

Rota `api/feira.php` (GET abertas/passadas/disponíveis; POST `levar` e `devolver`) chamando as funções existentes, com o tudo-ou-nada já garantido por `moverVarios`/`emTransacao`. Confirmar a mensagem de falta antes de chamar `levarParaFeira` (ou traduzir a exceção dela). Testes no padrão `tests/*_test.php`; publicar pela skill de implantação.
