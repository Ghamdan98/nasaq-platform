<?php

namespace App\Http\Controllers\Api;

use App\Exports\Accounting\ChartOfAccountsTemplateSpreadsheet;
use App\Http\Controllers\Controller;
use App\Models\CompanyMembership;
use App\Services\Accounting\ChartOfAccountsImportService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Exception as SpreadsheetException;
use PhpOffice\PhpSpreadsheet\Reader\Exception;
use Symfony\Component\HttpFoundation\Response;

class AccountingChartImportController extends Controller
{
    public function __construct(private readonly ChartOfAccountsImportService $imports) {}

    public function template(Request $request, ChartOfAccountsTemplateSpreadsheet $template): Response
    {
        $this->manager($request);

        return response($template->contents(), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="chart-of-accounts-template.xlsx"',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function preview(Request $request)
    {
        $membership = $this->manager($request);
        $validated = $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx', 'max:5120'],
            'replace_existing' => ['sometimes', 'boolean'],
        ], [
            'file.required' => 'اختر ملف شجرة الحسابات بصيغة XLSX.',
            'file.file' => 'تعذر استقبال الملف. اختر ملفًا صالحًا ثم أعد المحاولة.',
            'file.mimes' => 'صيغة الملف غير مدعومة. ارفع ملف Excel بصيغة XLSX.',
            'file.max' => 'حجم الملف يتجاوز الحد المسموح وهو 5 MB.',
        ]);

        try {
            $preview = $this->imports->preview(
                $validated['file'],
                $membership,
                (int) $request->user()->getKey(),
                in_array($validated['replace_existing'] ?? false, [true, 1, '1'], true)
            );
        } catch (SpreadsheetException|Exception $exception) {
            throw ValidationException::withMessages([
                'file' => 'تعذر قراءة ملف Excel. أعد حفظه بصيغة XLSX سليمة واستخدم القالب المعتمد.',
            ]);
        }

        if ($preview['issues'] !== []) {
            $errors = [];
            foreach ($preview['issues'] as $index => $issue) {
                $errors['issue_'.$index] = ["الصف {$issue['row']}، العمود {$issue['column']}: {$issue['reason']}"];
            }

            return response()->json([
                'message' => 'تعذر إعداد المعاينة؛ أصلح الأخطاء الظاهرة ثم أعد رفع الملف.',
                'errors' => $errors,
                'issues' => $preview['issues'],
            ], 422)->header('Cache-Control', 'no-store');
        }

        return response()->json($preview)->header('Cache-Control', 'no-store');
    }

    public function apply(Request $request)
    {
        $membership = $this->manager($request);
        $validated = $request->validate([
            'preview_token' => ['required', 'string', 'max:2000000'],
        ]);
        $result = $this->imports->apply(
            $validated['preview_token'],
            $membership,
            (int) $request->user()->getKey(),
            $request->ip()
        );

        return response()->json([
            'message' => ($result['replace_existing'] ?? false)
                ? 'تم استبدال دليل الحسابات بعد تأكيد المعاينة.'
                : 'تمت إضافة الحسابات بعد تأكيد المعاينة.',
            ...$result,
        ], 201);
    }

    private function manager(Request $request): CompanyMembership
    {
        $membership = $request->attributes->get('company_membership');
        abort_unless(
            $membership instanceof CompanyMembership
                && $membership->hasPermission('manage_accounting_setup'),
            403
        );

        return $membership;
    }
}
