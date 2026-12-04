<?php

namespace App\Services;

use DateTimeImmutable;
use DateTimeZone;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use ZipArchive;

class DatasetExporter
{
    public function csv(array $columns, array $records): void
    {
        $output = fopen('php://output', 'wb');
        try {
            $this->writeCsv($output, $columns, $records);
        } finally {
            fclose($output);
        }
    }

    public function csvZip(array $tables): void
    {
        $path = tempnam(sys_get_temp_dir(), 'nepdata-zip-');
        if ($path === false) {
            throw new RuntimeException('Could not create a temporary ZIP file.');
        }

        try {
            $zip = new ZipArchive;
            if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Could not open the ZIP file.');
            }
            try {
                foreach ($tables as $name => $table) {
                    $csv = fopen('php://memory', 'w+b');
                    try {
                        $this->writeCsv($csv, $table['columns'], $table['records']);
                        rewind($csv);
                        if (! $zip->addFromString($name.'.csv', stream_get_contents($csv))) {
                            throw new RuntimeException('Could not add a CSV file to the ZIP.');
                        }
                    } finally {
                        fclose($csv);
                    }
                }
            } finally {
                if (! $zip->close()) {
                    throw new RuntimeException('Could not finalize the ZIP file.');
                }
            }
            readfile($path);
        } finally {
            unlink($path);
        }
    }

    public function xlsx(array $columns, array $records): void
    {
        $this->xlsxTables([['title' => 'Testdata', 'columns' => $columns, 'records' => $records]]);
    }

    public function xlsxTables(array $tables): void
    {
        $spreadsheet = new Spreadsheet;
        try {
            $spreadsheet->getProperties()->setCreator('Nepdata-generator')->setTitle('Synthetische testdata');
            $spreadsheet->getDefaultStyle()->getFont()->setName('Calibri')->setSize(11);
            foreach (array_values($tables) as $index => $table) {
                $sheet = $index === 0 ? $spreadsheet->getActiveSheet() : $spreadsheet->createSheet();
                $sheet->setTitle($table['title']);
                $this->writeSheet($sheet, $table['columns'], $table['records']);
            }
            (new Xlsx($spreadsheet))->save('php://output');
        } finally {
            $spreadsheet->disconnectWorksheets();
        }
    }

    private function writeCsv($output, array $columns, array $records): void
    {
        fwrite($output, "\xEF\xBB\xBF");
        fputcsv($output, array_map(fn ($column) => $this->safeCsvCell($column['name']), $columns), ';', '"', '');

        foreach ($records as $record) {
            fputcsv($output, array_map(fn ($column) => $this->safeCsvCell($record[$column['name']]), $columns), ';', '"', '');
        }
    }

    private function writeSheet(Worksheet $sheet, array $columns, array $records): void
    {
        $lastColumn = Coordinate::stringFromColumnIndex(count($columns));
        $lastRow = count($records) + 1;

        foreach ($columns as $index => $column) {
            $letter = Coordinate::stringFromColumnIndex($index + 1);
            $sheet->setCellValueExplicit($letter.'1', $column['name'], DataType::TYPE_STRING);
            $width = mb_strlen($column['name']);

            foreach ($records as $rowIndex => $record) {
                $value = $record[$column['name']];
                $width = max($width, mb_strlen(is_bool($value) ? ($value ? 'TRUE' : 'FALSE') : (string) $value));
                [$typedValue, $type] = $this->excelValue($value, $column['type']);
                $sheet->setCellValueExplicit($letter.($rowIndex + 2), $typedValue, $type);
            }

            $sheet->getColumnDimension($letter)->setWidth(min(60, max(15, $width + 3)));
            if ($lastRow > 1) {
                $sheet->getStyle($letter.'2:'.$letter.$lastRow)->getNumberFormat()->setFormatCode($this->numberFormat($column));
            }
        }

        $sheet->getStyle('A1:'.$lastColumn.'1')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '176B50']],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(26);
        $sheet->freezePane('A2');
        $sheet->setAutoFilter('A1:'.$lastColumn.$lastRow);
    }

    private function excelValue(mixed $value, string $type): array
    {
        if ($value === null) {
            return [null, DataType::TYPE_NULL];
        }
        if (in_array($type, ['date', 'datetime', 'date_of_birth', 'car_registered_on'], true)) {
            return [Date::PHPToExcel(new DateTimeImmutable($value, new DateTimeZone('UTC'))), DataType::TYPE_NUMERIC];
        }
        if ($type === 'time') {
            [$hours, $minutes, $seconds] = array_map('intval', explode(':', $value));

            return [($hours * 3600 + $minutes * 60 + $seconds) / 86400, DataType::TYPE_NUMERIC];
        }
        if ($type === 'percentage') {
            return [$value / 100, DataType::TYPE_NUMERIC];
        }
        if (is_bool($value)) {
            return [$value, DataType::TYPE_BOOL];
        }
        if (is_int($value) || is_float($value)) {
            return [$value, DataType::TYPE_NUMERIC];
        }

        // Explicit strings preserve identifiers, leading zeros and formula-like text.
        return [(string) $value, DataType::TYPE_STRING];
    }

    private function numberFormat(array $column): string
    {
        $decimals = (int) ($column['decimals'] ?? 2);
        $suffix = $decimals > 0 ? '.'.str_repeat('0', $decimals) : '';

        return match ($column['type']) {
            'date', 'date_of_birth', 'car_registered_on' => 'dd-mm-yyyy',
            'datetime' => 'dd-mm-yyyy hh:mm:ss',
            'time' => 'hh:mm:ss',
            'price' => '"€" #,##0'.$suffix,
            'percentage' => '0'.$suffix.'%',
            'decimal' => '#,##0'.$suffix,
            'integer', 'car_mileage', 'computer_ram', 'computer_storage' => '#,##0',
            default => 'General',
        };
    }

    private function safeCsvCell(mixed $value): string
    {
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        $cell = is_bool($value) ? ($value ? 'true' : 'false') : (string) ($value ?? '');

        return preg_match('/^[\s]*[=+\-@]/u', $cell) === 1 || str_starts_with($cell, "\t") || str_starts_with($cell, "\r")
            ? "'".$cell : $cell;
    }
}
