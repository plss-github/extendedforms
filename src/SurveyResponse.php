<?php

namespace GlpiPlugin\Extendedforms;

use CommonDBTM;
use Glpi\Form\AnswersSet;
use Glpi\Form\Form;
use Override;

/**
 * Resposta de um formulário de pesquisa: o que o destino "Registro de
 * pesquisa" (Form\SurveyDestination) cria no lugar de um chamado.
 *
 * As respostas em si continuam no AnswersSet do GLPI; aqui ficam só o vínculo
 * e o cliente do link (pergunta "Cliente do link"), para as estatísticas.
 *
 * Tabela: glpi_plugin_extendedforms_surveyresponses (criada no hook.php).
 * Não tem página própria: só aparece no aviso depois do envio e nas
 * estatísticas do formulário (SurveyStatistics).
 */
final class SurveyResponse extends CommonDBTM
{
    public static $rightname = 'form';

    #[Override]
    public static function getTypeName($nb = 0)
    {
        return _n('Survey response', 'Survey responses', $nb, 'extendedforms');
    }

    #[Override]
    public static function getIcon()
    {
        return 'ti ti-chart-bar';
    }

    /** @var int[] Respostas criadas nesta requisição (envio em andamento) */
    private static array $created_now = [];

    /**
     * O GLPI só mostra no aviso pós-envio ("Item criado com sucesso: ...") os
     * itens que a pessoa pode ver. Quem acabou de enviar vê a resposta que
     * criou (só o texto, sem link, se não puder ver as estatísticas: ver
     * getLink). Fora disso, só quem pode ver as estatísticas do formulário.
     */
    #[Override]
    public function canViewItem(): bool
    {
        if (in_array((int) $this->getID(), self::$created_now, true)) {
            return true;
        }

        $form = Form::getById((int) ($this->fields['forms_forms_id'] ?? 0));
        return $form instanceof Form && SurveyStatistics::canViewForForm($form);
    }

    #[Override]
    public function post_addItem()
    {
        self::$created_now[] = (int) $this->getID();
    }

    /**
     * "Resposta registrada #N", com link para as estatísticas do formulário
     * só para quem pode vê-las.
     *
     * @param array<string, mixed> $options
     */
    #[Override]
    public function getLink($options = [])
    {
        $label = htmlescape(sprintf(__('Response recorded #%d', 'extendedforms'), $this->getID()));

        $form = Form::getById((int) ($this->fields['forms_forms_id'] ?? 0));
        if (!$form instanceof Form || !SurveyStatistics::canViewForForm($form)) {
            return $label;
        }

        return sprintf('<a href="%s">%s</a>', htmlescape(SurveyStatistics::getPageUrl($form)), $label);
    }

    /**
     * Respostas de pesquisa ligadas a um conjunto de respostas. Usado ao
     * apagar o AnswersSet (hook ITEM_PURGE).
     */
    public static function cleanForAnswersSet(AnswersSet $answers_set): void
    {
        (new self())->deleteByCriteria(['forms_answerssets_id' => $answers_set->getID()]);
    }

    /**
     * Respostas de pesquisa de um formulário apagado (hook ITEM_PURGE). O GLPI
     * não apaga os AnswersSet junto com o formulário, então o hook acima não roda.
     */
    public static function cleanForForm(Form $form): void
    {
        (new self())->deleteByCriteria(['forms_forms_id' => $form->getID()]);
    }
}
