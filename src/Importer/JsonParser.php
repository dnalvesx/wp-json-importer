<?php
declare(strict_types=1);

namespace Ftd\ImportadorObras\Importer;

use Ftd\ImportadorObras\Contracts\ParserInterface;
use RuntimeException;
use Generator;

class JsonParser implements ParserInterface
{
    /**
     * Lê um arquivo JSON inteiro. 
     * Se o JSON for gigantesco, em Enterprise usaríamos JSONStream, 
     * mas para catálogos normais json_decode resolve.
     */
    public function getRows(string $filePath): Generator
    {
        if (!file_exists($filePath) || !is_readable($filePath)) {
            throw new RuntimeException('Arquivo JSON não encontrado.');
        }

        $jsonStr = file_get_contents($filePath);
        $data = json_decode($jsonStr, true);

        if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) {
            throw new RuntimeException('JSON inválido ou malformado.');
        }

        foreach ($data as $item) {
            yield $item;
        }
    }
}
