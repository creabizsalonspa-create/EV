<h1>{{ $title }}</h1>
<p>{{ $ar ? 'سجلات محاكاة داخلية. لم يتم التحقق من التسوية مع المصرف أو مزود خدمات الدفع.' : 'Internal simulated ledger. Bank and payment provider reconciliation is unverified.' }}</p>
<p>
    {{ $ar ? 'الصفحة' : 'Page' }} {{ $report['current_page'] }} / {{ $report['last_page'] }}
    · {{ $ar ? 'الفواتير المطابقة' : 'Matching invoices' }} {{ $report['total'] }}
</p>
<p>
    {{ $ar ? 'المورد' : 'Vendor' }} {{ $report['scope']['vendor_id'] ?? ($ar ? 'الكل' : 'All') }}
    · {{ $ar ? 'العملة' : 'Currency' }} {{ $report['scope']['currency'] ?? ($ar ? 'الكل' : 'All') }}
    · {{ $ar ? 'من (UTC)' : 'From (UTC)' }} {{ $report['scope']['from'] ?? '—' }}
    · {{ $ar ? 'إلى (UTC)' : 'To (UTC)' }} {{ $report['scope']['to'] ?? '—' }}
</p>
@php
    $columns = [
        'invoiced_minor' => $ar ? 'الفاتورة' : 'Invoiced',
        'paid_minor' => $ar ? 'المدفوع' : 'Paid',
        'refunded_minor' => $ar ? 'المسترد' : 'Refunded',
        'unpaid_credited_minor' => $ar ? 'الرصيد غير المدفوع المسوّى' : 'Unpaid credit',
        'net_collected_minor' => $ar ? 'صافي التحصيل' : 'Net collected',
        'amount_due_minor' => $ar ? 'المستحق' : 'Due',
    ];
@endphp
@forelse ($report['data'] as $row)
    <h3>{{ $row['invoice_number'] }} · {{ $row['currency'] }}</h3>
    <table cellpadding="3">
        <tr>
            @foreach ($columns as $label)
                <th>{{ $label }}</th>
            @endforeach
        </tr>
        <tr>
            @foreach ($columns as $field => $label)
                <td>{{ \App\Services\Commercial\Documents\DocumentRenderer::signedMoney($row[$field], $row['minor_units']) }}</td>
            @endforeach
        </tr>
    </table>
    <p>
        {{ $ar ? 'القيود' : 'Journals' }} {{ $row['journal_count'] }}
        · {{ $row['status'] === 'reconciled' ? ($ar ? 'مطابق داخلياً' : 'Internally reconciled') : ($ar ? 'تتطلب المراجعة' : 'Attention required') }}
        @if ($row['issues'])
            · {{ implode(', ', $row['issues']) }}
        @endif
    </p>
@empty
    <p>{{ $ar ? 'لا توجد فواتير مطابقة.' : 'No matching invoices.' }}</p>
@endforelse
