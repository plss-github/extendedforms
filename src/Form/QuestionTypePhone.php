<?php

namespace GlpiPlugin\Extendedforms\Form;

use Glpi\Form\Question;
use Glpi\Form\QuestionType\AbstractQuestionTypeShortAnswer;
use Glpi\Form\QuestionType\QuestionTypeValidationInterface;
use Glpi\Form\ValidationResult;
use Override;

/**
 * Pergunta do tipo "Telefone": campo de texto que só aceita um telefone
 * brasileiro com DDD, gravado no formato (11) 98765-4321 (celular) ou
 * (11) 3456-7890 (fixo).
 *
 * Mesmo molde da pergunta CPF: variação de "Resposta curta"
 * (AbstractQuestionTypeShortAnswer), que traz a categoria nativa e os
 * templates do editor e do preenchimento. A máscara enquanto a pessoa digita
 * fica em public/js/phone.js, ligada só aos campos com data-extendedforms-phone.
 */
final class QuestionTypePhone extends AbstractQuestionTypeShortAnswer implements QuestionTypeValidationInterface
{
    #[Override]
    public function getInputType(): string
    {
        return 'tel';
    }

    /** Atributos extras do <input>, usados pelos templates da classe pai. */
    #[Override]
    public function getInputAttributes(): array
    {
        return [
            'placeholder'               => '(00) 00000-0000',
            // Cabe "+55 (11) 98765-4321" colado; a máscara deixa em 15
            'maxlength'                 => '20',
            'inputmode'                 => 'tel',
            'autocomplete'              => 'tel-national',
            'data-extendedforms-phone'  => '1',
        ];
    }

    #[Override]
    public function getName(): string
    {
        return __('Phone', 'extendedforms');
    }

    #[Override]
    public function getIcon(): string
    {
        return 'ti ti-phone';
    }

    /** Posição dentro de "Resposta curta": logo depois do CPF (40). */
    #[Override]
    public function getWeight(): int
    {
        return 50;
    }

    /**
     * Chamado pelo GLPI ao enviar o formulário. Respostas vazias não chegam
     * aqui (o GLPI pula), então só validamos quando algo foi digitado.
     */
    #[Override]
    public function validateAnswer(Question $question, mixed $answer): ValidationResult
    {
        $result = new ValidationResult(true);

        if (!is_string($answer) || !self::isValidPhone($answer)) {
            $result->addError($question, __('Please enter a valid phone number with area code', 'extendedforms'));
        }

        return $result;
    }

    /** A resposta é gravada já no formato (11) 98765-4321. */
    #[Override]
    public function prepareEndUserAnswer(Question $question, mixed $answer): mixed
    {
        return is_string($answer) ? self::format($answer) : $answer;
    }

    #[Override]
    public function formatRawAnswer(mixed $answer, Question $question): string
    {
        return self::format((string) $answer);
    }

    /**
     * DDD de 11 a 99 (sem zero) e o número: 8 dígitos começando com 2 a 5
     * (fixo) ou 9 dígitos começando com 9 (celular). Aceita com ou sem
     * pontuação, e com o 0 de discagem ou o +55 na frente.
     */
    public static function isValidPhone(string $phone): bool
    {
        $digits = self::digits($phone);

        return preg_match('/^[1-9][1-9](?:9\d{8}|[2-5]\d{7})$/', $digits) === 1;
    }

    /** 11987654321 vira (11) 98765-4321; o que não for telefone válido fica como veio. */
    public static function format(string $phone): string
    {
        if (!self::isValidPhone($phone)) {
            return $phone;
        }

        $digits = self::digits($phone);
        $split  = strlen($digits) === 11 ? 7 : 6;

        return sprintf('(%s) %s-%s', substr($digits, 0, 2), substr($digits, 2, $split - 2), substr($digits, $split));
    }

    /** Só os dígitos, sem o +55 do país e sem o 0 de discagem interurbana. */
    private static function digits(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone) ?? '';
        if (strlen($digits) > 11 && str_starts_with($digits, '55')) {
            $digits = substr($digits, 2);
        }
        if (strlen($digits) > 10 && str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }

        return $digits;
    }
}
