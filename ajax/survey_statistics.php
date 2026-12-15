<?php

/**
 * Conteúdo das estatísticas com os filtros escolhidos, para trocar o bloco
 * da aba "Estatísticas" sem recarregar o formulário
 * (templates/survey/statistics.html.twig).
 */

use Glpi\Form\Form;
use GlpiPlugin\Extendedforms\SurveyStatistics;

Session::checkLoginUser();

$form = Form::getById((int) ($_GET['forms_id'] ?? 0));
if (!$form instanceof Form || !SurveyStatistics::canViewForForm($form)) {
    http_response_code(403);
    exit;
}

header('Content-Type: text/html; charset=UTF-8');
echo SurveyStatistics::render($form, $_GET);
