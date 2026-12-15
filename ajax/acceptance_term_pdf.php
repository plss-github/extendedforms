<?php

/**
 * Pré-visualização do PDF do "Termo de aceite", pelos botões
 * "Pré-visualizar PDF" do modelo de termo (templates/term_template/form.html.twig)
 * e da pergunta (templates/acceptance_term/pdf_settings.html.twig).
 *
 * - Do modelo: chega o conteúdo e as margens da tela (ainda sem salvar).
 * - Da pergunta: chegam o título, o texto e a frase do termo como estão no
 *   editor; o conteúdo e as margens vêm do modelo salvo.
 * O papel timbrado e as imagens sempre vêm do que já está salvo.
 *
 * O pedido é feito por fetch com X-Requested-With, então o GLPI 11 valida o
 * token CSRF do cabeçalho X-Glpi-Csrf-Token antes de chegar aqui.
 */

use Glpi\Error\ErrorHandler;
use Glpi\Form\Form;
use GlpiPlugin\Extendedforms\Form\AcceptanceTermPdf;
use GlpiPlugin\Extendedforms\Form\QuestionTypeAcceptanceTermConfig;

Session::checkLoginUser();
Session::checkRight(Form::$rightname, UPDATE);

/** @param array<string, mixed> $data */
$send_json = static function (array $data, int $status = 200): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($data);
    exit;
};

if (($_POST['action'] ?? '') !== 'preview') {
    $send_json(['error' => 'Unknown action'], 400);
}

// Modelo salvo (0 = padrão): só um que a pessoa pode ver
$template = AcceptanceTermPdf::getTemplate((int) ($_POST['termtemplates_id'] ?? 0));
if ($template !== null && !$template->can($template->getID(), READ)) {
    Html::displayRightError();
}

// Conteúdo e margens da tela do modelo (só vêm de lá)
$content = isset($_POST['content']) ? (string) $_POST['content'] : null;
if ($content !== null && strlen($content) > AcceptanceTermPdf::MAX_PREVIEW_CONTENT_SIZE) {
    $send_json(['error' => __('The content is too big to be previewed.', 'extendedforms')], 400);
}
$margins = null;
if (isset($_POST['margin_top'])) {
    $margins = [
        'top'    => QuestionTypeAcceptanceTermConfig::toMargin($_POST['margin_top']),
        'sides'  => QuestionTypeAcceptanceTermConfig::toMargin($_POST['margin_sides'] ?? null),
        'bottom' => QuestionTypeAcceptanceTermConfig::toMargin($_POST['margin_bottom'] ?? null),
    ];
}

try {
    $pdf = AcceptanceTermPdf::renderPreview(
        $template,
        $content,
        $margins,
        (string) ($_POST['title'] ?? ''),
        (string) ($_POST['text'] ?? ''),
        (string) ($_POST['accept_label'] ?? ''),
        (int) ($_POST['questions_id'] ?? 0),
        !empty($_POST['cpf_enabled'])
    );
} catch (Throwable $e) {
    ErrorHandler::logCaughtException($e);
    $send_json(['error' => __('The PDF could not be generated. Check the template and the letterhead.', 'extendedforms')], 400);
}

header('Content-Type: application/pdf');
header('Content-Disposition: inline; filename="termo.pdf"');
echo $pdf;
exit;
