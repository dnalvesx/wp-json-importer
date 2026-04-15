<?php
declare(strict_types=1);

use Ftd\ImportadorObras\Common\Sanitizer;

class TestSanitizer extends WP_UnitTestCase
{
    public function test_parse_boolean_returns_correct_integer()
    {
        $this->assertSame(1, Sanitizer::parseBoolean('SIM'));
        $this->assertSame(1, Sanitizer::parseBoolean('  true  '));
        $this->assertSame(0, Sanitizer::parseBoolean('NAO'));
    }

    public function test_format_terms_normalizes_delimiters()
    {
        $input = 'Ficção; Fantasia, Romance   ; Aventura';
        $expected = ['Ficção', 'Fantasia', 'Romance', 'Aventura'];
        $this->assertSame($expected, Sanitizer::formatTerms($input));
    }
}
