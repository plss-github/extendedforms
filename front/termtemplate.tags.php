<?php

/**
 * Lista das tags do modelo de termo, aberta na janela do botão "Mostrar a
 * lista de tags disponíveis" (templates/term_template/form.html.twig), no
 * mesmo padrão da tradução dos modelos de notificação (front/notification.tags.php).
 *
 * Primeiro as tags do termo; depois as do GLPI para o item criado pelo
 * formulário, com a mesma tabela da tela nativa. O item é escolhido nos
 * botões do topo (chamado, mudança ou problema).
 */

use Glpi\Application\View\TemplateRenderer;
use Glpi\Form\Form;
use GlpiPlugin\Extendedforms\Form\AcceptanceTermPdf;

Session::checkRight(Form::$rightname, READ);

$itemtypes = [Ticket::class, Change::class, Problem::class];
$itemtype  = in_array($_GET['itemtype'] ?? '', $itemtypes, true) ? $_GET['itemtype'] : Ticket::class;

Html::popHeader(__('List of available tags'));
TemplateRenderer::getInstance()->display('@extendedforms/term_template/tags.html.twig', [
    'variables' => AcceptanceTermPdf::getVariableNames(),
    'itemtypes' => array_combine($itemtypes, array_map(fn($type) => $type::getTypeName(1), $itemtypes)),
    'itemtype'  => $itemtype,
]);
NotificationTemplateTranslation::showAvailableTags($itemtype);
Html::popFooter();
