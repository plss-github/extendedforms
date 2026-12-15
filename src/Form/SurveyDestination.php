<?php

namespace GlpiPlugin\Extendedforms\Form;

use Dropdown;
use Entity;
use Exception;
use Glpi\Application\View\TemplateRenderer;
use Glpi\Form\AccessControl\ControlType\AllowList;
use Glpi\Form\AccessControl\ControlType\AllowListConfig;
use Glpi\Form\AccessControl\ControlType\AllowListDropdown;
use Glpi\Form\AccessControl\ControlType\DirectAccess;
use Glpi\Form\AccessControl\ControlType\DirectAccessConfig;
use Glpi\Form\AccessControl\FormAccessControlManager;
use Glpi\Form\AnswersSet;
use Glpi\Form\Destination\FormDestination;
use Glpi\Form\Destination\FormDestinationInterface;
use Glpi\Form\Export\Context\DatabaseMapper;
use Glpi\Form\Export\Serializer\DynamicExportDataField;
use Glpi\Form\Form;
use Glpi\Form\Question;
use GlpiPlugin\Extendedforms\SurveyResponse;
use Group;
use Override;
use Profile;
use User;

/**
 * Destino "Registro de pesquisa": o formulário só registra as respostas,
 * sem criar chamado. Cada envio vira um SurveyResponse, com o cliente do
 * link (pergunta "Cliente do link"), e entra nas estatísticas do formulário.
 *
 * Pode ser combinado com outros destinos, por exemplo um chamado criado só
 * quando a nota da pergunta "Escala" for baixa.
 *
 * Configuração (campo config do FormDestination, em JSON):
 * ['stats_viewers' => AllowListConfig serializado] = quem pode ver as
 * estatísticas além de quem edita o formulário.
 */
final class SurveyDestination implements FormDestinationInterface
{
    public const CONFIG_STATS_VIEWERS = 'stats_viewers';

    /** Campo escondido que marca o envio da configuração (ver normalizeInput). */
    private const CONFIG_POSTED = '_extendedforms_survey';

    #[Override]
    public function createDestinationItems(Form $form, AnswersSet $answers_set, array $config): array
    {
        // Dois destinos de pesquisa no mesmo formulário (ex.: "Duplicar"): o
        // envio continua sendo uma resposta só. O segundo não cria outra nem
        // devolve a mesma de novo (o aviso pós-envio a mostraria duas vezes).
        $response = new SurveyResponse();
        if ($response->getFromDBByCrit(['forms_answerssets_id' => $answers_set->getID()])) {
            return [];
        }

        [$client_itemtype, $client_items_id] = self::getClient($answers_set);

        $id = $response->add([
            'forms_answerssets_id' => $answers_set->getID(),
            'forms_forms_id'       => $form->getID(),
            'users_id'             => (int) $answers_set->fields['users_id'],
            'client_itemtype'      => $client_itemtype,
            'client_items_id'      => $client_items_id,
        ]);
        if (!$id) {
            throw new Exception('Failed to save the survey response');
        }

        return [$response];
    }

    #[Override]
    public function postCreateDestinationItems(
        Form $form,
        AnswersSet $answers_set,
        FormDestination $destination,
        array $created_items,
    ): void {
        // Nada a fazer depois de criar
    }

    #[Override]
    public function renderConfigForm(Form $form, FormDestination $destination, array $config): string
    {
        global $CFG_GLPI;

        $client_question = QuestionTypeSurveyClient::getFirstQuestion($form);
        $client_itemtype = $client_question !== null
            ? QuestionTypeSurveyClient::getClientItemtype($client_question)
            : Entity::class;

        $viewers = self::getStatsViewers($config);

        return TemplateRenderer::getInstance()->render('@extendedforms/survey/destination_config.html.twig', [
            'posted_name'       => self::CONFIG_POSTED,
            'viewers_name'      => 'config[' . self::CONFIG_STATS_VIEWERS . ']',
            'viewers'           => [
                'users_id'    => $viewers->getUserIds(),
                'groups_id'   => $viewers->getGroupIds(),
                'profiles_id' => $viewers->getProfileIds(),
            ],
            'form'              => $form,
            'client_question'   => $client_question,
            'client_dropdown'   => $client_question !== null ? self::renderClientDropdown($client_itemtype, $form) : '',
            'has_direct_access' => self::getDirectAccessToken($form) !== null,
            'link_url'          => $CFG_GLPI['root_doc'] . '/plugins/extendedforms/ajax/survey_link.php',
        ]);
    }

    /**
     * Lista de clientes do gerador de links. O nome começa com "_" para não
     * entrar no config salvo do destino.
     *
     * Só clientes da entidade do formulário (e filhas, se recursivo): ver SurveyClientScope.
     *
     * @param class-string<\CommonDBTM> $itemtype
     */
    private static function renderClientDropdown(string $itemtype, Form $form): string
    {
        $entities  = SurveyClientScope::getGeneratorEntities($form);
        $item      = new $itemtype();
        $condition = $item->maybeActive() ? [$itemtype::getTableField('is_active') => 1] : [];

        return (string) Dropdown::show($itemtype, [
            'name'        => '_extendedforms_survey_client',
            'display'     => false,
            'width'       => '100%',
            'right'       => 'all',
            'entity'      => $entities !== [] ? $entities : [-1],
            'condition'   => $condition,
            'comments'    => false,
            'addicon'     => false,
            'aria_label'  => $itemtype::getTypeName(1),
            'displaywith' => Dropdown::getDisplayWith($itemtype),
        ]);
    }

