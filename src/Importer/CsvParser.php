<?php
declare(strict_types=1);

namespace Ftd\ImportadorObras\Importer;

use Ftd\ImportadorObras\Contracts\ParserInterface;
use RuntimeException;
use Generator;

class CsvParser implements ParserInterface
{
    public function getRows(string $filePath): Generator
    {
        if (!file_exists($filePath) || !is_readable($filePath)) {
            throw new RuntimeException('O arquivo CSV não pôde ser lido ou não existe.');
        }

        $handle = fopen($filePath, 'r');
        if ($handle === false) {
            throw new RuntimeException('Falha ao abrir stream do CSV.');
        }

        $headers = fgetcsv($handle, 10000, ',');
        if (!$headers) {
            fclose($handle);
            throw new RuntimeException('CSV malformado: Cabeçalhos ausentes.');
        }

        $headers = array_map(fn($h) => strtolower(trim($h)), $headers);

        while (($data = fgetcsv($handle, 10000, ',')) !== false) {
            if (count($headers) !== count($data)) {
                continue;
            }
            yield array_combine($headers, $data);
        }

        fclose($handle);
    }
}
