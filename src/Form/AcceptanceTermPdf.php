<?php

namespace GlpiPlugin\Extendedforms\Form;

use CommonITILObject;
use Document;
use Document_Item;
use Entity;
use Glpi\Error\ErrorHandler;
use Glpi\Form\Answer;
use Glpi\Form\AnswersSet;
use Glpi\Form\Destination\AnswersSet_FormDestinationItem;
use Glpi\Form\Form;
use Glpi\Form\Question;
use Glpi\RichText\RichText;
use GlpiPlugin\Extendedforms\QuestionLink;
use GlpiPlugin\Extendedforms\TermTemplate;
use Dropdown;
use Html;
use NotificationTarget;
use NotificationTemplate;
use Session;
use RuntimeException;
use Throwable;
use User;

/**
 * PDF do "Termo de aceite", anexado ao chamado criado pelo formulário.
 *
 * O formulário do GLPI não tem um hook próprio para "respostas enviadas".
 * Por isso o plugin usa o hook genérico ITEM_ADD (registrado no setup.php)
 * na classe que liga um conjunto de respostas a cada item criado por ele.
 *
 * O conteúdo, o papel timbrado e as margens vêm do modelo de termo escolhido
 * na pergunta (TermTemplate). Sem modelo, usa o conteúdo padrão
 * (getDefaultTemplate). Valem as tags dos modelos de notificação do GLPI
 * para o item criado (##ticket.id##, ##ticket.title##, ##FOREACH...##,
 * ##IF...##), as do termo, como ##usuario## (ver getVariableNames), e as da
 * versão anterior, {usuario}. O papel timbrado é desenhado atrás de cada página
 * (AcceptanceTermPdfDocument).
 */
final class AcceptanceTermPdf
{
    /** Tamanho máximo do conteúdo recebido na pré-visualização (2 MB). */
    public const MAX_PREVIEW_CONTENT_SIZE = 2 * 1024 * 1024;

    /** Tamanho máximo de uma imagem da descrição embutida no PDF (2 MB). */
    private const MAX_EMBEDDED_IMAGE_SIZE = 2 * 1024 * 1024;

    /**
     * Hook ITEM_ADD: chamado quando o GLPI liga as respostas de um
     * formulário a um item criado (chamado, mudança ou problema).
     * Gera um PDF para cada termo aceito que tenha a opção "Download em
     * PDF" ligada e o anexa ao item como documento.
     */
    public static function attachToCreatedItem(AnswersSet_FormDestinationItem $link): void
    {
        // Só chamados, mudanças e problemas recebem anexos
        $itemtype = $link->fields['itemtype'];
        if (!is_a($itemtype, CommonITILObject::class, true)) {
            return;
        }

        $item        = new $itemtype();
        $answers_set = AnswersSet::getById($link->fields[AnswersSet::getForeignKeyField()]);
        if (!$answers_set instanceof AnswersSet || !$item->getFromDB($link->fields['items_id'])) {
            return;
        }

        foreach ($answers_set->getAnswersByType(QuestionTypeAcceptanceTerm::class) as $answer) {
            $raw      = $answer->getRawAnswer();
            $question = Question::getById($answer->getQuestionId());
            $config   = $question instanceof Question ? $question->getExtraDataConfig() : null;
            $template = $config instanceof QuestionTypeAcceptanceTermConfig ? self::getTemplate($config->getPdfTemplateId()) : null;

            // Só termos aceitos, com a opção "Download em PDF" ligada
            if (
                !is_array($raw)
                || !($raw['accepted'] ?? false)
                || !$config instanceof QuestionTypeAcceptanceTermConfig
                || !$config->isPdfEnabled()
            ) {
                continue;
            }

            // Este hook roda dentro da transação que grava as respostas: uma
            // exceção aqui desfaria o envio inteiro e o chamado não seria
            // criado. Se o PDF falhar, o erro vai para o log do GLPI e o
            // formulário é enviado mesmo assim, só sem o anexo.
            try {
                // O GLPI cria documentos a partir de arquivos da pasta temporária
                // (GLPI_TMP_DIR): ele move o arquivo para a pasta de documentos.
                $filename = sprintf('termo-%d-%d.pdf', $answers_set->getID(), $answer->getQuestionId());
                $tmp_path = GLPI_TMP_DIR . '/' . $filename;
                $variables = self::getVariables($raw, $answers_set, $item);
                $content = self::render(
                    self::withCpf(self::getTemplateContent($template), $variables['cpf'] !== ''),
                    $template?->getMargins() ?? self::getDefaultMargins(),
                    $template?->getBackgroundDocument(),
                    self::getImageOwners($template, $answer->getQuestionId()),
                    $variables,
                    fn(string $label) => self::findAnswer($answers_set, $label),
                    self::getNotificationData($item)
                );
                if (file_put_contents($tmp_path, $content) === false) {
                    throw new RuntimeException('Unable to write ' . $tmp_path);
                }

                (new Document())->add([
                    'name'        => (string) ($raw['title'] ?? ''),
                    'entities_id' => $item->fields['entities_id'],
                    // itemtype + items_id: o documento já nasce anexado ao item
                    'itemtype'    => $itemtype,
                    'items_id'    => $item->getID(),
                    '_filename'   => [$filename],
                    '_no_message' => true,
                ]);

                // O GLPI copia o arquivo e deixa o original na pasta temporária
                if (is_file($tmp_path)) {
                    unlink($tmp_path);
                }
            } catch (Throwable $e) {
                // Grava a exceção completa no log de erros do GLPI (files/_log/php-errors.log)
                ErrorHandler::logCaughtException($e);
                if (isset($tmp_path) && is_file($tmp_path)) {
                    unlink($tmp_path);
                }
            }
        }
    }

