<?php

namespace App\Exports\Accounting;

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class AccountingReportSpreadsheet
{
    public function __construct(
        private readonly string $title,
        private readonly array $header,
        private readonly array $period,
        private readonly array $columns,
        private readonly array $rows,
        private readonly array $totals = [],
        private readonly array $currencyColumns = [],
    ) {}

    public function contents(): string
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle(mb_substr($this->title, 0, 31));
        $sheet->setRightToLeft(true);

        $row = 1;
        $company = $this->header['company'] ?? [];
        $companyName = $company['trade_name'] ?: ($company['legal_name'] ?: null);
        if ($companyName) {
            $sheet->setCellValue("A{$row}", $companyName);
            $sheet->mergeCells("A{$row}:".chr(64 + count($this->columns)).$row);
            $sheet->getStyle("A{$row}")->getFont()->setBold(true)->setSize(16);
            $row++;
        }
        foreach (['commercial_registration_number', 'phone', 'contact_email', 'address'] as $field) {
            if (! empty($company[$field])) {
                $labels = [
                    'commercial_registration_number' => 'السجل التجاري',
                    'phone' => 'الهاتف',
                    'contact_email' => 'البريد',
                    'address' => 'العنوان',
                ];
                $sheet->setCellValue("A{$row}", $labels[$field].': '.$company[$field]);
                $sheet->mergeCells("A{$row}:".chr(64 + count($this->columns)).$row);
                $row++;
            }
        }

        $sheet->setCellValue("A{$row}", $this->title);
        $sheet->mergeCells("A{$row}:".chr(64 + count($this->columns)).$row);
        $sheet->getStyle("A{$row}")->getFont()->setBold(true)->setSize(14)->getColor()->setRGB('173E75');
        $row++;

        foreach ($this->period as $label => $value) {
            $sheet->setCellValue("A{$row}", $label);
            $sheet->setCellValue("B{$row}", $value);
            $row++;
        }

        $row++;
        $headerRow = $row;
        foreach ($this->columns as $index => $column) {
            $sheet->setCellValue([$index + 1, $row], $column['label']);
        }
        $sheet->getStyle("A{$row}:".chr(64 + count($this->columns)).$row)->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '173E75']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
        ]);

        $row++;
        foreach ($this->rows as $dataRow) {
            foreach ($this->columns as $index => $column) {
                $value = $dataRow[$column['key']] ?? '';
                $sheet->setCellValue([$index + 1, $row], $value);
            }
            $row++;
        }

        if ($this->totals !== []) {
            foreach ($this->columns as $index => $column) {
                $sheet->setCellValue([$index + 1, $row], $index === 0 ? ($this->totals['label'] ?? 'الإجمالي') : ($this->totals[$column['key']] ?? ''));
            }
            $sheet->getStyle("A{$row}:".chr(64 + count($this->columns)).$row)->applyFromArray([
                'font' => ['bold' => true],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'DBEAFE']],
            ]);
            $row++;
        }

        $lastColumn = chr(64 + count($this->columns));
        $sheet->getStyle("A{$headerRow}:{$lastColumn}{$row}")
            ->getBorders()
            ->getAllBorders()
            ->setBorderStyle(Border::BORDER_THIN)
            ->getColor()
            ->setRGB('CBD5E1');
        $sheet->freezePane('A'.($headerRow + 1));
        $sheet->setAutoFilter("A{$headerRow}:{$lastColumn}".($row - 1));

        foreach ($this->currencyColumns as $columnIndex) {
            $letter = chr(64 + $columnIndex);
            $sheet->getStyle("{$letter}".($headerRow + 1).":{$letter}".($row - 1))
                ->getNumberFormat()
                ->setFormatCode('#,##0.00;[Red]-#,##0.00');
            $sheet->getStyle("{$letter}".($headerRow + 1).":{$letter}".($row - 1))
                ->getAlignment()
                ->setHorizontal(Alignment::HORIZONTAL_LEFT);
        }

        foreach (range(1, count($this->columns)) as $columnIndex) {
            $sheet->getColumnDimension(chr(64 + $columnIndex))->setAutoSize(true);
        }

        $temp = tempnam(sys_get_temp_dir(), 'acct-');
        (new Xlsx($spreadsheet))->save($temp);
        $contents = file_get_contents($temp);
        @unlink($temp);
        $spreadsheet->disconnectWorksheets();

        return $contents;
    }
}
