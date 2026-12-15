<?php

namespace GlpiPlugin\Extendedforms;

use CommonGLPI;
use Config;
use DBmysql;
use Glpi\Application\View\TemplateRenderer;
use Glpi\Form\Comment;
use Glpi\Form\Condition\ValidationStrategy;
use Glpi\Form\Condition\VisibilityStrategy;
use Glpi\Form\Export\Context\DatabaseMapper;
use Glpi\Form\Export\Serializer\FormSerializer;
use Glpi\Form\Form;
use Glpi\Form\Question;
use Glpi\Form\Section;
use Session;
use Throwable;

/**
 * Repositório de perguntas.
 *
 * Os modelos são perguntas comuns de um formulário "repositório", criado
 * pelo plugin, inativo e escondido da lista de formulários. Eles são
 * editados com o próprio editor do GLPI, aberto pela página de configuração
 * do plugin (front/config.php).
 * Esta classe também cria a aba "Repositório" nos formulários e copia
 * modelos para dentro deles.
 */
final class Repository extends CommonGLPI
{
    public static $rightname = 'form';

    private const CONFIG_CONTEXT = 'plugin:extendedforms';

    /** Lista dos modelos, com a busca nativa do GLPI (front/model.php). */
    public const LIST_PAGE = '/plugins/extendedforms/front/model.php';

    /** Editor dos modelos e criação do repositório (front/config.php). */
    public const EDITOR_PAGE = '/plugins/extendedforms/front/config.php';

    /** Configurações do plugin, como o backup dos modelos (front/settings.php). */
    public const SETTINGS_PAGE = '/plugins/extendedforms/front/settings.php';

    public static function getTypeName($nb = 0)
    {
        return __('Question repository', 'extendedforms');
    }

    public static function getIcon()
    {
        return 'ti ti-books';
    }

    /**
     * Item do plugin no menu Administração (registrado no setup.php com o
     * hook MENU_TOADD). Só aparece para quem pode ler e editar formulários,
     * a mesma regra da página que ele abre (front/config.php). Exigir "ler"
     * garante que quem não vê "Formulários" no menu também não vê este item.
     *
     * @return array{title: string, page: string, icon: string, links: array<string, string>}|false
     */
    public static function getMenuContent()
    {
        if (!Session::haveRightsAnd(Form::$rightname, [READ, UPDATE])) {
            return false;
        }

        // 'links' cria os botões do cabeçalho da página: "add" vira o
        // "+ Adicionar", que abre o editor dos modelos.
        return [
            'title' => self::getTypeName(),
            'page'  => self::LIST_PAGE,
            'icon'  => 'fa fa-book',
            'links' => [
                'search' => self::LIST_PAGE,
                'add'    => self::EDITOR_PAGE,
            ],
        ];
    }

    /**
     * ID do formulário usado como repositório (0 = nenhum).
     * Fica salvo na configuração do GLPI, no contexto do plugin.
     */
    public static function getRepositoryFormId(): int
    {
        $config = Config::getConfigurationValues(self::CONFIG_CONTEXT, ['repository_forms_id']);
        return (int) ($config['repository_forms_id'] ?? 0);
    }

    public static function setRepositoryFormId(int $forms_id): void
    {
        Config::setConfigurationValues(self::CONFIG_CONTEXT, ['repository_forms_id' => $forms_id]);
    }

    public static function getRepositoryForm(): ?Form
    {
        $forms_id = self::getRepositoryFormId();
        if ($forms_id === 0) {
            return null;
        }

        $form = Form::getById($forms_id);
        return $form instanceof Form ? $form : null;
    }

    /** Se o usuário atual pode editar o formulário-repositório (e salvar modelos nele). */
    public static function canUpdateRepository(): bool
    {
        $repository = self::getRepositoryForm();
        return $repository !== null && $repository->can($repository->getID(), UPDATE);
    }

    /**
     * Se o usuário atual pode criar o formulário-repositório: ele fica na
     * entidade raiz, então é preciso poder criar formulários nela.
     */
    public static function canCreateRepository(): bool
    {
        // can() recebe $input por referência: precisa ser uma variável
        $input = ['entities_id' => 0, 'is_recursive' => 1];
        return (new Form())->can(-1, CREATE, $input);
    }

