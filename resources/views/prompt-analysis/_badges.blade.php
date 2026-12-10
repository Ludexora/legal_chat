{{-- Mode badges: $requested, $executed --}}
<span class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[11px] font-semibold uppercase tracking-wide {{ $requested === 'advanced' ? 'bg-violet-100 text-violet-700' : ($requested === 'light' ? 'bg-emerald-100 text-emerald-700' : 'bg-slate-100 text-slate-500') }}">
    {{ $requested ?? 'mode unknown' }}
</span>
@if ($executed && $executed !== $requested)
    <span class="inline-flex rounded-full px-2 py-0.5 text-[11px] font-semibold {{ $executed === 'advanced_fallback' ? 'bg-amber-100 text-amber-800' : 'bg-slate-100 text-slate-600' }}">
        executed: {{ $executed }}
    </span>
@endif
