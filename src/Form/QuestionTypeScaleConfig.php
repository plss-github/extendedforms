<?php

namespace GlpiPlugin\Extendedforms\Form;

use Glpi\DBAL\JsonFieldInterface;
use Override;

/**
 * Configuração da pergunta "Escala", salva no extra_data da pergunta:
 * o modo (NPS de 0 a 10 ou estrelas de 1 a 5) e os rótulos opcionais das
 * pontas (ex.: "Nada provável" e "Muito provável").
 */
final class QuestionTypeScaleConfig implements JsonFieldInterface
{
    public const MODE      = 'mode';
    public const LABEL_MIN = 'label_min';
    public const LABEL_MAX = 'label_max';

    public const MODE_NPS   = 'nps';
    public const MODE_STARS = 'stars';
    public const MODES      = [self::MODE_NPS, self::MODE_STARS];

    public function __construct(
        private string $mode = self::MODE_NPS,
        private string $label_min = '',
        private string $label_max = '',
    ) {}

    #[Override]
    public static function jsonDeserialize(array $data): self
    {
        $mode = (string) ($data[self::MODE] ?? self::MODE_NPS);

        return new self(
            mode: in_array($mode, self::MODES, true) ? $mode : self::MODE_NPS,
            label_min: trim((string) ($data[self::LABEL_MIN] ?? '')),
            label_max: trim((string) ($data[self::LABEL_MAX] ?? '')),
        );
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return [
            self::MODE      => $this->mode,
            self::LABEL_MIN => $this->label_min,
            self::LABEL_MAX => $this->label_max,
        ];
    }

    public function getMode(): string
    {
        return $this->mode;
    }

    public function isNps(): bool
    {
        return $this->mode === self::MODE_NPS;
    }

    public function isStars(): bool
    {
        return $this->mode === self::MODE_STARS;
    }

    /** Menor nota: 0 no NPS, 1 nas estrelas. */
    public function getMin(): int
    {
        return $this->isNps() ? 0 : 1;
    }

    /** Maior nota: 10 no NPS, 5 nas estrelas. */
    public function getMax(): int
    {
        return $this->isNps() ? 10 : 5;
    }

    public function getLabelMin(): string
    {
        return $this->label_min;
    }

    public function getLabelMax(): string
    {
        return $this->label_max;
    }
}