    /**
     * Cria o formulário que guarda os modelos e o define como repositório.
     * Sem destinos (não gera chamado) e sem controle de acesso (ninguém
     * consegue preencher), além de inativo.
     */
    public static function createRepositoryForm(): Form
    {
        $form = new Form();
        $forms_id = $form->add([
            'name'                  => __('Question repository', 'extendedforms'),
            'entities_id'           => 0,
            'is_recursive'          => 1,
            'is_active'             => 0,
            '_init_destinations'    => false,
            '_init_access_policies' => false,
        ]);
        if (!$forms_id) {
            throw new RepositoryException('Unable to create the repository form');
        }

        self::setRepositoryFormId($forms_id);
        return $form;
    }

    /** Seção do repositório pelo ID (null se não for uma seção do repositório). */
    public static function getRepositorySection(int $sections_id): ?Section
    {
        $repository = self::getRepositoryForm();
        $section    = Section::getById($sections_id);
        if (
            $repository === null
            || !$section instanceof Section
            || (int) $section->fields['forms_forms_id'] !== $repository->getID()
        ) {
            return null;
        }

        return $section;
    }

    /** Seção onde está um modelo (null se a pergunta não for do repositório). */
    public static function getSectionOfModel(int $questions_id): ?Section
    {
        $question = Question::getById($questions_id);

        return $question instanceof Question
            ? self::getRepositorySection((int) $question->fields['forms_sections_id'])
            : null;
    }

    /**
     * Apaga um modelo do repositório. Usado pela lixeira de cada linha da
     * lista e pela ação global "Excluir permanentemente".
     * A exclusão é feita pela classe de perguntas do GLPI (Question), como no
     * editor de formulários: assim o hook ITEM_PURGE do plugin limpa os
     * vínculos, e as cópias nos outros formulários continuam existindo.
     * Quem chama é responsável por verificar a permissão (canUpdateRepository).
     *
     * @return bool false se a pergunta não for um modelo do repositório
     */
    public static function deleteModel(int $questions_id): bool
    {
        // O id vem do navegador: só apaga se a pergunta estiver no repositório
        if (self::getSectionOfModel($questions_id) === null) {
            return false;
        }

        return (new Question())->delete(['id' => $questions_id]);
    }

