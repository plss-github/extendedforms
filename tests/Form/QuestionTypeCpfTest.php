<?php

namespace GlpiPlugin\Extendedforms\Tests\Form;

use GlpiPlugin\Extendedforms\Form\QuestionTypeCpf;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class QuestionTypeCpfTest extends TestCase
{
    /** @return iterable<string, array{string, bool}> */
    public static function cpfProvider(): iterable
    {
        yield 'válido com pontuação'      => ['529.982.247-25', true];
        yield 'válido só com números'     => ['52998224725', true];
        yield 'válido do comentário'      => ['42431462846', true];
        yield 'primeiro dígito errado'    => ['529.982.247-35', false];
        yield 'segundo dígito errado'     => ['529.982.247-26', false];
        yield 'todos os dígitos iguais'   => ['111.111.111-11', false];
        yield 'dígitos a menos'           => ['5299822472', false];
        yield 'dígitos a mais'            => ['529982247251', false];
        yield 'vazio'                     => ['', false];
        yield 'letras'                    => ['abc.def.ghi-jk', false];
    }

    #[DataProvider('cpfProvider')]
    public function testIsValidCpf(string $cpf, bool $expected): void
    {
        $this->assertSame($expected, QuestionTypeCpf::isValidCpf($cpf));
    }
}
