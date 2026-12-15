<?php

/**
 * Ações da aba "Repositório" (templates/repository_tab.html.twig).
 * O GLPI 11 já valida o token CSRF de todo POST antes de chegar aqui.
 */

use Glpi\Form\Form;
use Glpi\Form\Question;
use Glpi\Form\Section;
use GlpiPlugin\Extendedforms\Repository;
use GlpiPlugin\Extendedforms\RepositoryException;

Session::checkRight(Form::$rightname, UPDATE);

$form = Form::getById((int) ($_POST['forms_forms_id'] ?? 0));
if (!$form instanceof Form || !$form->can($form->getID(), UPDATE)) {
    Html::displayRightError();
}

try {
    if (isset($_POST['add_model'])) {
        $model   = Question::getById((int) ($_POST['models_id'] ?? 0));
        $section = Section::getById((int) ($_POST['forms_sections_id'] ?? 0));

        if (
            !$model instanceof Question
            || !$section instanceof Section
            || $section->getForm()->getID() !== $form->getID()
        ) {
            Html::displayErrorAndDie(__('Invalid request', 'extendedforms'));
        }

        Repository::addModelToSection($model, $section);
        Session::addMessageAfterRedirect(
            htmlescape(sprintf(__('Question "%s" added to the form.', 'extendedforms'), $model->fields['name']))
        );
    } elseif (isset($_POST['add_section'])) {
        $model_section = Section::getById((int) ($_POST['models_sections_id'] ?? 0));
        if (!$model_section instanceof Section) {
            Html::displayErrorAndDie(__('Invalid request', 'extendedforms'));
        }

        $count = Repository::addSectionToForm($model_section, $form);
        Session::addMessageAfterRedirect(
            htmlescape(sprintf(
                _n('Section "%1$s" added to the form with %2$d question.', 'Section "%1$s" added to the form with %2$d questions.', $count, 'extendedforms'),
                $model_section->fields['name'],
                $count
            ))
        );
    } elseif (isset($_POST['save_as_model'])) {
        $question = Question::getById((int) ($_POST['questions_id'] ?? 0));
        if (!$question instanceof Question || $question->getForm()->getID() !== $form->getID()) {
            Html::displayErrorAndDie(__('Invalid request', 'extendedforms'));
        }

        // O modelo é gravado no formulário-repositório (entidade raiz): editar o
        // formulário de origem não basta, é preciso poder editar o repositório.
        if (!Repository::canUpdateRepository()) {
            Html::displayRightError();
        }

        Repository::saveQuestionAsModel($question);
        Session::addMessageAfterRedirect(
            htmlescape(sprintf(__('Question "%s" saved in the repository.', 'extendedforms'), $question->fields['name']))
        );
    }
} catch (RepositoryException $e) {
    // Pedido que não vale mais para o estado atual, como um clique duplo em
    // "Salvar no repositório" (a pergunta já virou cópia do modelo)
    Session::addMessageAfterRedirect(
        htmlescape(__('The action could not be completed. Reload the page and try again.', 'extendedforms')),
        false,
        ERROR
    );
}

Html::back();
