<?php

namespace GlpiPlugin\Extendedforms\Form;

use Glpi\Application\View\TemplateRenderer;
use Glpi\DBAL\JsonFieldInterface;
use Glpi\Form\Condition\ConditionHandler\NumberConditionHandler;
use Glpi\Form\Condition\ConditionValueTransformerInterface;
use Glpi\Form\Condition\UsedAsCriteriaInterface;
use Glpi\Form\Question;
use Glpi\Form\QuestionType\AbstractQuestionType;
use Glpi\Form\QuestionType\QuestionTypeCategoryInterface;
use Glpi\Form\QuestionType\QuestionTypeValidationInterface;
use Glpi\Form\ValidationResult;
use Override;

/**
 * Pergunta "Escala" (categoria "Pesquisa"): nota de 0 a 10 (NPS), com
 * botões numerados, ou de 1 a 5 estrelas. Rótulos das pontas opcionais.
 *
 * Resposta gravada: a nota (inteiro). Pode ser usada em condições com
 * comparação numérica, por exemplo "criar chamado se a nota for menor que 7".
 * Nas estatísticas: distribuição, média e, no NPS, promotores, neutros,
 * detratores e o NPS.
 */
final class QuestionTypeScale extends AbstractQuestionType implements
    QuestionTypeValidationInterface,
    UsedAsCriteriaInterface,
    ConditionValueTransformerInterface
{
    #[Override]
    public function getCategory(): QuestionTypeCategoryInterface
    {
        return QuestionTypeCategory::SURVEY;
    }

    #[Override]
    public function getName(): string
    {
        return __('Scale', 'extendedforms');
    }

    #[Override]
    public function getIcon(): string
    {
        return 'ti ti-star';
    }

    #[Override]
    public function getWeight(): int
    {
        return 10;
    }

    #[Override]
    public function getExtraDataConfigClass(): ?string
    {
        return QuestionTypeScaleConfig::class;
    }

    #[Override]
    public function isAllowedForUnauthenticatedAccess(): bool
    {
        return true;
    }

    #[Override]
    public function validateExtraDataInput(array $input): bool
    {
        $allowed_keys = [
            QuestionTypeScaleConfig::MODE,
            QuestionTypeScaleConfig::LABEL_MIN,
            QuestionTypeScaleConfig::LABEL_MAX,
        ];
        if (array_diff(array_keys($input), $allowed_keys) !== []) {
            return false;
        }

        foreach ($input as $key => $value) {
            $is_valid = $key === QuestionTypeScaleConfig::MODE
                ? in_array($value, QuestionTypeScaleConfig::MODES, true)
                : is_string($value);
            if (!$is_valid) {
                return false;
            }
        }

        return true;
    }

    #[Override]
    public function prepareExtraData(array $input): array
    {
        return QuestionTypeScaleConfig::jsonDeserialize($input)->jsonSerialize();
    }

    /** No editor: o modo e os rótulos das pontas. */
    #[Override]
    public function renderAdministrationTemplate(?Question $question): string
    {
        $template = <<<TWIG
            <div class="d-flex flex-wrap align-items-center gap-2">
                <select class="form-select w-auto" name="{{ mode_name }}" aria-label="{{ mode_label }}"
                    data-glpi-form-editor-specific-question-extra-data>
                    {% for value, label in modes %}
                        <option value="{{ value }}" {{ value == config.getMode() ? 'selected' }}>{{ label }}</option>
                    {% endfor %}
                </select>
                <input type="text" class="form-control w-auto" name="{{ min_name }}" value="{{ config.getLabelMin() }}"
                    placeholder="{{ min_label }}" aria-label="{{ min_label }}"
                    data-glpi-form-editor-specific-question-extra-data>
                <input type="text" class="form-control w-auto" name="{{ max_name }}" value="{{ config.getLabelMax() }}"
                    placeholder="{{ max_label }}" aria-label="{{ max_label }}"
                    data-glpi-form-editor-specific-question-extra-data>
            </div>
TWIG;

        return TemplateRenderer::getInstance()->renderFromStringTemplate($template, [
            'config'     => self::getConfig($question),
            'mode_name'  => QuestionTypeScaleConfig::MODE,
            'min_name'   => QuestionTypeScaleConfig::LABEL_MIN,
            'max_name'   => QuestionTypeScaleConfig::LABEL_MAX,
            'mode_label' => __('Scale type', 'extendedforms'),
            'min_label'  => __('Label of the lowest score', 'extendedforms'),
            'max_label'  => __('Label of the highest score', 'extendedforms'),
            'modes'      => [
                QuestionTypeScaleConfig::MODE_NPS   => __('NPS (0 to 10)', 'extendedforms'),
                QuestionTypeScaleConfig::MODE_STARS => __('Stars (1 to 5)', 'extendedforms'),
            ],
        ]);
    }

    /**
     * Para quem responde: botões numerados (NPS) ou estrelas. São rádios
     * escondidos (classe btn-check), então a nota escolhida é enviada como
     * uma resposta de rádio comum.
     *
     * As estrelas ficam em ordem inversa no HTML (5 a 1) e são mostradas da
     * esquerda para a direita com row-reverse: assim o CSS "~" pinta a
     * estrela escolhida e as menores, sem JS.
     */
    #[Override]
    public function renderEndUserTemplate(Question $question): string
    {
        $template = <<<TWIG
            <div class="d-inline-flex flex-column mw-100">
            {% if config.isStars() %}
                <style>
                    .extendedforms-stars { display: inline-flex; flex-direction: row-reverse; gap: .25rem; }
                    .extendedforms-stars label { color: var(--tblr-border-color-dark, #c8d3e1); font-size: 2rem; line-height: 1; cursor: pointer; }
                    .extendedforms-stars input:checked ~ label,
                    .extendedforms-stars label:hover,
                    .extendedforms-stars label:hover ~ label { color: var(--tblr-yellow, #f59f00); }
                    .extendedforms-stars input:focus-visible + label { outline: 2px solid var(--tblr-primary); border-radius: 4px; }
                </style>
                <div class="extendedforms-stars" role="radiogroup" aria-label="{{ label }}">
                    {% for value in config.getMax()..config.getMin() %}
                        <input type="radio" class="btn-check" name="{{ name }}" value="{{ value }}"
                            id="{{ id }}_{{ value }}" autocomplete="off">
                        <label for="{{ id }}_{{ value }}" title="{{ value }}/{{ config.getMax() }}">
                            <i class="ti ti-star-filled" aria-hidden="true"></i>
                            <span class="visually-hidden">{{ value }}</span>
                        </label>
                    {% endfor %}
                </div>
            {% else %}
                <div class="d-flex flex-wrap gap-1" role="radiogroup" aria-label="{{ label }}">
                    {% for value in config.getMin()..config.getMax() %}
                        <input type="radio" class="btn-check" name="{{ name }}" value="{{ value }}"
                            id="{{ id }}_{{ value }}" autocomplete="off">
                        <label class="btn btn-outline-primary px-0" style="min-width: 2.5rem;" for="{{ id }}_{{ value }}">{{ value }}</label>
                    {% endfor %}
                </div>
            {% endif %}
            {% if config.getLabelMin() or config.getLabelMax() %}
                <div class="d-flex justify-content-between gap-3 small text-muted mt-1">
                    <span>{{ config.getLabelMin() }}</span>
                    <span class="text-end">{{ config.getLabelMax() }}</span>
                </div>
            {% endif %}
            </div>
TWIG;

        return TemplateRenderer::getInstance()->renderFromStringTemplate($template, [
            'config' => self::getConfig($question),
            'name'   => $question->getEndUserInputName(),
            'id'     => 'extendedforms-scale-' . $question->getID(),
            'label'  => $question->fields['name'],
        ]);
    }

    #[Override]
    public function validateAnswer(Question $question, mixed $answer): ValidationResult
    {
        $result = new ValidationResult(true);

        if (self::toScore($answer, self::getConfig($question)) === null) {
            $result->addError($question, __('Please choose a score', 'extendedforms'));
        }

        return $result;
    }

    /**
     * Grava a nota como inteiro; null fora do intervalo. O GLPI pula
     * validateAnswer quando o valor é "0", então a checagem se repete aqui
     * (estrelas vão de 1 a 5).
     */
    #[Override]
    public function prepareEndUserAnswer(Question $question, mixed $answer): mixed
    {
        return self::toScore($answer, self::getConfig($question));
    }

    /**
     * Usado pelo GLPI na checagem de pergunta obrigatória e nas condições:
     * nota fora do intervalo vira texto vazio (sem resposta).
     */
    #[Override]
    public function transformConditionValueForComparisons(mixed $value, ?JsonFieldInterface $question_config): string|array
    {
        $config = $question_config instanceof QuestionTypeScaleConfig ? $question_config : new QuestionTypeScaleConfig();
        $score  = self::toScore($value, $config);

        return $score !== null ? (string) $score : '';
    }

    /** Nota inteira dentro do intervalo do modo, ou null. */
    public static function toScore(mixed $answer, QuestionTypeScaleConfig $config): ?int
    {
        $value = is_string($answer) || is_int($answer) ? filter_var($answer, FILTER_VALIDATE_INT) : false;

        return $value !== false && $value >= $config->getMin() && $value <= $config->getMax() ? $value : null;
    }

    /** "8/10" ou "4/5". */
    #[Override]
    public function formatRawAnswer(mixed $answer, Question $question): string
    {
        if (!is_numeric($answer)) {
            return '';
        }

        return sprintf('%d/%d', (int) $answer, self::getConfig($question)->getMax());
    }

    /** Condições com comparação numérica (igual, menor que, maior que...). */
    #[Override]
    public function getConditionHandlers(?JsonFieldInterface $question_config): array
    {
        return array_merge(parent::getConditionHandlers($question_config), [new NumberConditionHandler()]);
    }

    public static function getConfig(?Question $question): QuestionTypeScaleConfig
    {
        $config = $question?->getExtraDataConfig();

        return $config instanceof QuestionTypeScaleConfig ? $config : new QuestionTypeScaleConfig();
    }
}
