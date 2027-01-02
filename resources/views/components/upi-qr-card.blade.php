@props([
    'qr' => null,
    'title' => 'Scan & Pay via UPI',
    'compact' => false,
])

@if ($qr && !empty($qr['svg']))
    <div {{ $attributes->merge([
        'class' => $compact
            ? 'mt-2 pt-2.5 border-t border-dashed border-slate-400 text-center print:border-black print:text-black'
            : 'p-3.5 rounded-2xl bg-white border border-blue-200 text-center shadow-2xs print:border-none print:shadow-none print:p-1 print:text-black'
    ]) }}>
        <div class="text-[10px] font-extrabold uppercase tracking-wider {{ $compact ? 'text-slate-700 print:text-black' : 'text-blue-700' }}">
            {{ $title }}
        </div>
        <div class="mt-1.5 inline-block p-1.5 bg-white rounded-xl border border-slate-200 print:border-black print:rounded-none">
            {!! $qr['svg'] !!}
        </div>
        <div class="mt-1.5 font-mono text-sm font-black text-slate-900 print:text-black">
            ₹{{ number_format((float) ($qr['amount_rupees'] ?? 0), 2) }}
        </div>
        <div class="text-[10px] font-mono font-semibold text-slate-600 print:text-black break-all">
            UPI ID: {{ $qr['upi_id'] }}
        </div>
        @if (!empty($qr['note']))
            <div class="text-[9.5px] text-slate-500 print:text-black mt-0.5 truncate">
                Ref: {{ $qr['note'] }}
            </div>
        @endif
    </div>
@endif
