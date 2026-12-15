<?php

namespace GlpiPlugin\Extendedforms\Form;

use GlpiPlugin\Extendedforms\TermTemplate;
use Glpi\Application\View\TemplateRenderer;
use Glpi\Form\Question;
use Glpi\Form\QuestionType\AbstractQuestionType;
use Glpi\Form\QuestionType\QuestionTypeCategoryInterface;
use Glpi\Form\QuestionType\QuestionTypeValidationInterface;
use Glpi\Form\QuestionType\RawAnswerIsHtmlInterface;
use Glpi\Form\ValidationResult;
use Glpi\RichText\RichText;
use Override;

/**
 * Pergunta do tipo "Termo de aceite": mostra um termo e uma caixa que a
 * pessoa precisa marcar para enviar o formulário.
 *
 * O título do termo é o nome da pergunta e o texto do termo é a descrição
 * dela (campos nativos). O tipo acrescenta a frase de aceite e três opções:
 * "Download em PDF", "Descrição no formulário" e "Pedir CPF". Com o PDF
 * ligado, o editor mostra a escolha do modelo de termo
 * (templates/acceptance_term/pdf_settings.html.twig). Com "Pedir CPF", quem
 * aceita digita o CPF (obrigatório e validado), que vai para a resposta, o
 * chamado e o PDF (tag ##cpf##).
 *
 * Resposta enviada pelo navegador: ['accepted' => 'yes'|'no', 'cpf' => '...'].
 * Formulários abertos antes do CPF mandavam só 'yes' ou 'no', o que também é aceito.
 */
