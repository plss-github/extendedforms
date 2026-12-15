<?php

namespace GlpiPlugin\Extendedforms\Form;

use CommonDBTM;
use CommonTreeDropdown;
use Entity;
use Glpi\Application\View\TemplateRenderer;
use Glpi\DBAL\JsonFieldInterface;
use Glpi\Form\Condition\ConditionValueTransformerInterface;
use Glpi\Form\Condition\VisibilityStrategy;
use Glpi\Form\Form;
use Glpi\Form\Question;
use Glpi\Form\QuestionType\AbstractQuestionType;
use Glpi\Form\QuestionType\CustomMandatoryMessageInterface;
use Glpi\Form\QuestionType\QuestionTypeCategoryInterface;
use Glpi\Form\QuestionType\QuestionTypeItem;
use Glpi\Form\QuestionType\QuestionTypeValidationInterface;
use Glpi\Form\ValidationResult;
use GLPIKey;
use Override;

/**
 * Pergunta "Cliente do link" (categoria "Pesquisa"): identifica o cliente
 * de um formulário de pesquisa pelo link que ele recebeu.
 *
 * Quem responde não vê nada: o link gerado no destino "Registro de pesquisa"
 * traz o parâmetro efc=<ID do cliente>.<assinatura>, e a pergunta só o repassa
 * num campo escondido. A assinatura (HMAC com a chave do GLPI sobre o tipo e
 * o ID do cliente e o ID do formulário) impede trocar o ID na URL. Todas as
 * perguntas deste tipo do formulário aceitam o mesmo link; um formulário
 * duplicado ou importado tem outro ID, então precisa de links próprios.
 *
 * A pergunta é sempre obrigatória e sempre visível (forceInput, hooks
 * PRE_ITEM_ADD/UPDATE de Question): sem isso, o GLPI pularia a validação
 * quando o campo some do envio ou chega como "0". Link sem cliente ou com
 * assinatura errada não é aceito no envio.
 *
 * Resposta gravada: o ID do cliente (inteiro). O tipo do cliente fica no
 * extra_data da pergunta (QuestionTypeSurveyClientConfig).
 */
