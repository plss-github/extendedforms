<?php

namespace GlpiPlugin\Extendedforms\Form;

use CommonDBTM;
use CommonTreeDropdown;
use Dropdown;
use Entity;
use Glpi\Application\View\TemplateRenderer;
use Glpi\DBAL\JsonFieldInterface;
use Glpi\Form\Condition\ConditionHandler\EmptyConditionHandler;
use Glpi\Form\Condition\ConditionHandler\RegexConditionHandler;
use Glpi\Form\Condition\ConditionHandler\VisibilityConditionHandler;
use Glpi\Form\Question;
use Glpi\Form\QuestionType\QuestionTypeItem;
use Glpi\Form\QuestionType\QuestionTypeItemExtraDataConfig;
use Glpi\Form\QuestionType\QuestionTypeValidationInterface;
use Glpi\Form\ValidationResult;
use Override;

use function Safe\json_decode;

/**
 * Pergunta "Objetos do GLPI" (categoria "Item") com a chave "Permitir
 * múltiplas escolhas" ligada: quem responde escolhe vários itens.
 *
 * No editor não aparece como tipo à parte: a pergunta nativa "Objetos do
 * GLPI" ganha a chave ao lado de "Obrigatório", e ligar a chave troca o tipo
 * da pergunta por este (public/js/item_multiple.js). "Listas suspensas" não
 * tem a chave.
 *
 * O editor é o mesmo da pergunta nativa (tipo de objeto, raiz da árvore,
 * profundidade e valor padrão); só muda o que a pessoa vê ao responder: uma
 * lista em que dá para escolher vários itens.
 *
 * Formato da resposta:
 * - Enviada pelo navegador: ['itemtype' => 'Computer', 'items_id' => [1, 2]]
 *   (sem nada escolhido, items_id chega vazio ou nem chega).
 * - Gravada: [['itemtype' => 'Computer', 'items_id' => 1], ['itemtype' => 'Computer', 'items_id' => 2]]
 *   É o formato de lista que os itens associados do GLPI já entendem.
 */
final class QuestionTypeItemMultiple extends QuestionTypeItem implements QuestionTypeValidationInterface
{
    /** Máximo de itens guardados numa resposta (o resto é descartado). */
    public const MAX_ITEMS = 100;

    /** Logo depois de "Objetos do GLPI" (10); fica escondido do seletor de tipo. */
    #[Override]
    public function getWeight(): int
    {
        return 20;
    }

    /**
     * Mesmo nome do tipo nativo: no editor a pergunta continua aparecendo
     * como "Objetos do GLPI", e a diferença é a chave
     * "Permitir múltiplas escolhas" ligada (ver public/js/item_multiple.js).
     */
    #[Override]
    public function getName(): string
    {
        return parent::getName();
    }

    /**
     * A chave "Permitir múltiplas escolhas", ao lado de "Obrigatório", ligada.
     * Ela não tem name: não vai para o extra_data. Desligar troca a pergunta
     * de volta para o tipo nativo (public/js/item_multiple.js), que recebe a
     * mesma chave, desligada, pelo JavaScript.
     */
    #[Override]
    public function renderAdministrationOptionsTemplate(?Question $question): string
    {
        $template = <<<TWIG
            <label class="form-check form-switch mb-0 cursor-pointer" data-extendedforms-item-multiple>
                <input class="form-check-input" type="checkbox" checked>
                <span class="form-check-label">{{ label }}</span>
            </label>
TWIG;

        return TemplateRenderer::getInstance()->renderFromStringTemplate($template, [
            'label' => __('Allow multiple choices', 'extendedforms'),
        ]);
    }

