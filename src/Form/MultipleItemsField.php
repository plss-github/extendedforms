<?php

namespace GlpiPlugin\Extendedforms\Form;

use CommonITILObject;
use Glpi\Application\View\TemplateRenderer;
use Glpi\DBAL\JsonFieldInterface;
use Glpi\Form\AnswersSet;
use Glpi\Form\Destination\AbstractConfigField;
use Glpi\Form\Destination\CommonITILField\Category;
use Glpi\Form\Destination\CommonITILField\SimpleValueConfig;
use Glpi\Form\Destination\FormDestination;
use Glpi\Form\Form;
use InvalidArgumentException;
use Override;

/**
 * Campo dos destinos chamado, mudança e problema (seção "Itens associados"):
 * associa ao item criado os itens escolhidos nas perguntas com
 * "Permitir múltiplas escolhas" ligada. O campo nativo "Itens associados" só lista as
 * perguntas dos tipos nativos.
 */
final class MultipleItemsField extends AbstractConfigField
{
    public const ALL  = 'all';
    public const NONE = 'none';

    /** Tipos de pergunta cujas respostas este campo lê. */
    public const QUESTION_TYPES = [
        QuestionTypeItemMultiple::class,
    ];

    #[Override]
    public function getLabel(): string
    {
        return __('Items from multiple selection questions', 'extendedforms');
    }

    #[Override]
    public function getConfigClass(): string
    {
        return SimpleValueConfig::class;
    }

    #[Override]
    public function renderConfigForm(
        Form $form,
        FormDestination $destination,
        JsonFieldInterface $config,
        string $input_name,
        array $display_options
    ): string {
        if (!$config instanceof SimpleValueConfig) {
            throw new InvalidArgumentException("Unexpected config class");
        }

        $template = <<<TWIG
            {% import 'components/form/fields_macros.html.twig' as fields %}
            {% import '@extendedforms/components/help.html.twig' as help %}

            <div class="d-flex align-items-center gap-2">
                <div class="flex-grow-1">
                    {{ fields.dropdownArrayField(
                        input_name,
                        value,
                        possible_values,
                        '',
                        options|merge({
                            'field_class': '',
                            'no_label'   : true,
                            'mb'         : '',
                        })
                    ) }}
                </div>
                {{ help.icon(help_text) }}
            </div>
TWIG;

        return TemplateRenderer::getInstance()->renderFromStringTemplate($template, [
            'value'           => $config->getValue(),
            'possible_values' => [
                self::ALL  => __('Associate the chosen items', 'extendedforms'),
                self::NONE => __('Do not associate', 'extendedforms'),
            ],
            'input_name'      => $input_name . "[" . SimpleValueConfig::VALUE . "]",
            'options'         => $display_options,
            'help_text'       => __('Items chosen in the questions of this form with "Allow multiple choices" turned on. Only the types that can be linked to a ticket are associated, such as computers and monitors.', 'extendedforms'),
        ]);
    }

    #[Override]
    public function applyConfiguratedValueToInputUsingAnswers(
        JsonFieldInterface $config,
        array $input,
        AnswersSet $answers_set
    ): array {
        if (!$config instanceof SimpleValueConfig) {
            throw new InvalidArgumentException("Unexpected config class");
        }

        if ($config->getValue() !== self::ALL) {
            return $input;
        }

        $valid_itemtypes = array_keys(CommonITILObject::getAllTypesForHelpdesk());
        foreach ($answers_set->getAnswersByTypes(self::QUESTION_TYPES) as $answer) {
            foreach (QuestionTypeItemMultiple::normalizeAnswer($answer->getRawAnswer()) as $item) {
                if (
                    !in_array($item['itemtype'], $valid_itemtypes, true)
                    || $item['items_id'] <= 0
                    || in_array($item['items_id'], $input['items_id'][$item['itemtype']] ?? [])
                ) {
                    continue;
                }
                $input['items_id'][$item['itemtype']][] = $item['items_id'];
            }
        }

        return $input;
    }

    #[Override]
    public function getDefaultConfig(Form $form): SimpleValueConfig
    {
        return new SimpleValueConfig(self::ALL);
    }

    /** Logo depois do campo nativo "Itens associados" (300). */
    #[Override]
    public function getWeight(): int
    {
        return 310;
    }

    #[Override]
    public function getCategory(): Category
    {
        return Category::ASSOCIATED_ITEMS;
    }
}
