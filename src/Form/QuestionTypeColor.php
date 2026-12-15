<?php

namespace GlpiPlugin\Extendedforms\Form;

use Glpi\Application\View\TemplateRenderer;
use Glpi\Form\Question;
use Glpi\Form\QuestionType\AbstractQuestionType;
use Glpi\Form\QuestionType\QuestionTypeCategoryInterface;
use Glpi\Form\QuestionType\QuestionTypeValidationInterface;
use Glpi\Form\ValidationResult;
use Override;

/**
 * Pergunta do tipo "Cor": mostra um seletor de cor nativo do navegador.
 */
final class QuestionTypeColor extends AbstractQuestionType implements QuestionTypeValidationInterface
{
    #[Override]
    public function getCategory(): QuestionTypeCategoryInterface
    {
        return QuestionTypeCategory::COLOR;
    }

    #[Override]
    public function getName(): string
    {
        return __('Color', 'extendedforms');
    }

    #[Override]
    public function getIcon(): string
    {
        return 'ti ti-palette';
    }

    #[Override]
    public function getWeight(): int
    {
        return 10;
    }

    /** Também aparece em formulários respondidos sem login (Acesso direto). */
    #[Override]
    public function isAllowedForUnauthenticatedAccess(): bool
    {
        return true;
    }

    /**
     * O que o técnico vê no editor de formulários.
     * O campo "default_value" vira o valor padrão da pergunta.
     */
    #[Override]
    public function renderAdministrationTemplate(?Question $question): string
    {
        $template = <<<TWIG
            <input
                class="form-control form-control-color"
                style="width: 4rem; height: 2.5rem;"
                type="color"
                name="default_value"
                value="{{ question is not null ? question.fields.default_value : '#000000' }}"
            />
TWIG;

        return TemplateRenderer::getInstance()->renderFromStringTemplate($template, [
            'question' => $question,
        ]);
    }

    /**
     * O que o usuário final vê ao preencher o formulário.
     */
    #[Override]
    public function renderEndUserTemplate(Question $question): string
    {
        $template = <<<TWIG
            <input
                type="color"
                class="form-control form-control-color"
                style="width: 4rem; height: 2.5rem;"
                name="{{ question.getEndUserInputName() }}"
                value="{{ question.fields.default_value ?: '#000000' }}"
                aria-label="{{ question.fields.name }}"
            >
TWIG;

        return TemplateRenderer::getInstance()->renderFromStringTemplate($template, [
            'question' => $question,
        ]);
    }

    /**
     * Chamado pelo GLPI ao enviar o formulário. O seletor do navegador sempre
     * manda #rrggbb; outro formato só chega se o POST for montado à mão.
     */
    #[Override]
    public function validateAnswer(Question $question, mixed $answer): ValidationResult
    {
        $result = new ValidationResult(true);

        if (!is_string($answer) || !self::isValidColor($answer)) {
            $result->addError($question, __('Please choose a valid color', 'extendedforms'));
        }

        return $result;
    }

    /** Cor no formato hexadecimal do seletor: #rrggbb. */
    public static function isValidColor(string $color): bool
    {
        return preg_match('/^#[0-9a-f]{6}\z/i', $color) === 1;
    }
}
