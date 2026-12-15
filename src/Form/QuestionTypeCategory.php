<?php

namespace GlpiPlugin\Extendedforms\Form;

use Glpi\Form\QuestionType\QuestionTypeCategoryInterface;
use Override;

/**
 * Categorias próprias do plugin no editor de formulários.
 *
 * Padrão: cada tipo novo que não se encaixa numa categoria nativa do GLPI
 * ganha um caso aqui. Como a categoria tem um tipo só, o editor esconde o
 * seletor de subtipo e o tipo aparece direto na lista principal.
 *
 * Tipos que são variações de algo nativo (ex.: CPF dentro de "Resposta curta")
 * não entram aqui: eles retornam um caso de Glpi\Form\QuestionType\QuestionTypeCategory.
 *
 * Mesmo formato do enum nativo Glpi\Form\QuestionType\QuestionTypeCategory.
 */
enum QuestionTypeCategory: string implements QuestionTypeCategoryInterface
{
    case COLOR = "color";
    case ITEM_QUANTITY = "item_quantity";
    case ACCEPTANCE_TERM = "acceptance_term";
    case SURVEY = "survey";

    #[Override]
    public function getLabel(): string
    {
        return match ($this) {
            self::COLOR => __('Color', 'extendedforms'),
            self::ITEM_QUANTITY => __('List with quantity', 'extendedforms'),
            self::ACCEPTANCE_TERM => __('Acceptance term', 'extendedforms'),
            self::SURVEY => __('Survey', 'extendedforms'),
        };
    }

    #[Override]
    public function getIcon(): string
    {
        return match ($this) {
            self::COLOR => 'ti ti-palette',
            self::ITEM_QUANTITY => 'ti ti-list-numbers',
            self::ACCEPTANCE_TERM => 'ti ti-signature',
            self::SURVEY => 'ti ti-chart-bar',
        };
    }

    /**
     * Posição na lista. As nativas vão de 10 (Resposta curta) a 110 (Item),
     * de 10 em 10; use valores intermediários para encaixar entre elas.
     */
    #[Override]
    public function getWeight(): int
    {
        return match ($this) {
            self::COLOR => 75, // logo depois de "Arquivo" (70)
            self::ITEM_QUANTITY => 76,
            self::ACCEPTANCE_TERM => 77,
            self::SURVEY => 78,
        };
    }
}
