@extends('layouts.main')

@section('content')
<x-prompt-analysis-shell title="Prompt Analysis">
    <div class="mb-4 flex flex-wrap items-center gap-2 text-sm">
        @foreach (['' => 'All modes', 'light' => 'Light', 'advanced' => 'Advanced'] as $value => $label)
            <a href="{{ route('prompt-analysis.index', array_filter(['mode' => $value, 'captured' => $filters['captured'] ?? null], fn ($v) => $v !== null && $v !== '')) }}"
               class="rounded-full px-3 py-1 {{ ($filters['mode'] ?? '') === $value ? 'bg-slate-900 text-white' : 'bg-white text-slate-600 ring-1 ring-slate-200 hover:bg-slate-100' }}">{{ $label }}</a>
        @endforeach
        <span class="mx-1 text-slate-300">|</span>
        @foreach (['' => 'Any capture', '1' => 'Prompt stored', '0' => 'No stored prompt'] as $value => $label)
            <a href="{{ route('prompt-analysis.index', array_filter(['mode' => $filters['mode'] ?? null, 'captured' => $value], fn ($v) => $v !== null && $v !== '')) }}"
               class="rounded-full px-3 py-1 {{ (string) ($filters['captured'] ?? '') === $value ? 'bg-slate-900 text-white' : 'bg-white text-slate-600 ring-1 ring-slate-200 hover:bg-slate-100' }}">{{ $label }}</a>
        @endforeach
    </div>

    @if ($chats->isEmpty())
        <div class="rounded-2xl border border-slate-200 bg-white p-8 text-center text-slate-500">No saved answers match this filter.</div>
    @else
        <form method="GET" action="{{ route('prompt-analysis.compare') }}"
              x-data="{ picked: [] }" class="space-y-3">
            <div class="sticky top-0 z-10 flex items-center justify-between rounded-xl bg-white/95 p-3 text-sm shadow-sm ring-1 ring-slate-200 backdrop-blur">
                <span class="text-slate-600">Select two answers to compare side by side (<span x-text="picked.length">0</span>/2).</span>
                <button type="submit" :disabled="picked.length !== 2"
                        class="rounded-lg bg-slate-900 px-3 py-1.5 font-medium text-white disabled:cursor-not-allowed disabled:opacity-40">Compare</button>
            </div>
            <div class="overflow-hidden rounded-2xl border border-slate-200 bg-white">
                <table class="w-full text-left text-sm">
                    <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-400">
                        <tr><th class="w-10 p-3"></th><th class="p-3">Question</th><th class="p-3">Mode</th><th class="p-3">Prompt</th><th class="p-3">Saved</th></tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($chats as $chat)
                            @php $capture = $chat->prompt_metadata['capture'] ?? null; @endphp
                            <tr class="hover:bg-slate-50">
                                <td class="p-3"><input type="checkbox" name="ids[]" value="{{ $chat->id }}" x-model="picked"
                                       :disabled="picked.length >= 2 && ! picked.includes('{{ $chat->id }}')" class="rounded border-slate-300"></td>
                                <td class="p-3">
                                    <a href="{{ route('prompt-analysis.show', $chat->id) }}" class="font-medium text-slate-800 hover:text-blue-700">{{ \Illuminate\Support\Str::limit($chat->user_message, 110) }}</a>
                                    @if ($chat->comparison_of_chat_id)
                                        <span class="ml-1 rounded bg-blue-50 px-1.5 py-0.5 text-[11px] text-blue-700">comparison run of #{{ $chat->comparison_of_chat_id }}</span>
                                    @elseif ($chat->comparison_group)
                                        <span class="ml-1 rounded bg-blue-50 px-1.5 py-0.5 text-[11px] text-blue-700">has comparison</span>
                                    @endif
                                </td>
                                <td class="p-3">@include('prompt-analysis._badges', ['requested' => $chat->context_mode, 'executed' => $chat->prompt_metadata['executed_mode'] ?? null])</td>
                                <td class="p-3 text-xs {{ $chat->llm_prompt_messages ? 'text-emerald-700' : 'text-slate-400' }}">
                                    {{ $chat->llm_prompt_messages ? 'stored' : ($capture ? str_replace('_', ' ', $capture) : 'not captured') }}
                                </td>
                                <td class="whitespace-nowrap p-3 text-xs text-slate-500">{{ $chat->created_at?->format('Y-m-d H:i') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </form>
        <div class="mt-4">{{ $chats->links() }}</div>
    @endif
</x-prompt-analysis-shell>
@endsection
