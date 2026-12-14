<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;
use ZipArchive;

class SpreadsheetService
{
    public const MEMBER_COLUMNS = ['email', 'first_name', 'last_name', 'phone_number', 'category'];
    public const UNIT_COLUMNS = ['code', 'category'];

    public function download(array $columns, iterable $rows, string $filename): StreamedResponse
    {
        $this->ensureZipAvailable();

        return response()->streamDownload(function () use ($columns, $rows) {
            $workbook = new Spreadsheet();
            $sheet = $workbook->getActiveSheet();
            $sheet->fromArray($columns, null, 'A1');
            $sheet->getStyle('A1:'.Coordinate::stringFromColumnIndex(count($columns)).'1')->getFont()->setBold(true);
            foreach ($columns as $index => $column) {
                $letter = Coordinate::stringFromColumnIndex($index + 1);
                $sheet->getColumnDimension($letter)->setWidth(24);
                $sheet->getStyle($letter)->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
            }
            $rowNumber = 2;
            foreach ($rows as $row) {
                foreach ($columns as $index => $column) {
                    $sheet->setCellValueExplicit([$index + 1, $rowNumber], (string) ($row[$column] ?? ''), DataType::TYPE_STRING);
                }
                $rowNumber++;
            }
            (new XlsxWriter($workbook))->save('php://output');
            $workbook->disconnectWorksheets();
        }, $filename, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Cache-Control' => 'no-store']);
    }

    public function read(UploadedFile $file, array $columns): array
    {
        $this->ensureZipAvailable();

        $zip = new ZipArchive();
        if ($zip->open($file->getRealPath()) !== true) {
            throw ValidationException::withMessages(['file' => 'The file is not a valid XLSX workbook.']);
        }
        try {
            $uncompressed = 0;
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $entry = $zip->statIndex($index);
                if ($entry === false) {
                    throw ValidationException::withMessages(['file' => 'The workbook could not be inspected.']);
                }
                $uncompressed += $entry['size'];
                if ($uncompressed > 25 * 1024 * 1024 || $zip->numFiles > 1000) {
                    throw ValidationException::withMessages(['file' => 'The workbook is too large to import.']);
                }

            }
        } finally {
            $zip->close();
        }

        try {
            $reader = new XlsxReader();
            $reader->setReadDataOnly(true);
            $workbook = $reader->load($file->getRealPath());
        } catch (Throwable $exception) {
            report($exception);
            throw ValidationException::withMessages(['file' => 'The XLSX workbook could not be read.']);
        }

        try {
            if ($workbook->getSheetCount() !== 1) {
                throw ValidationException::withMessages(['file' => 'The workbook must contain exactly one worksheet.']);
            }
            $sheet = $workbook->getActiveSheet();
            $lastRow = $sheet->getHighestDataRow();
            $lastColumn = Coordinate::columnIndexFromString($sheet->getHighestDataColumn());
            if ($lastRow > 5001 || $lastColumn !== count($columns)) {
                throw ValidationException::withMessages(['file' => 'The workbook must use the template columns and contain at most 5,000 rows.']);
            }
            foreach ($columns as $index => $column) {
                if ($sheet->getCell([$index + 1, 1])->getValue() !== $column) {
                    throw ValidationException::withMessages(['file' => 'The workbook headers must match the template.']);
                }
            }
            $rows = [];
            for ($number = 2; $number <= $lastRow; $number++) {
                $values = [];
                $errors = [];
                foreach ($columns as $index => $column) {
                    $cell = $sheet->getCell([$index + 1, $number]);
                    $value = $cell->getValue();
                    if ($cell->getDataType() === DataType::TYPE_FORMULA || is_object($value) || is_array($value)) {
                        $errors[] = "Column {$column} must contain plain text, not a formula or rich text.";
                        $value = '';
                    } elseif (in_array($column, ['code', 'phone_number'], true) && $cell->getDataType() === DataType::TYPE_NUMERIC) {
                        $errors[] = "Column {$column} must be stored as text to preserve leading zeroes.";
                    }
                    $values[$column] = trim((string) ($value ?? ''));
                }
                if ($errors || count(array_filter($values, fn ($value) => $value !== '')) > 0) {
                    $rows[] = ['row' => $number, 'values' => $values, 'errors' => $errors];
                }
            }

            return $rows;
        } finally {
            $workbook->disconnectWorksheets();
        }
    }

    private function ensureZipAvailable(): void
    {
        abort_unless(class_exists(ZipArchive::class), 503, 'The PHP ZIP extension is required for spreadsheets.');
    }
}
