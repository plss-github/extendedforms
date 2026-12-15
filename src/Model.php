<?php

namespace GlpiPlugin\Extendedforms;

use CommonDBTM;
use Glpi\Form\Form;
use Glpi\Form\Question;
use Glpi\Form\Section;
use Glpi\Form\QuestionType\QuestionTypesManager;
use Html;
use MassiveAction;
use Override;

/**
 * Modelo do repositório, visto pelo motor de busca do GLPI.
 *
 * Um modelo é uma pergunta comum (Glpi\Form\Question) guardada no
 * formulário-repositório. A classe de perguntas do GLPI não tem opções de
 * busca, então ela não pode ser listada com a barra "Pesquisar / Ordenação".
 * Esta classe existe só para isso: aponta para a mesma tabela das perguntas
 * e declara as colunas da lista (front/model.php).
 *
 * Ela não cria nem altera perguntas: isso continua sendo feito pelo editor
 * de formulários do GLPI (front/config.php). A única ação da lista é excluir
 * modelos, e mesmo essa é repassada para a classe de perguntas do GLPI.
 */
final class Model extends CommonDBTM
{
    public static $rightname = 'form';

    /**
     * Usa a tabela das perguntas do GLPI em vez de uma tabela própria
     * (que seria glpi_plugin_extendedforms_models).
     */
    #[Override]
    public static function getTable($classname = null)
    {
        if ($classname !== null && $classname !== self::class) {
            return parent::getTable($classname);
        }

        return Question::getTable();
    }

    #[Override]
    public static function getTypeName($nb = 0)
    {
        return _n('Question model', 'Question models', $nb, 'extendedforms');
    }

    #[Override]
    public static function getIcon()
    {
        return Repository::getIcon();
    }

    /**
     * O nome de cada modelo na lista é um link para esta página: o editor
     * do repositório, onde todos os modelos são editados.
     */
    #[Override]
    public static function getFormURL($full = true)
    {
        global $CFG_GLPI;

        return ($full ? $CFG_GLPI['root_doc'] : '') . Repository::EDITOR_PAGE;
    }

