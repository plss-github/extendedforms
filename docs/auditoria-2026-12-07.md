# Auditoria — mudanças de 2026-12-03 a 2026-12-07

Escopo: commit `74491ba` (tudo desde `a9d5ad1`). Inclui a seleção múltipla em
"Objetos do GLPI" (`QuestionTypeItemMultiple`, `public/js/item_multiple.js`,
`MultipleItemsField`, `MultipleLinkedITILObjectsField`), o CPF no termo de
aceite, a pergunta Telefone (`QuestionTypePhone`, `public/js/phone.js`), as
seções do repositório com condições (`Repository::addSectionToForm`) e os
helps nos templates.

Fase 1: só o relatório. Nenhum código foi alterado.

## Round 1 — Auditoria

### 🔴 SEGURANÇA — 1 achado

**S1 — src/Form/QuestionTypeItemMultiple.php:191-218 — Tipo de objeto da resposta vem do navegador sem conferência**

O tipo de objeto chega num campo escondido (`answers_N[itemtype]`).
`normalizeAnswer()` só confere se é texto, e `prepareEndUserAnswer()` grava o
que chegou. Quem preenche pode trocar o campo no navegador, por exemplo de
`Computer` para `Ticket` ou `User`, e mandar quaisquer IDs. Efeitos:

- `MultipleLinkedITILObjectsField` vincula o chamado criado a chamados,
  mudanças ou problemas quaisquer, mesmo numa pergunta configurada para
  Computador.
- `MultipleItemsField` associa ativos de qualquer tipo aceito pelo chamado.
- `formatRawAnswer()` chama `parent::formatRawAnswer()`, que faz
  `$answer['itemtype']::getById()`. Isso põe no conteúdo do chamado o nome de
  qualquer usuário ou chamado pelo ID (vazamento de informação). Com um nome de
  classe que não é do GLPI, dá erro fatal ao mostrar a resposta.
- `transformConditionValueForComparisons()` faz `getFromDB` com o tipo
  enviado.

A pergunta nativa de item único tem a mesma confiança no campo escondido. Aqui,
porém, o efeito é maior, porque a resposta alimenta os dois campos de destino
novos.

**Correção sugerida:** em `prepareEndUserAnswer()` e em
`transformConditionValueForComparisons()`, ignorar o `itemtype` enviado e usar
o da configuração da pergunta (`getDefaultValueItemtype($question)` ou o
`$question_config`). Assim, só ficam IDs do tipo configurado.

### 🟠 BUGS — 2 achados

**B1 — public/js/phone.js:17 e src/Form/QuestionTypePhone.php:35 — Máscara estraga números colados com +55 ou com o 0 de discagem**

O servidor aceita `+55 11 98765-4321` e `011987654321`. A máscara, porém, pega
os 11 primeiros dígitos sem tirar o 55 ou o 0. Colar `+55 11 98765-4321` vira
`(55) 11987-6543`, e colar `011987654321` vira `(01) 19876-5432`: os dois são
recusados no envio. O `maxlength="15"` também corta `+55 …` digitado à mão.

**Correção sugerida:** na máscara, tirar o 55 do início quando houver mais de
11 dígitos e o 0 quando houver mais de 10, como `QuestionTypePhone::digits()`
já faz no servidor.

**B2 — public/js/item_multiple.js:83-96 — Chave fica ligada quando o GLPI recusa a troca de tipo**

Ao ligar ou desligar a chave, o script troca o tipo pelo seletor do editor. Se
a pergunta é usada em condições de outras perguntas, o GLPI pode recusar a
troca e voltar o seletor (`#checkItemConditionDependenciesForNewQuestionType`).
O script não percebe isso: a chave continua no estado novo, mas o tipo não
mudou. Salvando assim, a pergunta segue com o tipo antigo.

**Correção sugerida:** depois da troca, conferir o tipo atual. Se não mudou,
voltar a chave (por exemplo, guardando o estado anterior e conferindo no
`glpi-form-editor-question-type-changed` ou após um curto atraso).

### 🔵 QUALIDADE — 4 achados

**Q1 — src/Form/QuestionTypeItemMultiple.php:191 — Sem limite de itens por resposta**

Uma resposta montada à mão pode trazer milhares de IDs. Cada um gera
`getFromDB` em `transformConditionValueForComparisons()` (que roda no
obrigatório e nas condições) e em `formatRawAnswer()`, e depois um vínculo ou
uma associação. **Sugestão:** limitar a, por exemplo, 100 itens em
`normalizeAnswer()`.

