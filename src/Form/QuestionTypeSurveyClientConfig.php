<?php

namespace GlpiPlugin\Extendedforms\Form;

use Entity;
use Glpi\DBAL\JsonFieldInterface;
use Override;

/**
 * Configuração da pergunta "Cliente do link", salva no extra_data da
 * pergunta: o tipo de item que identifica o cliente (padrão: entidade).
 */
final class QuestionTypeSurveyClientConfig implements JsonFieldInterface
{
    public const ITEMTYPE = 'itemtype';

    public function __construct(
        private string $itemtype = Entity::class,
    ) {}

    #[Override]
    public static function jsonDeserialize(array $data): self
    {
        $itemtype = (string) ($data[self::ITEMTYPE] ?? '');

        return new self(
            itemtype: in_array($itemtype, QuestionTypeSurveyClient::getAllowedItemtypes(), true) ? $itemtype : Entity::class,
        );
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return [
            self::ITEMTYPE => $this->itemtype,
        ];
    }

    /** @return class-string<\CommonDBTM> */
    public function getItemtype(): string
    {
        return $this->itemtype;
    }
}
