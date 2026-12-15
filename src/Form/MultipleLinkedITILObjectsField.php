<?php

namespace GlpiPlugin\Extendedforms\Form;

use Change;
use CommonITILObject;
use CommonITILObject_CommonITILObject;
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
use Problem;
use Ticket;

/**
 * Campo dos destinos chamado, mudança e problema (seção "Itens associados"):
 * vincula o item criado aos chamados, mudanças e problemas escolhidos nas
 * perguntas "Objetos do GLPI" com "Permitir múltiplas escolhas" ligada.
 * O campo nativo "Vincular a objetos de assistência" só lista as perguntas
 * do tipo nativo, que aceitam um item só.
 *
 * Configuração: o tipo de vínculo (relacionado a, duplica, filho de, pai de)
 * ou "Não vincular".
 */
final class MultipleLinkedITILObjectsField extends AbstractConfigField
{
    public const NONE = 'none';

    private const ITIL_ITEMTYPES = [Ticket::class, Change::class, Problem::class];

    #[Override]
    public function getLabel(): string
    {
        return __('Assistance objects from multiple choice questions', 'extendedforms');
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

        $possible_values = [self::NONE => __('Do not link', 'extendedforms')];
        foreach (CommonITILObject_CommonITILObject::getITILLinkTypes() as $linktype => $data) {
            $possible_values[(string) $linktype] = $data['name'];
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
            'possible_values' => $possible_values,
            'input_name'      => $input_name . "[" . SimpleValueConfig::VALUE . "]",
            'options'         => $display_options,
            'help_text'       => __('Tickets, changes and problems chosen in the "GLPI objects" questions of this form with "Allow multiple choices" turned on. Each one is linked to the created item with the chosen link type.', 'extendedforms'),
        ]);
    }

    /** Os vínculos precisam do item já criado: ficam para depois da criação. */
    #[Override]
    public function applyConfiguratedValueAfterDestinationCreation(
        FormDestination $destination,
        JsonFieldInterface $config,
        AnswersSet $answers_set,
        array $created_objects
    ): void {
        if (!$config instanceof SimpleValueConfig) {
            throw new InvalidArgumentException("Unexpected config class");
        }

        $linktype = $config->getValue();
        if (!array_key_exists($linktype, CommonITILObject_CommonITILObject::getITILLinkTypes())) {
            return;
        }

        $source = $created_objects[$destination->getID()][0] ?? null;
        if (!$source instanceof CommonITILObject) {
            return;
        }

        $linked = [];
        foreach ($answers_set->getAnswersByType(QuestionTypeItemMultiple::class) as $answer) {
            foreach (QuestionTypeItemMultiple::normalizeAnswer($answer->getRawAnswer()) as $item) {
                $key = $item['itemtype'] . '_' . $item['items_id'];
                if (
                    !in_array($item['itemtype'], self::ITIL_ITEMTYPES, true)
                    || isset($linked[$key])
                    || ($item['itemtype'] === $source::class && $item['items_id'] === $source->getID())
                ) {
                    continue;
                }

                $target = getItemForItemtype($item['itemtype']);
                if (!$target instanceof CommonITILObject || !$target->getFromDB($item['items_id'])) {
                    continue;
                }

                $link_class = CommonITILObject_CommonITILObject::getLinkClass($source::class, $target::class);
                if ($link_class === null) {
                    continue;
                }

                /** @var CommonITILObject_CommonITILObject $link */
                $link = getItemForItemtype($link_class);
                $link->add($link->normalizeInput([
                    'itemtype_1' => $source::class,
                    'items_id_1' => $source->getID(),
                    'itemtype_2' => $target::class,
                    'items_id_2' => $target->getID(),
                    'link'       => $linktype,
                ]));
                $linked[$key] = true;
            }
        }
    }

    /** "Relacionado a", como o campo nativo. */
    #[Override]
    public function getDefaultConfig(Form $form): SimpleValueConfig
    {
        return new SimpleValueConfig((string) CommonITILObject_CommonITILObject::LINK_TO);
    }

    /** Logo depois de "Itens das perguntas de múltipla escolha" (310). */
    #[Override]
    public function getWeight(): int
    {
        return 320;
    }

    #[Override]
    public function getCategory(): Category
    {
        return Category::ASSOCIATED_ITEMS;
    }
}
