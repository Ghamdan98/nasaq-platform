<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 16mm 12mm 18mm; }
        body { direction: rtl; font-family: dejavusans; color: #172033; font-size: 9pt; line-height: 1.45; }
        .header { border-bottom: 2px solid #2563eb; padding-bottom: 4mm; margin-bottom: 5mm; }
        .header-grid, table.info, table.lines { width: 100%; border-collapse: collapse; }
        .header-grid td { border: 0; padding: 0; vertical-align: top; }
        .company { font-size: 13pt; font-weight: bold; color: #173e75; }
        .muted { color: #64748b; font-size: 8pt; }
        h1 { color: #173e75; font-size: 17pt; margin: 3mm 0; }
        table.info td, table.lines th, table.lines td { border: 1px solid #cbd5e1; padding: 2mm; vertical-align: top; }
        table.info td:nth-child(odd) { width: 18%; background: #f8fafc; font-weight: bold; }
        table.lines th { background: #eaf1fb; color: #173e75; }
        table.lines tfoot td { background: #dbeafe; font-weight: bold; }
        .money { direction: ltr; text-align: left; white-space: nowrap; }
        .status { display:inline-block; padding:1.5mm 3mm; border:1px solid #cbd5e1; background:#f1f5f9; font-weight:bold; }
        .balanced { border-color:#86efac; background:#f0fdf4; color:#166534; }
        .unbalanced { border-color:#f59e0b; background:#fffbeb; color:#92400e; }
        .footer { position: fixed; bottom: -12mm; left: 0; right: 0; border-top: 1px solid #cbd5e1; color: #64748b; font-size: 8pt; padding-top: 2mm; }
        .page-number { direction:ltr; text-align:left; float:left; }
    </style>
</head>
<body>
@php $company = $header['company'] ?? []; $companyName = $company['trade_name'] ?: ($company['legal_name'] ?: null); @endphp
<div class="header">
    <table class="header-grid">
        <tr>
            <td>
                @if(!empty($companyName))<div class="company">{{ $companyName }}</div>@endif
                @if(!empty($company['commercial_registration_number']))<div class="muted">السجل التجاري: {{ $company['commercial_registration_number'] }}</div>@endif
                @if(!empty($company['phone']))<div class="muted">الهاتف: {{ $company['phone'] }}</div>@endif
                @if(!empty($company['contact_email']))<div class="muted">{{ $company['contact_email'] }}</div>@endif
                @if(!empty($company['address']))<div class="muted">{{ $company['address'] }}</div>@endif
            </td>
            <td style="text-align:left">
                @if(!empty($header['logo_path']))<img src="{{ $header['logo_path'] }}" style="height:16mm" alt="شعار">@endif
            </td>
        </tr>
    </table>
</div>

<h1>القيد اليومي</h1>
<table class="info">
    <tr><td>رقم القيد</td><td>{{ $entry['entry_number'] ?? '—' }}</td><td>الحالة</td><td>{{ $entry['status_label'] }}</td></tr>
    <tr><td>التاريخ</td><td>{{ $entry['entry_date'] }}</td><td>الفترة المالية</td><td>{{ $entry['period']['name'] ?? '—' }} ({{ $entry['period']['starts_on'] ?? '—' }} — {{ $entry['period']['ends_on'] ?? '—' }})</td></tr>
    <tr><td>الوصف</td><td colspan="3">{{ $entry['description'] }}</td></tr>
    <tr><td>المرجع</td><td colspan="3">{{ $entry['reference'] ?: '—' }}</td></tr>
</table>

<table class="lines">
    <thead><tr><th>#</th><th>الحساب</th><th>البيان</th><th>مدين</th><th>دائن</th></tr></thead>
    <tbody>
    @foreach($entry['lines'] as $line)
        <tr>
            <td>{{ $line['line_number'] }}</td>
            <td>{{ $line['account_code'] }} — {{ $line['account_name'] }}</td>
            <td>{{ $line['description'] ?: '—' }}</td>
            <td class="money">{{ $line['debit_amount'] ?: '—' }}</td>
            <td class="money">{{ $line['credit_amount'] ?: '—' }}</td>
        </tr>
    @endforeach
    </tbody>
    <tfoot>
        <tr><td colspan="3">الإجماليات وحالة التوازن</td><td class="money">{{ $entry['totals']['debit'] }}</td><td class="money">{{ $entry['totals']['credit'] }}</td></tr>
        <tr><td colspan="3">الفرق</td><td colspan="2" class="money">{{ $entry['totals']['difference'] }}</td></tr>
    </tfoot>
</table>

<p class="status {{ $entry['totals']['difference'] === '0.00' ? 'balanced' : 'unbalanced' }}">
    {{ $entry['totals']['difference'] === '0.00' ? 'متوازن — المدين يساوي الدائن' : 'غير متوازن — الفرق '.$entry['totals']['difference'] }}
</p>

<div class="footer">
    <span>{{ $header['footer'] ?? '' }}</span>
    <span class="page-number">صفحة {PAGENO} من {nbpg}</span>
</div>
</body>
</html>
