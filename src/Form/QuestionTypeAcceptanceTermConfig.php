<?php

namespace GlpiPlugin\Extendedforms\Form;

use Glpi\DBAL\JsonFieldInterface;
use Override;

/**
 * Configuração da pergunta "Termo de aceite", salva no campo extra_data da
 * pergunta (em JSON). O título e o texto do termo não ficam aqui: são o nome
 * e a descrição da pergunta, campos nativos do GLPI.
 *
 * O PDF usa um modelo de termo (GlpiPlugin\Extendedforms\TermTemplate), com
 * o conteúdo, o papel timbrado e as margens. A pergunta guarda só o ID do
 * modelo escolhido (0 = modelo padrão).
 */
final class QuestionTypeAcceptanceTermConfig implements JsonFieldInterface
{
    // Nomes dos campos no JSON (e dos inputs no editor)
    public const ACCEPT_LABEL      = 'accept_label';
    public const PDF_ENABLED       = 'is_pdf_enabled';
    public const DESCRIPTION_SHOWN = 'is_description_shown';
    public const PDF_TEMPLATE_ID   = 'pdf_template_id';
    public const CPF_ENABLED       = 'is_cpf_enabled';

    /**
     * Chaves da versão anterior, em que o modelo HTML, o papel timbrado e as
     * margens ficavam na própria pergunta. Continuam aceitas (perguntas
     * salvas nessa versão) e são descartadas ao salvar de novo.
     */
    public const LEGACY_KEYS = [
        'pdf_template', 'pdf_template_name', 'pdf_background_documents_id',
        'pdf_margin_top', 'pdf_margin_sides', 'pdf_margin_bottom',
    ];

    public const DEFAULT_MARGIN = 20;
    public const MAX_MARGIN     = 100;

    public function __construct(
        private string $accept_label = '',
        private bool $is_pdf_enabled = false,
        private bool $is_description_shown = true,
        private int $pdf_template_id = 0,
        private bool $is_cpf_enabled = false,
    ) {}

    #[Override]
    public static function jsonDeserialize(array $data): self
    {
        // Os interruptores do editor chegam como "0" ou "1"
        return new self(
            accept_label: (string) ($data[self::ACCEPT_LABEL] ?? ''),
            is_pdf_enabled: (bool) ($data[self::PDF_ENABLED] ?? false),
            is_description_shown: (bool) ($data[self::DESCRIPTION_SHOWN] ?? true),
            pdf_template_id: max(0, (int) ($data[self::PDF_TEMPLATE_ID] ?? 0)),
            is_cpf_enabled: (bool) ($data[self::CPF_ENABLED] ?? false),
        );
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return [
            self::ACCEPT_LABEL      => $this->accept_label,
            self::PDF_ENABLED       => $this->is_pdf_enabled,
            self::DESCRIPTION_SHOWN => $this->is_description_shown,
            self::PDF_TEMPLATE_ID   => $this->pdf_template_id,
            self::CPF_ENABLED       => $this->is_cpf_enabled,
        ];
    }

    /** Margem em mm; vazia ou inválida volta para o padrão. */
    public static function toMargin(mixed $value): int
    {
        if (!is_numeric($value)) {
            return self::DEFAULT_MARGIN;
        }
        return max(0, min(self::MAX_MARGIN, (int) $value));
    }

    /** Frase digitada no editor (vazia se a pessoa não mudou o padrão). */
    public function getRawAcceptLabel(): string
    {
        return $this->accept_label;
    }

    /** Frase ao lado da caixa de aceite; usa o padrão traduzido se estiver vazia. */
    public function getAcceptLabel(): string
    {
        return $this->accept_label !== '' ? $this->accept_label : self::getDefaultAcceptLabel();
    }

    public static function getDefaultAcceptLabel(): string
    {
        return __('I have read and accept the terms', 'extendedforms');
    }

    /** Opção "Download em PDF". */
    public function isPdfEnabled(): bool
    {
        return $this->is_pdf_enabled;
    }

    /** Opção "Descrição no formulário": desligada, o texto fica recolhido atrás de um link. */
    public function isDescriptionShown(): bool
    {
        return $this->is_description_shown;
    }

    /** Opção "Pedir CPF": quem aceita digita o CPF, que vai para o PDF (##cpf##). */
    public function isCpfEnabled(): bool
    {
        return $this->is_cpf_enabled;
    }

    /** Modelo de termo escolhido (0 = modelo padrão). */
    public function getPdfTemplateId(): int
    {
        return $this->pdf_template_id;
    }
}
