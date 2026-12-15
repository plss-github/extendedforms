<?php

/**
 * Lista dos modelos de termo (aba "Modelos de termo" da página do plugin),
 * com a busca nativa do GLPI.
 */

use Glpi\Form\Form;
use GlpiPlugin\Extendedforms\Repository;
use GlpiPlugin\Extendedforms\TermTemplate;

// Mesma regra das outras abas do plugin: ler e editar formulários
Session::checkRight(Form::$rightname, READ);
Session::checkRight(Form::$rightname, UPDATE);

Html::header(TermTemplate::getTypeName(Session::getPluralNumber()), '', 'admin', Repository::class);

Repository::showTabs('term_templates');

if (TermTemplate::canCreate()) {
    echo '<div class="container-fluid mb-2"><a class="btn btn-primary" href="' . htmlescape(TermTemplate::getFormURL()) . '">'
        . '<i class="ti ti-plus me-1"></i>' . __s('Add') . '</a></div>';
}

Search::show(TermTemplate::class);

Html::footer();
