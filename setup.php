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

use Glpi\Form\AnswersSet;
use Glpi\Form\Destination\AbstractCommonITILFormDestination;
use Glpi\Form\Destination\AnswersSet_FormDestinationItem;
use Glpi\Form\Destination\FormDestination;
use Glpi\Form\Destination\FormDestinationManager;
use Glpi\Form\Form;
use Glpi\Form\Question;
use Glpi\Form\QuestionType\QuestionTypesManager;
use Glpi\Plugin\Hooks;
use GlpiPlugin\Extendedforms\Form\AcceptanceTermPdf;
use GlpiPlugin\Extendedforms\Form\QuestionTypeAcceptanceTerm;
use GlpiPlugin\Extendedforms\Form\QuestionTypeCategory;
use GlpiPlugin\Extendedforms\Form\QuestionTypeColor;
use GlpiPlugin\Extendedforms\Form\QuestionTypeCpf;
use GlpiPlugin\Extendedforms\Form\MultipleItemsField;
use GlpiPlugin\Extendedforms\Form\MultipleLinkedITILObjectsField;
use GlpiPlugin\Extendedforms\Form\QuestionTypeItemMultiple;
use GlpiPlugin\Extendedforms\Form\QuestionTypeItemQuantity;
use GlpiPlugin\Extendedforms\Form\QuestionTypePhone;
use GlpiPlugin\Extendedforms\Form\QuestionTypeScale;
use GlpiPlugin\Extendedforms\Form\QuestionTypeSurveyClient;
use GlpiPlugin\Extendedforms\Form\SurveyDestination;
use GlpiPlugin\Extendedforms\QuestionLink;
use GlpiPlugin\Extendedforms\Repository;
use GlpiPlugin\Extendedforms\SurveyResponse;
use GlpiPlugin\Extendedforms\SurveyStatistics;

/** @phpstan-ignore theCodingMachineSafe.function (safe to assume this isn't already defined) */
define('PLUGIN_EXTENDEDFORMS_VERSION', '0.2.0');

// Minimal GLPI version, inclusive
/** @phpstan-ignore theCodingMachineSafe.function (safe to assume this isn't already defined) */
define("PLUGIN_EXTENDEDFORMS_MIN_GLPI_VERSION", "11.0.0");

// Maximum GLPI version, exclusive
/** @phpstan-ignore theCodingMachineSafe.function (safe to assume this isn't already defined) */
define("PLUGIN_EXTENDEDFORMS_MAX_GLPI_VERSION", "11.0.99");

/**
 * Init hooks of the plugin.
 * REQUIRED
 */
