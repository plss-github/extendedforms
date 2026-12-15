<?php

/**
 * -------------------------------------------------------------------------
 * ExtendedForms plugin for GLPI
 * -------------------------------------------------------------------------
 *
 * MIT License
 *
 * Permission is hereby granted, free of charge, to any person obtaining a copy
 * of this software and associated documentation files (the "Software"), to deal
 * in the Software without restriction, including without limitation the rights
 * to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
 * copies of the Software, and to permit persons to whom the Software is
 * furnished to do so, subject to the following conditions:
 *
 * The above copyright notice and this permission notice shall be included in all
 * copies or substantial portions of the Software.
 *
 * THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 * IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 * FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
 * AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 * LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
 * OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
 * SOFTWARE.
 * -------------------------------------------------------------------------
 * @copyright Copyright (C) 2026 by the ExtendedForms plugin team.
 * @license   MIT https://opensource.org/licenses/mit-license.php
 * @link      https://github.com/pluginsGLPI/extendedforms
 * -------------------------------------------------------------------------
 */

use Glpi\Form\Condition\VisibilityStrategy;
use Glpi\Form\Destination\AnswersSet_FormDestinationItem;
use Glpi\Form\Destination\FormDestination;
use Glpi\Form\Question;
use GlpiPlugin\Extendedforms\Form\QuestionTypeSurveyClient;
use GlpiPlugin\Extendedforms\Form\SurveyDestination;
use GlpiPlugin\Extendedforms\Model;
use GlpiPlugin\Extendedforms\QuestionLink;
use GlpiPlugin\Extendedforms\Repository;
use GlpiPlugin\Extendedforms\SurveyResponse;
use GlpiPlugin\Extendedforms\TermTemplate;

/**
 * Plugin install process
 *
 * Também roda na atualização (quando PLUGIN_EXTENDEDFORMS_VERSION muda, o
 * GLPI pede para atualizar o plugin). Por isso cada passo verifica se já foi
 * feito. Mudanças de banco de versões futuras entram aqui, usando $migration.
 */