**Q2 — src/Form/QuestionTypeItemMultiple.php:93 — IDs fora da lista mostrada são aceitos**

A lista para quem responde respeita a raiz da árvore, a profundidade e
"somente ativos" (`getDropdownRestrictionParams`), mas o servidor não confere
os IDs recebidos com essas regras. Mesmo comportamento da pergunta nativa.
Fica registrado para decidir se vale reforçar (depende do S1 para ter efeito
real).

**Q3 — src/Repository.php:545-606 — "Adicionar" seção sem transação**

`addSectionToForm()` cria ou renomeia a seção e copia as perguntas uma a uma.
Se uma cópia falhar no meio (`RepositoryException`), o formulário fica com
parte das perguntas e a mensagem é só o erro genérico. **Sugestão:** envolver
em `$DB->beginTransaction()` / `commit()` / `rollBack()`.

**Q4 — public/js/item_multiple.js:35 — Tipo escondido ainda pode ser escolhido pelo teclado**

O tipo do plugin é escondido da lista do seletor só por CSS. A navegação por
setas do select2 pode passar pela opção escondida, e aí a pergunta vira
"múltipla" sem a pessoa ver. O efeito é pequeno, porque a chave aparece ligada.
**Sugestão:** cancelar a seleção dessa opção no evento `select2:selecting`
quando ela não vier da chave.

---

### Verificado sem achados

- **CSRF:** os formulários novos (Adicionar seção na aba Repositório) mandam
  `_glpi_csrf_token`, e o GLPI 11 valida todo POST. "Adicionar seção" no editor
  é um GET que cria no máximo uma seção vazia, reaproveitada por
  `getEmptySection()`, como já fazia o "+ Adicionar".
- **Direitos:** `front/repository.form.php` confere UPDATE no formulário de
  destino, e `addSectionToForm()` recusa seções que não são do repositório.
- **XSS:** os helps novos passam o texto por autoescape no atributo, e o balão
  usa `html: false`. O CPF vai escapado no PDF (`htmlescape`) e no chamado
  (`formatRawAnswer`). Os nomes de seções e perguntas na aba são escapados pelo
  Twig.
- **Condições copiadas:** só entram quando todas apontam para perguntas que
  vieram junto. O JSON é do próprio GLPI (repositório) e os UUIDs são
  remapeados.
- **CPF no termo:** é obrigatório e validado quando a opção está ligada. As
  respostas antigas (`'yes'`/`'no'`) continuam aceitas.

### Resumo

| Categoria   | Quantidade |
|-------------|------------|
| 🔴 Segurança | 1          |
| 🟠 Bugs      | 2          |
| 🔵 Qualidade | 4          |

---

## Fixes aplicados (aprovados: S1, B1, B2, Q1, Q3)

- **S1** [src/Form/QuestionTypeItemMultiple.php]: `prepareEndUserAnswer()` e
  `transformConditionValueForComparisons()` usam o tipo configurado na pergunta
  e ignoram o do navegador. `normalizeAnswer()` só aceita classes `CommonDBTM`,
  e a resposta gravada só mantém IDs que existem. Testado: `itemtype=Ticket`
  forjado virou só o computador existente, sem vínculos de chamado.
- **B1** [public/js/phone.js, src/Form/QuestionTypePhone.php]: a máscara tira
  o +55 e o 0 como o servidor, e o `maxlength` passou para 20 para caber o
  número colado.
- **B2** [public/js/item_multiple.js]: se o seletor de tipo voltar (troca
  recusada pelo GLPI), a chave volta junto.
- **Q1** [src/Form/QuestionTypeItemMultiple.php]: no máximo 100 itens por
  resposta (`MAX_ITEMS`).
- **Q3** [src/Repository.php]: `addSectionToForm()` roda numa transação, com
  rollback se uma cópia falhar.

---

## Round 2 — Auditoria das correções

Escopo: diff não commitado sobre `74491ba` (S1, B1, B2, Q1 e Q3 aplicados).
Fase 1: só o relatório. Nenhum código foi alterado nesta rodada.

### 🔴 SEGURANÇA — 0 achados

Conferido:
- O tipo enviado pelo navegador não chega mais a `getById`, aos vínculos nem
  aos itens associados. `prepareEndUserAnswer()` força o tipo configurado e
  filtra por IDs existentes, numa consulta só, limitada a 100 IDs.
