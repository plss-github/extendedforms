<?php

namespace GlpiPlugin\Extendedforms\Form;

use CommonDBTM;
use CommonItilObject_Item;
use CommonTreeDropdown;
use Dropdown;
use ITILCategory;
use Glpi\Application\View\TemplateRenderer;
use Glpi\Form\Question;
use Glpi\Form\QuestionType\AbstractQuestionType;
use Glpi\Form\QuestionType\QuestionTypeCategory as NativeCategory;
use Glpi\Form\QuestionType\QuestionTypeCategoryInterface;
use Glpi\Form\QuestionType\QuestionTypeDropdown;
use Glpi\Form\QuestionType\QuestionTypeItem;
use Glpi\Form\QuestionType\QuestionTypeItemDropdown;
use Glpi\Form\QuestionType\QuestionTypeNumber;
use Glpi\Form\QuestionType\QuestionTypeUserDevice;
use Glpi\Form\QuestionType\QuestionTypeValidationInterface;
use Glpi\Form\QuestionType\RawAnswerIsHtmlInterface;
use Glpi\Form\ValidationResult;
use Override;
use Session;

/**
 * Pergunta do tipo "Lista com quantidade": linhas com várias colunas lado a
 * lado. Quem preenche adiciona linhas com o botão "+" e remove com o "-".
 *
 * As colunas são configuradas no editor (título e tipo de cada uma). Tipos:
 * resposta curta, resposta longa, número, lista suspensa (com opções) e os
 * mesmos da pergunta nativa "Item": objetos do GLPI, dispositivos do usuário
 * e listas suspensas do GLPI. Uma pergunta nova começa com "Item" e "Quantidade".
 *
 * Formato da resposta:
 * - Enviada pelo navegador: ['rows' => [<chave> => ['cells' => [<nº da coluna> => valor]]]]
 *   Cada linha tem uma chave aleatória própria, então as colunas nunca se desalinham.
 *   Para objeto ou lista suspensa do GLPI, o valor é o ID do item (0 = nada escolhido).
 *   Para dispositivo do usuário, é "<classe>_<ID>", como na pergunta nativa.
 * - Gravada (depois de prepareEndUserAnswer):
 *   ['columns' => ['Item', 'Quantidade'], 'rows' => [['Cabo HDMI', '2'], ...]]
 *   Os títulos vão junto, para a resposta continuar legível se as colunas
 *   mudarem depois. Para os tipos de item, a célula guarda o nome do item.
 * - Respostas gravadas antes das várias colunas: [['item' => ..., 'quantity' => ...], ...].
 *   formatRawAnswer continua mostrando esse formato.
 */
