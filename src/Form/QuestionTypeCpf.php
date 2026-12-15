<?php

namespace GlpiPlugin\Extendedforms\Form;

use Glpi\Form\Question;
use Glpi\Form\QuestionType\AbstractQuestionTypeShortAnswer;
use Glpi\Form\QuestionType\QuestionTypeValidationInterface;
use Glpi\Form\ValidationResult;
use Override;

/**
 * Pergunta do tipo "CPF": campo de texto que só aceita um CPF válido.
 *
 * Segue o padrão B do DESENVOLVIMENTO.md: é uma variação de "Resposta curta",
 * então herda AbstractQuestionTypeShortAnswer, que já define a categoria
 * nativa SHORT_ANSWER e os templates do editor e do preenchimento.
 * O tipo aparece ao lado de Texto, E-mail e Número.
 */
final class QuestionTypeCpf extends AbstractQuestionTypeShortAnswer implements QuestionTypeValidationInterface
{
    #[Override]
    public function getInputType(): string
    {
        return 'text';
    }

    /**
     * Atributos extras do <input>, usados pelos templates da classe pai.
     */
    #[Override]
    public function getInputAttributes(): array
    {
        return [
            'placeholder' => '000.000.000-00',
            'maxlength'   => '14',
            'inputmode'   => 'numeric',
        ];
    }

    #[Override]
    public function getName(): string
    {
        return __('CPF', 'extendedforms');
    }

    #[Override]
    public function getIcon(): string
    {
        return 'ti ti-id';
    }

    /**
     * Posição dentro de "Resposta curta": Texto (10), E-mail (20), Número (30).
     */
    #[Override]
    public function getWeight(): int
    {
        return 40;
    }

    /**
     * Chamado pelo GLPI ao enviar o formulário. Respostas vazias não chegam
     * aqui (o GLPI pula), então só validamos quando algo foi digitado.
     */
    #[Override]
    public function validateAnswer(Question $question, mixed $answer): ValidationResult
    {
        $result = new ValidationResult(true);

        if (!is_string($answer) || !self::isValidCpf($answer)) {
            $result->addError($question, __('Please enter a valid CPF', 'extendedforms'));
        }

        return $result;
    }

    /**
     * Como a resposta aparece no chamado gerado e no resumo das respostas.
     * Quem digitou só números (42431462846) vê 424.314.628-46.
     */
    #[Override]
    public function formatRawAnswer(mixed $answer, Question $question): string
    {
        $digits = preg_replace('/\D/', '', (string) $answer);
        if (strlen($digits) !== 11) {
            return (string) $answer;
        }

        return sprintf(
            '%s.%s.%s-%s',
            substr($digits, 0, 3),
            substr($digits, 3, 3),
            substr($digits, 6, 3),
            substr($digits, 9, 2)
        );
    }

    /**
     * Aceita com ou sem pontuação (123.456.789-09 ou 12345678909).
     */
    public static function isValidCpf(string $cpf): bool
    {
        $digits = preg_replace('/\D/', '', $cpf);

        // 11 dígitos, e não todos iguais (111.111.111-11 passa no cálculo, mas é inválido)
        if (strlen($digits) !== 11 || preg_match('/^(\d)\1{10}$/', $digits)) {
            return false;
        }

        // Os dois últimos dígitos são verificadores, calculados a partir dos anteriores
        for ($position = 9; $position < 11; $position++) {
            $sum = 0;
            for ($i = 0; $i < $position; $i++) {
                $sum += (int) $digits[$i] * (($position + 1) - $i);
            }
            $check = ((10 * $sum) % 11) % 10;
            if ((int) $digits[$position] !== $check) {
                return false;
            }
        }

        return true;
    }
}
