<?php

/**
 * Editor dos modelos do repositório de perguntas (e criação do repositório,
 * na primeira vez). Aberta pelo "+ Adicionar" ou pelo nome de um modelo na
 * lista (front/model.php) e pelo ícone de configuração em Configurar > Plugins.
 * O GLPI 11 já valida o token CSRF de todo POST antes de chegar aqui.
 */

use Glpi\Application\View\TemplateRenderer;
use Glpi\Form\Form;
use GlpiPlugin\Extendedforms\Model;
use GlpiPlugin\Extendedforms\Repository;
use GlpiPlugin\Extendedforms\RepositoryException;

// Mesma regra do item de menu (Repository::getMenuContent): ler e editar formulários
Session::checkRight(Form::$rightname, READ);
Session::checkRight(Form::$rightname, UPDATE);

if (isset($_POST['create_repository'])) {
    if (!Repository::canCreateRepository()) {
        Html::displayRightError();
    }
    if (Repository::getRepositoryForm() === null) {
        try {
            Repository::createRepositoryForm();
            Session::addMessageAfterRedirect(
                htmlescape(__('The question repository was created.', 'extendedforms'))
            );
        } catch (RepositoryException $e) {
            Session::addMessageAfterRedirect(
                htmlescape(__('The action could not be completed. Reload the page and try again.', 'extendedforms')),
                false,
                ERROR
            );
        }
    }
    Html::back();
}

$repository = Repository::getRepositoryForm();

// Qual seção o editor mostra: a do modelo clicado na lista (?id=), uma
// seção pedida (?section=) ou, no "+ Adicionar", uma seção vazia.
// "Adicionar seção" (?new_section=1) também abre uma seção vazia, mas com o
// nome da seção à vista desde a primeira pergunta (?as_section=1).
$section    = null;
$as_section = !empty($_GET['as_section']) || !empty($_GET['new_section']);
if ($repository !== null) {
    if (isset($_GET['new_section'])) {
        // Vai direto para a seção vazia, abaixo
    } elseif (isset($_GET['id'])) {
        $section = Repository::getSectionOfModel((int) $_GET['id']);
    } elseif (isset($_GET['section'])) {
        $section = Repository::getRepositorySection((int) $_GET['section']);
    }
    if ($section === null && Repository::canUpdateRepository()) {
        // Redireciona para o endereço com ?section=, assim recarregar a
        // página não cria outra seção.
        try {
            $section = Repository::getEmptySection();
            Html::redirect(
                Repository::getConfigPageUrl() . '?section=' . $section->getID() . ($as_section ? '&as_section=1' : '')
            );
        } catch (RepositoryException $e) {
            Session::addMessageAfterRedirect(
                htmlescape(__('The action could not be completed. Reload the page and try again.', 'extendedforms')),
                false,
                ERROR
            );
            Html::redirect(Model::getSearchURL());
        }
    }
}

Html::header(Repository::getTypeName(), '', 'admin', Repository::class);

TemplateRenderer::getInstance()->display('@extendedforms/config.html.twig', [
    'repository'   => $repository,
    'can_create'   => Repository::canCreateRepository(),
    // uuid da seção em edição: o template esconde as outras seções do editor
    'section_uuid' => $section !== null ? $section->fields['uuid'] : null,
    // Seção com nome (criada por "Adicionar seção" ou já nomeada): o nome fica à vista
    'as_section'   => $section !== null && ($as_section || trim((string) $section->fields['name']) !== ''),
    'new_section_url' => Repository::getConfigPageUrl() . '?new_section=1',
    'list_url'     => Model::getSearchURL(),
]);

// Editor de perguntas do GLPI direto nesta página, sem as abas do formulário
// (catálogo, chamados, controle de acesso, traduções...). O editor salva por
// AJAX, então a pessoa continua nesta página depois de salvar.
if ($repository !== null && $repository->can($repository->getID(), UPDATE)) {
    echo '<div class="extendedforms-repository-editor">';
    $repository->showForm($repository->getID());
    echo '</div>';
}

Html::footer();