    /**
     * Repõe no repositório os modelos de um backup que não existem mais.
     * A importação do GLPI sempre cria um formulário novo, com uuids novos.
     * Por isso: importa num formulário temporário, move para o repositório só
     * as perguntas cujo uuid original sumiu, e apaga o temporário.
     * Devolver o uuid original à pergunta reposta é o que permite importar o
     * mesmo arquivo de novo sem duplicar.
     * Quem chama é responsável por verificar a permissão (canUpdateRepository).
     *
     * @return array{restored: int, skipped: int}
     */
    public static function importBackup(string $json): array
    {
        /** @var DBmysql $DB */
        global $DB;

        $repository = self::getRepositoryForm();
        if ($repository === null) {
            throw new RepositoryException('The question repository does not exist');
        }

        // O backup tem exatamente um formulário (o repositório)
        $data = json_decode($json, true);
        if (!is_array($data) || !is_array($data['forms'] ?? null) || count($data['forms']) !== 1) {
            throw new RepositoryException('The file is not a repository backup');
        }
        $spec           = $data['forms'][0];
        $question_specs = $spec['questions'] ?? [];
        $section_specs  = is_array($spec['sections'] ?? null) ? array_column($spec['sections'], null, 'id') : [];
        if (!is_array($question_specs) || !self::isValidBackupStructure($question_specs, $section_specs)) {
            throw new RepositoryException('The file is not a repository backup');
        }

        // Quais perguntas e seções do arquivo ainda existem. Consultado antes
        // de importar, direto no banco, para não depender de nenhum cache.
        $existing_questions = [];
        $existing_sections  = [];
        $question_uuids     = array_column($question_specs, 'uuid');
        $section_uuids      = array_column($section_specs, 'uuid');
        if ($question_uuids !== []) {
            $existing_questions = array_column((new Question())->find(['uuid' => $question_uuids]), 'id', 'uuid');
        }
        if ($section_uuids !== []) {
            $existing_sections = array_column((new Section())->find(['uuid' => $section_uuids]), null, 'uuid');
        }

        // Nada faltando: nem precisa importar
        if (count($existing_questions) === count($question_specs)) {
            return ['restored' => 0, 'skipped' => count($question_specs)];
        }

        // Posição da próxima seção movida: depois da última do repositório
        $next_rank = 0;
        foreach ($repository->getSections() as $section) {
            $next_rank = max($next_rank, (int) $section->fields['rank'] + 1);
        }

        // O mapper guarda "uuid do arquivo => id criado" durante a importação
        $mapper   = new DatabaseMapper(Session::getActiveEntities());
        $imported = (new FormSerializer())->importFormsFromJson($json, $mapper)->getImportedForms();
        if ($imported === []) {
            throw new RepositoryException('The backup could not be imported');
        }
        $temporary = current($imported);

        $targets = []; // [id original da seção => Section de destino]
        $result  = ['restored' => 0, 'skipped' => 0];

        $DB->beginTransaction();
        try {
            foreach ($question_specs as $question_spec) {
                // Modelo ainda existe: nada a repor
                if (isset($existing_questions[$question_spec['uuid']])) {
                    $result['skipped']++;
                    continue;
                }

                $original_id = $question_spec['section_id'];
                if (!isset($targets[$original_id])) {
                    $section_uuid = $section_specs[$original_id]['uuid'];
                    $existing     = $existing_sections[$section_uuid] ?? null;

                    if ($existing !== null && (int) $existing['forms_forms_id'] === $repository->getID()) {
                        // A seção original continua no repositório
                        $targets[$original_id] = Section::getById($existing['id']);
                    } else {
                        // Move a seção importada para o fim do repositório. Só
                        // recebe o uuid original se ele estiver livre.
                        $sections_id = $mapper->getItemId(Section::class, $section_uuid);
                        $update      = ['forms_forms_id' => $repository->getID(), 'rank' => $next_rank++];
                        if ($existing === null) {
                            $update['uuid'] = $section_uuid;
                        }
                        $DB->update(Section::getTable(), $update, ['id' => $sections_id]);
                        $targets[$original_id] = Section::getById($sections_id);
                    }
                }
                $target = $targets[$original_id];

                // Atualização direta no banco: é só trocar a pergunta de lugar
                // e devolver o uuid. As condições são zeradas porque apontam
                // para os uuids novos das outras perguntas importadas (mesma
                // regra de copyQuestion).
                $DB->update(Question::getTable(), [
                    'uuid'                  => $question_spec['uuid'],
                    'forms_sections_id'     => $target->getID(),
                    'forms_sections_uuid'   => $target->fields['uuid'],
                    'vertical_rank'         => self::getNextRank($target),
                    'horizontal_rank'       => null,
                    'visibility_strategy'   => VisibilityStrategy::ALWAYS_VISIBLE->value,
                    'conditions'            => '[]',
                    'validation_strategy'   => ValidationStrategy::NO_VALIDATION->value,
                    'validation_conditions' => '[]',
                ], ['id' => $mapper->getItemId(Question::class, $question_spec['uuid'])]);
                $result['restored']++;
            }
            $DB->commit();
        } catch (Throwable $e) {
            $DB->rollback();
            throw $e;
        } finally {
            // Apaga o temporário de vez, com as seções e perguntas que sobraram
            $temporary->delete(['id' => $temporary->getID()], true);
        }

        return $result;
    }

    /**
     * Confere, antes de importar, os campos do backup que importBackup usa:
     * cada pergunta com uuid e com uma seção que existe no arquivo, e cada
     * seção com uuid. Um arquivo editado à mão ou de outro sistema para aqui,
     * com a mensagem de arquivo inválido, em vez de falhar no meio.
     *
     * @param array<mixed> $question_specs
     * @param array<mixed> $section_specs [id da seção no arquivo => seção]
     */
    private static function isValidBackupStructure(array $question_specs, array $section_specs): bool
    {
        foreach ($section_specs as $section_spec) {
            if (!is_array($section_spec) || !is_string($section_spec['uuid'] ?? null) || $section_spec['uuid'] === '') {
                return false;
            }
        }
        foreach ($question_specs as $question_spec) {
            if (
                !is_array($question_spec)
                || !is_string($question_spec['uuid'] ?? null)
                || $question_spec['uuid'] === ''
                || !is_scalar($question_spec['section_id'] ?? null)
                || !isset($section_specs[$question_spec['section_id']])
            ) {
                return false;
            }
        }
        return true;
    }