function plugin_extendedforms_install(): bool
{
    /** @var DBmysql $DB */
    global $DB;

    $migration = new Migration(PLUGIN_EXTENDEDFORMS_VERSION);

    $default_charset   = DBConnection::getDefaultCharset();
    $default_collation = DBConnection::getDefaultCollation();
    $default_key_sign  = DBConnection::getDefaultPrimaryKeySignOption();

    // Vínculos entre cópias e modelos do repositório de perguntas
    $table = QuestionLink::getTable();
    if (!$DB->tableExists($table)) {
        $DB->doQuery(
            "CREATE TABLE `$table` (
                `id` int {$default_key_sign} NOT NULL AUTO_INCREMENT,
                `forms_questions_id` int {$default_key_sign} NOT NULL DEFAULT '0',
                `forms_questions_id_model` int {$default_key_sign} NOT NULL DEFAULT '0',
                PRIMARY KEY (`id`),
                UNIQUE KEY `forms_questions_id` (`forms_questions_id`),
                KEY `forms_questions_id_model` (`forms_questions_id_model`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$default_charset} COLLATE={$default_collation} ROW_FORMAT=DYNAMIC"
        );
    }

    // Modelos do PDF do termo de aceite (TermTemplate). As margens ficam em
    // mm; o papel timbrado é um documento ligado ao modelo (Document_Item).
    $table = TermTemplate::getTable();
    if (!$DB->tableExists($table)) {
        $DB->doQuery(
            "CREATE TABLE `$table` (
                `id` int {$default_key_sign} NOT NULL AUTO_INCREMENT,
                `name` varchar(255) DEFAULT NULL,
                `entities_id` int {$default_key_sign} NOT NULL DEFAULT '0',
                `is_recursive` tinyint NOT NULL DEFAULT '0',
                `content` longtext,
                `margin_top` int NOT NULL DEFAULT '20',
                `margin_sides` int NOT NULL DEFAULT '20',
                `margin_bottom` int NOT NULL DEFAULT '20',
                `comment` text,
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `name` (`name`),
                KEY `entities_id` (`entities_id`),
                KEY `is_recursive` (`is_recursive`),
                KEY `date_creation` (`date_creation`),
                KEY `date_mod` (`date_mod`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$default_charset} COLLATE={$default_collation} ROW_FORMAT=DYNAMIC"
        );
    }
    // Respostas dos formulários de pesquisa (destino "Registro de pesquisa").
    // As respostas ficam no AnswersSet do GLPI; aqui, o vínculo e o cliente.
    $table = SurveyResponse::getTable();
    if (!$DB->tableExists($table)) {
        $DB->doQuery(
            "CREATE TABLE `$table` (
                `id` int {$default_key_sign} NOT NULL AUTO_INCREMENT,
                `forms_answerssets_id` int {$default_key_sign} NOT NULL DEFAULT '0',
                `forms_forms_id` int {$default_key_sign} NOT NULL DEFAULT '0',
                `users_id` int {$default_key_sign} NOT NULL DEFAULT '0',
                `client_itemtype` varchar(255) NOT NULL DEFAULT '',
                `client_items_id` int {$default_key_sign} NOT NULL DEFAULT '0',
                `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `forms_answerssets_id` (`forms_answerssets_id`),
                KEY `forms_forms_id` (`forms_forms_id`),
                KEY `users_id` (`users_id`),
                KEY `client` (`client_itemtype`, `client_items_id`),
                KEY `date_creation` (`date_creation`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$default_charset} COLLATE={$default_collation} ROW_FORMAT=DYNAMIC"
        );
    }

    // "Cliente do link" é sempre obrigatória e visível (QuestionTypeSurveyClient::forceInput);
    // acerta as perguntas criadas antes dessa regra
    $DB->update(Question::getTable(), [
        'is_mandatory'        => 1,
        'visibility_strategy' => VisibilityStrategy::ALWAYS_VISIBLE->value,
        'conditions'          => '[]',
    ], ['type' => QuestionTypeSurveyClient::class]);

    // Lista de modelos: entidade (80) e última alteração (19)
    $migration->updateDisplayPrefs([TermTemplate::class => [80, 19]]);

    // Colunas mostradas por padrão na lista de modelos (front/model.php),
    // além do nome: Tipo (3), Seção (5), Usado em (6) e Ações (7). Os números
    // são os 'id' das opções de busca em Model::rawSearchOptions().
    // Só acrescenta as que ainda não existem.
    $migration->updateDisplayPrefs([Model::class => [3, 5, 6, 7]]);

    $migration->executeMigration();

    return true;
}

/**
 * Filtro padrão da busca para as classes do plugin.
 * O GLPI chama esta função sozinho, pelo nome (plugin_<chave>_addDefaultWhere),
 * sempre que monta uma lista de uma classe do plugin.
 *
 * @return array<string, mixed> Critérios WHERE (vazio = sem filtro extra)
 */
function plugin_extendedforms_addDefaultWhere(string $itemtype): array
{
    // A lista de modelos só mostra as perguntas do formulário-repositório
    if ($itemtype === Model::class) {
        return Model::getRepositoryCriteria();
    }

    return [];
}

/**
 * Plugin uninstall process
 */
function plugin_extendedforms_uninstall(): bool
{
    /** @var DBmysql $DB */
    global $DB;

    // Apaga o formulário-repositório: sem o plugin ele deixaria de ficar
    // escondido e apareceria em Administração > Formulários. As cópias nos
    // outros formulários continuam, só perdem o vínculo. Vem antes de apagar
    // a tabela, porque o hook ITEM_PURGE ainda limpa os vínculos nela.
    $repository = Repository::getRepositoryForm();
    if ($repository !== null) {
        $repository->delete(['id' => $repository->getID()], true);
    }

    // Destinos "Registro de pesquisa": sem o plugin, ficariam nos formulários
    // como destino indisponível. As respostas (AnswersSet) continuam no GLPI.
    $DB->delete(FormDestination::getTable(), ['itemtype' => SurveyDestination::class]);
    $DB->delete(AnswersSet_FormDestinationItem::getTable(), ['itemtype' => SurveyResponse::class]);

    foreach ([QuestionLink::getTable(), TermTemplate::getTable(), SurveyResponse::getTable()] as $table) {
        if ($DB->tableExists($table)) {
            $DB->dropTable($table);
        }
    }

    // Os documentos dos modelos de termo (papel timbrado, imagens) ficam no
    // GLPI, como os PDFs já anexados aos chamados: só perdem o vínculo.
    // Também saem as preferências de colunas, as buscas salvas e o histórico.
    foreach ([Model::class, TermTemplate::class] as $itemtype) {
        $DB->delete(DisplayPreference::getTable(), ['itemtype' => $itemtype]);
        $DB->delete(SavedSearch::getTable(), ['itemtype' => $itemtype]);
    }
    $DB->delete(Document_Item::getTable(), ['itemtype' => TermTemplate::class]);
    $DB->delete(Log::getTable(), ['itemtype' => TermTemplate::class]);

    // Apaga a configuração do plugin (formulário usado como repositório)
    Config::deleteConfigurationValues('plugin:extendedforms', ['repository_forms_id']);

    return true;
}
