# ExtendedForms

Plugin para o **GLPI 11** que complementa os formulários nativos com mais opções de perguntas e recursos de identificação e comentários.

> **Status:** em desenvolvimento. Já funcionam os tipos de pergunta **Cor**, **CPF**, **Lista com quantidade** e **Termo de aceite**, e o **repositório de perguntas** (modelos reutilizáveis que atualizam as cópias nos formulários), com lista de modelos e backup.

Este é também um projeto de **aprendizado**: a equipe está construindo o primeiro plugin de GLPI, então o escopo cresce em etapas pequenas.

## Funcionalidades

### Tipos de pergunta

Aparecem no editor de formulários (Administração > Formulários), junto com os tipos nativos.

| Tipo | O que faz |
| --- | --- |
| **Cor** | Seletor de cor do navegador. |
| **CPF** | Campo de texto que só aceita um CPF válido. Fica dentro de "Resposta curta". |
| **Lista com quantidade** | Linhas com um item e uma quantidade. O item pode ser texto, lista suspensa ou item do GLPI. |
| **Termo de aceite** | Mostra um termo e uma caixa de aceite. Sem marcar a caixa, o formulário não é enviado. |

#### Termo de aceite

- O **título** do termo é o nome da pergunta e o **texto** do termo é a descrição dela.
- A **frase de aceite** ao lado da caixa é editável (padrão: "Li e aceito os termos").
- Opção **Descrição no formulário**: desligada, o texto do termo fica recolhido atrás do link "Ler o termo".
- Opção **Download em PDF**: ligada, o chamado criado pelo formulário recebe um PDF anexo com o termo, quem aceitou e a data e hora.
- **Modelos de termo** (aba "Modelos de termo" do repositório de perguntas), no estilo dos modelos de notificação do GLPI:
  - **Conteúdo** no editor rico, com as tags da aba "Tags": `##titulo##`, `##texto##`, `##frase_aceite##`, `##usuario##`, `##login##`, `##email##`, `##data##`, `##formulario##`, `##chamado##`, `##chamado_titulo##`, `##entidade##` e `##resposta.Nome da pergunta##` (a resposta de outra pergunta do formulário). As tags antigas, como `{usuario}`, continuam valendo. Imagens coladas no editor entram no PDF.
  - **Papel timbrado:** o PDF anexado na aba "Documentos" do modelo é desenhado atrás de cada página. A página N do termo usa a página N do papel timbrado, e a última se repete.
  - **Margens:** topo, laterais e rodapé em mm, para o texto não ficar por cima do cabeçalho e do rodapé do papel timbrado.
  - **Pré-visualizar PDF**, no modelo e na pergunta, com dados de exemplo.
  - Na pergunta, com o PDF ligado, escolhe-se o modelo; sem modelo, o PDF usa o conteúdo padrão.
- O chamado mostra a frase aceita e o texto do termo como estava no momento do aceite, mesmo que o termo seja editado depois.
- O PDF só é gerado quando o formulário cria um chamado, mudança ou problema. Ele é um registro do sistema, não uma assinatura digital.
- O tipo não aparece em formulários respondidos sem login.

### Repositório de perguntas

Guarda **modelos** de perguntas que podem ser copiados para qualquer formulário. Quando um modelo é editado, as cópias são atualizadas.

- **Administração > Repositório de perguntas** abre a lista de modelos, com a busca nativa do GLPI, a seção de cada modelo e os formulários onde ele é usado.
- **+ Adicionar** abre o editor para criar uma ou mais perguntas de uma vez. Com mais de uma pergunta, a seção precisa de um nome.
- Cada linha tem os botões de editar e excluir; a ação em massa "Excluir permanentemente" apaga vários modelos. As cópias nos formulários continuam, mas deixam de ser atualizadas.
- Em cada formulário, a aba **Repositório** copia modelos para o formulário e salva perguntas do formulário como modelos.
- Aba **Configurações > Backup**:
  - **Exportar modelos** baixa um arquivo com todas as seções e perguntas do repositório.
  - **Importar modelos** repõe os modelos do arquivo que não existem mais. Os modelos existentes não são alterados, e as cópias em outros formulários não são religadas.

Os modelos ficam num formulário interno, inativo e escondido da lista de formulários. Só quem pode ler e editar formulários vê o repositório.

## Objetivo

Estender os formulários nativos do GLPI 11 (Administração > Formulários) sem alterar o core:

- mais opções de tipos de pergunta;
- comentários/observações para facilitar a identificação de perguntas e formulários.

O usuário técnico configura os recursos no editor de formulários. O usuário final apenas preenche o formulário e vê o resultado.

## Compatibilidade

- **GLPI:** 11.x. A intenção é suportar o máximo possível de subversões do 11. A compatibilidade real será testada e registrada nesta seção.
- A atualização do GLPI entre versões intermediárias (11.0 para 11.1) é manual, então cada subversão precisa ser testada separadamente.

| Versão do GLPI | Status |
| --- | --- |
| 11.0.11 | Testado em ambiente local de desenvolvimento |
| Outras subversões do 11 | A testar |

## Instalação (ambiente de teste)

Use sempre uma instância de **teste** do GLPI, nunca a de produção.

1. Clone o repositório dentro do diretório `plugins/` da instância, **com o nome da pasta em minúsculas**:

   ```bash
   cd /caminho/do/glpi/plugins
   git clone https://github.com/PedroBorgonhone/ExtendedForms.git extendedforms
   ```

   O nome da pasta deve ser exatamente `extendedforms`: o GLPI usa esse nome internamente e ele não pode mudar depois.

2. Instale as dependências PHP:

   ```bash
   cd extendedforms
   composer install
   ```