final class QuestionTypeAcceptanceTerm extends AbstractQuestionType implements
    QuestionTypeValidationInterface,
    RawAnswerIsHtmlInterface
{
    // Valores enviados pelo formulário (ver renderEndUserTemplate)
    private const ACCEPTED     = 'yes';
    private const NOT_ACCEPTED = 'no';

    #[Override]
    public function getCategory(): QuestionTypeCategoryInterface
    {
        return QuestionTypeCategory::ACCEPTANCE_TERM;
    }

    #[Override]
    public function getName(): string
    {
        return __('Acceptance term', 'extendedforms');
    }

    #[Override]
    public function getIcon(): string
    {
        return 'ti ti-signature';
    }

    #[Override]
    public function getWeight(): int
    {
        return 10;
    }

    /** Também aparece em formulários respondidos sem login (Acesso direto). */
    #[Override]
    public function isAllowedForUnauthenticatedAccess(): bool
    {
        return true;
    }

    #[Override]
    public function getExtraDataConfigClass(): ?string
    {
        return QuestionTypeAcceptanceTermConfig::class;
    }

    /**
     * O GLPI recusa a pergunta se o extra_data tiver chaves que o tipo não
     * conhece. Os interruptores chegam do editor como "0"/"1" e, quando a
     * pergunta é copiada pelo repositório, já como true/false. O ID do modelo
     * chega como texto do editor e como número do repositório. As chaves da
     * versão anterior (modelo HTML e papel timbrado na própria pergunta)
     * continuam aceitas e são descartadas em prepareExtraData.
     */
    #[Override]
    public function validateExtraDataInput(array $input): bool
    {
        $allowed_keys = array_merge(
            [
                QuestionTypeAcceptanceTermConfig::ACCEPT_LABEL,
                QuestionTypeAcceptanceTermConfig::PDF_ENABLED,
                QuestionTypeAcceptanceTermConfig::DESCRIPTION_SHOWN,
                QuestionTypeAcceptanceTermConfig::PDF_TEMPLATE_ID,
                QuestionTypeAcceptanceTermConfig::CPF_ENABLED,
            ],
            QuestionTypeAcceptanceTermConfig::LEGACY_KEYS,
        );
        if (array_diff(array_keys($input), $allowed_keys) !== []) {
            return false;
        }

        foreach ($input as $key => $value) {
            $is_valid = match ($key) {
                QuestionTypeAcceptanceTermConfig::ACCEPT_LABEL    => is_string($value),
                QuestionTypeAcceptanceTermConfig::PDF_TEMPLATE_ID => is_numeric($value) && (int) $value >= 0,
                QuestionTypeAcceptanceTermConfig::PDF_ENABLED,
                QuestionTypeAcceptanceTermConfig::CPF_ENABLED,
                QuestionTypeAcceptanceTermConfig::DESCRIPTION_SHOWN => is_bool($value) || in_array($value, ['0', '1', 0, 1], true),
                default                                           => true, // chave antiga: descartada
            };
            if (!$is_valid) {
                return false;
            }
        }

        // Modelo escolhido precisa existir (0 = modelo padrão)
        $template_id = (int) ($input[QuestionTypeAcceptanceTermConfig::PDF_TEMPLATE_ID] ?? 0);
        return $template_id === 0 || AcceptanceTermPdf::getTemplate($template_id) !== null;
    }

    /**
     * Grava os valores com o tipo certo (o editor manda tudo como texto) e
     * descarta as chaves da versão anterior.
     */
    #[Override]
    public function prepareExtraData(array $input): array
    {
        return QuestionTypeAcceptanceTermConfig::jsonDeserialize($input)->jsonSerialize();
    }

    /**
     * O que o técnico vê no editor: a frase de aceite e, com o PDF ligado,
     * a personalização do PDF. Ficam no extra_data
     * (atributo data-glpi-form-editor-specific-question-extra-data).
     */
    #[Override]
    public function renderAdministrationTemplate(?Question $question): string
    {
        $template = <<<TWIG
            <label class="d-flex align-items-center gap-2 mb-0">
                <input class="form-check-input m-0" type="checkbox" disabled>
                <input
                    class="form-control"
                    type="text"
                    name="{{ name }}"
                    value="{{ accept_label }}"
                    placeholder="{{ placeholder }}"
                    aria-label="{{ aria_label }}"
                    data-glpi-form-editor-specific-question-extra-data
                    data-extendedforms-term-accept-label
                >
            </label>
TWIG;

        $renderer = TemplateRenderer::getInstance();
        $config   = $this->getConfig($question);

        return $renderer->renderFromStringTemplate($template, [
            'name'         => QuestionTypeAcceptanceTermConfig::ACCEPT_LABEL,
            'accept_label' => $config->getRawAcceptLabel(),
            'placeholder'  => QuestionTypeAcceptanceTermConfig::getDefaultAcceptLabel(),
            'aria_label'   => __('Acceptance text', 'extendedforms'),
        ]) . $renderer->render('@extendedforms/acceptance_term/pdf_settings.html.twig', $this->getPdfSettingsParams($config, $question));
    }

    /**
     * Dados do painel do PDF no editor (templates/acceptance_term/pdf_settings.html.twig).
     * O modelo escolhido aparece na lista mesmo que a pessoa não o veja nas
     * entidades ativas, para não ser trocado sem querer ao salvar.
     *
     * @return array<string, mixed>
     */
    private function getPdfSettingsParams(QuestionTypeAcceptanceTermConfig $config, ?Question $question): array
    {
        global $CFG_GLPI;

        $choices  = TermTemplate::getChoices();
        $selected = AcceptanceTermPdf::getTemplate($config->getPdfTemplateId());
        if ($selected !== null && !isset($choices[$selected->getID()])) {
            $choices[$selected->getID()] = (string) $selected->fields['name'];
        }

        return [
            'ajax_url'      => $CFG_GLPI['root_doc'] . '/plugins/extendedforms/ajax/acceptance_term_pdf.php',
            'templates_url' => TermTemplate::getSearchURL(),
            'pdf_enabled'   => $config->isPdfEnabled(),
            // Pergunta nova (ainda sem ID): a pré-visualização sai sem as imagens do texto
            'question_id'   => $question !== null ? $question->getID() : 0,
            'field_name'    => QuestionTypeAcceptanceTermConfig::PDF_TEMPLATE_ID,
            'selected'      => $selected?->getID() ?? 0,
            'choices'       => $choices,
            'messages'      => [
                'error' => __('The action could not be completed. Reload the page and try again.', 'extendedforms'),
            ],
        ];
    }

    /**
     * Opções no rodapé da pergunta, no editor: três interruptores, como
     * "Data" e "Hora" da pergunta de data nativa. O input escondido com "0"
     * garante que a opção desligada também seja enviada.
     */
    #[Override]
    public function renderAdministrationOptionsTemplate(?Question $question): string
    {
        $template = <<<TWIG
            <div class="d-flex gap-2">
                {% for name, option in options %}
                    <label class="form-check form-switch mb-0">
                        <input type="hidden" name="{{ name }}" value="0"
                            data-glpi-form-editor-specific-question-extra-data>
                        <input class="form-check-input" type="checkbox" name="{{ name }}"
                            value="1" {{ option.checked ? 'checked' : '' }}
                            {{ name == pdf_key ? 'data-extendedforms-term-pdf-switch' }}
                            {{ name == cpf_key ? 'data-extendedforms-term-cpf-switch' }}
                            data-glpi-form-editor-specific-question-extra-data>
                        <span class="form-check-label">{{ option.label }}</span>
                    </label>
                {% endfor %}
            </div>
TWIG;

        $config = $this->getConfig($question);

        return TemplateRenderer::getInstance()->renderFromStringTemplate($template, [
            'pdf_key' => QuestionTypeAcceptanceTermConfig::PDF_ENABLED,
            'cpf_key' => QuestionTypeAcceptanceTermConfig::CPF_ENABLED,
            'options' => [
                QuestionTypeAcceptanceTermConfig::PDF_ENABLED => [
                    'label'   => __('PDF download', 'extendedforms'),
                    'checked' => $config->isPdfEnabled(),
                ],
                QuestionTypeAcceptanceTermConfig::DESCRIPTION_SHOWN => [
                    'label'   => __('Description in the form', 'extendedforms'),
                    'checked' => $config->isDescriptionShown(),
                ],
                QuestionTypeAcceptanceTermConfig::CPF_ENABLED => [
                    'label'   => __('Ask for CPF', 'extendedforms'),
                    'checked' => $config->isCpfEnabled(),
                ],
            ],
        ]);
    }

    /**
     * O que o usuário final vê. O título e a descrição são desenhados pelo
     * GLPI antes deste trecho (templates/pages/form_renderer.html.twig).
     * Com "Descrição no formulário" desligada, a descrição é escondida por
     * CSS e o link "Ler o termo" a mostra ou esconde.
     */
    #[Override]
    public function renderEndUserTemplate(Question $question): string
    {
        $template = <<<TWIG
            {% if not description_shown and has_description %}
                <style>
                    [data-glpi-form-renderer-id="{{ id }}"] .block-description:not(.extendedforms-term-open) {
                        display: none;
                    }
                </style>
                <a href="#" class="d-inline-block mb-2" role="button"
                    onclick="this.closest('section').querySelector('.block-description').classList.toggle('extendedforms-term-open'); return false;">
                    <i class="ti ti-file-text me-1"></i>{{ read_label }}
                </a>
            {% endif %}
            {% if cpf_enabled %}
                <div class="mb-2" style="max-width: 16rem;">
                    <label class="form-label mb-1" for="extendedforms-term-cpf-{{ id }}">{{ cpf_label }}</label>
                    <input class="form-control" type="text" id="extendedforms-term-cpf-{{ id }}"
                        name="{{ name }}[cpf]" placeholder="000.000.000-00" maxlength="14"
                        inputmode="numeric" autocomplete="off">
                </div>
            {% endif %}
            <label class="form-check mb-0">
                {# "no" faz a resposta chegar ao servidor mesmo com a caixa desmarcada #}
                <input type="hidden" name="{{ name }}[accepted]" value="{{ not_accepted }}">
                <input class="form-check-input" type="checkbox" name="{{ name }}[accepted]" value="{{ accepted }}">
                <span class="form-check-label">{{ accept_label }}</span>
            </label>
TWIG;

        $config = $this->getConfig($question);

        return TemplateRenderer::getInstance()->renderFromStringTemplate($template, [
            'id'                => $question->getID(),
            'name'              => $question->getEndUserInputName(),
            'accepted'          => self::ACCEPTED,
            'not_accepted'      => self::NOT_ACCEPTED,
            'accept_label'      => $config->getAcceptLabel(),
            'description_shown' => $config->isDescriptionShown(),
            'has_description'   => trim(strip_tags((string) $question->fields['description'])) !== '',
            'read_label'        => __('Read the term', 'extendedforms'),
            'cpf_enabled'       => $config->isCpfEnabled(),
            'cpf_label'         => __('CPF', 'extendedforms'),
        ]);
    }

    /**
     * Chamado pelo GLPI ao enviar o formulário. Respostas vazias não chegam
     * aqui (o GLPI pula); por isso a caixa desmarcada manda "no", e o envio
     * é recusado até a pessoa aceitar. Com "Pedir CPF", o CPF também é
     * obrigatório e precisa ser válido.
     */
    #[Override]
    public function validateAnswer(Question $question, mixed $answer): ValidationResult
    {
        $result = new ValidationResult(true);

        if (!self::isAccepted($answer)) {
            $result->addError($question, __('You must accept the term to continue', 'extendedforms'));
        } elseif ($this->getConfig($question)->isCpfEnabled() && !QuestionTypeCpf::isValidCpf(self::getCpf($answer))) {
            $result->addError($question, __('Please enter a valid CPF', 'extendedforms'));
        }

        return $result;
    }

    /** A caixa de aceite foi marcada (resposta nova, em array, ou antiga, em texto). */
    private static function isAccepted(mixed $answer): bool
    {
        $value = is_array($answer) ? ($answer['accepted'] ?? null) : $answer;
        return $value === self::ACCEPTED;
    }

    /** CPF digitado, como veio do navegador ('' se não houver). */
    private static function getCpf(mixed $answer): string
    {
        return is_array($answer) && is_string($answer['cpf'] ?? null) ? trim($answer['cpf']) : '';
    }

    /**
     * O que fica gravado na resposta: uma cópia do termo como estava na hora
     * do aceite. Assim dá para saber o que a pessoa aceitou mesmo que o termo
     * seja editado depois.
     *
     * O CPF só entra com "Pedir CPF" ligado, já no formato 000.000.000-00.
     *
     * @return array{accepted: bool, label: string, title: string, text: string, cpf?: string}
     */
    #[Override]
    public function prepareEndUserAnswer(Question $question, mixed $answer): mixed
    {
        $config   = $this->getConfig($question);
        $prepared = [
            'accepted' => self::isAccepted($answer),
            'label'    => $config->getAcceptLabel(),
            'title'    => (string) $question->fields['name'],
            'text'     => (string) $question->fields['description'],
        ];
        if ($config->isCpfEnabled()) {
            $prepared['cpf'] = self::formatCpf(self::getCpf($answer));
        }

        return $prepared;
    }

    /** 42431462846 vira 424.314.628-46; o que não tiver 11 dígitos fica como veio. */
    public static function formatCpf(string $cpf): string
    {
        $digits = preg_replace('/\D/', '', $cpf) ?? '';
        if (strlen($digits) !== 11) {
            return $cpf;
        }

        return sprintf('%s.%s.%s-%s', substr($digits, 0, 3), substr($digits, 3, 3), substr($digits, 6, 3), substr($digits, 9, 2));
    }

    /**
     * Como a resposta aparece no chamado gerado e no resumo das respostas:
     * a frase que a pessoa aceitou, o CPF (se pedido) e, abaixo, o texto do
     * termo aceito.
     * Devolve HTML (por isso a classe implementa RawAnswerIsHtmlInterface):
     * a frase é escapada e o texto do termo, que vem do editor de texto
     * rico, é limpo por getSafeHtml.
     */
    #[Override]
    public function formatRawAnswer(mixed $answer, Question $question): string
    {
        if (!is_array($answer) || !($answer['accepted'] ?? false)) {
            return '';
        }

        $cpf = (string) ($answer['cpf'] ?? '');

        return sprintf(
            '<strong>%s</strong>%s<blockquote>%s</blockquote>',
            htmlescape((string) ($answer['label'] ?? '')),
            $cpf !== '' ? '<br>' . htmlescape(__('CPF', 'extendedforms') . ': ' . $cpf) : '',
            RichText::getSafeHtml((string) ($answer['text'] ?? ''))
        );
    }

    private function getConfig(?Question $question): QuestionTypeAcceptanceTermConfig
    {
        $config = $question?->getExtraDataConfig();

        return $config instanceof QuestionTypeAcceptanceTermConfig
            ? $config
            : new QuestionTypeAcceptanceTermConfig();
    }
}