function plugin_init_extendedforms(): void
{
    // Só registra os tipos se o plugin estiver ativado.
    $plugin = new Plugin();
    if (!$plugin->isActivated('extendedforms')) {
        return;
    }

    $types_manager = QuestionTypesManager::getInstance();

    // Registra todas as categorias próprias do plugin de uma vez.
    foreach (QuestionTypeCategory::cases() as $category) {
        $types_manager->registerPluginCategory($category);
    }

    // Tipos de pergunta do plugin: adicione os novos aqui.
    $types_manager->registerPluginQuestionType(new QuestionTypeColor());
    $types_manager->registerPluginQuestionType(new QuestionTypeCpf());
    $types_manager->registerPluginQuestionType(new QuestionTypePhone());
    $types_manager->registerPluginQuestionType(new QuestionTypeItemQuantity());
    $types_manager->registerPluginQuestionType(new QuestionTypeAcceptanceTerm());
    $types_manager->registerPluginQuestionType(new QuestionTypeSurveyClient());
    $types_manager->registerPluginQuestionType(new QuestionTypeScale());

    // Seleção múltipla na pergunta "Objetos do GLPI": tipo escondido do
    // seletor, trocado pela chave "Permitir múltiplas escolhas"
    // (public/js/item_multiple.js)
    $types_manager->registerPluginQuestionType(new QuestionTypeItemMultiple());

    // Formulário de pesquisa: destino que só registra as respostas
    FormDestinationManager::getInstance()->registerPluginDestinationType(new SurveyDestination());

    // Chamado, mudança e problema: associa os itens das perguntas de seleção múltipla
    FormDestinationManager::getInstance()->registerPluginCommonITILConfigField(
        AbstractCommonITILFormDestination::class,
        new MultipleItemsField()
    );
    // e vincula os chamados, mudanças e problemas escolhidos nelas
    FormDestinationManager::getInstance()->registerPluginCommonITILConfigField(
        AbstractCommonITILFormDestination::class,
        new MultipleLinkedITILObjectsField()
    );

    // Repositório de perguntas: aba "Repositório" nos formulários
    Plugin::registerClass(Repository::class, ['addtabon' => Form::class]);

    // Aba "Estatísticas" nos formulários com o destino de pesquisa
    Plugin::registerClass(SurveyStatistics::class, ['addtabon' => Form::class]);

    global $PLUGIN_HOOKS;

    // Ícone de ajuda "?" do plugin: liga o balão também em conteúdo carregado
    // depois por AJAX (ver public/js/help.js)
    $PLUGIN_HOOKS[Hooks::ADD_JAVASCRIPT]['extendedforms'] = ['js/help.js', 'js/item_multiple.js', 'js/phone.js'];
    // Formulários respondidos sem login (Acesso direto): máscara do Telefone
    $PLUGIN_HOOKS[Hooks::ADD_JAVASCRIPT_ANONYMOUS_PAGE]['extendedforms'] = ['js/phone.js'];

    // Página de configuração do plugin (ícone em Configurar > Plugins): o repositório
    $PLUGIN_HOOKS[Hooks::CONFIG_PAGE]['extendedforms'] = 'front/config.php';

    // Item no menu Administração. As classes de plugins entram no fim da
    // lista, e "Formulários" é o último item nativo: fica logo abaixo dele.
    $PLUGIN_HOOKS[Hooks::MENU_TOADD]['extendedforms'] = ['admin' => Repository::class];

    // Esconde o formulário-repositório da lista de formulários
    $PLUGIN_HOOKS[Hooks::ADD_DEFAULT_WHERE]['extendedforms'] = [Repository::class, 'hideRepositoryFromSearch'];

    // Ao salvar um modelo do repositório, atualiza as cópias dele
    $PLUGIN_HOOKS[Hooks::ITEM_UPDATE]['extendedforms'] = [
        Question::class => [QuestionLink::class, 'syncFromModel'],
    ];

    // Ao ligar um chamado às respostas de um formulário, anexa o PDF dos
    // termos de aceite (o formulário não tem um hook próprio de "enviado")
    $PLUGIN_HOOKS[Hooks::ITEM_ADD]['extendedforms'] = [
        AnswersSet_FormDestinationItem::class => [AcceptanceTermPdf::class, 'attachToCreatedItem'],
    ];

    // Ao apagar uma pergunta, remove os vínculos dela com o repositório;
    // ao apagar um conjunto de respostas, a resposta de pesquisa ligada a ele
    $PLUGIN_HOOKS[Hooks::ITEM_PURGE]['extendedforms'] = [
        Question::class   => [QuestionLink::class, 'cleanForQuestion'],
        AnswersSet::class => [SurveyResponse::class, 'cleanForAnswersSet'],
        Form::class       => [SurveyResponse::class, 'cleanForForm'],
    ];

    // Destino "Registro de pesquisa": grava a lista de quem pode ver as
    // estatísticas no mesmo formato da aba "Controles de acesso".
    // "Cliente do link": sempre obrigatória e sempre visível.
    $PLUGIN_HOOKS[Hooks::PRE_ITEM_ADD]['extendedforms'] = [
        FormDestination::class => [SurveyDestination::class, 'normalizeInput'],
        Question::class        => [QuestionTypeSurveyClient::class, 'forceInput'],
    ];
    $PLUGIN_HOOKS[Hooks::PRE_ITEM_UPDATE]['extendedforms'] = [
        FormDestination::class => [SurveyDestination::class, 'normalizeInput'],
        Question::class        => [QuestionTypeSurveyClient::class, 'forceInput'],
    ];
}

/**
 * Get the name and the version of the plugin
 * REQUIRED
 *
 * @return array{
 *      name: string,
 *      version: string,
 *      author: string,
 *      license: string,
 *      homepage: string,
 *      requirements: array{
 *          glpi: array{
 *              min: string,
 *              max: string,
 *          }
 *      }
 * }
 */
function plugin_version_extendedforms(): array
{
    return [
        'name'           => 'ExtendedForms',
        'version'        => PLUGIN_EXTENDEDFORMS_VERSION,
        'author'         => 'Gabriel Henrique, Pedro Perioto',
        'license'        => 'MIT',
        'homepage'       => 'https://github.com/PedroBorgonhone/ExtendedForms',
        'requirements'   => [
            'glpi' => [
                'min' => PLUGIN_EXTENDEDFORMS_MIN_GLPI_VERSION,
                'max' => PLUGIN_EXTENDEDFORMS_MAX_GLPI_VERSION,
            ],
        ],
    ];
}

/**
 * Check pre-requisites before install
 * OPTIONAL
 */
function plugin_extendedforms_check_prerequisites(): bool
{
    return true;
}

/**
 * Check configuration process
 * OPTIONAL
 *
 * @param bool $verbose Whether to display message on failure. Defaults to false.
 */
function plugin_extendedforms_check_config(bool $verbose = false): bool
{
    // Your configuration check
    return true;

    // Example:
    // if ($verbose) {
    //    echo __('Installed / not configured', 'extendedforms');
    // }
    // return false;
}
