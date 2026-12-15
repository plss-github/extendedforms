<?php

namespace GlpiPlugin\Extendedforms\Form;

use Glpi\DBAL\JsonFieldInterface;
use Override;

/**
 * Opções da pergunta "Lista com quantidade", gravadas no extra_data da
 * pergunta: a lista de colunas. Cada coluna tem um título, um tipo e o que
 * esse tipo precisa (as opções da lista suspensa ou o tipo de item do GLPI).
 *
 * Os tipos de item seguem a pergunta nativa "Item": objetos do GLPI
 * (glpi_item), dispositivos do usuário (user_device) e listas suspensas do
 * GLPI (glpi_dropdown). Os dois que escolhem um tipo de item guardam a
 * classe em "itemtype".
 *
 * Formato no JSON:
 *   {"columns": [
 *     {"label": "Item", "type": "short_text", "options": [], "itemtype": ""},
 *     {"label": "Quantidade", "type": "number", "options": [], "itemtype": ""}
 *   ]}
 *
 * Perguntas salvas antes das várias colunas guardavam item_label,
 * quantity_label, column_type, options e itemtype. Elas são lidas como duas
 * colunas (a primeira com o tipo antigo, a segunda de número), sem mudar
 * nada no banco. O formato novo é gravado quando a pergunta é salva de novo.
 */
final class QuestionTypeItemQuantityConfig implements JsonFieldInterface
{
    public const COLUMNS = 'columns';

    // Tipos possíveis de cada coluna
    public const COLUMN_SHORT_TEXT = 'short_text';
    public const COLUMN_LONG_TEXT  = 'long_text';
    public const COLUMN_NUMBER     = 'number';
    public const COLUMN_DROPDOWN   = 'dropdown';
    public const COLUMN_GLPI_ITEM     = 'glpi_item';
    public const COLUMN_USER_DEVICE   = 'user_device';
    public const COLUMN_GLPI_DROPDOWN = 'glpi_dropdown';

    public const COLUMN_TYPES = [
        self::COLUMN_SHORT_TEXT,
        self::COLUMN_LONG_TEXT,
        self::COLUMN_NUMBER,
        self::COLUMN_DROPDOWN,
        self::COLUMN_GLPI_ITEM,
        self::COLUMN_USER_DEVICE,
        self::COLUMN_GLPI_DROPDOWN,
    ];

    /** Tipos em que a coluna escolhe um tipo de item do GLPI (guardado em "itemtype"). */
    public const ITEMTYPE_COLUMN_TYPES = [self::COLUMN_GLPI_ITEM, self::COLUMN_GLPI_DROPDOWN];

    /** Limite de colunas: mais do que isso não cabe numa linha do formulário. */
    public const MAX_COLUMNS = 6;

    /** Chaves do formato antigo (uma coluna de item e uma de quantidade). */
    public const LEGACY_KEYS = ['item_label', 'quantity_label', 'column_type', 'options', 'itemtype', 'options_order'];

    /**
     * @param array<int, array{label: string, type: string, options: string[], itemtype: string}> $columns
     */
    public function __construct(
        private array $columns = [],
    ) {}

    #[Override]
    public static function jsonDeserialize(array $data): self
    {
        if (isset($data[self::COLUMNS]) && is_array($data[self::COLUMNS])) {
            $columns = array_values(array_filter($data[self::COLUMNS], 'is_array'));
            return new self(array_map([self::class, 'normalizeColumn'], $columns));
        }

        return new self(self::columnsFromLegacy($data));
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return [self::COLUMNS => $this->getColumns()];
    }

    /**
     * Colunas da pergunta. Sem nenhuma (pergunta nova), devolve as duas
     * padrão: "Item" (resposta curta) e "Quantidade" (número).
     *
     * @return array<int, array{label: string, type: string, options: string[], itemtype: string}>
     */
    public function getColumns(): array
    {
        if ($this->columns !== []) {
            return $this->columns;
        }

        return [
            self::normalizeColumn(['label' => __('Item', 'extendedforms'), 'type' => self::COLUMN_SHORT_TEXT]),
            self::normalizeColumn(['label' => __('Quantity', 'extendedforms'), 'type' => self::COLUMN_NUMBER]),
        ];
    }