    /** Endereço da aba Configurações (front/settings.php). */
    public static function getSettingsPageUrl(): string
    {
        global $CFG_GLPI;
        return $CFG_GLPI['root_doc'] . self::SETTINGS_PAGE;
    }

    /**
     * Abas do plugin (Perguntas, Modelos de termo e Configurações), mostradas
     * no topo das páginas. Cada aba é uma página: são links com aparência de aba.
     *
     * @param 'models'|'term_templates'|'settings' $active Aba da página atual
     */
    public static function showTabs(string $active): void
    {
        TemplateRenderer::getInstance()->display('@extendedforms/tabs.html.twig', [
            'active'       => $active,
            'models_url'   => Model::getSearchURL(),
            'settings_url' => self::getSettingsPageUrl(),
            'term_templates_url'   => TermTemplate::getSearchURL(),
            'term_templates_count' => countElementsInTable(TermTemplate::getTable(), getEntitiesRestrictCriteria(TermTemplate::getTable(), '', '', true)),
            'count'        => countElementsInTable(Model::getTable(), Model::getRepositoryCriteria()),
        ]);
    }

    /**
     * Seção vazia para o "+ Adicionar": reaproveita uma que não tenha
     * perguntas nem comentários; se não houver, cria uma no fim.
     * Reaproveitar evita acumular seções vazias quando a pessoa abre o
     * "+ Adicionar" e sai sem salvar nada.
     */
    public static function getEmptySection(): Section
    {
        $repository = self::getRepositoryForm();
        if ($repository === null) {
            throw new RepositoryException('The question repository does not exist');
        }

        $max_rank = -1;
        foreach ($repository->getSections() as $section) {
            $max_rank = max($max_rank, (int) $section->fields['rank']);
            if ($section->getQuestions() === [] && $section->getFormComments() === []) {
                return $section;
            }
        }

        $section = new Section();
        if (!$section->add(['forms_forms_id' => $repository->getID(), 'name' => '', 'rank' => $max_rank + 1])) {
            throw new RepositoryException('Unable to create the section');
        }

        return $section;
    }

    /** Endereço da página de configuração do plugin. */
    public static function getConfigPageUrl(): string
    {
        global $CFG_GLPI;
        return $CFG_GLPI['root_doc'] . self::EDITOR_PAGE;
    }

    /**
     * Hook add_default_where: esconde o formulário-repositório das listas
     * de formulários do GLPI (Administração > Formulários). Ele continua
     * acessível pela página de configuração do plugin.
     *
     * @param array{0: string, 1: array} $params [itemtype, critérios WHERE]
     * @return array{0: string, 1: array}
     */
    public static function hideRepositoryFromSearch(array $params): array
    {
        [$itemtype, $criteria] = $params;

        $forms_id = self::getRepositoryFormId();
        if ($itemtype === Form::class && $forms_id > 0) {
            $criteria[] = [Form::getTable() . '.id' => ['<>', $forms_id]];
        }

        return [$itemtype, $criteria];
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if (!$item instanceof Form || !$item->can($item->getID(), UPDATE)) {
            return '';
        }

        return self::createTabEntry(self::getTypeName(), 0, null, self::getIcon());
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if ($item instanceof Form) {
            self::showForForm($item);
        }
        return true;
    }

    /**
     * Conteúdo da aba "Repositório" de um formulário.
     */
    public static function showForForm(Form $form): void
    {
        $repository = self::getRepositoryForm();

        $models          = [];
        $models_sections = [];
        if ($repository !== null && $repository->getID() !== $form->getID()) {
            foreach ($repository->getQuestions() as $question) {
                $type = $question->getQuestionType();
                $models[] = [
                    'id'   => $question->getID(),
                    'name' => $question->fields['name'],
                    'type' => $type !== null ? $type->getName() : '',
                ];
            }

            // Seções do repositório que podem ser adicionadas inteiras: as que
            // têm nome (criadas por "Adicionar seção" ou com mais de uma
            // pergunta). Fica de fora a "Primeira seção" que o GLPI cria junto
            // com o formulário-repositório.
            foreach ($repository->getSections() as $section) {
                $questions = self::getSortedQuestions($section);
                $name      = trim((string) $section->fields['name']);
                if (
                    $name === ''
                    || $questions === []
                    || ((int) $section->fields['rank'] === 0 && in_array($name, ['First section', __('First section')], true))
                ) {
                    continue;
                }
                $models_sections[] = [
                    'id'        => $section->getID(),
                    'name'      => $section->fields['name'],
                    'questions' => array_map(fn(Question $question) => $question->fields['name'], $questions),
                ];
            }
        }

        $sections = [];
        foreach (array_values($form->getSections()) as $index => $section) {
            $sections[$section->getID()] = $section->fields['name'] !== ''
                ? $section->fields['name']
                : sprintf(__('Section %d', 'extendedforms'), $index + 1);
        }

        TemplateRenderer::getInstance()->display('@extendedforms/repository_tab.html.twig', [
            'form'          => $form,
            'repository'    => $repository,
            'is_repository' => $repository !== null && $repository->getID() === $form->getID(),
            'models'        => $models,
            'model_sections' => $models_sections,
            'sections'      => $sections,
            'linked'        => self::getLinkedQuestions($form),
            'own_questions' => self::canUpdateRepository() ? self::getUnlinkedQuestions($form) : [],
            'config_url'    => self::getConfigPageUrl(),
        ]);
    }

