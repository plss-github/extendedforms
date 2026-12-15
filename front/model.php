<?php

/**
 * Lista dos modelos do repositório de perguntas, com a busca nativa do GLPI.
 * Aberta por Administração > Repositório de perguntas.
 */

use Glpi\Form\Form;
use GlpiPlugin\Extendedforms\Model;
use GlpiPlugin\Extendedforms\Repository;

// Mesma regra do item de menu (Repository::getMenuContent): ler e editar formulários
Session::checkRight(Form::$rightname, READ);
Session::checkRight(Form::$rightname, UPDATE);

// Sem repositório ainda: vai para a página que tem o botão de criar
if (Repository::getRepositoryForm() === null) {
    Html::redirect(Repository::getConfigPageUrl());
}

// Lixeira de uma linha da lista (botão desenhado em Model::getSpecificValueToDisplay).
// O GLPI 11 já valida o token CSRF de todo POST antes de chegar aqui.
if (isset($_POST['delete_model'])) {
    if (!Repository::canUpdateRepository()) {
        Html::displayRightError();
    }
    if (Repository::deleteModel((int) $_POST['delete_model'])) {
        Session::addMessageAfterRedirect(htmlescape(__('Item successfully deleted')));
    } else {
        Session::addMessageAfterRedirect(
            htmlescape(__('The action could not be completed. Reload the page and try again.', 'extendedforms')),
            false,
            ERROR
        );
    }
    Html::back();
}

Html::header(Model::getTypeName(Session::getPluralNumber()), '', 'admin', Repository::class);

Repository::showTabs('models');

// A classe em volta da lista serve para o CSS abaixo valer só aqui
echo '<div class="extendedforms-model-list">';
Search::show(Model::class);
echo '</div>';

// Formulário usado pelas lixeiras das linhas (atributo form="..." do botão)
echo '<form id="extendedforms-delete-model" method="post" action="">';
echo Html::closeForm(false);
?>
<style>
    /* Linhas mais altas e sem bordas verticais: um ar mais leve que o padrão */
    .extendedforms-model-list table.search-results td,
    .extendedforms-model-list table.search-results th {
        padding-top: .8rem;
        padding-bottom: .8rem;
        border-left: 0;
        border-right: 0;
    }
</style>
<?php

Html::footer();