- `normalizeAnswer()` recusa classes fora de `CommonDBTM` também nas respostas
  já gravadas. Isso evita o erro fatal com respostas forjadas antes do fix.
- A transação em `addSectionToForm()` usa a API do GLPI, que cria savepoints
  quando o `clone()` da pergunta abre a sua própria.

### 🟠 BUGS — 0 achados

Conferido:
- A máscara e o servidor tiram o +55 e o 0 do mesmo jeito. O DDD 55 (RS) com 11
  dígitos não é cortado, porque só se tira o 55 com mais de 11 dígitos.
- B2: com a troca feita, o evento `glpi-form-editor-question-type-changed` tira
  a pendência e o vigia para. Com a troca recusada, o seletor volta, e a chave
  volta junto.

### 🔵 QUALIDADE — 2 achados

**Q5 — public/js/item_multiple.js:92-113 — Ligar e desligar a chave muito rápido perde o tipo de objeto**

A pendência é guardada por pergunta. Um segundo clique antes de a primeira
troca terminar sobrescreve a pendência da primeira. O vigia da primeira vê o
seletor diferente do alvo dela e apaga a pendência da segunda. A pergunta
troca de tipo normalmente, mas o tipo de objeto escolhido (ex.: Computador)
não é restaurado e volta ao padrão. **Sugestão:** guardar um contador por
pergunta e só agir quando a pendência for a mesma que o vigia criou.

**Q6 — src/Form/QuestionTypeItemMultiple.php:199-201 — Sem configuração, as condições usam o tipo do navegador**

Se `$question_config` vier nulo (pergunta sem tipo de objeto configurado), o
tipo forçado fica `null` e `normalizeAnswer()` aceita o tipo enviado. O efeito
é só ler nomes para comparar condições e o obrigatório, sem nada mostrado ou
gravado. **Sugestão:** passar `''` nesse caso, para não aceitar nenhum item.

### Ainda abertos do Round 1 (não aprovados)

- Q2: IDs fora da raiz, da profundidade ou das entidades visíveis são aceitos
  (igual à pergunta nativa).
- Q4: o tipo escondido ainda pode ser escolhido pelo teclado no seletor.

### Resumo

| Categoria   | Quantidade |
|-------------|------------|
| 🔴 Segurança | 0          |
| 🟠 Bugs      | 0          |
| 🔵 Qualidade | 2 (+2 abertos do Round 1) |

### Fixes aplicados do Round 2 (aprovados: Q5, Q6)

- **Q5** [public/js/item_multiple.js]: cada clique cria a sua própria
  pendência. Um clique novo durante uma troca mantém o tipo de objeto do
  primeiro clique, e cada vigia só age sobre a pendência que ele criou. Sem
  resposta do GLPI em 15 s, a pendência é apagada.
- **Q6** [src/Form/QuestionTypeItemMultiple.php]: sem configuração, o tipo
  forçado é `''`, e nenhum item vindo do navegador é aceito. Testado: sem
  configuração devolve vazio, e com a configuração de Computador ignora o
  `itemtype=User` enviado.

### Fixes aplicados em 2026-12-08 (aprovados: Q2, Q4)

- **Q2** [src/Form/QuestionTypeItemMultiple.php, `prepareEndUserAnswer()`]: a
  resposta só mantém IDs que a lista mostrada também ofereceria: que existem,
  não estão na lixeira nem são modelos, estão nas entidades de quem responde
  (`getEntitiesRestrictCriteria`) e respeitam "somente ativos", a raiz e a
  profundidade da árvore (`getDropdownRestrictionParams`). Raiz sem filhos e
  não selecionável dá resposta vazia (antes geraria `IN ()` inválido).
  Testado: computador na lixeira, modelo e ID inexistente descartados;
  entidade raiz e usuário aceitos; com a raiz 1 não selecionável, nada é
  aceito, e com ela selecionável, só a 1.
- **Q4** [public/js/item_multiple.js]: escolher o tipo escondido no seletor
  (inclusive pelo teclado) é cancelado em `select2:selecting`. Só a chave
  troca para ele.

---

## Round 3 — Auditoria (2026-12-08)

Escopo: diff não commitado sobre `74491ba`, com todos os fixes dos Rounds 1 e 2
(S1, B1, B2, Q1-Q6). Fase 1: só o relatório. Nenhum código foi alterado nesta
rodada.

