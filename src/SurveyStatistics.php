<?php

namespace GlpiPlugin\Extendedforms;

use CommonGLPI;
use DateTime;
use Generator;
use Glpi\Application\View\TemplateRenderer;
use Glpi\Form\AccessControl\AccessVote;
use Glpi\Form\AccessControl\ControlType\AllowList;
use Glpi\Form\AccessControl\FormAccessParameters;
use Glpi\Form\Answer;
use Glpi\Form\AnswersSet;
use Glpi\Form\Form;
use Glpi\Form\Question;
use Glpi\Form\QuestionType\AbstractQuestionTypeSelectable;
use Glpi\Form\QuestionType\AbstractQuestionTypeShortAnswer;
use Glpi\Form\QuestionType\QuestionTypeDateTime;
use Glpi\Form\QuestionType\QuestionTypeInterface;
use Glpi\Form\QuestionType\QuestionTypeLongText;
use Glpi\Form\QuestionType\QuestionTypeNumber;
use Glpi\Form\QuestionType\QuestionTypeUrgency;
use Glpi\Form\QuestionType\RawAnswerIsHtmlInterface;
use Glpi\RichText\RichText;
use GlpiPlugin\Extendedforms\Form\QuestionTypeScale;
use GlpiPlugin\Extendedforms\Form\QuestionTypeScaleConfig;
use GlpiPlugin\Extendedforms\Form\QuestionTypeSurveyClient;
use GlpiPlugin\Extendedforms\Form\SurveyClientScope;
use GlpiPlugin\Extendedforms\Form\SurveyDestination;
use Html;
use Override;
use Session;
use Throwable;
use User;

/**
 * Estatísticas de um formulário de pesquisa: aba "Estatísticas" nos
 * formulários com o destino "Registro de pesquisa", a página
 * front/survey_statistics.php (para quem está na lista "Quem pode ver as
 * estatísticas" sem acesso aos formulários) e a exportação CSV
 * (front/survey_export.php).
 *
 * Lê os AnswersSet do formulário e agrega em PHP. O cliente de cada envio
 * vem do SurveyResponse (ou, sem ele, da pergunta "Cliente do link").
 * Filtros (GET): from e to (AAAA-MM-DD) e client ("<classe>:<ID>").
 */
final class SurveyStatistics extends CommonGLPI
{
    /** Quantas respostas de texto aparecem por pergunta. */
    private const LAST_TEXTS = 10;

    /** Período padrão, sem data nos filtros: os últimos 90 dias. */
    public const DEFAULT_PERIOD_DAYS = 90;

    /** Envios lidos do banco por vez. */
    private const BATCH_SIZE = 500;

    #[Override]
    public static function getTypeName($nb = 0)
    {
        return __('Statistics', 'extendedforms');
    }

    public static function getIcon(): string
    {
        return 'ti ti-chart-bar';
    }

    #[Override]
    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if (!$item instanceof Form || !self::canViewForForm($item)) {
            return '';
        }