    /**
     * Copia um modelo para o fim de uma seção e grava o vínculo.
     *
     * @return int ID da pergunta criada
     */
    public static function addModelToSection(Question $model, Section $section): int
    {
        $repository = self::getRepositoryForm();
        if ($repository === null || $model->getForm()->getID() !== $repository->getID()) {
            throw new RepositoryException('The question is not a model of the repository');
        }

        $copy_id = self::copyQuestion($model, $section);

        (new QuestionLink())->add([
            'forms_questions_id'       => $copy_id,
            'forms_questions_id_model' => $model->getID(),
        ]);

        return $copy_id;
    }

    /**
     * Adiciona ao formulário uma seção do repositório com todas as perguntas
     * dela, na ordem do repositório, cada uma vinculada ao seu modelo (como
     * no "Adicionar" de um modelo só). Se a primeira seção do formulário
     * ainda está vazia, ela recebe o nome, a descrição e as perguntas; senão,
     * cria uma seção nova no fim. O GLPI só mostra os nomes das seções
     * quando o formulário tem mais de uma.
     *
     * @return int quantidade de perguntas adicionadas
     */
    public static function addSectionToForm(Section $model_section, Form $form): int
    {
        $repository = self::getRepositoryForm();
        if (
            $repository === null
            || (int) $model_section->fields['forms_forms_id'] !== $repository->getID()
            || $form->getID() === $repository->getID()
        ) {
            throw new RepositoryException('The section is not a section of the repository');
        }

        $questions = self::getSortedQuestions($model_section);
        if ($questions === []) {
            throw new RepositoryException('The section has no questions');
        }

        // Tudo ou nada: se uma cópia falhar, o formulário não fica com metade da seção
        /** @var DBmysql $DB */
        global $DB;
        $DB->beginTransaction();
        try {
            $max_rank = -1;
            $first    = null;
            foreach ($form->getSections() as $section) {
                $max_rank = max($max_rank, (int) $section->fields['rank']);
                if ($first === null || (int) $section->fields['rank'] < (int) $first->fields['rank']) {
                    $first = $section;
                }
            }

            if ($first !== null && self::isEmptySection($first)) {
                // Primeira seção ainda vazia (formulário novo): ela vira a seção
                // do repositório, com o nome e a descrição dela
                if (!$first->update([
                    'id'          => $first->getID(),
                    'name'        => $model_section->fields['name'],
                    'description' => $model_section->fields['description'],
                ])) {
                    throw new RepositoryException('Unable to rename the section');
                }
                $target = $first;
            } else {
                $target = new Section();
                if (!$target->add([
                    'forms_forms_id' => $form->getID(),
                    'name'           => $model_section->fields['name'],
                    'description'    => $model_section->fields['description'],
                    'rank'           => $max_rank + 1,
                ])) {
                    throw new RepositoryException('Unable to create the section');
                }
            }

            // uuid do modelo => uuid da cópia, para refazer as condições internas
            $uuids = [];
            $copies = [];
            foreach ($questions as $model) {
                $copy = Question::getById(self::addModelToSection($model, $target));
                if ($copy instanceof Question) {
                    $uuids[$model->fields['uuid']] = $copy->fields['uuid'];
                    $copies[] = [$model, $copy];
                }
            }
            foreach ($copies as [$model, $copy]) {
                self::copyInternalConditions($model, $copy, $uuids);
            }
            $DB->commit();
        } catch (Throwable $e) {
            $DB->rollBack();
            throw $e;
        }

        return count($questions);
    }