    #[Override]
    public function renderEndUserTemplate(Question $question): string
    {
        $itemtype = $this->getDefaultValueItemtype($question) ?? '0';

        $default_items_id = $this->getDefaultValueItemId($question);
        $values = self::isSelectedId($itemtype, $default_items_id) ? [$default_items_id] : [];

        $template = <<<TWIG
            {% import 'components/form/fields_macros.html.twig' as fields %}

            {{ fields.hiddenField(question.getEndUserInputName() ~ '[itemtype]', itemtype) }}
            {% set dropdown_options = {
                'no_label'    : true,
                'right'       : 'all',
                'aria_label'  : aria_label,
                'mb'          : '',
                'addicon'     : false,
                'comments'    : false,
                'condition'   : dropdown_restriction_params,
                'nochecklimit': true,
                'multiple'    : true,
                'width'       : '100%',
            } %}
            {% if displaywith is not empty %}
                {% set dropdown_options = dropdown_options|merge({'displaywith': displaywith}) %}
            {% endif %}
            {{ fields.dropdownField(
                itemtype,
                question.getEndUserInputName() ~ '[items_id]',
                values,
                '',
                dropdown_options
            ) }}
TWIG;

        return TemplateRenderer::getInstance()->renderFromStringTemplate($template, [
            'question'                    => $question,
            'itemtype'                    => $itemtype,
            'values'                      => $values,
            'aria_label'                  => $question->fields['name'],
            'dropdown_restriction_params' => $this->getDropdownRestrictionParams($question),
            'displaywith'                 => Dropdown::getDisplayWith($itemtype),
        ]);
    }

    #[Override]
    public function prepareEndUserAnswer(Question $question, mixed $answer): mixed
    {
        return $this->getAllowedItems($question, $answer);
    }

    /**
     * Chamado pelo GLPI ao enviar o formulário, antes de gravar: recusa o
     * envio se algum item não puder ser escolhido (só acontece com um envio
     * montado à mão). Assim uma pergunta obrigatória não passa com itens que
     * prepareEndUserAnswer descartaria.
     */
    #[Override]
    public function validateAnswer(Question $question, mixed $answer): ValidationResult
    {
        $result = new ValidationResult(true);

        $sent = self::normalizeAnswer($answer, $this->getDefaultValueItemtype($question) ?? '');
        if (count($this->getAllowedItems($question, $answer)) < count($sent)) {
            $result->addError($question, __('Choose only items from the list', 'extendedforms'));
        }

        return $result;
    }

    /**
     * Itens da resposta que a pessoa podia escolher na lista. O tipo de
     * objeto enviado pelo navegador (campo escondido) é ignorado: vale o
     * configurado na pergunta.
     *
     * @return list<array{itemtype: string, items_id: int}>
     */
    private function getAllowedItems(Question $question, mixed $answer): array
    {
        $items = self::normalizeAnswer($answer, $this->getDefaultValueItemtype($question) ?? '');
        if ($items === []) {
            return [];
        }

        // Só IDs que a lista mostrada também ofereceria: que existem, não estão
        // na lixeira nem são modelos, estão nas entidades de quem responde e
        // respeitam as regras da pergunta (somente ativos, raiz e profundidade
        // da árvore). A entidade raiz, 0, é uma linha da tabela também.
        /** @var \DBmysql $DB */
        global $DB;
        /** @var class-string<CommonDBTM> $itemtype */
        $itemtype = $items[0]['itemtype'];
        $item     = new $itemtype();
        $table    = $itemtype::getTable();

        $where = [$itemtype::getTableField('id') => array_column($items, 'items_id')];
        if ($item->maybeDeleted()) {
            $where[$itemtype::getTableField('is_deleted')] = 0;
        }
        if ($item->maybeTemplate()) {
            $where[$itemtype::getTableField('is_template')] = 0;
        }
        if ($item->isEntityAssign()) {
            $where[] = getEntitiesRestrictCriteria($table, '', '', $item->maybeRecursive());
        }
        $restriction = $this->getDropdownRestrictionParams($question)['WHERE'] ?? [];
        if (in_array([], $restriction, true)) {
            // Ex.: raiz da árvore sem filhos e não selecionável: a lista fica vazia
            return [];
        }
        if ($restriction !== []) {
            $where[] = $restriction;
        }

        $existing = array_map('intval', array_column(
            iterator_to_array($DB->request([
                'SELECT' => $itemtype::getTableField('id') . ' AS id',
                'FROM'   => $table,
                'WHERE'  => $where,
            ])),
            'id'
        ));

        // E que a pessoa pode ver, pela regra de leitura do próprio GLPI
        // (chamados só os dela sem "ver todos", lembretes conforme a
        // visibilidade, usuários conforme as entidades). Ao todo, no máximo
        // MAX_ITEMS itens carregados.
        $allowed = [];
        foreach ($items as $candidate) {
            if (!in_array($candidate['items_id'], $existing, true)) {
                continue;
            }
            $object = new $itemtype();
            if ($object->getFromDB($candidate['items_id']) && $object->canViewItem()) {
                $allowed[] = $candidate;
            }
        }

        return $allowed;
    }