3. No GLPI, acesse **Configurar > Plugins**, instale e ative o plugin **ExtendedForms**.

## Estrutura do projeto

```
extendedforms/
├── setup.php            # registro do plugin, versão, pré-requisitos e hooks
├── hook.php             # funções de instalação e desinstalação
├── extendedforms.xml    # metadados do plugin
├── composer.json        # dependências e autoload PSR-4
├── src/                 # classes PHP (com namespace)
│   └── Form/            # tipos de pergunta
├── front/               # páginas do plugin (lista de modelos, editor, configurações)
├── ajax/                # respostas a chamadas do navegador
├── templates/           # templates de interface
├── locales/             # traduções (pt_BR)
├── lib/fpdi/            # biblioteca FPDI (MIT), para o papel timbrado dos modelos de termo
├── tests/               # testes automatizados
├── tools/               # scripts de apoio ao desenvolvimento
├── Makefile             # atalhos de desenvolvimento
└── .github/             # workflows de CI
```

O esqueleto também inclui configurações de qualidade de código (PHPStan, Psalm, Rector, PHP-CS-Fixer, PHPUnit), que serão adotadas gradualmente.

## Escopo

### Primeira versão (MVP)

1. Plugin instalável, ativável e removível em Configurar > Plugins, sem erros.
2. Uma página de configuração simples.
3. **Um** novo tipo de pergunta, o mais simples possível, funcionando no editor e no preenchimento do formulário.

### Depois do MVP

- Mais tipos de pergunta (feitos: CPF, Lista com quantidade, Termo de aceite).
- Repositório de perguntas, com lista de modelos e backup (feito).
- Tradução para português, em `locales/` (feito).
- Campo de observação/identificação por pergunta ou por formulário.
- Testes de compatibilidade em mais subversões do GLPI 11.

### Fora do escopo por enquanto

- Publicação no marketplace do GLPI.
- Migração de dados de plugins antigos.
- Qualquer funcionalidade que exija alterar o core do GLPI.

## Pontos a validar antes de implementar

Alguns pontos técnicos ainda não foram confirmados e podem mudar o escopo:

| # | Dúvida | Resultado |
| --- | --- | --- |
| 1 | Um plugin consegue registrar um tipo de pergunta novo nos formulários nativos? Por qual mecanismo? | Sim: `QuestionTypesManager::registerPluginQuestionType()` em `setup.php`, com uma classe que estende `AbstractQuestionType` |
| 2 | Existe hook para estender a tela do editor de formulários (por exemplo, um campo extra por pergunta)? | Pendente |
| 3 | Onde ficam os arquivos estáticos (CSS/JS) e os templates de um plugin no GLPI 11? | Templates Twig em `templates/` (usados como `@extendedforms/...`); scripts em `front/` e `ajax/` |
| 4 | Como declarar a compatibilidade mínima e máxima em `setup.php`? | Em `requirements.glpi.min`/`max` de `plugin_version_extendedforms()` (constantes `PLUGIN_EXTENDEDFORMS_MIN/MAX_GLPI_VERSION`) |

## Roadmap

- [x] Esqueleto gerado e repositório criado
- [x] Ambiente de teste: GLPI 11 + PHP + Composer rodando
- [x] Plugin instalável e ativável em Configurar > Plugins
- [ ] Spikes: responder os 4 pontos acima
- [x] Primeiro tipo de pergunta funcionando
- [x] Página de configuração
- [x] Mais tipos de pergunta: CPF, Lista com quantidade, Termo de aceite
- [x] Repositório de perguntas: lista de modelos, abas e backup (exportar e importar)
- [ ] Comentários/identificação por pergunta ou por formulário
- [ ] Testes de compatibilidade em subversões do GLPI 11
- [ ] Documentação de instalação e uso

## Desativação e desinstalação

- **Desativar** o plugin mantém tudo no banco. Enquanto ele estiver desativado, as perguntas dos tipos do plugin (Cor, CPF, Lista com quantidade, Termo de aceite) não aparecem nos formulários, o formulário do repositório aparece na lista de formulários e os termos aceitos deixam de gerar PDF.
- **Desinstalar** apaga o formulário do repositório (com os modelos), os vínculos entre modelos e cópias e a configuração do plugin. As cópias nos outros formulários continuam como perguntas comuns. As perguntas dos tipos do plugin continuam gravadas nos formulários, mas não aparecem até o plugin ser instalado de novo; troque o tipo delas ou apague-as antes de desinstalar. Os PDFs de termos já anexados aos chamados são documentos do GLPI e continuam lá. Os modelos de termo são apagados; os documentos deles (papel timbrado e imagens) ficam no GLPI, sem vínculo.

## Desenvolvimento

O script `plugin.sh` do esqueleto depende de `rsync` e de quebras de linha no padrão Linux. No Windows, o caminho mais simples é usar o **WSL** e clonar os repositórios dentro dele, para evitar a conversão de quebras de linha do Git do Windows.

## Referências

- [Documentação de desenvolvimento de plugins do GLPI](https://glpi-developer-documentation.readthedocs.io/en/master/plugins/tutorial.html)
- [Formulários do GLPI (documentação oficial)](https://help.glpi-project.org/documentation/12-en/administration/forms)
- [Plugin vazio oficial (`pluginsGLPI/empty`)](https://github.com/pluginsGLPI/empty)
- [Plugin de exemplo (`pluginsGLPI/example`)](https://github.com/pluginsGLPI/example)

## Licença

MIT. Veja o arquivo [LICENSE](LICENSE).

<!-- teste de acesso - Pedro -->
<!-- teste de acesso - Gabriel -->