        return self::createTabEntry(self::getTypeName(), 0, null, self::getIcon());
    }

    #[Override]
    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if ($item instanceof Form && self::canViewForForm($item)) {
            echo self::render($item, []);
        }
        return true;
    }

    /**
     * Pode ver as estatísticas quem edita o formulário ou quem está na lista
     * "Quem pode ver as estatísticas" de um destino de pesquisa dele.
     */
    public static function canViewForForm(Form $form): bool
    {
        $destinations = SurveyDestination::getDestinations($form);
        if ($destinations === []) {
            return false;
        }

        if ($form->canUpdateItem() && Form::canUpdate()) {
            return true;
        }

        $session = Session::getCurrentSessionInfo();
        if ($session === null) {
            return false;
        }

        $parameters = new FormAccessParameters(session_info: $session);
        foreach ($destinations as $destination) {
            $viewers = SurveyDestination::getStatsViewers($destination->getConfig());
            if ((new AllowList())->canAnswer($form, $viewers, $parameters) === AccessVote::Grant) {
                return true;
            }
        }

        return false;
    }

    /** Página das estatísticas, fora do formulário. */
    public static function getPageUrl(Form $form): string
    {
        global $CFG_GLPI;

        return $CFG_GLPI['root_doc'] . '/plugins/extendedforms/front/survey_statistics.php?forms_id=' . $form->getID();
    }

    /**
     * Conteúdo das estatísticas, com os filtros.
     *
     * @param array<string, mixed> $params Filtros vindos do GET
     */
    public static function render(Form $form, array $params): string
    {
        global $CFG_GLPI;

        $filters = self::getFilters($params);

        // Uma leitura (em lotes) dos envios do período, de todos os clientes:
        // a lista de clientes do filtro usa todos; os números, só os do
        // cliente escolhido. Os envios não ficam guardados, só os contadores.
        $clients = [];
        $per_day = [];
        $total   = 0;
        $blocks  = self::initBlocks($form);
        foreach (self::eachSubmission($form, ['client' => ''] + $filters) as $submission) {
            if ($submission['client'] !== '' && !isset($clients[$submission['client']])) {
                $clients[$submission['client']] = self::getClientName($submission);
            }
            if ($filters['client'] !== '' && $filters['client'] !== $submission['client']) {
                continue;
            }

            $total++;
            $day = substr($submission['date'], 0, 10);
            $per_day[$day] = ($per_day[$day] ?? 0) + 1;
            self::addToBlocks($blocks, $submission);
        }
        asort($clients, SORT_NATURAL | SORT_FLAG_CASE);

        $query = http_build_query(['forms_id' => $form->getID()] + array_filter([
            'from'   => $filters['from'],
            'to'     => $filters['to'],
            'client' => $filters['client'],
        ]));

        return TemplateRenderer::getInstance()->render('@extendedforms/survey/statistics.html.twig', [
            'form'        => $form,
            'filters'     => $filters,
            'default_days' => self::DEFAULT_PERIOD_DAYS,
            'clients'     => $clients,
            'total'       => $total,
            'per_day'     => self::getResponsesPerDay($per_day),
            'blocks'      => self::finishBlocks($blocks),
            'page_url'    => $CFG_GLPI['root_doc'] . '/plugins/extendedforms/front/survey_statistics.php',
            'ajax_url'    => $CFG_GLPI['root_doc'] . '/plugins/extendedforms/ajax/survey_statistics.php',
            'export_url'  => $CFG_GLPI['root_doc'] . '/plugins/extendedforms/front/survey_export.php?' . $query,
        ]);
    }

    /**
     * Filtros válidos: datas no formato AAAA-MM-DD e cliente "<classe>:<ID>".
     * Sem nenhuma data, o período é o dos últimos DEFAULT_PERIOD_DAYS dias
     * (is_default_period), para não ler todas as respostas de uma vez.
     *
     * @param array<string, mixed> $params
     * @return array{from: string, to: string, client: string, is_default_period: bool}
     */
    public static function getFilters(array $params): array
    {
        $date = static function (mixed $value): string {
            $value = is_string($value) ? $value : '';
            $parsed = DateTime::createFromFormat('!Y-m-d', $value);
            return $parsed !== false && $parsed->format('Y-m-d') === $value ? $value : '';
        };

        $client = is_string($params['client'] ?? null) ? $params['client'] : '';

        $from = $date($params['from'] ?? '');
        $to   = $date($params['to'] ?? '');
        $is_default_period = $from === '' && $to === '';
        if ($is_default_period) {
            $from = date('Y-m-d', strtotime('-' . self::DEFAULT_PERIOD_DAYS . ' days', strtotime($_SESSION['glpi_currenttime'] ?? 'now')));
        }

        return [
            'from'              => $from,
            'to'                => $to,
            'client'            => preg_match('/^[A-Za-z0-9_\\\\]+:\d+$/', $client) === 1 ? $client : '',
            'is_default_period' => $is_default_period,
        ];
    }

    /**
     * Envios do formulário, do mais antigo ao mais recente, lidos do banco
     * em lotes de BATCH_SIZE (a exportação CSV escreve cada um na hora).
     *
     * @param array{from: string, to: string, client: string} $filters
     * @return Generator<int, array{id: int, date: string, users_id: int, client_itemtype: string, client_items_id: int, client: string, answers: array<int, Answer>}>
     */
    public static function eachSubmission(Form $form, array $filters): Generator
    {
        /** @var \DBmysql $DB */
        global $DB;

        $where = [AnswersSet::getTable() . '.forms_forms_id' => $form->getID()];
        if ($filters['from'] !== '') {
            $where[] = [AnswersSet::getTable() . '.date_creation' => ['>=', $filters['from'] . ' 00:00:00']];
        }
        if ($filters['to'] !== '') {
            $where[] = [AnswersSet::getTable() . '.date_creation' => ['<=', $filters['to'] . ' 23:59:59']];
        }

        $criteria = [
            'SELECT'    => [
                AnswersSet::getTable() . '.id',
                AnswersSet::getTable() . '.date_creation',
                AnswersSet::getTable() . '.users_id',
                AnswersSet::getTable() . '.answers',
            ],
            'FROM'      => AnswersSet::getTable(),
            'WHERE'     => $where,
            'ORDER'     => [AnswersSet::getTable() . '.date_creation ASC', AnswersSet::getTable() . '.id ASC'],
            'LIMIT'     => self::BATCH_SIZE,
        ];

        // Tipo do cliente de cada pergunta "Cliente do link" (envios sem SurveyResponse)
        $client_itemtypes = [];
        foreach ($form->getQuestionsByTypes([QuestionTypeSurveyClient::class]) as $question) {
            $client_itemtypes[$question->getID()] = QuestionTypeSurveyClient::getClientItemtype($question);
        }

        // Clientes que quem está vendo pode ver (SurveyClientScope), por "<classe>:<ID>"
        $visible_clients = [];

        for ($start = 0; ; $start += self::BATCH_SIZE) {
            $rows = iterator_to_array($DB->request($criteria + ['START' => $start]), false);
            if ($rows === []) {
                return;
            }

            // Cliente de cada envio do lote, pelo primeiro SurveyResponse dele
            // (sem JOIN: dois destinos de pesquisa criariam linhas repetidas)
            $responses = [];
            foreach (
                $DB->request([
                    'SELECT' => ['forms_answerssets_id', 'client_itemtype', 'client_items_id'],
                    'FROM'   => SurveyResponse::getTable(),
                    'WHERE'  => ['forms_answerssets_id' => array_column($rows, 'id')],
                    'ORDER'  => 'id ASC',
                ]) as $response
            ) {
                $responses[(int) $response['forms_answerssets_id']] ??= $response;
            }

            foreach ($rows as $row) {
                $submission = self::toSubmission($row + ($responses[(int) $row['id']] ?? []), $client_itemtypes);

                // Envio de cliente de uma entidade que a pessoa não vê: fica de fora
                if ($submission['client'] !== '') {
                    $visible_clients[$submission['client']] ??= SurveyClientScope::isClientVisible(
                        $submission['client_itemtype'],
                        $submission['client_items_id']
                    );
                    if (!$visible_clients[$submission['client']]) {
                        continue;
                    }
                }

                if ($filters['client'] === '' || $filters['client'] === $submission['client']) {
                    yield $submission;
                }
            }
        }
    }

    /**
     * Uma linha do AnswersSet (com o cliente do SurveyResponse, se houver) como envio.
     *
     * @param array<string, mixed>  $row
     * @param array<int, string>    $client_itemtypes [ID da pergunta "Cliente do link" => classe]
     * @return array{id: int, date: string, users_id: int, client_itemtype: string, client_items_id: int, client: string, answers: array<int, Answer>}
     */
    private static function toSubmission(array $row, array $client_itemtypes): array
    {
        $answers = [];
        $decoded = json_decode((string) $row['answers'], true);
        foreach (is_array($decoded) ? $decoded : [] as $data) {
            try {
                $answer = Answer::fromDecodedJsonData($data);
            } catch (Throwable) {
                continue;
            }
            $answers[$answer->getQuestionId()] = $answer;
        }

        // Sem cliente, a classe fica vazia (a entidade raiz tem ID 0)
        $itemtype = (string) ($row['client_itemtype'] ?? '');
        $items_id = (int) ($row['client_items_id'] ?? 0);
        if ($itemtype === '') {
            foreach ($answers as $question_id => $answer) {
                if (
                    $answer->getRawType() === QuestionTypeSurveyClient::class
                    && is_numeric($answer->getRawAnswer())
                    && (int) $answer->getRawAnswer() >= 0
                ) {
                    $itemtype = $client_itemtypes[$question_id] ?? \Entity::class;
                    $items_id = (int) $answer->getRawAnswer();
                    break;
                }
            }
        }

        return [
            'id'              => (int) $row['id'],
            'date'            => (string) $row['date_creation'],
            'users_id'        => (int) $row['users_id'],
            'client_itemtype' => $itemtype,
            'client_items_id' => $items_id,
            'client'          => $itemtype !== '' ? $itemtype . ':' . $items_id : '',
            'answers'         => $answers,
        ];
    }

    /** @param array<string, mixed> $submission */
    public static function getClientName(array $submission): string
    {
        return $submission['client_itemtype'] !== ''
            ? QuestionTypeSurveyClient::getClientName($submission['client_itemtype'], $submission['client_items_id'])
            : '';
    }

    /** Nome de quem respondeu, "Anônimo" (sem login) ou "Usuário removido (#ID)". */
    public static function getUserName(int $users_id): string
    {
        if ($users_id <= 0) {
            return __('Anonymous', 'extendedforms');
        }

        $user = User::getById($users_id);
        return $user instanceof User
            ? $user->getFriendlyName()
            : sprintf(__('Removed user (#%d)', 'extendedforms'), $users_id);
    }

    /**
     * @param array<string, int> $counts [AAAA-MM-DD => envios], do dia mais antigo ao mais recente
     * @return array<int, array{label: string, count: int, width: float}>
     */
    private static function getResponsesPerDay(array $counts): array
    {
        $max  = $counts === [] ? 1 : max($counts);
        $rows = [];
        foreach ($counts as $day => $count) {
            $rows[] = [
                'label' => (string) Html::convDate($day),
                'count' => $count,
                'width' => round($count * 100 / $max, 1),
            ];
        }

        return $rows;
    }

    /**
     * Contadores de um bloco por pergunta, na ordem do formulário. Perguntas
     * de tipos sem estatística (arquivo, itens, atores...) e o "Cliente do
     * link" ficam de fora.
     *
     * @return array<int, array{question: Question, type: QuestionTypeInterface, kind: string, answered: int, data: array<string, mixed>, scale: ?QuestionTypeScaleConfig}>
     */
    private static function initBlocks(Form $form): array
    {
        $blocks = [];
        foreach ($form->getQuestions() as $question) {
            $type = $question->getQuestionType();
            $kind = match (true) {
                $type instanceof AbstractQuestionTypeSelectable => 'options',
                $type instanceof QuestionTypeScale             => 'scale',
                $type instanceof QuestionTypeNumber            => 'number',
                $type instanceof QuestionTypeUrgency           => 'distribution',
                $type instanceof QuestionTypeDateTime          => 'date',
                $type instanceof AbstractQuestionTypeShortAnswer,
                $type instanceof QuestionTypeLongText          => 'texts',
                default                                        => null,
            };
            if ($kind === null) {
                continue;
            }

            $blocks[$question->getID()] = [
                'question' => $question,
                'type'     => $type,
                'kind'     => $kind,
                'answered' => 0,
                'data'     => [],
                // Escala: a configuração é lida uma vez, não a cada resposta
                'scale'    => $kind === 'scale' ? QuestionTypeScale::getConfig($question) : null,
            ];
        }

        return $blocks;
    }

    /**
     * Soma um envio aos contadores dos blocos. Os textos guardam só os
     * últimos LAST_TEXTS (os envios chegam do mais antigo ao mais recente).
     *
     * @param array<int, array<string, mixed>> $blocks
     * @param array<string, mixed>             $submission
     */
    private static function addToBlocks(array &$blocks, array $submission): void
    {
        foreach ($blocks as $question_id => &$block) {
            $answer = $submission['answers'][$question_id] ?? null;
            $raw    = $answer?->getRawAnswer();
            if ($raw === null || $raw === '' || $raw === []) {
                continue;
            }
            // Urgência sem escolha ("-----") chega como 0
            if ($block['kind'] === 'distribution' && (int) $raw === 0) {
                continue;
            }

            $data = &$block['data'];
            switch ($block['kind']) {
                case 'options':
                    foreach ((array) $raw as $uuid) {
                        $key = is_string($uuid) ? $uuid : '';
                        $data[$key] = ($data[$key] ?? 0) + 1;
                    }
                    break;
                case 'scale':
                    // Só nota válida conta como resposta (envios antigos podem ter 0 nas estrelas)
                    $config = $block['scale'];
                    $score  = is_numeric($raw) ? (int) $raw : null;
                    if ($score === null || $score < $config->getMin() || $score > $config->getMax()) {
                        continue 2;
                    }
                    $data[$score] = ($data[$score] ?? 0) + 1;
                    break;
                case 'number':
                    if (is_numeric($raw)) {
                        $data[] = (float) $raw;
                    }
                    break;
                case 'distribution':
                    $key = (string) (is_scalar($raw) ? $raw : json_encode($raw));
                    $data['counts'][$key] = ($data['counts'][$key] ?? 0) + 1;
                    $data['labels'][$key] ??= self::format($block['type'], $block['question'], $raw);
                    break;
                case 'date':
                    $text = is_string($raw) ? trim($raw) : '';
                    if (preg_match('/^(\d{4})-(\d{2})/', $text, $matches) === 1) {
                        $key = $matches[1] . '-' . $matches[2];
                        $data['labels'][$key] = $matches[2] . '/' . $matches[1];
                    } elseif (preg_match('/^(\d{2}):\d{2}/', $text, $matches) === 1) {
                        $key = $matches[1];
                        $data['labels'][$key] = $matches[1] . ':00';
                    } else {
                        break;
                    }
                    $data['counts'][$key] = ($data['counts'][$key] ?? 0) + 1;
                    break;
                case 'texts':
                    $data[] = ['raw' => $raw, 'date' => $submission['date']];
                    if (count($data) > self::LAST_TEXTS) {
                        array_shift($data);
                    }
                    break;
            }
            unset($data);

            $block['answered']++;
        }
        unset($block);
    }

    /**
     * Blocos prontos para o template, a partir dos contadores.
     *
     * @param array<int, array<string, mixed>> $blocks
     * @return array<int, array<string, mixed>>
     */
    private static function finishBlocks(array $blocks): array
    {
        $result = [];
        foreach ($blocks as $block) {
            $type     = $block['type'];
            $question = $block['question'];
            $answered = $block['answered'];

            $result[] = match ($block['kind']) {
                'options'      => self::getOptionsBlock($type, $question, $block['data'], $answered),
                'scale'        => self::getScaleBlock($question, $block['data'], $answered),
                'number'       => self::getNumberBlock($block['data']),
                'distribution' => self::getCountsBlock($block['data'], $answered, 'krsort'),
                'date'         => self::getCountsBlock($block['data'], $answered, 'ksort'),
                'texts'        => self::getTextsBlock($type, $question, array_reverse($block['data'])),
            } + [
                'title'    => (string) $question->fields['name'],
                'type'     => $type->getName(),
                // Os tipos nativos sem ícone próprio usam o da categoria
                'icon'     => $type->getIcon() !== 'ti ti-icons-off' ? $type->getIcon() : $type->getCategory()->getIcon(),
                'answered' => $answered,
            ];
        }

        return $result;
    }

    /**
     * Rádio, lista suspensa e caixas de seleção: contagem e % por opção.
     * As respostas guardam o UUID da opção; UUID que não existe mais na
     * pergunta conta como "Opção removida".
     *
     * @param array<string, int> $counted [UUID => vezes escolhido]
     * @return array<string, mixed>
     */
    private static function getOptionsBlock(AbstractQuestionTypeSelectable $type, Question $question, array $counted, int $answered): array
    {
        $counts = [];
        $labels = [];
        foreach ($type->getOptions($question) as $uuid => $label) {
            $counts[$uuid] = $counted[$uuid] ?? 0;
            $labels[$uuid] = (string) $label;
            unset($counted[$uuid]);
        }
        $removed = array_sum($counted);
        if ($removed > 0) {
            $counts['_removed'] = $removed;
            $labels['_removed'] = __('Removed option', 'extendedforms');
        }

        return ['kind' => 'bars', 'rows' => self::toBars($counts, $labels, $answered)];
    }

    /**
     * Urgência (por nome) e data (por mês, ou por hora se a pergunta só
     * pede a hora): contagem por valor.
     *
     * @param array{counts?: array<string, int>, labels?: array<string, string>} $data
     * @param 'krsort'|'ksort' $sort
     * @return array<string, mixed>
     */
    private static function getCountsBlock(array $data, int $answered, string $sort): array
    {
        $counts = $data['counts'] ?? [];
        $sort === 'krsort' ? krsort($counts, SORT_NATURAL) : ksort($counts);

        return ['kind' => 'bars', 'rows' => self::toBars($counts, $data['labels'] ?? [], $answered)];
    }

    /**
     * Número: média, mínimo, máximo e mediana.
     *
     * @param float[] $values
     * @return array<string, mixed>
     */
    private static function getNumberBlock(array $values): array
    {
        if ($values === []) {
            return ['kind' => 'summary', 'summary' => []];
        }
        sort($values);

        return [
            'kind'    => 'summary',
            'summary' => [
                __('Average', 'extendedforms') => self::formatNumber(array_sum($values) / count($values)),
                __('Minimum', 'extendedforms') => self::formatNumber($values[0]),
                __('Maximum', 'extendedforms') => self::formatNumber($values[count($values) - 1]),
                __('Median', 'extendedforms')  => self::formatNumber(self::median($values)),
            ],
        ];
    }

    /**
     * Textos: as últimas respostas, com a data do envio.
     *
     * @param array<int, array{raw: mixed, date: string}> $answers Do mais recente ao mais antigo
     * @return array<string, mixed>
     */
    private static function getTextsBlock(QuestionTypeInterface $type, Question $question, array $answers): array
    {
        $texts = [];
        foreach ($answers as $answer) {
            $texts[] = [
                'date' => (string) Html::convDateTime($answer['date']),
                'text' => self::format($type, $question, $answer['raw']),
            ];
        }

        return ['kind' => 'texts', 'texts' => $texts];
    }

    /**
     * Escala: distribuição de todas as notas, média e, no modo NPS,
     * promotores (9-10), neutros (7-8), detratores (0-6) e o NPS
     * (% promotores - % detratores).
     *
     * @param array<int, int> $counted [nota => vezes]
     * @return array<string, mixed>
     */
    private static function getScaleBlock(Question $question, array $counted, int $total): array
    {
        $config = QuestionTypeScale::getConfig($question);

        $counts = [];
        $labels = [];
        $sum    = 0;
        foreach (range($config->getMax(), $config->getMin()) as $value) {
            $counts[$value] = $counted[$value] ?? 0;
            $labels[$value] = $config->isStars() ? str_repeat('★', $value) : (string) $value;
            $sum += $value * $counts[$value];
        }

        $summary = [
            __('Average', 'extendedforms') => $total > 0 ? self::formatNumber($sum / $total) : '-',
        ];

        $nps = null;
        if ($config->isNps() && $total > 0) {
            $promoters  = $counts[9] + $counts[10];
            $detractors = array_sum(array_intersect_key($counts, array_flip(range(0, 6))));
            $passives   = $total - $promoters - $detractors;
            $nps = [
                'score' => (int) round(($promoters - $detractors) * 100 / $total),
                'rows'  => [
                    ['label' => __('Promoters (9-10)', 'extendedforms'), 'count' => $promoters, 'percent' => round($promoters * 100 / $total, 1), 'color' => 'bg-success'],
                    ['label' => __('Passives (7-8)', 'extendedforms'), 'count' => $passives, 'percent' => round($passives * 100 / $total, 1), 'color' => 'bg-warning'],
                    ['label' => __('Detractors (0-6)', 'extendedforms'), 'count' => $detractors, 'percent' => round($detractors * 100 / $total, 1), 'color' => 'bg-danger'],
                ],
            ];
        }

        return [
            'kind'    => 'scale',
            'rows'    => self::toBars($counts, $labels, $total),
            'summary' => $summary,
            'nps'     => $nps,
        ];
    }

    /**
     * Linhas de barras: percentual sobre quem respondeu a pergunta.
     *
     * @param array<int|string, int>    $counts
     * @param array<int|string, string> $labels
     * @return array<int, array{label: string, count: int, percent: float}>
     */
    private static function toBars(array $counts, array $labels, int $answered): array
    {
        $rows = [];
        foreach ($counts as $key => $count) {
            $rows[] = [
                'label'   => $labels[$key] ?? (string) $key,
                'count'   => $count,
                'percent' => $answered > 0 ? round($count * 100 / $answered, 1) : 0.0,
            ];
        }

        return $rows;
    }

    /**
     * Resposta em texto simples, como aparece no chamado (formatRawAnswer),
     * sem HTML. Se a pergunta tiver sido apagada, usa o valor gravado.
     */
    public static function format(QuestionTypeInterface $type, Question $question, mixed $raw): string
    {
        try {
            $text = $type->formatRawAnswer($raw, $question);
        } catch (Throwable) {
            $text = is_scalar($raw) ? (string) $raw : '';
        }

        if ($type instanceof RawAnswerIsHtmlInterface || $type instanceof QuestionTypeLongText) {
            $text = RichText::getTextFromHtml($text, false, true);
        }

        return trim($text);
    }

    /** @param float[] $sorted */
    private static function median(array $sorted): float
    {
        $count  = count($sorted);
        $middle = intdiv($count, 2);

        return $count % 2 === 1 ? $sorted[$middle] : ($sorted[$middle - 1] + $sorted[$middle]) / 2;
    }

    private static function formatNumber(float $value): string
    {
        return Html::formatNumber($value, false, floor($value) === $value ? 0 : 2);
    }
}
