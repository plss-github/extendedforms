<?php

namespace GlpiPlugin\Extendedforms\Tests\Form;

use GlpiPlugin\Extendedforms\Form\QuestionTypeColor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class QuestionTypeColorTest extends TestCase
{
    /** @return iterable<string, array{string, bool}> */
    public static function colorProvider(): iterable
    {
        yield 'minúsculas'        => ['#1a2b3c', true];
        yield 'maiúsculas'        => ['#A1B2C3', true];
        yield 'preto'             => ['#000000', true];
        yield 'sem #'             => ['1a2b3c', false];
        yield 'formato curto'     => ['#abc', false];
        yield 'caractere inválido' => ['#12345g', false];
        yield 'nome de cor'       => ['red', false];
        yield 'com sobra'         => ['#1a2b3c<script>', false];
        yield 'quebra de linha'   => ["#1a2b3c\n", false];
        yield 'vazio'             => ['', false];
    }

    #[DataProvider('colorProvider')]
    public function testIsValidColor(string $color, bool $expected): void
    {
        $this->assertSame($expected, QuestionTypeColor::isValidColor($color));
    }
}
