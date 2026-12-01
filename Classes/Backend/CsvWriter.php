<?php

declare(strict_types=1);

namespace RDLAB\ServerAnalytics\Backend;

final class CsvWriter
{
    /**
     * @param list<string> $header
     * @param iterable<array<int|string, int|float|string>> $rows
     */
    public function toString(array $header, iterable $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            throw new \RuntimeException('Could not open a temporary stream', 1764600002);
        }
        fputcsv($handle, $header, ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($handle, array_map($this->cell(...), array_values($row)), ',', '"', '');
        }
        rewind($handle);
        $csv = (string)stream_get_contents($handle);
        fclose($handle);
        return $csv;
    }

    /**
     * Keeps spreadsheet programs from evaluating cells as formulas.
     */
    private function cell(int|float|string $value): string
    {
        $value = (string)$value;
        return $value !== '' && in_array($value[0], ['=', '+', '-', '@'], true) ? "'" . $value : $value;
    }
}
