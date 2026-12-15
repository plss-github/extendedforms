<?php

/**
 * Exportação CSV das respostas de um formulário de pesquisa, pelo botão
 * "Exportar CSV" das estatísticas (mesmos filtros e mesma permissão).
 *
 * Uma linha por envio: data, cliente, usuário (ou "Anônimo") e uma coluna
 * por pergunta, com a resposta como aparece no chamado (formatRawAnswer).
 * Separador ";" e BOM UTF-8, para o Excel em português abrir direto.
 */

use Glpi\Form\Form;
use GlpiPlugin\Extendedforms\Form\QuestionTypeSurveyClient;
use GlpiPlugin\Extendedforms\SurveyStatistics;

Session::checkLoginUser();

$form = Form::getById((int) ($_GET['forms_id'] ?? 0));
if (!$form instanceof Form || !SurveyStatistics::canViewForForm($form)) {
    Html::displayRightError();
}

$filters = SurveyStatistics::getFilters($_GET);

// Perguntas atuais do formulário, na ordem; o cliente já tem a coluna própria
$questions = array_filter(
    $form->getQuestions(),
    static fn($question) => $question->getQuestionType() !== null
        && !$question->getQuestionType() instanceof QuestionTypeSurveyClient
);

// Perguntas que não existem mais, mas têm resposta no período: viram colunas
// no fim, com o título gravado na resposta. Primeira leitura (em lotes) só
// para descobrir essas colunas; a segunda escreve as linhas.
$existing = $form->getQuestions();
$removed  = [];
foreach (SurveyStatistics::eachSubmission($form, $filters) as $submission) {
    foreach ($submission['answers'] as $question_id => $answer) {
        if (
            !isset($existing[$question_id])
            && !isset($removed[$question_id])
            && $answer->getRawType() !== QuestionTypeSurveyClient::class
        ) {
            $removed[$question_id] = $answer->getQuestionLabel();
        }
    }
}

// Evita que o Excel trate uma resposta como fórmula (=, +, -, @)
$cell = static function (string $value): string {
    return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'" . $value : $value;
};

// Resposta de pergunta apagada: o valor gravado, sem formatação
$raw_text = static function (mixed $raw): string {
    if (is_scalar($raw)) {
        return (string) $raw;
    }
    return is_array($raw) ? implode(', ', array_filter($raw, 'is_scalar')) : '';
};

$filename = sprintf('pesquisa-%d-%s.csv', $form->getID(), date('Y-m-d'));
header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');

$output = fopen('php://output', 'w');
fwrite($output, "\xEF\xBB\xBF");

$header = [__('Date'), __('Client', 'extendedforms'), User::getTypeName(1)];
foreach ($questions as $question) {
    $header[] = $cell((string) $question->fields['name']);
}
foreach ($removed as $label) {
    $header[] = $cell($label);
}
fputcsv($output, $header, ';', '"', '');

// Nomes de clientes e usuários se repetem: busca cada um uma vez
$client_names = [];
$user_names   = [];

foreach (SurveyStatistics::eachSubmission($form, $filters) as $submission) {
    $client_names[$submission['client']] ??= SurveyStatistics::getClientName($submission);
    $user_names[$submission['users_id']] ??= SurveyStatistics::getUserName($submission['users_id']);

    $line = [
        (string) Html::convDateTime($submission['date']),
        $cell($client_names[$submission['client']]),
        $cell($user_names[$submission['users_id']]),
    ];
    foreach ($questions as $question) {
        $answer = $submission['answers'][$question->getID()] ?? null;
        $line[] = $answer !== null
            ? $cell(SurveyStatistics::format($question->getQuestionType(), $question, $answer->getRawAnswer()))
            : '';
    }
    foreach (array_keys($removed) as $question_id) {
        $answer = $submission['answers'][$question_id] ?? null;
        $line[] = $answer !== null ? $cell($raw_text($answer->getRawAnswer())) : '';
    }
    fputcsv($output, $line, ';', '"', '');
}

fclose($output);
exit;
