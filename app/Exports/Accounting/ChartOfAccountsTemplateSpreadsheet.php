<?php

namespace App\Exports\Accounting;

use App\Services\Accounting\CommercialChartOfAccountsTemplate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;

class ChartOfAccountsTemplateSpreadsheet
{
    public const HEADINGS = ['code', 'name_ar', 'name_en', 'category', 'parent_code', 'is_group', 'is_active'];

    public function __construct(private readonly CommercialChartOfAccountsTemplate $chartTemplate) {}

    public function contents(): string
    {
        $accountRows = array_map(fn (array $account): array => [
            $account['code'],
            $account['name_ar'],
            $account['name_en'],
            $account['category'],
            $account['parent_code'],
            $account['is_group'] ? 1 : 0,
            ($account['is_active'] ?? true) ? 1 : 0,
        ], $this->chartTemplate->accounts());
        $lastAccountRow = count($accountRows) + 1;

        $spreadsheet = new Spreadsheet;
        $accounts = $spreadsheet->getActiveSheet();
        $accounts->setTitle('accounts');
        $accounts->setRightToLeft(true);
        $accounts->fromArray([self::HEADINGS, ...$accountRows], null, 'A1', true);
        $accounts->getStyle('A1:G1')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '173E75']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);
        $accounts->getStyle("A2:A{$lastAccountRow}")->getNumberFormat()->setFormatCode('@');
        $accounts->getStyle("E2:E{$lastAccountRow}")->getNumberFormat()->setFormatCode('@');
        $accounts->freezePane('A2');
        $accounts->setAutoFilter("A1:G{$lastAccountRow}");
        foreach (range('A', 'G') as $column) {
            $accounts->getColumnDimension($column)->setAutoSize(true);
        }

        $instructions = $spreadsheet->createSheet();
        $instructions->setTitle('تعليمات');
        $instructions->setRightToLeft(true);
        $instructions->fromArray([
            ['تعليمات استيراد شجرة الحسابات'],
            ['تحتوي ورقة accounts على دليل حسابات تجاري عام جاهز للاستيراد والتخصيص.'],
            ['راجع الحسابات والتصنيفات وملاءمتها لنشاط منشأتك قبل الرفع؛ القالب لا يغني عن مراجعة المحاسب.'],
            ['الحسابات الاختيارية ذات المتطلبات الخاصة قد تكون غير مفعلة مبدئيًا؛ راجع عمود is_active قبل الاستخدام.'],
            ['الاستيراد العادي يضيف حسابات جديدة فقط؛ خيار الاستبدال الكامل مستقل ويتطلب معاينة وتأكيدًا ويحفظ نسخة احتياطية.'],
            ['يجب وجود الأعمدة السبعة في الصف الأول وبالأسماء نفسها: '.implode(', ', self::HEADINGS)],
            ['code: رمز فريد من أحرف إنجليزية أو أرقام أو . أو _ أو -، وبحد أقصى 64 حرفًا.'],
            ['name_ar: اسم الحساب بالعربية وهو إلزامي. name_en: اسم إضافي اختياري.'],
            ['category: استخدم إحدى القيم: asset, liability, equity, revenue, expense.'],
            ['parent_code: رمز حساب أب موجود في الملف أو في دليل المنشأة؛ اتركه فارغًا للحساب الجذري.'],
            ['يجب أن يكون الحساب الأب فعالًا وتجميعيًا ومن التصنيف نفسه.'],
            ['is_group و is_active: استخدم 1 أو 0؛ الحساب التجميعي لا يقبل الترحيل.'],
            ['الحد الأقصى 2000 حساب في الملف. الرموز المكررة أو الحسابات الدائرية تمنع الاستيراد كاملًا.'],
            ['قبل الاستيراد، ارفع الملف من صفحة دليل الحسابات، راجع المعاينة ثم أكد الإضافة.'],
        ], null, 'A1');
        $instructions->getColumnDimension('A')->setWidth(110);
        $instructions->getStyle('A1')->getFont()->setBold(true)->setSize(14)->getColor()->setRGB('173E75');
        $instructions->getStyle('A1:A14')->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
        foreach (range(1, 14) as $row) {
            $instructions->getRowDimension($row)->setRowHeight($row === 1 ? 28 : 32);
        }

        $temporaryFile = tempnam(sys_get_temp_dir(), 'chart-template-');
        if ($temporaryFile === false) {
            throw new RuntimeException('Could not create a temporary Excel template file.');
        }

        try {
            (new Xlsx($spreadsheet))->save($temporaryFile);
            $contents = file_get_contents($temporaryFile);
            if ($contents === false) {
                throw new RuntimeException('Could not read the generated Excel template.');
            }

            return $contents;
        } finally {
            if (is_file($temporaryFile)) {
                unlink($temporaryFile);
            }
            $spreadsheet->disconnectWorksheets();
        }
    }
}