    /**
     * Copia as condições de visibilidade e de validação de um modelo para a
     * cópia dele, quando todas apontam para perguntas da mesma seção (que
     * vieram junto): as referências passam a apontar para as cópias. Se
     * alguma condição apontar para fora da seção, aquele conjunto de
     * condições não é copiado (a cópia fica sempre visível ou sem validação),
     * porque copiar só parte das condições mudaria a regra.
     *
     * @param array<string, string> $uuids uuid do modelo => uuid da cópia
     */
    private static function copyInternalConditions(Question $model, Question $copy, array $uuids): void
    {
        /** @var DBmysql $DB */
        global $DB;

        $update = [];
        $pairs  = [
            ['visibility_strategy', 'conditions'],
            ['validation_strategy', 'validation_conditions'],
        ];
        foreach ($pairs as [$strategy_field, $conditions_field]) {
            $conditions = json_decode((string) $model->fields[$conditions_field], true);
            if (!is_array($conditions) || $conditions === []) {
                continue;
            }

            $remapped = self::remapConditions($conditions, $uuids);
            if ($remapped === null) {
                continue;
            }
            $update[$strategy_field]   = $model->fields[$strategy_field];
            $update[$conditions_field] = json_encode($remapped);
        }

        if ($update !== []) {
            // Direto no banco: as colunas já estão no formato do GLPI, e um
            // update() comum dispararia a sincronização dos modelos à toa
            $DB->update(Question::getTable(), $update, ['id' => $copy->getID()]);
        }
    }

    /**
     * Condições com as perguntas trocadas pelas cópias, ou null se alguma
     * apontar para algo que não veio junto (outra seção, comentário...).
     *
     * @param array<mixed> $conditions
     * @param array<string, string> $uuids
     * @return array<mixed>|null
     */
    private static function remapConditions(array $conditions, array $uuids): ?array
    {
        foreach ($conditions as $index => $condition) {
            $item_uuid = is_array($condition) ? ($condition['item_uuid'] ?? null) : null;
            $item_type = is_array($condition) ? ($condition['item_type'] ?? null) : null;
            if ($item_type !== 'question' || !is_string($item_uuid) || !isset($uuids[$item_uuid])) {
                return null;
            }
            $conditions[$index]['item_uuid'] = $uuids[$item_uuid];
            $conditions[$index]['item']      = 'question-' . $uuids[$item_uuid];
        }
        return $conditions;
    }

    /** Seção sem perguntas nem comentários (lido direto do banco, sem o cache da seção). */
    private static function isEmptySection(Section $section): bool
    {
        return countElementsInTable(Question::getTable(), ['forms_sections_id' => $section->getID()]) === 0
            && countElementsInTable(Comment::getTable(), ['forms_sections_id' => $section->getID()]) === 0;
    }

    /**
     * Perguntas de uma seção na ordem em que aparecem (de cima para baixo e,
     * na mesma linha, da esquerda para a direita).
     *
     * @return Question[]
     */
    private static function getSortedQuestions(Section $section): array
    {
        $questions = array_values($section->getQuestions());
        usort(
            $questions,
            fn(Question $a, Question $b) => [(int) $a->fields['vertical_rank'], (int) $a->fields['horizontal_rank']]
                <=> [(int) $b->fields['vertical_rank'], (int) $b->fields['horizontal_rank']]
        );
        return $questions;
    }

    /**
     * Salva uma pergunta que já existe num formulário como modelo do
     * repositório, numa seção só dele (como o "+ Adicionar"): o editor do
     * repositório mostra a seção inteira do modelo aberto, então dividir a
     * seção com outro modelo faria os dois aparecerem juntos. A pergunta original passa
     * a ser uma cópia vinculada ao novo modelo, então recebe as edições
     * futuras do modelo como qualquer outra cópia.
     *
     * @return int ID do modelo criado
     */
    public static function saveQuestionAsModel(Question $question): int
    {
        $repository = self::getRepositoryForm();
        if ($repository === null) {
            throw new RepositoryException('The question repository does not exist');
        }
        if ($question->getForm()->getID() === $repository->getID()) {
            throw new RepositoryException('The question is already a model');
        }
        if ((new QuestionLink())->getFromDBByCrit(['forms_questions_id' => $question->getID()])) {
            throw new RepositoryException('The question already comes from the repository');
        }

        $model_id = self::copyQuestion($question, self::getEmptySection());

        (new QuestionLink())->add([
            'forms_questions_id'       => $question->getID(),
            'forms_questions_id_model' => $model_id,
        ]);

        return $model_id;
    }

