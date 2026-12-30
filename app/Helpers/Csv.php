<?php

namespace App\Helpers;

/**
 * CSV files for export and import
 */
class Csv
{
    // Spreadsheets run a cell that starts with one of these as a formula
    private const FORMULA_START = '[=+\-@\t\r\n]';

    /**
     * Build CSV text. A value a spreadsheet would run as a formula gets a ' in front, which makes it text.
     */
    public static function build(array $rows, array $headers): string
    {
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, $headers, ',', '"', '\\');
        foreach ($rows as $row) {
            fputcsv($handle, array_map(self::escape(...), array_values($row)), ',', '"', '\\');
        }
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);
        return $csv;
    }

    /**
     * Values of one line of an imported file, without the ' that build() adds
     */
    public static function parseLine(string $line): array
    {
        return array_map(
            fn($value) => is_string($value) && preg_match("/^'+" . self::FORMULA_START . '/', $value) ? substr($value, 1) : $value,
            str_getcsv(trim($line), ',', '"', '\\')
        );
    }

    /**
     * Values that already start with ' and a formula get one more, so an import gives back exactly what was exported
     */
    private static function escape(mixed $value): mixed
    {
        if (!is_string($value) || is_numeric($value)) {
            return $value;
        }
        return preg_match("/^'*" . self::FORMULA_START . '/', $value) ? "'" . $value : $value;
    }
}
