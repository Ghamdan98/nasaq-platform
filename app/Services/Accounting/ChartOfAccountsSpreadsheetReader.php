<?php

namespace App\Services\Accounting;

use App\Exports\Accounting\ChartOfAccountsTemplateSpreadsheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class ChartOfAccountsSpreadsheetReader
{
    private const MAX_ACCOUNTS = 2000;

    public function read(UploadedFile $file): array
    {
        $reader = IOFactory::createReaderForFile($file->getRealPath());
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($file->getRealPath());

        try {
            $sheet = $spreadsheet->getSheet(0);

            return $this->readFirstSheet($sheet);
        } finally {
            $spreadsheet->disconnectWorksheets();
        }
    }

    private function readFirstSheet(Worksheet $sheet): array
    {
        $highestColumn = Coordinate::columnIndexFromString($sheet->getHighestDataColumn());
        $headers = [];
        $issues = [];
        $allowed = ChartOfAccountsTemplateSpreadsheet::HEADINGS;

        for ($column = 1; $column <= $highestColumn; $column++) {
            $coordinate = Coordinate::stringFromColumnIndex($column).'1';
            $header = $this->normalizeHeader($this->cellString($sheet->getCell($coordinate)->getValue()));
            if ($header === '') {
                $issues[] = ['row' => 1, 'column' => $coordinate, 'reason' => 'يوجد عنوان عمود فارغ.'];

                continue;
            }
            if (! in_array($header, $allowed, true)) {
                $issues[] = ['row' => 1, 'column' => $coordinate, 'reason' => "اسم العمود [{$header}] غير مدعوم."];
            }
            if (in_array($header, $headers, true)) {
                $issues[] = ['row' => 1, 'column' => $coordinate, 'reason' => "عنوان العمود [{$header}] مكرر."];
            }
            $headers[$column] = $header;
        }

        foreach ($allowed as $requiredHeader) {
            if (! in_array($requiredHeader, $headers, true)) {
                $issues[] = ['row' => 1, 'column' => $requiredHeader, 'reason' => "العمود المطلوب [{$requiredHeader}] غير موجود."];
            }
        }

        if ($issues !== []) {
            return ['rows' => [], 'issues' => $issues];
        }

        $lastRow = $sheet->getHighestDataRow();
        if ($lastRow - 1 > self::MAX_ACCOUNTS) {
            return [
                'rows' => [],
                'issues' => [[
                    'row' => self::MAX_ACCOUNTS + 2,
                    'column' => 'A',
                    'reason' => 'الحد الأقصى هو 2000 حساب في الملف الواحد.',
                ]],
            ];
        }

        $rows = [];
        for ($rowNumber = 2; $rowNumber <= $lastRow; $rowNumber++) {
            $data = [];
            foreach ($headers as $column => $header) {
                $coordinate = Coordinate::stringFromColumnIndex($column).$rowNumber;
                $data[$header] = $this->cellString($sheet->getCell($coordinate)->getValue());
            }
            if (count(array_filter($data, fn (string $value): bool => $value !== '')) === 0) {
                continue;
            }
            $rows[] = ['row' => $rowNumber, 'data' => $data];
        }

        if ($rows === []) {
            $issues[] = ['row' => 2, 'column' => 'A', 'reason' => 'أضف حسابًا واحدًا على الأقل بعد صف العناوين.'];
        }

        return ['rows' => $rows, 'issues' => $issues];
    }

    private function normalizeHeader(string $header): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($header)), '_');
    }

    private function cellString(mixed $value): string
    {
        if ($value === null || is_bool($value)) {
            return $value === null ? '' : ($value ? '1' : '0');
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value)) {
            return rtrim(rtrim(sprintf('%.14F', $value), '0'), '.');
        }
        if (is_string($value)) {
            return trim($value);
        }

        return '';
    }
}