final class QuestionTypeItemQuantity extends AbstractQuestionType implements
    QuestionTypeValidationInterface,
    RawAnswerIsHtmlInterface
{
    #[Override]
    public function getCategory(): QuestionTypeCategoryInterface
    {
        return QuestionTypeCategory::ITEM_QUANTITY;
    }

    #[Override]
    public function getName(): string
    {
        return __('List with quantity', 'extendedforms');
    }

    #[Override]
    public function getIcon(): string
    {
        return 'ti ti-list-numbers';
    }

    #[Override]
    public function getWeight(): int
    {
        return 10;
    }

    #[Override]
    public function getExtraDataConfigClass(): ?string
    {
        return QuestionTypeItemQuantityConfig::class;
    }

    /**
     * O GLPI recusa a pergunta se o extra_data tiver chaves que o tipo não
     * conhece. Do editor, as colunas chegam como texto JSON num campo
     * escondido (o editor do GLPI só monta extra_data de um nível). Quando a
     * pergunta é copiada ou sincronizada pelo repositório, chegam já como
     * lista. Perguntas antigas copiadas pelo repositório trazem as chaves do
     * formato antigo, que também são aceitas.
     */
    #[Override]
    public function validateExtraDataInput(array $input): bool
    {
        $allowed_keys = array_merge([QuestionTypeItemQuantityConfig::COLUMNS], QuestionTypeItemQuantityConfig::LEGACY_KEYS);
        if (array_diff(array_keys($input), $allowed_keys) !== []) {
            return false;
        }

        if (!array_key_exists(QuestionTypeItemQuantityConfig::COLUMNS, $input)) {
            // Formato antigo: a conversão em colunas fica com prepareExtraData
            return true;
        }

        $columns = self::decodeColumns($input[QuestionTypeItemQuantityConfig::COLUMNS]);
        if ($columns === null || $columns === [] || count($columns) > QuestionTypeItemQuantityConfig::MAX_COLUMNS) {
            return false;
        }

        foreach ($columns as $column) {
            if (!is_array($column) || !is_string($column['label'] ?? '')) {
                return false;
            }
            $type = $column['type'] ?? null;
            if (!in_array($type, QuestionTypeItemQuantityConfig::COLUMN_TYPES, true)) {
                return false;
            }
            $options = $column['options'] ?? [];
            if (!is_array($options) || array_filter($options, fn($option) => !is_scalar($option)) !== []) {
                return false;
            }
            $itemtype = $column['itemtype'] ?? '';
            if (
                in_array($type, QuestionTypeItemQuantityConfig::ITEMTYPE_COLUMN_TYPES, true)
                && !in_array($itemtype, self::getAllowedItemtypes($type), true)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Grava sempre no formato novo: só a chave "columns", com cada coluna
     * normalizada (opções limpas, sem chaves que o tipo não usa).
     */
    #[Override]
    public function prepareExtraData(array $input): array
    {
        if (array_key_exists(QuestionTypeItemQuantityConfig::COLUMNS, $input)) {
            $columns = self::decodeColumns($input[QuestionTypeItemQuantityConfig::COLUMNS]) ?? [];
            $columns = array_map(
                [QuestionTypeItemQuantityConfig::class, 'normalizeColumn'],
                array_values(array_filter($columns, 'is_array'))
            );
        } else {
            $columns = QuestionTypeItemQuantityConfig::columnsFromLegacy($input);
        }

        // Tipo de item inválido (formato antigo): usa o primeiro da lista (ex.: Computador)
        foreach ($columns as &$column) {
            if (
                in_array($column['type'], QuestionTypeItemQuantityConfig::ITEMTYPE_COLUMN_TYPES, true)
                && !in_array($column['itemtype'], self::getAllowedItemtypes($column['type']), true)
            ) {
                $column['itemtype'] = self::getAllowedItemtypes($column['type'])[0];
            }
        }
        unset($column);

        return [QuestionTypeItemQuantityConfig::COLUMNS => $columns];
    }

    /**
     * O que o técnico vê no editor (templates/item_quantity/administration.html.twig).
     */
    #[Override]
    public function renderAdministrationTemplate(?Question $question): string
    {
        return TemplateRenderer::getInstance()->render('@extendedforms/item_quantity/administration.html.twig', [
            'columns'      => $this->getConfig($question)->getColumns(),
            'max_columns'  => QuestionTypeItemQuantityConfig::MAX_COLUMNS,
            'column_types' => self::getColumnTypeChoices(),
            'itemtypes'    => [
                QuestionTypeItemQuantityConfig::COLUMN_GLPI_ITEM     => self::getItemtypeChoices(QuestionTypeItemQuantityConfig::COLUMN_GLPI_ITEM),
                QuestionTypeItemQuantityConfig::COLUMN_GLPI_DROPDOWN => self::getItemtypeChoices(QuestionTypeItemQuantityConfig::COLUMN_GLPI_DROPDOWN),
            ],
        ]);
    }

    /**
     * O que o usuário final vê (templates/item_quantity/end_user.html.twig).
     * As linhas novas são pedidas ao servidor (ajax/item_quantity_row.php),
     * porque a lista de itens do GLPI precisa ser montada para cada linha.
     */
    #[Override]
    public function renderEndUserTemplate(Question $question): string
    {
        global $CFG_GLPI;

        return TemplateRenderer::getInstance()->render('@extendedforms/item_quantity/end_user.html.twig', [
            'columns'   => $this->getDisplayColumns($question),
            'first_row' => $this->renderRow($question),
            'row_url'   => $CFG_GLPI['root_doc'] . '/plugins/extendedforms/ajax/item_quantity_row.php?questions_id=' . $question->getID(),
        ]);
    }

    /**
     * HTML de uma linha vazia (templates/item_quantity/row.html.twig).
     */
    public function renderRow(Question $question): string
    {
        $key     = mt_rand();
        $name    = $question->getEndUserInputName() . "[rows][$key][cells]";
        $columns = $this->getDisplayColumns($question);

        foreach ($columns as $index => &$column) {
            $column['name'] = $name . "[$index]";
            $column['dropdown'] = match ($column['type']) {
                QuestionTypeItemQuantityConfig::COLUMN_GLPI_ITEM,
                QuestionTypeItemQuantityConfig::COLUMN_GLPI_DROPDOWN => self::renderItemDropdown($column['itemtype'], $column['name'], $column['display_label']),
                QuestionTypeItemQuantityConfig::COLUMN_USER_DEVICE   => self::renderUserDeviceDropdown($column['name'], $column['display_label']),
                default                                              => '',
            };
        }
        unset($column);

        return TemplateRenderer::getInstance()->render('@extendedforms/item_quantity/row.html.twig', [
            'columns' => $columns,
        ]);
    }

    /**
     * Descarta as linhas vazias e troca o ID dos itens do GLPI pelo nome.
     * O resultado é o que fica gravado nas respostas do formulário.
     */
    #[Override]
    public function prepareEndUserAnswer(Question $question, mixed $answer): mixed
    {
        $columns = $this->getDisplayColumns($question);
        $rows    = [];
        foreach ($this->getRows($question, $answer) as $cells) {
            $row = [];
            foreach ($columns as $index => $column) {
                $row[] = match ($column['type']) {
                    QuestionTypeItemQuantityConfig::COLUMN_GLPI_ITEM,
                    QuestionTypeItemQuantityConfig::COLUMN_GLPI_DROPDOWN => self::getItemName(self::getGlpiItem($column['type'], $column['itemtype'], $cells[$index])),
                    QuestionTypeItemQuantityConfig::COLUMN_USER_DEVICE   => self::getUserDeviceName($cells[$index]),
                    default                                              => $cells[$index],
                };
            }
            $rows[] = $row;
        }

        return [
            'columns' => array_column($columns, 'display_label'),
            'rows'    => $rows,
        ];
    }

    /**
     * Chamado ao enviar o formulário. A resposta sempre chega como lista
     * (mesmo vazia), então a verificação de "obrigatório" também é feita aqui.
     * Uma linha começada precisa ter todas as colunas preenchidas.
     */
    #[Override]
    public function validateAnswer(Question $question, mixed $answer): ValidationResult
    {
        $result  = new ValidationResult(true);
        $columns = $this->getDisplayColumns($question);
        $rows    = $this->getRows($question, $answer);

        if ($rows === []) {
            if ($question->fields['is_mandatory']) {
                $result->addError($question, __('This field is mandatory'));
            }
            return $result;
        }

        foreach ($rows as $cells) {
            foreach ($columns as $index => $column) {
                $error = self::validateCell($column, $cells[$index]);
                if ($error !== null) {
                    $result->addError($question, $error);
                    return $result;
                }
            }
        }

        return $result;
    }

    /**
     * Como a resposta aparece no chamado e no resumo: uma tabela com os
     * títulos das colunas e uma linha por linha preenchida.
     * Como implementa RawAnswerIsHtmlInterface, o GLPI não escapa este HTML,
     * então cada valor é escapado aqui. Respostas longas mantêm as quebras de linha.
     */
    #[Override]
    public function formatRawAnswer(mixed $answer, Question $question): string
    {
        if (!is_array($answer) || $answer === []) {
            return '';
        }

        // Resposta gravada antes das várias colunas: lista "item: quantidade"
        if (!isset($answer['rows'])) {
            $lines = '';
            foreach ($answer as $row) {
                $lines .= sprintf(
                    '<li>%s: %d</li>',
                    nl2br(htmlescape((string) ($row['item'] ?? ''))),
                    (int) ($row['quantity'] ?? 0)
                );
            }
            return '<ul>' . $lines . '</ul>';
        }

        if (!is_array($answer['rows']) || $answer['rows'] === []) {
            return '';
        }

        $cell = fn($value, $tag) => sprintf(
            '<%1$s style="border: 1px solid #ccc; padding: 4px 8px; text-align: left;">%2$s</%1$s>',
            $tag,
            nl2br(htmlescape((string) $value))
        );

        $html = '<table style="border-collapse: collapse;"><thead><tr>';
        foreach ((array) ($answer['columns'] ?? []) as $label) {
            $html .= $cell($label, 'th');
        }
        $html .= '</tr></thead><tbody>';
        foreach ($answer['rows'] as $row) {
            $html .= '<tr>';
            foreach ((array) $row as $value) {
                $html .= $cell($value, 'td');
            }
            $html .= '</tr>';
        }

        return $html . '</tbody></table>';
    }

    /**
     * Erro de uma célula de uma linha preenchida, ou null se estiver certa.
     *
     * @param array{type: string, options: string[], itemtype: string, display_label: string} $column
     */
    private static function validateCell(array $column, string $value): ?string
    {
        if ($value === '') {
            return __('Fill in every column of the lines you use', 'extendedforms');
        }

        return match ($column['type']) {
            QuestionTypeItemQuantityConfig::COLUMN_NUMBER => ctype_digit($value) && (int) $value >= 1
                ? null
                : sprintf(__('Enter a whole number of at least 1 in "%s"', 'extendedforms'), $column['display_label']),
            QuestionTypeItemQuantityConfig::COLUMN_DROPDOWN => in_array($value, $column['options'], true)
                ? null
                : sprintf(__('Choose an option from the list in "%s"', 'extendedforms'), $column['display_label']),
            QuestionTypeItemQuantityConfig::COLUMN_GLPI_ITEM,
            QuestionTypeItemQuantityConfig::COLUMN_GLPI_DROPDOWN => self::getGlpiItem($column['type'], $column['itemtype'], $value) !== null
                ? null
                : sprintf(__('Choose an option from the list in "%s"', 'extendedforms'), $column['display_label']),
            QuestionTypeItemQuantityConfig::COLUMN_USER_DEVICE => self::getUserDeviceName($value) !== ''
                ? null
                : sprintf(__('Choose an option from the list in "%s"', 'extendedforms'), $column['display_label']),
            default => null,
        };
    }

    /**
     * Converte o que o navegador enviou em listas de valores, uma posição
     * por coluna, ignorando linhas totalmente vazias. Nas listas de itens do
     * GLPI, 0 significa "nada escolhido" e vira texto vazio.
     *
     * @return array<int, array<int, string>>
     */
    private function getRows(Question $question, mixed $answer): array
    {
        if (!is_array($answer) || !is_array($answer['rows'] ?? null)) {
            return [];
        }

        $columns = $this->getDisplayColumns($question);

        $rows = [];
        foreach ($answer['rows'] as $row) {
            $cells = is_array($row) && is_array($row['cells'] ?? null) ? $row['cells'] : [];

            $values = [];
            foreach ($columns as $index => $column) {
                $value = $cells[$index] ?? '';
                $value = is_scalar($value) ? trim((string) $value) : '';
                if (in_array($column['type'], QuestionTypeItemQuantityConfig::ITEMTYPE_COLUMN_TYPES, true) && (int) $value <= 0) {
                    $value = '';
                }
                if ($column['type'] === QuestionTypeItemQuantityConfig::COLUMN_USER_DEVICE && $value === '0') {
                    $value = '';
                }
                $values[] = $value;
            }

            if (implode('', $values) === '') {
                continue;
            }
            $rows[] = $values;
        }

        return $rows;
    }

    /**
     * Colunas com o título já pronto para mostrar ("Coluna N" se estiver vazio).
     *
     * @return array<int, array{label: string, type: string, options: string[], itemtype: string, display_label: string}>
     */
    private function getDisplayColumns(?Question $question): array
    {
        $columns = [];
        foreach ($this->getConfig($question)->getColumns() as $index => $column) {
            $column['display_label'] = QuestionTypeItemQuantityConfig::getColumnLabel($column, $index);
            $columns[] = $column;
        }
        return $columns;
    }

    private function getConfig(?Question $question): QuestionTypeItemQuantityConfig
    {
        $config = $question?->getExtraDataConfig();

        return $config instanceof QuestionTypeItemQuantityConfig
            ? $config
            : new QuestionTypeItemQuantityConfig();
    }

    /**
     * Colunas vindas do editor (texto JSON) ou do repositório (lista).
     *
     * @return array<mixed>|null null se não for uma lista
     */
    private static function decodeColumns(mixed $columns): ?array
    {
        if (is_string($columns)) {
            $columns = json_decode($columns, true);
        }
        return is_array($columns) ? array_values($columns) : null;
    }

    /**
     * Opções do seletor "tipo da coluna" do editor: [grupo => [valor => nome]].
     * Primeiro os campos simples, com os nomes dos tipos nativos; depois os
     * três tipos da pergunta nativa "Item", com os mesmos nomes.
     *
     * @return array<string, array<string, string>>
     */
    private static function getColumnTypeChoices(): array
    {
        return [
            __('Field', 'extendedforms') => [
                QuestionTypeItemQuantityConfig::COLUMN_SHORT_TEXT => NativeCategory::SHORT_ANSWER->getLabel(),
                QuestionTypeItemQuantityConfig::COLUMN_LONG_TEXT  => NativeCategory::LONG_ANSWER->getLabel(),
                QuestionTypeItemQuantityConfig::COLUMN_NUMBER     => (new QuestionTypeNumber())->getName(),
                QuestionTypeItemQuantityConfig::COLUMN_DROPDOWN   => (new QuestionTypeDropdown())->getName(),
            ],
            NativeCategory::ITEM->getLabel() => [
                QuestionTypeItemQuantityConfig::COLUMN_GLPI_ITEM     => (new QuestionTypeItem())->getName(),
                QuestionTypeItemQuantityConfig::COLUMN_USER_DEVICE   => (new QuestionTypeUserDevice())->getName(),
                QuestionTypeItemQuantityConfig::COLUMN_GLPI_DROPDOWN => (new QuestionTypeItemDropdown())->getName(),
            ],
        ];
    }

    /**
     * Tipos de item que uma coluna de objeto ou de lista suspensa do GLPI
     * pode escolher, agrupados como na pergunta nativa: [grupo => [classe => nome]].
     *
     * @return array<string, array<string, string>>
     */
    private static function getItemtypeChoices(string $column_type): array
    {
        $choices = [];
        foreach (self::getNativeItemtypes($column_type) as $group => $itemtypes) {
            foreach ($itemtypes as $itemtype) {
                if (is_string($itemtype) && class_exists($itemtype)) {
                    $choices[$group][$itemtype] = $itemtype::getTypeName(1);
                }
            }
        }
        return $choices;
    }

    /**
     * Mesmos tipos de item que a pergunta nativa correspondente oferece.
     *
     * @return string[]
     */
    private static function getAllowedItemtypes(string $column_type): array
    {
        $groups = self::getNativeItemtypes($column_type);
        return $groups === [] ? [] : array_values(array_merge(...array_values(array_map('array_values', $groups))));
    }

    /**
     * @return array<string, array<mixed>>
     */
    private static function getNativeItemtypes(string $column_type): array
    {
        return match ($column_type) {
            QuestionTypeItemQuantityConfig::COLUMN_GLPI_ITEM     => (new QuestionTypeItem())->getAllowedItemtypes(),
            QuestionTypeItemQuantityConfig::COLUMN_GLPI_DROPDOWN => (new QuestionTypeItemDropdown())->getAllowedItemtypes(),
            default                                              => [],
        };
    }

    /**
     * Lista de itens do GLPI com busca, a mesma usada pela pergunta nativa "Item".
     */
    private static function renderItemDropdown(string $itemtype, string $name, string $aria_label): string
    {
        $item = getItemForItemtype($itemtype);
        if (!$item instanceof CommonDBTM) {
            return '';
        }

        $condition = [];
        if ($item->maybeActive()) {
            $condition[$itemtype::getTableField('is_active')] = 1;
        }
        // Como na pergunta nativa: no portal, só as categorias visíveis nele
        if ($item instanceof ITILCategory && Session::getCurrentInterface() === 'helpdesk') {
            $condition[ITILCategory::getTableField('is_helpdeskvisible')] = 1;
        }

        return (string) Dropdown::show($itemtype, [
            'name'         => $name,
            'display'      => false,
            'width'        => '100%',
            'right'        => 'all',
            'entity'       => Session::getActiveEntities(),
            'condition'    => $condition,
            'comments'     => false,
            'addicon'      => false,
            'nochecklimit' => true,
            'aria_label'   => $aria_label,
            'displaywith'  => Dropdown::getDisplayWith($itemtype),
        ]);
    }

    /**
     * Lista dos dispositivos de quem responde (os seus e os dos seus grupos),
     * a mesma da pergunta nativa "Dispositivos do usuário".
     */
    private static function renderUserDeviceDropdown(string $name, string $aria_label): string
    {
        return (string) Dropdown::showFromArray($name, self::getUserDevices(), [
            'display'             => false,
            'display_emptychoice' => true,
            'width'               => '100%',
            'aria_label'          => $aria_label,
        ]);
    }

    /**
     * @return array<string, array<string, string>> [grupo => ["<classe>_<ID>" => nome]]
     */
    private static function getUserDevices(): array
    {
        return CommonItilObject_Item::getMyDevices(Session::getLoginUserID(), Session::getActiveEntities());
    }

    /**
     * Nome de um dispositivo de quem responde, ou texto vazio se o valor não
     * estiver na lista dele (assim um valor qualquer enviado no POST não passa).
     */
    private static function getUserDeviceName(string $value): string
    {
        if ($value === '') {
            return '';
        }
        foreach (self::getUserDevices() as $devices) {
            if (isset($devices[$value])) {
                return (string) $devices[$value];
            }
        }
        return '';
    }

    private static function getGlpiItem(string $column_type, string $itemtype, string $items_id): ?CommonDBTM
    {
        if ((int) $items_id <= 0 || !in_array($itemtype, self::getAllowedItemtypes($column_type), true)) {
            return null;
        }
        $item = $itemtype::getById((int) $items_id);
        if (!$item instanceof CommonDBTM) {
            return null;
        }

        // Só aceita o que a lista de itens (renderItemDropdown) poderia mostrar:
        // nada excluído, modelo ou inativo, e só das entidades ativas de quem
        // responde. Sem isso, um ID qualquer enviado no POST gravaria na resposta
        // o nome e o inventário de um item que a pessoa não vê.
        if ($item->isDeleted() || $item->isTemplate() || !$item->isActive()) {
            return null;
        }
        if ($item->isEntityAssign() && !Session::haveAccessToEntity($item->getEntityID(), $item->isRecursive())) {
            return null;
        }
        // Mesma regra da lista (renderItemDropdown): no portal, só categorias visíveis nele
        if (
            $item instanceof ITILCategory
            && Session::getCurrentInterface() === 'helpdesk'
            && !$item->fields['is_helpdeskvisible']
        ) {
            return null;
        }

        return $item;
    }

    private static function getItemName(?CommonDBTM $item): string
    {
        if ($item === null) {
            return '';
        }

        $name = $item instanceof CommonTreeDropdown
            ? $item->fields['completename']
            : $item->getFriendlyName();

        // Para equipamentos, acrescenta o número de inventário (ex.: "Monitor 23 - NM 412041")
        if ($item->isField('otherserial') && !empty($item->fields['otherserial'])) {
            $name .= ' - ' . $item->fields['otherserial'];
        }

        return (string) $name;
    }
}
