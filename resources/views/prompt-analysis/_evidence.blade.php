{{-- One evidence item ($e) with its source label, kind and legal metadata. $cited: citation labels. --}}
@php
    $kindClass = match ($e['evidence_kind'] ?? null) {
        'chunk' => 'bg-sky-100 text-sky-700',
        'provision' => 'bg-violet-100 text-violet-700',
        'subsection' => 'bg-fuchsia-100 text-fuchsia-700',
        'cross_reference' => 'bg-indigo-100 text-indigo-700',
        default => 'bg-slate-100 text-slate-600',
    };
@endphp
<div class="flex flex-wrap items-center gap-1.5 text-[11px]">
    @if (! empty($e['source_id']))<span class="rounded bg-slate-800 px-1.5 py-0.5 font-mono text-white">{{ $e['source_id'] }}</span>@endif
    <span class="rounded px-1.5 py-0.5 font-semibold {{ $kindClass }}">{{ str_replace('_', ' ', $e['evidence_kind'] ?? ($e['source'] ?? 'source')) }}</span>
    @foreach (['node_id' => 'node', 'case_law_id' => 'case', 'act_id' => 'act', 'related_to' => 'from node', 'status' => 'status', 'version_no' => 'v', 'repealed_date' => 'repealed', 'rerank_score' => 'score'] as $key => $label)
        @if (isset($e[$key]))<span class="rounded bg-slate-100 px-1.5 py-0.5 text-slate-600 {{ $key === 'status' && $e[$key] !== 'active' ? 'bg-amber-100 text-amber-800' : '' }}">{{ $label }} {{ $e[$key] }}</span>@endif
    @endforeach
    @if (! empty($e['source_id']) && in_array($e['source_id'], $cited ?? [], true))
        <span class="rounded bg-emerald-100 px-1.5 py-0.5 font-semibold text-emerald-700">cited in answer</span>
    @endif
</div>
@if (array_key_exists('text', $e) && $e['text'] !== null)
    <pre class="mt-1.5 max-h-72 overflow-auto whitespace-pre-wrap break-words rounded-lg bg-slate-50 p-2.5 font-sans text-xs leading-relaxed text-slate-700">{{ $e['text'] }}</pre>
@else
    <p class="mt-1 text-xs italic text-slate-400">Text not stored.</p>
@endif
