@extends('layouts.main')

@section('content')
@php $r = $record; $chat = $r['chat']; @endphp
<x-prompt-analysis-shell :title="'Answer #'.$chat->id" :crumb="'Answer #'.$chat->id">
    <div class="space-y-5">
        <section class="rounded-2xl border border-slate-200 bg-white p-5">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="min-w-0">
                    <p class="text-xs uppercase tracking-wide text-slate-400">Question · {{ $chat->created_at?->format('Y-m-d H:i') }}</p>
                    <p class="mt-1 whitespace-pre-wrap break-words font-medium text-slate-900">{{ $r['question'] }}</p>
                    <div class="mt-2 flex flex-wrap gap-1.5">
                        @include('prompt-analysis._badges', ['requested' => $r['requested_mode'], 'executed' => $r['executed_mode']])
                        <span class="rounded-full px-2 py-0.5 text-[11px] {{ $r['has_prompt'] ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-500' }}">{{ $r['capture_label'] }}</span>
                        @if ($chat->comparison_of_chat_id)
                            <a href="{{ route('prompt-analysis.show', $chat->comparison_of_chat_id) }}" class="rounded-full bg-blue-50 px-2 py-0.5 text-[11px] text-blue-700">comparison run of #{{ $chat->comparison_of_chat_id }}</a>
                        @endif
                    </div>
                </div>
                @if (! $chat->comparison_of_chat_id && in_array($r['requested_mode'], ['light', 'advanced'], true))
                    <form method="POST" action="{{ route('prompt-analysis.run', $chat->id) }}"
                          x-data @submit="if (! confirm('This sends the question to the model again (one extra LLM request). Continue?')) $event.preventDefault()">
                        @csrf
                        <button class="rounded-lg bg-slate-900 px-3 py-2 text-sm font-medium text-white hover:bg-slate-700">
                            Compare with {{ $r['requested_mode'] === 'light' ? 'Advanced' : 'Light' }}
                        </button>
                        <p class="mt-1 max-w-[16rem] text-[11px] text-slate-400">Same question and history snapshot; stored separately, never added to the conversation.</p>
                    </form>
                @endif
            </div>
            @if ($related->isNotEmpty())
                <div class="mt-3 flex flex-wrap gap-2 border-t border-slate-100 pt-3 text-xs">
                    <span class="text-slate-500">Linked answers:</span>
                    @foreach ($related as $other)
                        <a class="rounded bg-slate-100 px-2 py-0.5 text-slate-700 hover:bg-slate-200"
                           href="{{ route('prompt-analysis.compare', ['ids' => [$chat->id, $other->id]]) }}">compare with #{{ $other->id }} ({{ $other->context_mode }})</a>
                    @endforeach
                </div>
            @endif
        </section>

        <section class="rounded-2xl border border-slate-200 bg-white p-5">
            <h3 class="mb-3 text-sm font-semibold text-slate-800">Metrics</h3>
            @include('prompt-analysis._metrics', ['r' => $r])
        </section>

        @unless ($r['has_prompt'])
            <div class="rounded-2xl border border-slate-200 bg-white p-5 text-sm text-slate-600">
                <p class="font-semibold text-slate-800">{{ $r['capture_label'] }}</p>
                <p class="mt-1">The exact prompt for this answer is not available. Any evidence shown below comes from the sources saved with the answer, not from a stored prompt.</p>
            </div>
        @endunless

        @if ($r['system'])
            <details class="rounded-2xl border border-slate-200 bg-white p-5">
                <summary class="cursor-pointer text-sm font-semibold text-slate-800">System instructions</summary>
                <pre class="mt-3 whitespace-pre-wrap break-words rounded-lg bg-slate-50 p-3 font-sans text-xs text-slate-700">{{ $r['system'] }}</pre>
            </details>
        @endif

        <section class="rounded-2xl border border-slate-200 bg-white p-5">
            <h3 class="text-sm font-semibold text-slate-800">Conversation history <span class="font-normal text-slate-400">(context only, not legal evidence)</span></h3>
            @forelse ($r['history'] as $block)
                <pre class="mt-2 whitespace-pre-wrap break-words rounded-lg bg-amber-50/60 p-3 font-sans text-xs text-slate-700">{{ $block }}</pre>
            @empty
                <p class="mt-2 text-xs text-slate-400">{{ $r['has_prompt'] ? 'No history was included in this prompt.' : 'Not available.' }}</p>
            @endforelse
        </section>

        <section class="rounded-2xl border border-slate-200 bg-white p-5">
            <h3 class="text-sm font-semibold text-slate-800">Legal evidence sent to the model ({{ count($r['evidence']) }})</h3>
            <p class="mt-0.5 text-xs text-slate-400">
                Chunks come from the search index; provisions, subsections and cross-references are current database records (Advanced).
                @if (! $r['evidence_from_capture']) Taken from saved sources (no prompt capture). @endif
            </p>
            <div class="mt-3 space-y-3">
                @forelse ($r['evidence'] as $e)
                    <div class="rounded-xl border border-slate-100 p-3">@include('prompt-analysis._evidence', ['e' => $e, 'cited' => $r['citations']])</div>
                @empty
                    <p class="text-xs text-slate-400">No legal evidence was sent.</p>
                @endforelse
            </div>
            @if ($r['unsupported'])
                <p class="mt-3 text-xs text-amber-700">Answer cited labels that were not supplied: {{ implode(', ', $r['unsupported']) }}</p>
            @endif
        </section>

        @if ($r['omitted'] || $r['issues'])
            <section class="rounded-2xl border border-amber-200 bg-amber-50 p-5 text-xs text-amber-900">
                <h3 class="text-sm font-semibold">Removed, truncated or failed evidence</h3>
                <ul class="mt-2 list-disc space-y-0.5 pl-5">
                    @foreach ($r['omitted'] as $o)
                        <li>Omitted ({{ $o['reason'] ?? 'budget' }}): {{ isset($o['node_id']) ? 'node '.$o['node_id'] : (isset($o['case_law_id']) ? 'case '.$o['case_law_id'] : 'source') }}</li>
                    @endforeach
                    @foreach ($r['issues'] as $issue)
                        <li>{{ str_replace('_', ' ', $issue['reason'] ?? 'issue') }}{{ isset($issue['node_id']) ? ' — node '.$issue['node_id'] : '' }}</li>
                    @endforeach
                </ul>
            </section>
        @endif

        <section class="rounded-2xl border border-slate-200 bg-white p-5">
            <h3 class="text-sm font-semibold text-slate-800">Retrieved chunks ({{ count($r['retrieved']) }})</h3>
            <p class="mt-0.5 text-xs text-slate-400">The search results before any expansion, in ranking order.</p>
            <div class="mt-3 space-y-3">
                @forelse ($r['retrieved'] as $e)
                    <div class="rounded-xl border border-slate-100 p-3">@include('prompt-analysis._evidence', ['e' => $e + ['evidence_kind' => 'chunk'], 'cited' => []])</div>
                @empty
                    <p class="text-xs text-slate-400">Not recorded.</p>
                @endforelse
            </div>
        </section>

        @if ($r['question_block'])
            <section class="rounded-2xl border border-slate-200 bg-white p-5">
                <h3 class="text-sm font-semibold text-slate-800">Question block</h3>
                <pre class="mt-2 whitespace-pre-wrap break-words rounded-lg bg-slate-50 p-3 font-sans text-xs text-slate-700">{{ $r['question_block'] }}</pre>
            </section>
        @endif

        @if ($r['messages'])
            <details class="rounded-2xl border border-slate-200 bg-white p-5">
                <summary class="cursor-pointer text-sm font-semibold text-slate-800">Exact messages sent to the provider ({{ count($r['messages']) }})</summary>
                @foreach ($r['messages'] as $message)
                    <p class="mt-3 text-[11px] font-semibold uppercase tracking-wide text-slate-400">{{ $message['role'] ?? '' }}</p>
                    <pre class="mt-1 max-h-[32rem] overflow-auto whitespace-pre-wrap break-words rounded-lg bg-slate-900 p-3 font-mono text-[11px] leading-relaxed text-slate-100">{{ $message['content'] ?? '' }}</pre>
                @endforeach
            </details>
        @endif

        @if ($r['auxiliary'])
            <details class="rounded-2xl border border-slate-200 bg-white p-5">
                <summary class="cursor-pointer text-sm font-semibold text-slate-800">Auxiliary model calls ({{ count($r['auxiliary']) }})</summary>
                @foreach ($r['auxiliary'] as $call)
                    <p class="mt-3 text-xs font-semibold text-slate-600">{{ $call['purpose'] ?? 'auxiliary' }} · {{ $call['model'] ?? '' }}</p>
                    @foreach ($call['messages'] ?? [] as $message)
                        <pre class="mt-1 whitespace-pre-wrap break-words rounded-lg bg-slate-50 p-2 font-mono text-[11px] text-slate-700">{{ ($message['role'] ?? '').': '.($message['content'] ?? '') }}</pre>
                    @endforeach
                @endforeach
            </details>
        @endif

        <section class="rounded-2xl border border-slate-200 bg-white p-5">
            <h3 class="text-sm font-semibold text-slate-800">Answer</h3>
            <pre class="mt-2 whitespace-pre-wrap break-words font-sans text-sm leading-relaxed text-slate-800">{{ $r['answer'] }}</pre>
        </section>
    </div>
</x-prompt-analysis-shell>
@endsection
