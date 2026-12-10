{{-- Metrics for one normalised record ($r). Provider numbers and local estimates are labelled separately. --}}
@php $fmt = fn ($v, $suffix = '') => $v === null || $v === '' ? '—' : (is_numeric($v) ? number_format((float) $v, fmod((float) $v, 1) ? 1 : 0).$suffix : $v); @endphp
<dl class="grid grid-cols-2 gap-x-4 gap-y-1.5 text-xs sm:grid-cols-3">
    <div><dt class="text-slate-400">Requested mode</dt><dd class="font-medium text-slate-800">{{ $r['requested_mode'] ?? '—' }}</dd></div>
    <div><dt class="text-slate-400">Executed mode</dt><dd class="font-medium text-slate-800">{{ $r['executed_mode'] ?? '—' }}</dd></div>
    <div><dt class="text-slate-400">Route / status</dt><dd class="font-medium text-slate-800">{{ $r['route'] ?? '—' }} / {{ $r['status'] ?? '—' }}</dd></div>
    <div><dt class="text-slate-400">Model</dt><dd class="font-medium text-slate-800 break-all">{{ $r['provider'] ? $r['provider'].' · ' : '' }}{{ $r['model'] ?? '—' }}</dd></div>
    <div><dt class="text-slate-400">Context tokens (estimate)</dt><dd class="font-medium text-slate-800">{{ $fmt($r['context_tokens']) }}</dd></div>
    <div><dt class="text-slate-400">Prompt tokens (estimate)</dt><dd class="font-medium text-slate-800">{{ $fmt($r['prompt_tokens']) }}</dd></div>
    <div><dt class="text-slate-400">Input tokens (provider)</dt><dd class="font-medium text-slate-800">{{ $fmt($r['input_tokens']) }}</dd></div>
    <div><dt class="text-slate-400">Output tokens (provider)</dt><dd class="font-medium text-slate-800">{{ $fmt($r['output_tokens']) }}</dd></div>
    <div><dt class="text-slate-400">Evidence blocks</dt><dd class="font-medium text-slate-800">{{ count($r['evidence']) }}</dd></div>
    <div><dt class="text-slate-400">Retrieval / expansion</dt><dd class="font-medium text-slate-800">{{ $fmt($r['timing']['retrieval_ms'] ?? null, ' ms') }} / {{ $fmt($r['timing']['expansion_ms'] ?? null, ' ms') }}</dd></div>
    <div><dt class="text-slate-400">Generation</dt><dd class="font-medium text-slate-800">{{ $fmt($r['timing']['generation_ms'] ?? null, ' ms') }}</dd></div>
    <div><dt class="text-slate-400">Total (RAG service)</dt><dd class="font-medium text-slate-800">{{ $fmt($r['timing']['total_ms'] ?? null, ' ms') }}</dd></div>
</dl>
