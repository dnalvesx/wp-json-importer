<?php
declare(strict_types=1);

use Ftd\ImportadorObras\Importer\CsvParser;

class TestCsvParser extends WP_UnitTestCase
{
    private string $tempCsv;

    public function setUp(): void
    {
        parent::setUp();
        $this->tempCsv = wp_tempnam('csv');
        $data = "post_title,tax_destaque\nObra 1,SIM\nObra 2,NAO";
        file_put_contents($this->tempCsv, $data);
    }

    public function tearDown(): void
    {
        unlink($this->tempCsv);
        parent::tearDown();
    }

    public function test_generator_yields_correct_associative_array()
    {
        $parser = new CsvParser();
        $generator = $parser->getRows($this->tempCsv);
        $rows = iterator_to_array($generator);
        
        $this->assertCount(2, $rows);
        $this->assertSame('Obra 1', $rows[0]['post_title']);
    }
}
