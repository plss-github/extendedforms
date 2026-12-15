<?php

namespace GlpiPlugin\Extendedforms;

use CommonDBTM;
use DBmysql;
use Glpi\Form\Question;

/**
 * Vínculo entre uma pergunta de um formulário e o modelo do repositório
 * de onde ela foi copiada.
 *
 * Tabela: glpi_plugin_extendedforms_questionlinks (criada no hook.php)
 * - forms_questions_id       : a cópia, dentro do formulário que usa o modelo
 * - forms_questions_id_model : o modelo, dentro do formulário-repositório
 */
final class QuestionLink extends CommonDBTM
{
    public static $rightname = 'form';

    public static function getTypeName($nb = 0)
    {
        return _n('Question link', 'Question links', $nb, 'extendedforms');
    }

    /**
     * Campos copiados do modelo para as cópias a cada alteração.
     * Ficam de fora, decididos em cada formulário: seção, posição,
     * obrigatório e condições de exibição/validação.
     */
    public const SYNCED_FIELDS = ['name', 'description', 'type', 'extra_data', 'default_value'];

    /**
     * Chamado pelo hook ITEM_UPDATE depois que uma pergunta é salva.
     *
     * O GLPI só dispara ITEM_UPDATE quando algum campo realmente mudou, e
     * $question->updates lista quais. Se a pergunta é modelo de alguma cópia
     * e mudou um campo sincronizado, as cópias recebem os valores novos.
     */
    public static function syncFromModel(Question $question): void
    {
        if (array_intersect(self::SYNCED_FIELDS, $question->updates) === []) {
            return;
        }

        $links = (new self())->find(['forms_questions_id_model' => $question->getID()]);
        if ($links === []) {
            // Não é modelo de nenhuma cópia (inclusive quando é a própria cópia
            // sendo atualizada por esta função: não há recursão).
            return;
        }

        // default_value fica de fora do update(): é copiado direto (copyDefaultValue)
        $values = [];
        foreach (array_diff(self::SYNCED_FIELDS, ['default_value']) as $field) {
            $values[$field] = $question->fields[$field];
        }

        foreach ($links as $link) {
            $copy = new Question();
            if (!$copy->getFromDB($link['forms_questions_id'])) {
                continue;
            }
            $copy->update(['id' => $copy->getID()] + $values);
            self::copyDefaultValue($question, $copy->getID());
        }
    }

    /**
     * Copia o valor padrão como está gravado no banco, sem passar pelo
     * update()/add(). Eles formatam o valor de novo (formatDefaultValueForDB)
     * e, em tipos nativos como Item e atores, o valor já formatado vira NULL.
     */
    public static function copyDefaultValue(Question $source, int $target_id): void
    {
        /** @var DBmysql $DB */
        global $DB;

        $DB->update(
            Question::getTable(),
            ['default_value' => $source->fields['default_value']],
            ['id' => $target_id]
        );
    }

    /**
     * Chamado pelo hook ITEM_PURGE quando uma pergunta é apagada de vez:
     * remove os vínculos em que ela aparece, seja como cópia ou como modelo.
     * As cópias de um modelo apagado continuam existindo, só perdem o vínculo.
     */
    public static function cleanForQuestion(Question $question): void
    {
        (new self())->deleteByCriteria([
            'OR' => [
                'forms_questions_id'       => $question->getID(),
                'forms_questions_id_model' => $question->getID(),
            ],
        ]);
    }
}