### 🔴 SEGURANÇA — 1 achado

**S2 — src/Form/QuestionTypeItemMultiple.php:131-185 — Itens que a pessoa não pode ver passam pela conferência do servidor**

A lista que quem responde vê é montada por `Dropdown::getDropdownValue()`. Para
Chamado, Mudança e Problema, quem não tem "ver todos" só vê os seus (critérios
de `SQLProvider`). Os lembretes e feeds RSS têm visibilidade própria, e os
usuários aparecem conforme os perfis nas entidades. A conferência do Q2 olha
só lixeira, modelo, entidade e as regras da pergunta. Quem monta o envio à mão
ainda consegue:

- vincular o chamado criado a um chamado de outra pessoa da mesma entidade,
  que ela não vê (`MultipleLinkedITILObjectsField`). Depois, o título desse
  chamado aparece nos "chamados vinculados" do chamado dela;
- ver no texto da resposta (`formatRawAnswer`) o nome de chamados, lembretes ou
  usuários que não aparecem para ela.

A pergunta nativa de item único não confere nada no servidor, então isso não é
uma regressão. Mas, com o vínculo automático do plugin, a consequência fica
maior.

**Correção sugerida:** depois da consulta do Q2 (no máximo 100 IDs), carregar
cada item e manter só os que passam em `canViewItem()` (o mesmo direito de
leitura do GLPI para aquele item). Isso cobre chamados, lembretes e usuários
sem replicar cada regra de visibilidade.

### 🟠 BUGS — 0 achados

Conferido:
- O Q4 cancela só a escolha do tipo escondido no `select2:selecting`. A chave
  troca o valor por `.val().trigger('change')`, sem passar por esse evento, e
  a escolha de "Objetos do GLPI" nativo continua normal.
- Com o Q2, a raiz da árvore sem filhos devolve vazio, sem `IN ()`. A entidade
  raiz (0) é aceita: `Entity` não é "de entidade" para
  `getEntitiesRestrictCriteria`.
- Os critérios de `getDropdownRestrictionParams()` já vêm com a tabela no nome
  do campo, então combinam com o `FROM` da consulta.

### 🔵 QUALIDADE — 1 achado

**Q7 — src/Form/QuestionTypeItemMultiple.php:193-215 — Pergunta obrigatória pode ficar gravada vazia**

O obrigatório é conferido por `transformConditionValueForComparisons()`, que
só olha se o ID existe. Os filtros do Q2 (e do S2, se aprovado) ficam em
`prepareEndUserAnswer()`, que roda depois. Um envio forjado só com itens
inválidos passa como "respondido" e é gravado como `[]`. Pelo navegador
normal isso não acontece. **Sugestão:** implementar `validateAnswer()`
(`QuestionTypeValidationInterface`) com a mesma filtragem, recusando quando
sobrar menos item do que foi enviado.

### Resumo

| Categoria   | Quantidade |
|-------------|------------|
| 🔴 Segurança | 1          |
| 🟠 Bugs      | 0          |
| 🔵 Qualidade | 1          |

### Fixes aplicados do Round 3 (aprovados: S2, Q7)

- **S2** [src/Form/QuestionTypeItemMultiple.php, `getAllowedItems()`]: além
  dos filtros do Q2, cada item precisa passar em `canViewItem()`, a regra de
  leitura do GLPI. É a mesma visibilidade que a lista aplica (chamados só os
  da pessoa sem "ver todos", ativos conforme `AssignableItem`).
- **Q7** [src/Form/QuestionTypeItemMultiple.php, `validateAnswer()`]: o tipo
  passa a implementar `QuestionTypeValidationInterface` e recusa o envio com
  "Escolha só itens da lista" quando algum item enviado não seria aceito.

Testado com `glpi` (superadmin) e `post-only` (autoatendimento, entidade
"Teste"):

| Envio                         | glpi       | post-only                          |
|-------------------------------|------------|------------------------------------|
| Chamado de outra pessoa       | aceito     | descartado                         |
| Chamado do próprio post-only  | aceito     | aceito                             |
| Computador da entidade raiz   | aceito     | descartado                         |
| Computador da entidade Teste  | aceito     | descartado (sem direito de ver ativos, como na lista) |
| Usuários                      | aceitos    | aceitos                            |
| Obrigatória só com item inválido | —       | recusada com a mensagem            |

Os dados de teste foram apagados.