    #[Override]
    public function formatRawAnswer(mixed $answer, Question $question): string
    {
        $names = [];
        foreach (self::normalizeAnswer($answer) as $item) {
            $name = parent::formatRawAnswer($item, $question);
            if ($name !== '') {
                $names[] = $name;
            }
        }

        return implode(', ', $names);
    }

    /**
     * Condições: só "vazio", "não vazio" e expressão regular, aplicadas sobre
     * os nomes dos itens escolhidos separados por vírgula. As condições
     * nativas de "Item" comparam um único item e não servem aqui.
     */
    #[Override]
    public function getConditionHandlers(?JsonFieldInterface $question_config): array
    {
        return [
            new VisibilityConditionHandler(),
            new RegexConditionHandler($this, $question_config),
            new EmptyConditionHandler($this, $question_config),
        ];
    }

    /**
     * Também usado pelo GLPI para saber se uma pergunta obrigatória foi
     * respondida: sem itens escolhidos, devolve ''.
     */
    #[Override]
    public function transformConditionValueForComparisons(mixed $value, ?JsonFieldInterface $question_config): string
    {
        if (is_string($value) && json_validate($value)) {
            $value = json_decode($value, true);
        }

        // Tipo configurado na pergunta (o enviado pelo navegador não vale)
        $itemtype = $question_config instanceof QuestionTypeItemExtraDataConfig
            ? ($question_config->getItemtype() ?? '')
            : '';

        $names = [];
        foreach (self::normalizeAnswer($value, $itemtype) as $item) {
            $object = getItemForItemtype($item['itemtype']);
            if ($object && $object->getFromDB($item['items_id'])) {
                $names[] = $object instanceof CommonTreeDropdown
                    ? $object->fields['completename']
                    : $object->getName();
            }
        }

        return implode(', ', $names);
    }

    /**
     * Itens da resposta como lista de ['itemtype' => ..., 'items_id' => <int>].
     * Aceita a resposta enviada pelo navegador, a já gravada e a de uma
     * pergunta que era de item único (['itemtype' => ..., 'items_id' => <int>]).
     *
     * Com $forced_itemtype (o tipo configurado na pergunta), a resposta do
     * navegador passa a usar esse tipo e itens de outro tipo são descartados.
     * Só entram classes do GLPI (CommonDBTM) e no máximo MAX_ITEMS itens.
     *
     * @return list<array{itemtype: string, items_id: int}>
     */
    public static function normalizeAnswer(mixed $answer, ?string $forced_itemtype = null): array
    {
        if (!is_array($answer) || $answer === []) {
            return [];
        }

        if (!array_is_list($answer)) {
            $itemtype = $forced_itemtype ?? ($answer['itemtype'] ?? null);
            $ids = $answer['items_id'] ?? [];
            if (!is_array($ids)) {
                $ids = [$ids];
            }
            $answer = array_map(fn($id) => ['itemtype' => $itemtype, 'items_id' => $id], $ids);
        }

        $items = [];
        foreach ($answer as $item) {
            $itemtype = $item['itemtype'] ?? null;
            $items_id = $item['items_id'] ?? null;
            if (
                !is_string($itemtype)
                || ($forced_itemtype !== null && $itemtype !== $forced_itemtype)
                || !is_a($itemtype, CommonDBTM::class, true)
                || !is_numeric($items_id)
                || !self::isSelectedId($itemtype, (int) $items_id)
            ) {
                continue;
            }
            $items[$itemtype . '_' . (int) $items_id] = ['itemtype' => $itemtype, 'items_id' => (int) $items_id];
            if (count($items) >= self::MAX_ITEMS) {
                break;
            }
        }

        return array_values($items);
    }

    /** -1 é "nada escolhido"; 0 só vale para a entidade raiz. */
    private static function isSelectedId(string $itemtype, int $items_id): bool
    {
        return $items_id > 0 || ($items_id === 0 && $itemtype === Entity::class);
    }
}
