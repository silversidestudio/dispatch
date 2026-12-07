<?php

namespace App\Services;

class CsvExportService
{
    public function cell(mixed $value): string
    {
        $value = (string) ($value ?? '');

        // Spreadsheet programs may evaluate cells beginning with these characters.
        return preg_match('/^[\s]*[=+\-@]/u', $value) || preg_match('/^[\t\r\n]/', $value)
            ? "'".$value
            : $value;
    }
}
