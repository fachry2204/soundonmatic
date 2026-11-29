@props(['summary'])
@if ($summary)
    <section class="info-banner mb-6" role="status" aria-live="polite" aria-atomic="true" data-completion-notice
        style="border-color:{{ $summary['attention'] ? '#efc797' : '#a9d8c6' }};background:{{ $summary['attention'] ? '#fff7ed' : '#eefaf4' }};color:#192c27">
        <div class="min-w-0">
            <strong class="block">{{ $summary['title'] }}{{ $summary['attention'] ? ' — perlu perhatian' : '' }}</strong>
            <p class="mt-1 break-words">{{ $summary['message'] }}</p>
        </div>
    </section>
@endif