    /**
     * Colunas disponíveis na lista e critérios da busca.
     * A opção 1 (Nome, com link) vem da classe pai.
     */
    #[Override]
    public function rawSearchOptions()
    {
        $options = parent::rawSearchOptions();

        // A opção 1 (Nome, com link) vem da classe pai. Como a tabela é a das
        // perguntas do GLPI, sem 'itemtype' o link apontaria para a tela
        // genérica de Question em vez do editor do repositório (getFormURL).
        foreach ($options as &$option) {
            if (($option['id'] ?? null) == 1) {
                $option['itemtype'] = self::class;
            }
        }
        unset($option);

        $options[] = [
            'id'            => '2',
            'table'         => self::getTable(),
            'field'         => 'id',
            'name'          => __('ID'),
            'datatype'      => 'number',
            'massiveaction' => false,
        ];
        $options[] = [
            'id'            => '3',
            'table'         => self::getTable(),
            'field'         => 'type',
            'name'          => __('Type'),
            // O banco guarda o nome da classe do tipo; a lista mostra o nome
            // legível (getSpecificValueToDisplay). 'itemtype' é necessário
            // porque a tabela pertence à classe de perguntas do GLPI.
            'datatype'      => 'specific',
            'itemtype'      => self::class,
            'nosearch'      => true,
            'massiveaction' => false,
        ];
        $options[] = [
            'id'            => '4',
            'table'         => QuestionLink::getTable(),
            'field'         => 'id',
            'name'          => __('Questions using the model', 'extendedforms'),
            'datatype'      => 'count',
            'forcegroupby'  => true,
            'usehaving'     => true,
            'massiveaction' => false,
            'joinparams'    => [
                'jointype'  => 'child',
                'linkfield' => 'forms_questions_id_model',
            ],
        ];
        $options[] = [
            'id'            => '5',
            'table'         => Section::getTable(),
            'field'         => 'name',
            'name'          => Section::getTypeName(1),
            'datatype'      => 'string',
            'massiveaction' => false,
        ];
        $options[] = [
            'id'            => '6',
            'table'         => Form::getTable(),
            'field'         => 'name',
            'name'          => __('Used in', 'extendedforms'),
            'datatype'      => 'string',
            'forcegroupby'  => true,
            'massiveaction' => false,
            // Caminho até o nome do formulário, de dentro para fora:
            // modelo -> vínculos -> cópia -> seção da cópia -> formulário
            'joinparams'    => [
                'beforejoin' => [
                    'table'      => Section::getTable(),
                    'joinparams' => [
                        'beforejoin' => [
                            'table'      => Question::getTable(),
                            'linkfield'  => 'forms_questions_id',
                            'joinparams' => [
                                'beforejoin' => [
                                    'table'      => QuestionLink::getTable(),
                                    'joinparams' => [
                                        'jointype'  => 'child',
                                        'linkfield' => 'forms_questions_id_model',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
        $options[] = [
            'id'            => '7',
            'table'         => self::getTable(),
            // A coluna não mostra o uuid: o campo só serve de "gancho" para
            // getSpecificValueToDisplay() desenhar os ícones de cada linha.
            'field'         => 'uuid',
            'name'          => __('Actions'),
            'datatype'      => 'specific',
            'itemtype'      => self::class,
            'nosearch'      => true,
            'nosort'        => true,
            'massiveaction' => false,
        ];

        return $options;
    }

    /**
     * Texto mostrado na coluna "Tipo": o nome do tipo de pergunta
     * (ex.: "CPF") em vez do nome da classe gravado no banco.
     * O motor de busca espera HTML já escapado.
     */
    #[Override]
    public static function getSpecificValueToDisplay($field, $values, array $options = [])
    {
        if (!is_array($values)) {
            $values = [$field => $values];
        }

        if ($field === 'type') {
            $type = (string) ($values[$field] ?? '');
            if (!QuestionTypesManager::getInstance()->isValidQuestionType($type)) {
                return '';
            }

            return htmlescape((new $type())->getName());
        }

        // Coluna "Ações": lápis (abre o editor) e lixeira. A lixeira é um
        // botão do formulário "extendedforms-delete-model", que fica no fim
        // de front/model.php: a lista já está dentro do formulário das ações
        // globais, e um formulário não pode ficar dentro de outro.
        if ($field === 'uuid') {
            $id = (int) ($options['raw_data']['id'] ?? 0);
            if ($id === 0) {
                return '';
            }

            $out = '<a class="btn btn-sm btn-icon btn-ghost-secondary" href="'
                . htmlescape(self::getFormURLWithID($id)) . '" title="' . __s('Edit') . '">'
                . '<i class="ti ti-pencil"></i></a>';

            if (Repository::canUpdateRepository()) {
                $out .= ' <button type="submit" class="btn btn-sm btn-icon btn-ghost-danger"'
                    . ' form="extendedforms-delete-model" name="delete_model" value="' . $id . '"'
                    . ' title="' . _sx('button', 'Delete permanently') . '"'
                    . ' onclick="return confirm(\'' . htmlescape(jsescape(__('Confirm the final deletion?'))) . '\');">'
                    . '<i class="ti ti-trash"></i></button>';
            }

            return $out;
        }

        return parent::getSpecificValueToDisplay($field, $values, $options);
    }

    /**
     * Bloqueia as ações em massa padrão do GLPI: elas mexeriam direto na
     * tabela de perguntas, pulando as regras do editor de formulários.
     * A única ação da lista é a de getSpecificMassiveActions().
     */
    #[Override]
    public function getForbiddenStandardMassiveAction()
    {
        return ['update', 'clone', 'delete', 'purge', 'restore', 'add_transfer_list', 'amend_comment', 'add_note'];
    }

    /**
     * Ações do botão "Ações" da lista: só "Excluir permanentemente".
     * É por existir pelo menos uma ação que o GLPI desenha a coluna de
     * caixinhas de seleção.
     */
    #[Override]
    public function getSpecificMassiveActions($checkitem = null)
    {
        // Não chama a classe pai: as ações dela (transferir, desbloquear...)
        // não fazem sentido para modelos de pergunta.
        $repository = Repository::getRepositoryForm();
        if ($repository === null || !$repository->can($repository->getID(), UPDATE)) {
            return [];
        }

        $key = self::class . MassiveAction::CLASS_ACTION_SEPARATOR . 'delete_model';

        return [$key => '<i class="ti ti-trash"></i>' . _sx('button', 'Delete permanently')];
    }

    /**
     * Janela mostrada depois de escolher a ação: aviso e botão de confirmar.
     */
    #[Override]
    public static function showMassiveActionsSubForm(MassiveAction $ma)
    {
        if ($ma->getAction() !== 'delete_model') {
            return parent::showMassiveActionsSubForm($ma);
        }

        echo '<p>' . __s('The copies of these models in other forms are kept, but stop being updated.', 'extendedforms') . '</p>';
        echo Html::submit(_x('button', 'Delete permanently'), ['name' => 'massiveaction']);

        return true;
    }

    /**
     * Executa a ação nos modelos marcados. A exclusão é feita pela classe de
     * perguntas do GLPI (Question), como no editor de formulários: assim o
     * hook ITEM_PURGE do plugin limpa os vínculos com as cópias.
     */
    #[Override]
    public static function processMassiveActionsForOneItemtype(MassiveAction $ma, CommonDBTM $item, array $ids)
    {
        if ($ma->getAction() !== 'delete_model') {
            parent::processMassiveActionsForOneItemtype($ma, $item, $ids);
            return;
        }

        $can_update = Repository::canUpdateRepository();

        foreach ($ids as $id) {
            if (!$can_update) {
                $ma->itemDone($item->getType(), $id, MassiveAction::ACTION_NORIGHT);
                continue;
            }

            $ok = Repository::deleteModel((int) $id);
            $ma->itemDone($item->getType(), $id, $ok ? MassiveAction::ACTION_OK : MassiveAction::ACTION_KO);
        }
    }

    /**
     * Filtro sempre aplicado à lista: só as perguntas que estão nas seções
     * do formulário-repositório. Sem ele, a lista mostraria as perguntas de
     * todos os formulários do GLPI.
     *
     * @return array<string, int[]>
     */
    public static function getRepositoryCriteria(): array
    {
        $section_ids = [];
        $repository  = Repository::getRepositoryForm();
        if ($repository !== null) {
            foreach ($repository->getSections() as $section) {
                $section_ids[] = $section->getID();
            }
        }

        // Sem repositório (ou sem seções), 0 não corresponde a nenhuma seção: lista vazia
        return [self::getTable() . '.forms_sections_id' => $section_ids !== [] ? $section_ids : [0]];
    }
}
