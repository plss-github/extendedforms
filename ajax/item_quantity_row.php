<?php

/**
 * Devolve o HTML de uma linha vazia da pergunta "Lista com quantidade".
 * Chamado pelo botão "+" (templates/item_quantity/end_user.html.twig).
 */

use Glpi\Form\AccessControl\FormAccessControlManager;
use Glpi\Form\AccessControl\FormAccessParameters;
use Glpi\Form\Form;
use Glpi\Form\Question;
use GlpiPlugin\Extendedforms\Form\QuestionTypeItemQuantity;

// Exige login: o GLPI não mostra a "Lista com quantidade" em formulários
// respondidos sem login (o tipo não implementa isAllowedForUnauthenticatedAccess),
// então ninguém sem login precisa deste script.
Session::checkLoginUser();

$question = Question::getById((int) ($_GET['questions_id'] ?? 0));
$type     = $question instanceof Question ? $question->getQuestionType() : null;
if (!$type instanceof QuestionTypeItemQuantity) {
    http_response_code(400);
    return;
}

// Mesma regra dos controllers de formulário do GLPI: quem administra
// formulários passa direto (pré-visualização). O token de acesso direto vem
// da sessão, porque o JS envia o cabeçalho X-Requested-With.
if (!Session::haveRight(Form::$rightname, READ)) {
    $parameters = new FormAccessParameters(
        session_info: Session::getCurrentSessionInfo(),
        url_parameters: $_GET,
    );
    if (!FormAccessControlManager::getInstance()->canAnswerForm($question->getForm(), $parameters)) {
        http_response_code(403);
        return;
    }
}

header('Content-Type: text/html; charset=UTF-8');
echo $type->renderRow($question);
