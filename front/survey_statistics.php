<?php

/**
 * Estatísticas de um formulário de pesquisa fora da página do formulário:
 * para quem está na lista "Quem pode ver as estatísticas" sem acesso aos
 * formulários, e destino do link "Resposta registrada #N" do aviso pós-envio.
 * Mesmo conteúdo da aba "Estatísticas" (SurveyStatistics::render).
 */

use Glpi\Form\Form;
use GlpiPlugin\Extendedforms\SurveyStatistics;

Session::checkLoginUser();

$form = Form::getById((int) ($_GET['forms_id'] ?? 0));
if (!$form instanceof Form || !SurveyStatistics::canViewForForm($form)) {
    Html::displayRightError();
}

$title = sprintf('%s - %s', $form->fields['name'], SurveyStatistics::getTypeName());
if (Session::getCurrentInterface() === 'helpdesk') {
    Html::helpHeader($title);
} else {
    Html::header($title, '', 'admin', Form::class);
}

echo '<div class="container-fluid"><h2 class="px-3 pt-2 mb-0"><i class="ti ti-chart-bar me-2"></i>'
    . htmlescape($title) . '</h2>';
echo SurveyStatistics::render($form, $_GET);
echo '</div>';

if (Session::getCurrentInterface() === 'helpdesk') {
    Html::helpFooter();
} else {
    Html::footer();
}
