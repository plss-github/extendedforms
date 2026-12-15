<?php

/**
 * Gerador de links do formulário de pesquisa, pelo botão "Gerar link" da
 * configuração do destino "Registro de pesquisa"
 * (templates/survey/destination_config.html.twig).
 *
 * Recebe o formulário e o cliente; devolve em JSON o link do formulário
 * (com o token do "Acesso direto", se ativo, e o parâmetro efc assinado),
 * o QR code em SVG e o nome do cliente.
 *
 * O pedido é feito por fetch com X-Requested-With, então o GLPI 11 valida o
 * token CSRF do cabeçalho X-Glpi-Csrf-Token antes de chegar aqui.
 */

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Glpi\Error\ErrorHandler;
use Glpi\Form\Form;
use GlpiPlugin\Extendedforms\Form\QuestionTypeSurveyClient;
use GlpiPlugin\Extendedforms\Form\SurveyClientScope;
use GlpiPlugin\Extendedforms\Form\SurveyDestination;

/** @var array<string, mixed> $CFG_GLPI */
global $CFG_GLPI;

Session::checkLoginUser();

/** @param array<string, mixed> $data */
$send_json = static function (array $data, int $status = 200): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($data);
    exit;
};

// Só quem edita o formulário gera links
$form = Form::getById((int) ($_POST['forms_id'] ?? 0));
if (!$form instanceof Form || !$form->can($form->getID(), UPDATE)) {
    $send_json(['error' => __('You do not have permission to do this.', 'extendedforms')], 403);
}

$question = QuestionTypeSurveyClient::getFirstQuestion($form);
if ($question === null) {
    $send_json(['error' => __('Add a "Client from the link" question to the form to generate one link per client.', 'extendedforms')], 400);
}

// Cliente: só um que a pessoa veria na lista do gerador
$itemtype = QuestionTypeSurveyClient::getClientItemtype($question);
$client   = $itemtype::getById((int) ($_POST['items_id'] ?? 0));
$visible  = $client instanceof CommonDBTM && match (true) {
    $client instanceof Entity => Session::haveAccessToEntity($client->getID()),
    $client->isEntityAssign() => Session::haveAccessToEntity($client->getEntityID(), $client->isRecursive()),
    default                   => true,
};
if (!$visible || $client->isDeleted() || $client->isTemplate() || !SurveyClientScope::isClientOfForm($client, $form)) {
    $send_json(['error' => __('Choose a client', 'extendedforms')], 400);
}

$token = QuestionTypeSurveyClient::buildToken($question, $client->getID());
if ($token === null) {
    $send_json(['error' => __('The link could not be generated. Reload the page and try again.', 'extendedforms')], 500);
}

$parameters = [QuestionTypeSurveyClient::URL_PARAMETER => $token];
$direct_access_token = SurveyDestination::getDirectAccessToken($form);
if ($direct_access_token !== null) {
    $parameters = ['token' => $direct_access_token] + $parameters;
}
$url = $CFG_GLPI['url_base'] . '/Form/Render/' . $form->getID() . '?' . http_build_query($parameters);

try {
    $svg = (new Writer(new ImageRenderer(new RendererStyle(320, 2), new SvgImageBackEnd())))->writeString($url);
} catch (Throwable $e) {
    ErrorHandler::logCaughtException($e);
    $send_json(['error' => __('The link could not be generated. Reload the page and try again.', 'extendedforms')], 500);
}

// O SVG vem com a declaração XML: tira para poder pôr direto na página
$svg = trim((string) preg_replace('/^<\?xml[^>]*\?>/', '', $svg));

$send_json([
    'url'  => $url,
    'svg'  => $svg,
    'name' => QuestionTypeSurveyClient::getClientName($itemtype, $client->getID()),
]);
