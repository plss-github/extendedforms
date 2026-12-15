<?php

namespace GlpiPlugin\Extendedforms;

use CommonDBTM;
use Document;
use Document_Item;
use Entity;
use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Extendedforms\Form\AcceptanceTermPdf;
use GlpiPlugin\Extendedforms\Form\QuestionTypeAcceptanceTermConfig;
use Log;
use Override;

/**
 * Modelo do PDF do "Termo de aceite", no estilo dos modelos de notificação
 * do GLPI: conteúdo no editor rico com tags (as do GLPI, como ##ticket.id##,
 * e as do termo, como ##usuario##: botão "Mostrar a lista de tags"),
 * papel timbrado como PDF anexado na aba "Documentos" e margens.
 * A pergunta só escolhe qual modelo usar (sem modelo, usa o padrão).
 *
 * Tabela: glpi_plugin_extendedforms_termtemplates (criada no hook.php).
 * Páginas: front/termtemplate.php (lista) e front/termtemplate.form.php.
 * Usa o mesmo direito dos formulários: quem edita formulários edita modelos.
 */
final class TermTemplate extends CommonDBTM
{
    public static $rightname = 'form';

    public $dohistory = true;

    #[Override]
    public static function getTypeName($nb = 0)
    {
        return _n('Term template', 'Term templates', $nb, 'extendedforms');
    }

    #[Override]
    public static function getIcon()
    {
        return 'ti ti-file-certificate';
    }

    #[Override]
    public function defineTabs($options = [])
    {
        $tabs = [];
        $this->addDefaultFormTab($tabs);
        // Aba nativa de documentos: o PDF anexado aqui é o papel timbrado
        $this->addStandardTab(Document_Item::class, $tabs, $options);
        $this->addStandardTab(Log::class, $tabs, $options);
        return $tabs;
    }

    #[Override]
    public function showForm($ID, array $options = [])
    {
        $this->initForm($ID, $options);

        global $CFG_GLPI;

        TemplateRenderer::getInstance()->display('@extendedforms/term_template/form.html.twig', [
            'item'             => $this,
            'params'           => $options,
            'default_content'  => AcceptanceTermPdf::getDefaultTemplate(),
            'max_margin'       => QuestionTypeAcceptanceTermConfig::MAX_MARGIN,
            'preview_url'      => $CFG_GLPI['root_doc'] . '/plugins/extendedforms/ajax/acceptance_term_pdf.php',
            'background'       => $this->isNewItem() ? null : $this->getBackgroundDocument(),
        ]);
        return true;
    }

    #[Override]
    public function prepareInputForAdd($input)
    {
        return parent::prepareInputForAdd(self::prepareMargins($input));
    }

    #[Override]
    public function prepareInputForUpdate($input)
    {
        return parent::prepareInputForUpdate(self::prepareMargins($input));
    }

    /**
     * Imagens coladas no editor viram documentos ligados ao modelo, como nos
     * modelos de notificação (mas com o vínculo, que é o que permite
     * embuti-las no PDF: ver AcceptanceTermPdf::embedDocumentImages).
     */
    #[Override]
    public function post_addItem()
    {
        $this->input = $this->addFiles($this->input, [
            'force_update'  => true,
            'name'          => 'content',
            'content_field' => 'content',
        ]);
        parent::post_addItem();
    }

    #[Override]
    public function post_updateItem($history = true)
    {
        $this->input = $this->addFiles($this->input, [
            'force_update'  => true,
            'name'          => 'content',
            'content_field' => 'content',
        ]);
        parent::post_updateItem($history);
    }

    /** Ao apagar o modelo, os documentos ligados a ele perdem o vínculo (ficam no GLPI). */
    #[Override]
    public function cleanDBonPurge()
    {
        $this->deleteChildrenAndRelationsFromDb([Document_Item::class]);
    }

    #[Override]
    public function rawSearchOptions()
    {
        // A opção 1 (Nome, com link) vem da classe pai
        $options = parent::rawSearchOptions();

        $options[] = [
            'id'            => '2',
            'table'         => self::getTable(),
            'field'         => 'id',
            'name'          => __('ID'),
            'datatype'      => 'number',
            'massiveaction' => false,
        ];
        $options[] = [
            'id'            => '16',
            'table'         => self::getTable(),
            'field'         => 'comment',
            'name'          => __('Comments'),
            'datatype'      => 'text',
        ];
        $options[] = [
            'id'            => '19',
            'table'         => self::getTable(),
            'field'         => 'date_mod',
            'name'          => __('Last update'),
            'datatype'      => 'datetime',
            'massiveaction' => false,
        ];
        $options[] = [
            'id'            => '80',
            'table'         => 'glpi_entities',
            'field'         => 'completename',
            'name'          => Entity::getTypeName(1),
            'datatype'      => 'dropdown',
            'massiveaction' => false,
        ];

        return $options;
    }

    /**
     * Papel timbrado: o PDF mais recente anexado ao modelo (aba Documentos).
     */
    public function getBackgroundDocument(): ?Document
    {
        if ($this->isNewItem()) {
            return null;
        }

        $rows = (new Document_Item())->find([
            'itemtype' => self::class,
            'items_id' => $this->getID(),
        ]);
        $ids = array_column($rows, 'documents_id');
        if ($ids === []) {
            return null;
        }

        $documents = (new Document())->find(['id' => $ids, 'mime' => 'application/pdf'], ['id DESC'], 1);
        $row       = reset($documents);
        return $row !== false ? Document::getById($row['id']) ?: null : null;
    }

    /** @return array{top: int, sides: int, bottom: int} margens em mm */
    public function getMargins(): array
    {
        return [
            'top'    => QuestionTypeAcceptanceTermConfig::toMargin($this->fields['margin_top'] ?? null),
            'sides'  => QuestionTypeAcceptanceTermConfig::toMargin($this->fields['margin_sides'] ?? null),
            'bottom' => QuestionTypeAcceptanceTermConfig::toMargin($this->fields['margin_bottom'] ?? null),
        ];
    }

    /**
     * Opções da lista de modelos no editor da pergunta: os modelos que a
     * pessoa vê nas entidades ativas. [ID => nome]
     *
     * @return array<int, string>
     */
    public static function getChoices(): array
    {
        $choices = [];
        foreach ((new self())->find(getEntitiesRestrictCriteria(self::getTable(), '', '', true), ['name']) as $row) {
            $choices[(int) $row['id']] = (string) $row['name'];
        }
        return $choices;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private static function prepareMargins(array $input): array
    {
        foreach (['margin_top', 'margin_sides', 'margin_bottom'] as $field) {
            if (array_key_exists($field, $input)) {
                $input[$field] = QuestionTypeAcceptanceTermConfig::toMargin($input[$field]);
            }
        }
        return $input;
    }
}
