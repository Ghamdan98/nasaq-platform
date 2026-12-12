<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 16mm 12mm 18mm; }
        body { direction: rtl; font-family: dejavusans; color: #172033; font-size: 9pt; line-height: 1.45; }
        .header { border-bottom: 2px solid #2563eb; padding-bottom: 4mm; margin-bottom: 5mm; }
        .header-grid { width: 100%; border: 0; }
        .header-grid td { border: 0; padding: 0; vertical-align: top; }
        .company { font-size: 11pt; font-weight: bold; color: #173e75; }
        .muted { color: #64748b; font-size: 8pt; }
        h1 { color: #173e75; font-size: 16pt; margin: 3mm 0 2mm; }
        .period { background: #f1f5f9; border: 1px solid #cbd5e1; padding: 2mm 3mm; margin-bottom: 4mm; }
        table.data { width: 100%; border-collapse: collapse; margin-top: 2mm; }
        table.data th, table.data td { border: 1px solid #cbd5e1; padding: 1.7mm; vertical-align: top; }
        table.data th { background: #eaf1fb; color: #173e75; }
        table.data tfoot td { background: #dbeafe; font-weight: bold; }
        .money { direction: ltr; text-align: left; white-space: nowrap; }
        .status { margin-top: 3mm; padding: 2mm 3mm; border: 1px solid #86efac; background: #f0fdf4; color: #166534; }
        .status-warning { border-color: #f59e0b; background: #fffbeb; color: #92400e; }
        .footer { position: fixed; bottom: -12mm; left: 0; right: 0; border-top: 1px solid #cbd5e1; color: #64748b; font-size: 8pt; padding-top: 2mm; }
        .page-number { direction: ltr; text-align: left; }
    </style>
</head>
<body>
@php
    $company = $header['company'] ?? [];
    $companyName = $company['trade_name'] ?: ($company['legal_name'] ?: null);
@endphp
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
                @if(!empty($header['logo_url']) && !empty($header['logo_path']))<img src="{{ $header['logo_path'] }}" style="height:16mm" alt="شعار">@endif
            </td>
        </tr>
    </table>
</div>

<h1>{{ $title }}</h1>
<div class="period">
    @foreach($period as $label => $value)
        <strong>{{ $label }}:</strong> {{ $value }}<br>
    @endforeach
</div>

<table class="data">
    <thead>
        <tr>
            @foreach($columns as $column)<th>{{ $column['label'] }}</th>@endforeach
        </tr>
    </thead>
    <tbody>
        @forelse($rows as $row)
            <tr>
                @foreach($columns as $column)
                    @php $key = $column['key']; $class = in_array($key, $moneyKeys ?? [], true) ? 'money' : ''; @endphp
                    <td class="{{ $class }}">{{ $row[$key] ?? '—' }}</td>
                @endforeach
            </tr>
        @empty
            <tr><td colspan="{{ count($columns) }}">لا توجد بيانات تطابق عوامل التصفية.</td></tr>
        @endforelse
    </tbody>
    @if(!empty($totals))
        <tfoot>
            <tr>
                @foreach($columns as $column)
                    @php $key = $column['key']; @endphp
                    <td class="{{ in_array($key, $moneyKeys ?? [], true) ? 'money' : '' }}">{{ $column['key'] === ($columns[0]['key'] ?? null) ? ($totals['label'] ?? 'الإجمالي') : ($totals[$key] ?? '') }}</td>
                @endforeach
            </tr>
        </tfoot>
    @endif
</table>

@if(isset($notice))
    <div class="period">{{ $notice }}</div>
@endif
@if(isset($status))
    <div class="status {{ $status['balanced'] ? '' : 'status-warning' }}">{{ $status['text'] }}</div>
@endif

<div class="footer">
    <span>{{ $header['footer'] ?? '' }}</span>
    <span class="page-number" style="float:left">صفحة {PAGENO} من {nbpg}</span>
</div>
</body>
</html>
