<?php

/**
 * Formulário do modelo de termo (TermTemplate). Mesmo fluxo dos formulários
 * do GLPI. O GLPI 11 já valida o token CSRF de todo POST antes de chegar aqui.
 */

use Glpi\Form\Form;
use GlpiPlugin\Extendedforms\Repository;
use GlpiPlugin\Extendedforms\TermTemplate;

Session::checkRight(Form::$rightname, READ);

$template = new TermTemplate();

if (isset($_POST['add'])) {
    $template->check(-1, CREATE, $_POST);
    $id = $template->add($_POST);
    Html::redirect($id ? $template->getLinkURL() : TermTemplate::getSearchURL());
} elseif (isset($_POST['update'])) {
    $template->check((int) $_POST['id'], UPDATE);
    $template->update($_POST);
    Html::back();
} elseif (isset($_POST['purge'])) {
    $template->check((int) $_POST['id'], PURGE);
    $template->delete($_POST, true);
    $template->redirectToList();
}

Html::header(TermTemplate::getTypeName(1), '', 'admin', Repository::class);
$template->display(['id' => (int) ($_GET['id'] ?? 0)]);
Html::footer();
