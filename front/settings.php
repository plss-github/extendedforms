<?php

/**
 * Aba Configurações do repositório de perguntas. Por enquanto só o backup
 * (exportar e importar os modelos). Aberta pela aba no topo da lista (front/model.php).
 */

use Glpi\Application\View\TemplateRenderer;
use Glpi\Form\Form;
use GlpiPlugin\Extendedforms\Repository;

// Mesma regra do item de menu (Repository::getMenuContent): ler e editar formulários
Session::checkRight(Form::$rightname, READ);
Session::checkRight(Form::$rightname, UPDATE);

// Sem repositório ainda: vai para a página que tem o botão de criar
$repository = Repository::getRepositoryForm();
if ($repository === null) {
    Html::redirect(Repository::getConfigPageUrl());
}

// Botão "Importar modelos". O GLPI 11 já valida o token CSRF de todo POST
// antes de chegar aqui.
if (isset($_POST['import_models'])) {
    if (!Repository::canUpdateRepository()) {
        Html::displayRightError();
    }
    try {
        $file = $_FILES['backup_file'] ?? null;
        if ($file === null || $file['error'] !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Upload failed');
        }
        $result = Repository::importBackup((string) file_get_contents($file['tmp_name']));
        Session::addMessageAfterRedirect(htmlescape(sprintf(
            __('%1$d models restored, %2$d already existed.', 'extendedforms'),
            $result['restored'],
            $result['skipped']
        )));
    } catch (Throwable $e) {
        // Arquivo inválido, de outra versão do GLPI, ou falha ao importar
        Session::addMessageAfterRedirect(
            htmlescape(__('The file could not be imported. Use a file exported from this page.', 'extendedforms')),
            false,
            ERROR
        );
    }
    Html::back();
}

Html::header(Repository::getTypeName(), '', 'admin', Repository::class);

Repository::showTabs('settings');

TemplateRenderer::getInstance()->display('@extendedforms/settings.html.twig', [
    // Exportação de formulários do GLPI, só com o formulário-repositório
    'export_url' => Html::getPrefixedUrl('/Form/Export') . '?' . http_build_query(['ids' => [$repository->getID()]]),
]);

Html::footer();