    /**
     * Tags do modelo, com a explicação de cada uma (aba "Tags" do modelo).
     * ##resposta.Nome da pergunta## fica de fora daqui: é tratada à parte em
     * render().
     *
     * @return array<string, string>
     */
    public static function getVariableNames(): array
    {
        return [
            'titulo'         => __('Title of the term (question name)', 'extendedforms'),
            'texto'          => __('Text of the term (question description)', 'extendedforms'),
            'frase_aceite'   => __('Acceptance sentence', 'extendedforms'),
            'usuario'        => __('Name of who accepted', 'extendedforms'),
            'login'          => __('Login of who accepted', 'extendedforms'),
            'cpf'            => __('CPF typed by who accepted (option "Ask for CPF" of the question)', 'extendedforms'),
            'email'          => __('Email of who accepted', 'extendedforms'),
            'data'           => __('Date and time of the acceptance', 'extendedforms'),
            'formulario'     => __('Form name', 'extendedforms'),
            'chamado'        => __('Number of the ticket created', 'extendedforms'),
            'chamado_titulo' => __('Title of the ticket created', 'extendedforms'),
            'entidade'       => __('Entity of the ticket created', 'extendedforms'),
        ];
    }

    /**
     * Conteúdo usado quando a pergunta não escolheu um modelo (e o conteúdo
     * inicial de um modelo novo).
     */
    public static function getDefaultTemplate(): string
    {
        return sprintf(
            "<h1>##titulo##</h1>\n##texto##\n<p><b>[x] ##frase_aceite##</b></p>\n<p>%s: ##usuario## (##login##)<br>%s: ##data##</p>\n",
            htmlescape(__('Accepted by', 'extendedforms')),
            htmlescape(__('Date'))
        );
    }

    /**
     * Com CPF digitado e um conteúdo sem a tag ##cpf## (ou {cpf}), acrescenta
     * uma linha "CPF: ..." no fim, para o CPF sempre sair no PDF. Quem quiser
     * escolher a posição põe a tag no modelo.
     */
    public static function withCpf(string $content, bool $has_cpf): string
    {
        if (!$has_cpf || str_contains($content, '##cpf##') || str_contains($content, '{cpf}')) {
            return $content;
        }

        return $content . sprintf('<p>%s: ##cpf##</p>', htmlescape(__('CPF', 'extendedforms')));
    }

