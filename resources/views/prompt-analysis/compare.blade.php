@extends('layouts.main')

@section('content')
@php
    $sides = ['left' => $left, 'right' => $right];
    $name = fn ($r) => ucfirst($r['requested_mode'] ?? 'unknown').' #'.$r['chat']->id;
    $stateStyle = [
        'common' => ['bg-white', 'In both'],
        'changed' => ['bg-amber-50', 'Same source, different text'],
        'left_only' => ['bg-sky-50', 'Only in '.$name($left)],
        'right_only' => ['bg-violet-50', 'Only in '.$name($right)],
    ];
    $count = fn ($rows, $state) => collect($rows)->where('state', $state)->count();
@endphp
<x-prompt-analysis-shell title="Side-by-side comparison" crumb="Compare" :wide="true">
    <div class="space-y-5">
        @if ($warnings)
            <div class="rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
                <p class="font-semibold">Comparison conditions differ</p>
                <ul class="mt-1 list-disc pl-5">@foreach ($warnings as $w)<li>{{ $w }}</li>@endforeach</ul>
            </div>
        @else
            <div class="rounded-2xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-900">
                Same question, history, model and retrieval results were recorded for both answers; the context strategy is the recorded difference.
            </div>
        @endif

        <div class="grid gap-4 lg:grid-cols-2">
            @foreach ($sides as $r)
                <section class="rounded-2xl border border-slate-200 bg-white p-5">
                    <div class="mb-3 flex flex-wrap items-center gap-1.5">
                        <a href="{{ route('prompt-analysis.show', $r['chat']->id) }}" class="font-semibold text-slate-900 hover:text-blue-700">{{ $name($r) }}</a>
                        @include('prompt-analysis._badges', ['requested' => $r['requested_mode'], 'executed' => $r['executed_mode']])
                        <span class="text-[11px] text-slate-400">{{ $r['capture_label'] }}</span>
                    </div>
                    <p class="mb-3 whitespace-pre-wrap break-words text-sm text-slate-700">{{ $r['question'] }}</p>
                    @include('prompt-analysis._metrics', ['r' => $r])
                    <p class="mt-3 text-xs text-slate-500">
                        {{ collect($r['evidence'])->where('evidence_kind', 'chunk')->count() }} chunks ·
                        {{ collect($r['evidence'])->where('evidence_kind', 'provision')->count() }} database provisions ·
                        {{ collect($r['evidence'])->where('evidence_kind', 'subsection')->count() }} subsections ·
                        {{ collect($r['evidence'])->where('evidence_kind', 'cross_reference')->count() }} cross-references ·
                        {{ count($r['omitted']) }} omitted
                    </p>
                </section>
            @endforeach
        </div>

        <section class="rounded-2xl border border-slate-200 bg-white p-5">
            <h3 class="text-sm font-semibold text-slate-800">Answers</h3>
            <p class="mt-0.5 text-xs text-slate-400">
                {{ $answer['identical'] ? 'The answers are identical.' : 'Highlighted sentences appear in only one answer.' }}
                Length and detail are not measures of correctness.
            </p>
            <div class="mt-3 grid gap-4 lg:grid-cols-2">
                @foreach (['left' => $left, 'right' => $right] as $side => $r)
                    <div class="rounded-xl border border-slate-100 p-3 text-sm leading-relaxed text-slate-800">
                        <p class="mb-1 text-[11px] font-semibold uppercase tracking-wide text-slate-400">{{ $name($r) }}</p>
                        @foreach ($answer[$side] as $sentence)
                            <span class="{{ $sentence['shared'] ? '' : ($side === 'left' ? 'bg-sky-100' : 'bg-violet-100') }}">{{ $sentence['text'] }}</span>
                        @endforeach
                    </div>
                @endforeach
            </div>
        </section>

        <section class="rounded-2xl border border-slate-200 bg-white p-5">
            <h3 class="text-sm font-semibold text-slate-800">Legal evidence sent to the model</h3>
            <p class="mt-0.5 text-xs text-slate-400">
                Matched by source record (node or case). In both: {{ $count($evidence, 'common') }} ·
                different text: {{ $count($evidence, 'changed') }} ·
                only {{ $name($left) }}: {{ $count($evidence, 'left_only') }} ·
                only {{ $name($right) }}: {{ $count($evidence, 'right_only') }}.
                "Different text" usually means an index chunk on one side and the current database provision on the other.
            </p>
            <div class="mt-3 space-y-2">
                @foreach ($evidence as $row)
                    <div class="grid gap-3 rounded-xl border border-slate-100 p-3 lg:grid-cols-2 {{ $stateStyle[$row['state']][0] }}">
                        <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-500 lg:col-span-2">{{ $stateStyle[$row['state']][1] }} · {{ $row['key'] }}</p>
                        @foreach (['left', 'right'] as $side)
                            <div class="min-w-0">
                                @if ($row[$side])
                                    @include('prompt-analysis._evidence', ['e' => $row[$side], 'cited' => $sides[$side]['citations']])
                                @else
                                    <p class="text-xs italic text-slate-400">Not supplied to this answer.</p>
                                @endif
                            </div>
                        @endforeach
                    </div>
                @endforeach
            </div>
        </section>

        <section class="rounded-2xl border border-slate-200 bg-white p-5">
            <h3 class="text-sm font-semibold text-slate-800">Removed or truncated evidence</h3>
            <div class="mt-2 grid gap-4 text-xs lg:grid-cols-2">
                @foreach ($sides as $r)
                    <div>
                        <p class="font-semibold text-slate-600">{{ $name($r) }}</p>
                        @forelse ($r['omitted'] as $o)
                            <p class="text-amber-800">Omitted ({{ $o['reason'] ?? 'budget' }}): {{ $o['node_id'] ?? ($o['case_law_id'] ?? 'source') }}</p>
                        @empty
                            <p class="text-slate-400">Nothing omitted.</p>
                        @endforelse
                    </div>
                @endforeach
            </div>
        </section>

        <section class="rounded-2xl border border-slate-200 bg-white p-5">
            <h3 class="text-sm font-semibold text-slate-800">Retrieved chunks (before expansion)</h3>
            <p class="mt-0.5 text-xs text-slate-400">In both: {{ $count($retrieved, 'common') }} · only {{ $name($left) }}: {{ $count($retrieved, 'left_only') }} · only {{ $name($right) }}: {{ $count($retrieved, 'right_only') }}</p>
            <div class="mt-3 space-y-2">
                @forelse ($retrieved as $row)
                    <div class="rounded-xl border border-slate-100 p-3 {{ $stateStyle[$row['state']][0] }}">
                        <p class="mb-1 text-[11px] font-semibold uppercase tracking-wide text-slate-500">{{ $stateStyle[$row['state']][1] }}</p>
                        @include('prompt-analysis._evidence', ['e' => ($row['left'] ?? $row['right']) + ['evidence_kind' => 'chunk'], 'cited' => []])
                    </div>
                @empty
                    <p class="text-xs text-slate-400">Retrieved chunks were not recorded for these answers.</p>
                @endforelse
            </div>
        </section>
    </div>
</x-prompt-analysis-shell>
@endsection
