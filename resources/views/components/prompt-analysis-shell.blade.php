@props(['title', 'crumb' => null, 'wide' => false])
{{-- Shared page frame for Prompt Analysis pages. --}}
<div class="absolute inset-0 flex min-h-0 flex-col overflow-hidden bg-slate-50">
    <section class="relative shrink-0 overflow-hidden px-4 py-6 text-white lg:px-12"
             style="background: linear-gradient(135deg, #050D1A 0%, #0B1729 50%, #1A3A5C 100%);">
        <div class="relative">
            <p class="text-sm font-medium text-blue-300/70">
                <a href="{{ route('prompt-analysis.index') }}" class="hover:text-blue-200">Prompt Analysis</a>
                @if ($crumb)<span class="px-1 text-blue-400/40">/</span>{{ $crumb }}@endif
            </p>
            <h2 class="lx-brand mt-2 text-2xl font-700 lg:text-3xl">{{ $title }}</h2>
            <p class="mt-1 max-w-3xl text-sm text-blue-100/60">
                Research view of the exact prompts sent to the model. Larger context or longer answers are not, by themselves, evidence of higher accuracy.
            </p>
        </div>
    </section>
    <div class="min-h-0 flex-1 overflow-y-auto">
        <div class="mx-auto w-full {{ $wide ? 'max-w-7xl' : 'max-w-5xl' }} px-4 py-6 lg:px-6">
            @if ($errors->any())
                <div class="mb-4 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-800">{{ $errors->first() }}</div>
            @endif
            {{ $slot }}
        </div>
    </div>
</div>