    /**
     * Copia uma pergunta para o fim de uma seção (de outro formulário).
     * clone() é o mesmo mecanismo que o GLPI usa para duplicar formulários:
     * gera um uuid novo e copia as traduções da pergunta.
     */
    private static function copyQuestion(Question $source, Section $section): int
    {
        $copy_id = $source->clone([
            'forms_sections_id'     => $section->getID(),
            'vertical_rank'         => self::getNextRank($section),
            'horizontal_rank'       => 'NULL',
            // Condições apontam para perguntas do formulário de origem: não
            // fazem sentido no outro formulário.
            'visibility_strategy'   => VisibilityStrategy::ALWAYS_VISIBLE->value,
            'conditions'            => '[]',
            'validation_strategy'   => ValidationStrategy::NO_VALIDATION->value,
            'validation_conditions' => '[]',
        ]);

        if (!$copy_id) {
            throw new RepositoryException('Unable to copy the question');
        }

        // O clone() perde o valor padrão de alguns tipos nativos: regrava o original
        QuestionLink::copyDefaultValue($source, $copy_id);

        return $copy_id;
    }

    /**
     * Próxima posição livre no fim da seção. Perguntas e comentários
     * dividem a mesma sequência de posições. Lê direto do banco porque
     * o objeto Section guarda os blocos em cache.
     */
    private static function getNextRank(Section $section): int
    {
        /** @var DBmysql $DB */
        global $DB;

        $max = -1;
        foreach ([Question::getTable(), Comment::getTable()] as $table) {
            $row = $DB->request([
                'SELECT' => ['MAX' => 'vertical_rank AS max_rank'],
                'FROM'   => $table,
                'WHERE'  => ['forms_sections_id' => $section->getID()],
            ])->current();
            if ($row['max_rank'] !== null) {
                $max = max($max, (int) $row['max_rank']);
            }
        }
        return $max + 1;
    }

    /**
     * Perguntas deste formulário que não têm vínculo com o repositório
     * (as que podem ser salvas como modelo).
     *
     * @return array<int, array{id: int, name: string, type: string}>
     */
    private static function getUnlinkedQuestions(Form $form): array
    {
        $model_ids = self::getModelIds($form);

        $questions = [];
        foreach ($form->getQuestions() as $question) {
            if (isset($model_ids[$question->getID()])) {
                continue;
            }
            $type = $question->getQuestionType();
            $questions[] = [
                'id'   => $question->getID(),
                'name' => $question->fields['name'],
                'type' => $type !== null ? $type->getName() : '',
            ];
        }
        return $questions;
    }

    /**
     * Perguntas deste formulário que vieram do repositório.
     *
     * @return array<int, array{name: string, model: string}>
     */
    private static function getLinkedQuestions(Form $form): array
    {
        $model_ids = self::getModelIds($form);
        if ($model_ids === []) {
            return [];
        }

        // Nomes dos modelos numa consulta só
        $model_names = array_column(
            (new Question())->find(['id' => array_values(array_unique($model_ids))]),
            'name',
            'id'
        );

        $linked = [];
        foreach ($form->getQuestions() as $question) {
            if (!isset($model_ids[$question->getID()])) {
                continue;
            }
            $linked[] = [
                'name'  => $question->fields['name'],
                'model' => $model_names[$model_ids[$question->getID()]] ?? '',
            ];
        }
        return $linked;
    }

    /**
     * Vínculos das perguntas do formulário com o repositório, numa consulta só.
     *
     * @return array<int, int> [ID da cópia => ID do modelo]
     */
    private static function getModelIds(Form $form): array
    {
        $question_ids = array_map(fn(Question $question) => $question->getID(), array_values($form->getQuestions()));
        if ($question_ids === []) {
            return [];
        }

        $model_ids = [];
        foreach ((new QuestionLink())->find(['forms_questions_id' => $question_ids]) as $link) {
            $model_ids[(int) $link['forms_questions_id']] = (int) $link['forms_questions_id_model'];
        }
        return $model_ids;
    }
}
