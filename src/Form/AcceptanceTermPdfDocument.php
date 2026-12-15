<?php

namespace GlpiPlugin\Extendedforms\Form;

// FPDI fica copiada em lib/fpdi (ver lib/fpdi/LEIA-ME.txt): o plugin não usa Composer
require_once __DIR__ . '/../../lib/fpdi/src/autoload.php';

use setasign\Fpdi\Tcpdf\Fpdi;

/**
 * PDF do termo de aceite (TCPDF, que vem com o GLPI) com um PDF de fundo
 * opcional, como um papel timbrado. O fundo é importado pela FPDI e
 * desenhado no cabeçalho de cada página, antes do texto.
 *
 * Página N do resultado usa a página N do fundo; se o fundo tiver menos
 * páginas, as que sobram usam a última (ex.: capa e páginas de continuação).
 */
final class AcceptanceTermPdfDocument extends Fpdi
{
    /** @var array<int, string> páginas importadas do fundo, a partir de 1 */
    private array $background_pages = [];

    /**
     * Importa o PDF de fundo. Lança exceção se o arquivo não puder ser lido
     * pela FPDI (ex.: PDF protegido por senha).
     */
    public function setBackground(string $path): void
    {
        $count = $this->setSourceFile($path);
        for ($page = 1; $page <= $count; $page++) {
            $this->background_pages[$page] = $this->importPage($page);
        }
    }

    public function hasBackground(): bool
    {
        return $this->background_pages !== [];
    }

    /**
     * Tamanho e orientação da página do fundo que a próxima página vai usar,
     * para a página do termo ter o mesmo formato (A4, carta, paisagem...).
     *
     * @return array{orientation: string, format: array{0: float, 1: float}}|null
     */
    public function getNextPageFormat(): ?array
    {
        $template = $this->getBackgroundForPage($this->getNumPages() + 1);
        if ($template === null) {
            return null;
        }

        $size = $this->getTemplateSize($template);
        return [
            'orientation' => $size['orientation'],
            'format'      => [$size['width'], $size['height']],
        ];
    }

    /**
     * O TCPDF chama Header() no começo de cada página. Aqui ele só desenha o
     * fundo, ocupando a página toda.
     */
    public function Header() // phpcs:ignore PSR1.Methods.CamelCapsMethodName
    {
        $template = $this->getBackgroundForPage($this->getPage());
        if ($template === null) {
            return;
        }

        $this->useTemplate($template, 0, 0, $this->getPageWidth(), $this->getPageHeight());
    }

    /**
     * Toda página nova, inclusive as da quebra automática, usa o formato da
     * página do fundo que ela vai receber (o TCPDF repetiria o formato da
     * página atual, que pode ser outro).
     */
    public function AddPage($orientation = '', $format = '', $keepmargins = false, $tocpage = false) // phpcs:ignore PSR1.Methods.CamelCapsMethodName
    {
        if ($format === '' && ($next = $this->getNextPageFormat()) !== null) {
            $orientation = $next['orientation'];
            $format      = $next['format'];
            $keepmargins = true;
        }
        parent::AddPage($orientation, $format, $keepmargins, $tocpage);
    }

    private function getBackgroundForPage(int $page): ?string
    {
        if ($this->background_pages === []) {
            return null;
        }
        return $this->background_pages[min($page, count($this->background_pages))];
    }
}