    /** @return array{top: int, sides: int, bottom: int} */
    public static function getDefaultMargins(): array
    {
        $margin = QuestionTypeAcceptanceTermConfig::DEFAULT_MARGIN;
        return ['top' => $margin, 'sides' => $margin, 'bottom' => $margin];
    }

    /** Modelo de termo pelo ID, ou null (0, apagado ou inexistente: usa o padrão). */
    public static function getTemplate(int $termtemplates_id): ?TermTemplate
    {
        if ($termtemplates_id <= 0) {
            return null;
        }
        $template = TermTemplate::getById($termtemplates_id);
        return $template instanceof TermTemplate ? $template : null;
    }

    /** Conteúdo do modelo (limpo como todo texto rico do GLPI), ou o padrão. */
    public static function getTemplateContent(?TermTemplate $template): string
    {
        $content = $template !== null ? (string) $template->fields['content'] : '';
        return trim(strip_tags($content)) !== '' || str_contains($content, '<img')
            ? RichText::getSafeHtml($content)
            : self::getDefaultTemplate();
    }

    /**
     * Gera o PDF e devolve o conteúdo do arquivo.
     *
     * @param array{top: int, sides: int, bottom: int} $margins em mm
     * @param array<class-string, int[]> $image_owners itens cujas imagens podem ser embutidas
     * @param array<string, string> $variables valores já em HTML seguro (ver getVariables)
     * @param callable(string): ?string $find_answer resposta (HTML) de uma pergunta pelo nome
     * @param array<string, mixed> $notification_data tags do GLPI para o item criado (getNotificationData)
     */
    public static function render(
        string $content,
        array $margins,
        ?Document $background,
        array $image_owners,
        array $variables,
        callable $find_answer,
        array $notification_data = []
    ): string {
        // Primeiro as tags do GLPI, com o mesmo processamento dos modelos de
        // notificação (##FOREACH##, ##IF##). As do termo não são conhecidas
        // por ele e ficam para o passo seguinte.
        if ($notification_data !== []) {
            $content = NotificationTemplate::process($content, self::toHtmlData($notification_data), html_context: true);
        }

        // ##nome##, ##resposta.Nome da pergunta## e, da versão anterior,
        // {nome} e {resposta:Nome da pergunta}. Tag desconhecida fica como
        // está, para a pessoa ver no PDF que digitou errado.
        $html = preg_replace_callback(
            '/##resposta\.([^#<>]+?)##|##([a-z_]+)##|\{resposta:([^{}<>]+)\}|\{([a-z_]+)\}/u',
            function (array $match) use ($variables, $find_answer): string {
                $answer_label = ($match[1] ?? '') !== '' ? $match[1] : ($match[3] ?? '');
                if ($answer_label !== '') {
                    return $find_answer(html_entity_decode(trim($answer_label), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '';
                }
                $name = ($match[2] ?? '') !== '' ? $match[2] : ($match[4] ?? '');
                return $variables[$name] ?? $match[0];
            },
            $content
        ) ?? $content;
        $html = self::removeExternalImages(self::embedDocumentImages($html, $image_owners));

        // TCPDF é a biblioteca de PDF que já vem com o GLPI; a subclasse acrescenta o fundo
        $pdf = new AcceptanceTermPdfDocument('P', 'mm', 'A4', true, 'UTF-8');
        $pdf->setPrintFooter(false);
        $pdf->SetMargins($margins['sides'], $margins['top'], $margins['sides']);
        $pdf->SetAutoPageBreak(true, $margins['bottom']);
        $pdf->SetTitle(html_entity_decode(strip_tags($variables['titulo'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        $background_path = self::getDocumentPath($background);
        if ($background_path !== null) {
            try {
                $pdf->setBackground($background_path);
            } catch (Throwable $e) {
                // Fundo ilegível (ex.: PDF protegido): o termo sai sem fundo,
                // em vez de o chamado ficar sem PDF
                ErrorHandler::logCaughtException($e);
            }
        }
        // O cabeçalho do TCPDF é onde o fundo é desenhado; sem fundo, fica vazio
        $pdf->setPrintHeader($pdf->hasBackground());
        $pdf->setHeaderMargin(0);

        $pdf->AddPage();
        $pdf->SetFont('helvetica', '', 11);
        $pdf->writeHTML($html);

        // 'S' devolve o PDF como texto; a gravação fica com quem chama. Com
        // 'F', um erro de gravação faria o TCPDF encerrar o script com die()
        // (configuração padrão dele), e um try/catch não pegaria.
        return $pdf->Output('termo.pdf', 'S');
    }

    /**
     * PDF de exemplo para os botões "Pré-visualizar" (no modelo e na
     * pergunta), com dados de exemplo no lugar das respostas.
     * $content e $margins substituem os do modelo (o que está na tela do
     * modelo, ainda sem salvar). O papel timbrado e as imagens vêm do que
     * já está salvo no modelo e na pergunta. Quem chama confere o direito de
     * ver o modelo; a pergunta só entra se a pessoa puder editar o formulário.
     *
     * @param array{top: int, sides: int, bottom: int}|null $margins
     */
    public static function renderPreview(
        ?TermTemplate $template,
        ?string $content,
        ?array $margins,
        string $title,
        string $text,
        string $accept_label,
        int $questions_id = 0,
        bool $cpf_enabled = false
    ): string {
        $user = User::getById(Session::getLoginUserID());

        $question = $questions_id > 0 ? Question::getById($questions_id) : false;
        if (!$question instanceof Question || !$question->getForm()->can($question->getForm()->getID(), UPDATE)) {
            $questions_id = 0;
        }

        $variables = [
            'titulo'         => htmlescape($title !== '' ? $title : __('Example term', 'extendedforms')),
            'texto'          => RichText::getSafeHtml($text),
            'frase_aceite'   => htmlescape($accept_label !== '' ? $accept_label : QuestionTypeAcceptanceTermConfig::getDefaultAcceptLabel()),
            'usuario'        => htmlescape($user instanceof User ? $user->getFriendlyName() : '-'),
            'login'          => htmlescape($user instanceof User ? (string) $user->fields['name'] : '-'),
            'cpf'            => '123.456.789-09',
            'email'          => htmlescape($user instanceof User ? (string) $user->getDefaultEmail() : ''),
            'data'           => htmlescape((string) Html::convDateTime($_SESSION['glpi_currenttime'])),
            'formulario'     => htmlescape(__('Example form', 'extendedforms')),
            'chamado'        => '123',
            'chamado_titulo' => htmlescape(__('Example ticket', 'extendedforms')),
            'entidade'       => htmlescape((string) Dropdown::getDropdownName(Entity::getTable(), Session::getActiveEntity())),
        ];

        return self::render(
            self::withCpf($content !== null ? RichText::getSafeHtml($content) : self::getTemplateContent($template), $cpf_enabled),
            $margins ?? $template?->getMargins() ?? self::getDefaultMargins(),
            $template?->getBackgroundDocument(),
            self::getImageOwners($template, $questions_id),
            $variables,
            fn(string $label) => htmlescape(sprintf(__('[answer to "%s"]', 'extendedforms'), $label))
        );
    }

    /**
     * Tags dos modelos de notificação do GLPI para o item criado (chamado,
     * mudança ou problema), como numa notificação "novo item". Se não der
     * para montar, o PDF sai sem elas (as tags ficam como estão) e o erro
     * vai para o log.
     *
     * @return array<string, mixed>
     */
    private static function getNotificationData(CommonITILObject $item): array
    {
        try {
            $target = NotificationTarget::getInstance($item, 'new', ['item' => $item]);
            if (!$target instanceof NotificationTarget) {
                return [];
            }
            $data = $target->getForTemplate('new', ['item' => $item]);
            return is_array($data) ? $data : [];
        } catch (Throwable $e) {
            ErrorHandler::logCaughtException($e);
            return [];
        }
    }

    /**
     * Valores das tags do GLPI prontos para HTML, como o GLPI faz nas
     * notificações (NotificationTemplate::getDataForHtml, que é privado):
     * texto rico limpo por getSafeHtml, texto simples escapado.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private static function toHtmlData(array $data): array
    {
        foreach ($data as $tag => $value) {
            if (is_array($value)) {
                $data[$tag] = self::toHtmlData($value);
            } elseif (is_string($value)) {
                $data[$tag] = RichText::isRichTextHtmlContent($value)
                    ? RichText::getSafeHtml($value)
                    : nl2br(htmlescape($value));
            }
        }
        return $data;
    }

    /**
     * Itens cujas imagens podem ser embutidas no PDF: o modelo de termo (as
     * coladas no conteúdo) e a pergunta (as coladas na descrição), mais o
     * modelo do repositório, se a pergunta for cópia de um: a descrição da
     * cópia aponta para as imagens enviadas no modelo.
     *
     * @return array<class-string, int[]>
     */
    private static function getImageOwners(?TermTemplate $template, int $questions_id): array
    {
        $owners = [];
        if ($template !== null) {
            $owners[TermTemplate::class] = [$template->getID()];
        }
        if ($questions_id > 0) {
            $owners[Question::class] = [$questions_id];
            $link = new QuestionLink();
            if ($link->getFromDBByCrit(['forms_questions_id' => $questions_id])) {
                $owners[Question::class][] = (int) $link->fields['forms_questions_id_model'];
            }
        }
        return $owners;
    }

    /**
     * Tira do HTML as imagens que não estão embutidas (data:image png, jpeg
     * ou gif). O TCPDF buscaria uma imagem com URL a partir do servidor, e o
     * HTML pode vir de quem preenche o formulário (##resposta...## de uma
     * resposta longa).
     */
    private static function removeExternalImages(string $html): string
    {
        $result = preg_replace_callback(
            '/<img\b[^>]*>/i',
            function (array $match): string {
                $has_src = preg_match('/\bsrc\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $match[0], $src) === 1;
                $value   = $has_src ? html_entity_decode(trim($src[1] . ($src[2] ?? '') . ($src[3] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
                return preg_match('#^data:image/(png|jpe?g|gif);base64,#i', $value) === 1 ? $match[0] : '';
            },
            $html
        );
        if ($result === null) {
            // Sem o filtro não dá para gerar com segurança: quem chama registra no log
            throw new RuntimeException('Unable to filter the images of the term: ' . preg_last_error_msg());
        }
        return $result;
    }

    /**
     * Imagens coladas no editor rico são documentos do GLPI, com endereço do
     * tipo /front/document.send.php?docid=N, que o TCPDF não consegue buscar
     * (o pedido iria sem sessão). Aqui elas viram data:image, lidas direto do
     * disco. Só documentos de imagem ligados a um dos itens indicados (o GLPI
     * liga as imagens coladas ao item onde foram coladas), para o conteúdo ou
     * uma resposta não conseguirem embutir um documento qualquer.
     *
     * @param array<class-string, int[]> $owners
     */
    private static function embedDocumentImages(string $html, array $owners): string
    {
        if ($owners === []) {
            return $html;
        }
        $result = preg_replace_callback(
            '/(<img\b[^>]*?\bsrc\s*=\s*)(["\'])([^"\']*?docid=(\d+)[^"\']*)\2/i',
            function (array $match) use ($owners): string {
                $data = self::getImageData((int) $match[4], $owners);
                return $data !== null ? $match[1] . $match[2] . $data . $match[2] : $match[0];
            },
            $html
        );
        return $result ?? $html;
    }

    /**
     * Imagem de um documento ligado a um dos itens, como data:image, ou null.
     *
     * @param array<class-string, int[]> $owners
     */
    private static function getImageData(int $documents_id, array $owners): ?string
    {
        $links = [];
        foreach ($owners as $itemtype => $ids) {
            $links[] = ['itemtype' => $itemtype, 'items_id' => $ids];
        }

        $document = Document::getById($documents_id);
        if (
            !$document instanceof Document
            || !in_array($document->fields['mime'], ['image/png', 'image/jpeg', 'image/gif'], true)
            || countElementsInTable(Document_Item::getTable(), ['documents_id' => $documents_id, 'OR' => $links]) === 0
        ) {
            return null;
        }

        $path = self::getDocumentPath($document);
        if ($path === null || filesize($path) > self::MAX_EMBEDDED_IMAGE_SIZE) {
            return null;
        }
        $content = file_get_contents($path);
        return $content !== false ? 'data:' . $document->fields['mime'] . ';base64,' . base64_encode($content) : null;
    }

    /** Caminho do arquivo de um documento no disco, ou null. */
    private static function getDocumentPath(?Document $document): ?string
    {
        if ($document === null || $document->fields['filepath'] === '') {
            return null;
        }
        $path = GLPI_DOC_DIR . '/' . $document->fields['filepath'];
        return is_file($path) ? $path : null;
    }

    /**
     * Valores das variáveis para um termo aceito. Usa a cópia do termo
     * gravada na resposta (prepareEndUserAnswer), não a pergunta atual.
     * Tudo é escapado, menos o texto do termo, que vem do editor de texto
     * rico e é limpo por getSafeHtml.
     *
     * @param array{label?: string, title?: string, text?: string, cpf?: string} $raw
     * @return array<string, string>
     */
    private static function getVariables(array $raw, AnswersSet $answers_set, CommonITILObject $item): array
    {
        $user   = User::getById($answers_set->fields['users_id']);
        $form   = $answers_set->getItem();
        $entity = Entity::getById($item->fields['entities_id']);

        return [
            'titulo'         => htmlescape((string) ($raw['title'] ?? '')),
            'texto'          => RichText::getSafeHtml((string) ($raw['text'] ?? '')),
            'frase_aceite'   => htmlescape((string) ($raw['label'] ?? '')),
            // Formulário respondido sem login (Acesso direto): users_id = 0
            'usuario'        => htmlescape($user instanceof User ? $user->getFriendlyName() : ((int) $answers_set->fields['users_id'] === 0 ? __('Anonymous', 'extendedforms') : '-')),
            'login'          => htmlescape($user instanceof User ? (string) $user->fields['name'] : '-'),
            // Só com a opção "Pedir CPF" da pergunta; vazio nos outros casos
            'cpf'            => htmlescape((string) ($raw['cpf'] ?? '')),
            'email'          => htmlescape($user instanceof User ? (string) $user->getDefaultEmail() : ''),
            'data'           => htmlescape((string) Html::convDateTime($answers_set->fields['date_creation'])),
            'formulario'     => htmlescape($form instanceof Form ? (string) $form->fields['name'] : ''),
            'chamado'        => (string) $item->getID(),
            'chamado_titulo' => htmlescape((string) $item->fields['name']),
            'entidade'       => htmlescape($entity instanceof Entity ? (string) $entity->fields['completename'] : ''),
        ];
    }

    /**
     * Resposta de outra pergunta do mesmo formulário, pelo nome da pergunta
     * (sem diferenciar maiúsculas). getFormattedAnswer já devolve HTML seguro.
     */
    private static function findAnswer(AnswersSet $answers_set, string $label): ?string
    {
        foreach ($answers_set->getAnswers() as $answer) {
            if ($answer instanceof Answer && mb_strtolower(trim($answer->getQuestionLabel())) === mb_strtolower($label)) {
                return RichText::getSafeHtml((string) $answer->getFormattedAnswer());
            }
        }
        return null;
    }
}