final class QuestionTypeSurveyClient extends AbstractQuestionType implements
    QuestionTypeValidationInterface,
    CustomMandatoryMessageInterface,
    ConditionValueTransformerInterface
{
    /** Parâmetro da URL com o cliente e a assinatura. */
    public const URL_PARAMETER = 'efc';

    /** Tamanho da assinatura no link, em caracteres hexadecimais. */
    private const SIGNATURE_LENGTH = 16;

    /** Valor enviado quando o link não tem cliente válido (ver renderEndUserTemplate). */
    private const INVALID_LINK = 'invalid';

    /** @var array<string, array<string, array<string, string>>> Tipos de cliente por idioma (getItemtypeChoices) */
    private static array $itemtype_choices = [];

    private static ?string $key = null;

    #[Override]
    public function getCategory(): QuestionTypeCategoryInterface
    {
        return QuestionTypeCategory::SURVEY;
    }

    #[Override]
    public function getName(): string
    {
        return __('Client from the link', 'extendedforms');
    }

    #[Override]
    public function getIcon(): string
    {
        return 'ti ti-link';
    }

    #[Override]
    public function getWeight(): int
    {
        return 20;
    }

    #[Override]
    public function getExtraDataConfigClass(): ?string
    {
        return QuestionTypeSurveyClientConfig::class;
    }

    /** Quem responde sem login também passa pelo link. */
    #[Override]
    public function isAllowedForUnauthenticatedAccess(): bool
    {
        return true;
    }

    #[Override]
    public function validateExtraDataInput(array $input): bool
    {
        if (array_diff(array_keys($input), [QuestionTypeSurveyClientConfig::ITEMTYPE]) !== []) {
            return false;
        }

        $itemtype = $input[QuestionTypeSurveyClientConfig::ITEMTYPE] ?? Entity::class;
        return in_array($itemtype, self::getAllowedItemtypes(), true);
    }

    #[Override]
    public function prepareExtraData(array $input): array
    {
        return QuestionTypeSurveyClientConfig::jsonDeserialize($input)->jsonSerialize();
    }

    /**
     * No editor: o tipo do cliente, com os mesmos tipos da pergunta nativa "Item".
     */
    #[Override]
    public function renderAdministrationTemplate(?Question $question): string
    {
        $template = <<<TWIG
            {% import '@extendedforms/components/help.html.twig' as help %}
            <div class="d-flex align-items-center gap-2">
                <select class="form-select w-auto" name="{{ name }}" aria-label="{{ label }}"
                    data-glpi-form-editor-specific-question-extra-data>
                    {% for group, choices in itemtypes %}
                        <optgroup label="{{ group }}">
                            {% for value, choice_label in choices %}
                                <option value="{{ value }}" {{ value == selected ? 'selected' }}>{{ choice_label }}</option>
                            {% endfor %}
                        </optgroup>
                    {% endfor %}
                </select>
                {{ help.icon(help_text) }}
            </div>
TWIG;

        return TemplateRenderer::getInstance()->renderFromStringTemplate($template, [
            'name'      => QuestionTypeSurveyClientConfig::ITEMTYPE,
            'label'     => __('Client type', 'extendedforms'),
            'itemtypes' => self::getItemtypeChoices(),
            'selected'  => $question !== null ? self::getClientItemtype($question) : Entity::class,
            'help_text' => __('Not shown to whoever answers: the client comes from the link generated in the "Survey record" destination. Without a valid link, the form is not sent.', 'extendedforms'),
        ]);
    }

    /**
     * Para quem responde: só o campo escondido com o efc da URL, e o bloco
     * da pergunta escondido por CSS (como a descrição do Termo de aceite).
     * Se o link não tiver cliente válido, o bloco aparece com o aviso, e o
     * envio é recusado em validateAnswer.
     */
    #[Override]
    public function renderEndUserTemplate(Question $question): string
    {
        $template = <<<TWIG
            {% if is_valid %}
                <style>
                    [data-glpi-form-renderer-id="{{ id }}"][data-glpi-form-renderer-question] {
                        display: none !important;
                    }
                </style>
                <input type="hidden" name="{{ name }}" value="{{ value }}">
            {% else %}
                <input type="hidden" name="{{ name }}" value="{{ invalid }}">
                <div class="alert alert-danger mb-0" role="alert">
                    <i class="ti ti-link-off me-1"></i>{{ message }}
                </div>
            {% endif %}
TWIG;

        $token = $_GET[self::URL_PARAMETER] ?? '';
        $token = is_string($token) ? $token : '';

        return TemplateRenderer::getInstance()->renderFromStringTemplate($template, [
            'id'       => $question->getID(),
            'name'     => $question->getEndUserInputName(),
            'is_valid' => self::parseToken($token, $question) !== null,
            'value'    => $token,
            'invalid'  => self::INVALID_LINK,
            'message'  => self::getInvalidLinkMessage(),
        ]);
    }

    /**
     * O campo sempre chega preenchido (ver renderEndUserTemplate), então o
     * GLPI sempre chama esta validação.
     */
    #[Override]
    public function validateAnswer(Question $question, mixed $answer): ValidationResult
    {
        $result = new ValidationResult(true);

        // Fora do formato, a checagem de obrigatória já recusou com a mesma
        // mensagem (a pergunta é sempre obrigatória: ver forceInput)
        $has_format = is_string($answer) && self::hasTokenFormat($answer);
        if (
            ($has_format && self::parseToken($answer, $question) === null)
            || (!$has_format && !$question->fields['is_mandatory'])
        ) {
            $result->addError($question, self::getInvalidLinkMessage());
        }

        return $result;
    }

    /** Grava só o ID do cliente; null se o link não for válido (nunca 0, que é a entidade raiz). */
    #[Override]
    public function prepareEndUserAnswer(Question $question, mixed $answer): mixed
    {
        return is_string($answer) ? self::parseToken($answer, $question) : null;
    }

    #[Override]
    public function getCustomMandatoryErrorMessage(): string
    {
        return self::getInvalidLinkMessage();
    }

    /**
     * Usado pelo GLPI na checagem de pergunta obrigatória: link inválido
     * vira texto vazio, e o envio é recusado mesmo quando o valor ("0")
     * faria o GLPI pular validateAnswer.
     */
    #[Override]
    public function transformConditionValueForComparisons(mixed $value, ?JsonFieldInterface $question_config): string|array
    {
        // Só o formato: a assinatura é conferida em validateAnswer, que o GLPI
        // chama para qualquer valor que passe por aqui
        return is_string($value) && self::hasTokenFormat($value) ? $value : '';
    }

    /**
     * Hooks PRE_ITEM_ADD e PRE_ITEM_UPDATE de Question: "Cliente do link"
     * sempre obrigatória e sempre visível.
     */
    public static function forceInput(Question $question): void
    {
        $type = $question->input['type'] ?? $question->fields['type'] ?? null;
        if ($type !== self::class || !is_array($question->input)) {
            return;
        }

        $question->input['is_mandatory']        = 1;
        $question->input['visibility_strategy'] = VisibilityStrategy::ALWAYS_VISIBLE->value;
        $question->input['_conditions']         = [];
    }

    /** Nome do cliente, ou "Cliente removido (#ID)". */
    #[Override]
    public function formatRawAnswer(mixed $answer, Question $question): string
    {
        // A entidade raiz tem ID 0
        if (!is_numeric($answer) || (int) $answer < 0) {
            return '';
        }

        return self::getClientName(self::getClientItemtype($question), (int) $answer);
    }

    /**
     * Tipos de cliente possíveis: os mesmos da pergunta nativa "Item".
     *
     * @return string[]
     */
    public static function getAllowedItemtypes(): array
    {
        return array_keys(array_merge(...array_values(self::getItemtypeChoices())));
    }

    /**
     * @return array<string, array<string, string>> [grupo => [classe => nome]]
     */
    public static function getItemtypeChoices(): array
    {
        // Os nomes dependem do idioma: cache por idioma, só nesta requisição
        $language = (string) ($_SESSION['glpilanguage'] ?? '');
        if (isset(self::$itemtype_choices[$language])) {
            return self::$itemtype_choices[$language];
        }

        $choices = [];
        foreach ((new QuestionTypeItem())->getAllowedItemtypes() as $group => $itemtypes) {
            foreach ($itemtypes as $itemtype) {
                if (is_string($itemtype) && is_a($itemtype, CommonDBTM::class, true)) {
                    $choices[$group][$itemtype] = $itemtype::getTypeName(1);
                }
            }
        }
        return self::$itemtype_choices[$language] = $choices;
    }

    /** @return class-string<CommonDBTM> */
    public static function getClientItemtype(Question $question): string
    {
        $config = $question->getExtraDataConfig();

        return $config instanceof QuestionTypeSurveyClientConfig ? $config->getItemtype() : Entity::class;
    }

    /** Primeira pergunta "Cliente do link" do formulário. */
    public static function getFirstQuestion(Form $form): ?Question
    {
        $questions = $form->getQuestionsByTypes([self::class]);

        return $questions !== [] ? reset($questions) : null;
    }

    /** Nome do cliente para estatísticas e exportação. */
    public static function getClientName(string $itemtype, int $items_id): string
    {
        $item = is_a($itemtype, CommonDBTM::class, true) ? $itemtype::getById($items_id) : false;
        if (!$item instanceof CommonDBTM) {
            return sprintf(__('Removed client (#%d)', 'extendedforms'), $items_id);
        }

        return (string) ($item instanceof CommonTreeDropdown ? $item->fields['completename'] : $item->getFriendlyName());
    }

    /**
     * Valor do parâmetro efc do link de um cliente: "<ID>.<assinatura>".
     * Null se a chave do GLPI não puder ser lida.
     */
    public static function buildToken(Question $question, int $items_id): ?string
    {
        $signature = self::sign($question, $items_id);

        return $signature !== null ? $items_id . '.' . $signature : null;
    }

    /**
     * ID do cliente de um efc, se a assinatura confere e o cliente existe
     * e é da entidade do formulário.
     */
    public static function parseToken(string $token, Question $question): ?int
    {
        if (!self::hasTokenFormat($token, $matches)) {
            return null;
        }

        $items_id  = (int) $matches[1];
        $signature = self::sign($question, $items_id);
        if ($signature === null || !hash_equals($signature, $matches[2])) {
            return null;
        }

        // O cliente precisa existir e ser da entidade do formulário (SurveyClientScope)
        $client = self::getClientItemtype($question)::getById($items_id);
        return $client instanceof CommonDBTM && SurveyClientScope::isClientOfForm($client, $question->getForm())
            ? $items_id
            : null;
    }

    /**
     * efc no formato "<ID>.<assinatura>".
     *
     * @param array<int, string> $matches
     */
    private static function hasTokenFormat(string $token, ?array &$matches = null): bool
    {
        return preg_match('/^(\d{1,10})\.([0-9a-f]{' . self::SIGNATURE_LENGTH . '})$/', $token, $matches) === 1;
    }

    private static function sign(Question $question, int $items_id): ?string
    {
        // A chave do GLPI é lida do disco uma vez por requisição
        self::$key ??= (string) (new GLPIKey())->get();
        if (self::$key === '') {
            return null;
        }

        // O tipo do cliente entra na assinatura: se ele mudar no editor (ou
        // pela sincronização do repositório), os links antigos deixam de valer
        // em vez de apontar para outro item com o mesmo ID. O formulário (e não
        // a pergunta) entra para várias perguntas deste tipo aceitarem o mesmo link.
        $data = sprintf(
            'extendedforms-survey-client:%s:%d:%d',
            self::getClientItemtype($question),
            $items_id,
            (int) $question->getForm()->getID()
        );
        return substr(hash_hmac('sha256', $data, self::$key), 0, self::SIGNATURE_LENGTH);
    }

    private static function getInvalidLinkMessage(): string
    {
        return __('Invalid link, ask for a new one', 'extendedforms');
    }
}