    #[Override]
    public function useDefaultConfigLayout(): bool
    {
        return true;
    }

    /** Depois de Chamado (10), Problema (20) e Mudança (30). */
    #[Override]
    public function getWeight(): int
    {
        return 100;
    }

    #[Override]
    public function getLabel(): string
    {
        return __('Survey record', 'extendedforms');
    }

    #[Override]
    public function getIcon(): string
    {
        return 'ti ti-chart-bar';
    }

    /**
     * Na exportação, os IDs de usuários, grupos e perfis viram nomes, como
     * na aba "Controles de acesso".
     */
    #[Override]
    public function exportDynamicConfig(array $config): DynamicExportDataField
    {
        $viewers = (new AllowList())->exportDynamicConfig(self::getStatsViewers($config));

        return new DynamicExportDataField(
            [self::CONFIG_STATS_VIEWERS => $viewers->getData()],
            $viewers->getRequirements()
        );
    }

    #[Override]
    public static function prepareDynamicConfigDataForImport(array $config, DatabaseMapper $mapper): array
    {
        $viewers = $config[self::CONFIG_STATS_VIEWERS] ?? [];

        return [
            self::CONFIG_STATS_VIEWERS => is_array($viewers)
                ? AllowList::prepareDynamicConfigDataForImport($viewers, $mapper)
                : [],
        ];
    }

    /** Quem pode ver as estatísticas, pela configuração do destino. */
    public static function getStatsViewers(array $config): AllowListConfig
    {
        $viewers = $config[self::CONFIG_STATS_VIEWERS] ?? [];

        return AllowListConfig::jsonDeserialize(is_array($viewers) ? $viewers : []);
    }

    /**
     * Hooks PRE_ITEM_ADD e PRE_ITEM_UPDATE do FormDestination. O GLPI grava
     * o config de destinos de plugin do jeito que chega do navegador; aqui a
     * lista "Quem pode ver as estatísticas" (valores "users_id-5",
     * "groups_id-2"...) vira um AllowListConfig, como na aba "Controles de acesso".
     */
    public static function normalizeInput(FormDestination $destination): void
    {
        $itemtype = $destination->input['itemtype'] ?? $destination->fields['itemtype'] ?? null;
        $config   = $destination->input['config'] ?? null;
        if ($itemtype !== self::class || !is_array($config) || !isset($config[self::CONFIG_POSTED])) {
            return;
        }

        // Sem ninguém escolhido, o navegador manda um texto vazio
        $values = $config[self::CONFIG_STATS_VIEWERS] ?? [];
        $values = is_array($values) ? array_filter($values, 'is_string') : [];

        $destination->input['config'] = [
            self::CONFIG_STATS_VIEWERS => AllowListConfig::jsonDeserialize([
                AllowListConfig::KEY_USER_IDS    => AllowListDropdown::getPostedIds($values, User::class),
                AllowListConfig::KEY_GROUP_IDS   => AllowListDropdown::getPostedIds($values, Group::class),
                AllowListConfig::KEY_PROFILE_IDS => AllowListDropdown::getPostedIds($values, Profile::class),
            ])->jsonSerialize(),
        ];
    }

    /**
     * Token do "Acesso direto" do formulário, ou null se ele não estiver ativo.
     */
    public static function getDirectAccessToken(Form $form): ?string
    {
        foreach (FormAccessControlManager::getInstance()->getActiveAccessControlsForForm($form) as $control) {
            $config = $control->getConfig();
            if ($control->getStrategy() instanceof DirectAccess && $config instanceof DirectAccessConfig) {
                return $config->getToken();
            }
        }

        return null;
    }

    /** Formulários com este destino (para a aba "Estatísticas"). */
    public static function isUsedByForm(Form $form): bool
    {
        return self::getDestinations($form) !== [];
    }

    /**
     * @return FormDestination[]
     */
    public static function getDestinations(Form $form): array
    {
        return array_filter(
            $form->getDestinations(),
            static fn(FormDestination $destination): bool => $destination->fields['itemtype'] === self::class
        );
    }

    /**
     * Cliente do envio, pela primeira pergunta "Cliente do link" respondida.
     *
     * @return array{0: string, 1: int} [classe, ID]; ['', 0] sem cliente (a classe vazia
     *         indica a falta: a entidade raiz tem ID 0)
     */
    public static function getClient(AnswersSet $answers_set): array
    {
        foreach ($answers_set->getAnswersByType(QuestionTypeSurveyClient::class) as $answer) {
            // A entidade raiz tem ID 0
            $raw = $answer->getRawAnswer();
            if (!is_numeric($raw) || (int) $raw < 0) {
                continue;
            }
            $items_id = (int) $raw;

            $question = Question::getById($answer->getQuestionId());
            $itemtype = $question instanceof Question
                ? QuestionTypeSurveyClient::getClientItemtype($question)
                : Entity::class;

            return [$itemtype, $items_id];
        }

        return ['', 0];
    }
}