    /**
     * Coluna com todas as chaves e valores do tipo certo. Opções vazias ou
     * repetidas são descartadas.
     *
     * @param array<string, mixed> $column
     * @return array{label: string, type: string, options: string[], itemtype: string}
     */
    public static function normalizeColumn(array $column): array
    {
        $type = (string) ($column['type'] ?? '');
        if (!in_array($type, self::COLUMN_TYPES, true)) {
            $type = self::COLUMN_SHORT_TEXT;
        }

        $options = $column['options'] ?? [];
        if (is_string($options)) {
            // Formato bem antigo: um texto com uma opção por linha
            $options = preg_split('/\R/', $options) ?: [];
        }
        $options = is_array($options) ? array_values($options) : [];
        $options = array_map(fn($option) => trim((string) $option), array_filter($options, 'is_scalar'));
        $options = array_values(array_unique(array_filter($options, fn($option) => $option !== '')));

        return [
            'label'    => trim((string) ($column['label'] ?? '')),
            'type'     => $type,
            'options'  => $type === self::COLUMN_DROPDOWN ? $options : [],
            'itemtype' => in_array($type, self::ITEMTYPE_COLUMN_TYPES, true) ? trim((string) ($column['itemtype'] ?? '')) : '',
        ];
    }

    /**
     * Título da coluna para mostrar: o digitado ou "Coluna N". O padrão não
     * é gravado, assim ele aparece no idioma de quem está vendo.
     *
     * @param array{label: string} $column
     */
    public static function getColumnLabel(array $column, int $index): string
    {
        return $column['label'] !== ''
            ? $column['label']
            : sprintf(__('Column %d', 'extendedforms'), $index + 1);
    }

    /**
     * Converte o formato antigo em duas colunas. Sem column_type, a primeira
     * coluna vira lista suspensa se tiver opções, senão resposta curta (mesma
     * regra de antes).
     *
     * @param array<string, mixed> $data
     * @return array<int, array{label: string, type: string, options: string[], itemtype: string}>
     */
    public static function columnsFromLegacy(array $data): array
    {
        if (array_intersect(array_keys($data), self::LEGACY_KEYS) === []) {
            return [];
        }

        $options = $data['options'] ?? [];
        if (is_array($options) && is_array($data['options_order'] ?? null)) {
            // Ordem definida pelo arrastar e soltar do editor antigo
            $order = $data['options_order'];
            uksort($options, fn($a, $b) => ($order[$a] ?? 0) <=> ($order[$b] ?? 0));
        }

        $legacy_types = [self::COLUMN_SHORT_TEXT, self::COLUMN_LONG_TEXT, self::COLUMN_DROPDOWN, self::COLUMN_GLPI_ITEM];
        $type = (string) ($data['column_type'] ?? '');
        if (!in_array($type, $legacy_types, true)) {
            $type = !empty($options) ? self::COLUMN_DROPDOWN : self::COLUMN_SHORT_TEXT;
        }

        $item_label     = trim((string) ($data['item_label'] ?? ''));
        $quantity_label = trim((string) ($data['quantity_label'] ?? ''));

        return [
            self::normalizeColumn([
                'label'    => $item_label !== '' ? $item_label : __('Item', 'extendedforms'),
                'type'     => $type,
                'options'  => $options,
                'itemtype' => $data['itemtype'] ?? '',
            ]),
            self::normalizeColumn([
                'label' => $quantity_label !== '' ? $quantity_label : __('Quantity', 'extendedforms'),
                'type'  => self::COLUMN_NUMBER,
            ]),
        ];
    }
}
