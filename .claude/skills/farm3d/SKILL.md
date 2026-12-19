---
name: farm3d
description: Use when changing or debugging the farm3d / pedidos3d production system (PHP + MySQL) — orders, production, stock (estoque), BOM/peças, filament (filamentos), pricing (precificação), reports, migrations, or its connection to the Ideias Flamboyant store and Clube.
---

# farm3d (produção, estoque e filamento)

Sistema em PHP 8 + MySQL, sem framework. A estrutura e as telas estão no `README.md`. O farm3d faz parte do ecossistema Ideias Flamboyant: é ele quem manda em produto técnico, custo, preço e estoque. O desenho aprovado está em
`g:\Drives compartilhados\Trabalho\Projetos\clube Flamboyant\docs\superpowers\specs\2026-12-01-ecossistema-loja-clube-farm3d-design.md` (seção 7.6). As skills `ecossistema` e `implantacao` ficam no repositório da Frente, `.claude/skills/`; leia-as antes de mudar regras ou publicar.

## Credenciais

O `config.php` vai para o Git **sem senha**. Ele carrega o `config.local.php`, que fica **só** no servidor e na máquina de cada desenvolvedor e está no `.gitignore` (modelo em `config.local.exemplo.php`). Sem esse arquivo, o sistema para e mostra "Falta config.local.php". Nunca escreva credenciais em arquivo versionado, nem em mensagem de commit.

## Migrações de banco

- Ficam em `database/migrations/migracao_NNN_<assunto>.sql`, em ordem, e são **idempotentes**: conferem em `INFORMATION_SCHEMA` antes de criar coluna ou tabela (veja a 014).
- Cada migração nova vem com `migracao_NNN_desfazer.sql`.
- Só somam: nada de apagar ou renomear coluna na mesma publicação.
- Em produção, rodam pelo phpMyAdmin **depois** do backup (skill `implantacao`).
- Teste primeiro no banco de homologação `u182367286_farm_homolog`.

## Estoque (onde está o saldo)

- **Produto simples:** `produtos.estoque`.
- **Produto com ficha técnica:** o estoque físico fica na **peça** (`produto_pecas.estoque`, migração 014). As cores (`produto_pecas_cores`) só definem o consumo de filamento. Quantos produtos dá para montar vem de `capacidadeMontagem()` em `includes/estoque.php`.
- Toda entrada e saída passa pelas funções de `includes/estoque.php` (`produzirProdutoPronto`, `consumirProdutoPronto`, `registrarMovimento`), nunca por `UPDATE` solto. Assim os movimentos e relatórios ficam certos.

## Verificação

- `php tests/rodar.php` deve terminar com `OK`. Ele roda todos os `tests/*_test.php`.
  - O nome do banco local de testes precisa terminar em `_teste`. A credencial fica em `tests/config_teste.local.php`, que está fora do Git. O modelo está em `config.local.exemplo.php`.
  - `recriaBanco()` monta o banco com `tests/fixtures/estrutura_producao.sql`, que é a estrutura real de produção, e depois aplica as migrações 018 em diante. Para atualizar a estrutura, rode `php tests/gerar_estrutura.php <exportação só da estrutura>`.
  - `tests/contrato_test.php` garante que nenhuma chave que as telas recebem some das respostas da API. O contrato fica em `tests/fixtures/contrato_rotas.json` e só é regravado com o código de **antes** de uma mudança, por `php tests/contrato.php gravar`.
- Logado, `api/conferencia.php` mostra o resultado dos `database/conferir_*.sql`. Quando tudo bate, a resposta traz `ok: true`.
- `php -l <arquivo>` em cada PHP alterado.
- A pasta `tests/` é bloqueada para a web por `.htaccess` e roda só pela linha de comando.
