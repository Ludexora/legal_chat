@extends('layouts.main')

@section('content')
    @include('chat.chat')
@endsection

@push('scripts')
<script>
    if (typeof marked !== 'undefined') {
        marked.setOptions({ breaks: true });
    }

    function chatInterface({ initialChats, storeUrl, csrfToken, initialSessionId, initialError }) {
        return {
            chats: initialChats ?? [],
            draftMessage: '',
            loading: false,
            errorMessage: initialError ?? '',
            currentSessionId: initialSessionId ?? '',
            contextMode: 'light',

            init() {
                try {
                    this.contextMode = localStorage.getItem('ludexora-context-mode') === 'advanced' ? 'advanced' : 'light';
                } catch {}
                this.scrollToBottom();
                this.$watch('draftMessage', () => this.autoGrow());
            },

            get isNewChat() {
                return this.chats.length === 0 && !this.loading;
            },

            // Short note on what evidence really reached the model (requested mode is shown separately).
            contextNote(chat) {
                if (chat.route === 'structural') return 'Database count';
                if (chat.context_status === 'no_evidence') return 'No relevant evidence found';
                if (chat.executed_mode === 'advanced_fallback') return 'Expansion failed: used retrieved chunks';
                if (chat.executed_mode === 'advanced_partial') return 'Partial expansion';
                if (chat.context_status === 'reduced') return 'Evidence trimmed to fit';
                // Rows saved before executed_mode existed.
                if (['fallback', 'partial'].includes(chat.context_status)) return 'Reduced evidence';
                if (chat.context_status === 'indexed_only') return 'Indexed evidence only';
                return '';
            },

            setContextMode(mode) {
                this.contextMode = mode;
                try {
                    localStorage.setItem('ludexora-context-mode', mode);
                } catch {}
            },

            autoGrow() {
                this.$nextTick(() => {
                    const el = this.$refs.messageInput;
                    if (!el) return;
                    el.style.height = 'auto';
                    el.style.height = `${Math.min(el.scrollHeight, 192)}px`;
                });
            },

            async submitMessage() {
                const message = this.draftMessage.trim();
                if (!message || this.loading) return;

                // Optimistic: show user message immediately
                const idx = this.chats.length;
                const selectedMode = this.contextMode;
                this.chats.push({ user_message: message, ai_response: '', typing: false, context_mode: selectedMode });
                this.draftMessage = '';
                if (this.$refs.messageInput) this.$refs.messageInput.style.height = 'auto';
                this.loading = true;
                this.errorMessage = '';
                this.scrollToBottom();

                const formData = new FormData();
                formData.append('message', message);
                formData.append('session_id', this.currentSessionId);
                formData.append('context_mode', selectedMode);

                const controller = new AbortController();
                const timeoutId = setTimeout(() => controller.abort(), 90000);

                try {
                    const res = await fetch(storeUrl, {
                        method: 'POST',
                        headers: {
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': csrfToken,
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                        body: formData,
                        signal: controller.signal,
                    });

                    clearTimeout(timeoutId);

                    const data = await res.json().catch(() => ({}));
                    if (data.session_id) this.currentSessionId = data.session_id;
                    if (!res.ok) {
                        const error = new Error(data.message || 'Could not get a response. Please try again.');
                        error.userMessage = res.status === 503 && data.message ? data.message : null;
                        throw error;
                    }

                    this.chats[idx].context_mode = data.context_mode;
                    this.chats[idx].executed_mode = data.executed_mode;
                    this.chats[idx].route = data.route;
                    this.chats[idx].context_status = data.context_status;
                    this.chats[idx].sources = data.sources ?? [];
                    this.chats[idx].context_items = data.context_items;
                    this.chats[idx].elapsed_ms = data.elapsed_ms;

                    this.loading = false;

                    // Animate reply character by character
                    this.chats[idx].typing = true;
                    await this.typeText(idx, data.ai_response ?? '');
                    this.chats[idx].typing = false;

                } catch (e) {
                    clearTimeout(timeoutId);
                    this.loading = false;
                    this.chats.splice(idx, 1);
                    if (e.name === 'AbortError') {
                        this.errorMessage = 'The request timed out. The server is taking too long — please try again.';
                    } else if (e.userMessage) {
                        this.errorMessage = e.userMessage;
                    } else {
                        this.errorMessage = 'Could not get a response. Please try again.';
                    }
                }
            },

            async typeText(idx, fullText) {
                if (!fullText) return;
                const len = fullText.length;
                // Aim for ~2 s total animation regardless of response length
                const charsPerFrame = Math.max(1, Math.ceil(len / 120));
                let pos = 0;
                return new Promise(resolve => {
                    const tick = () => {
                        pos = Math.min(pos + charsPerFrame, len);
                        this.chats[idx].ai_response = fullText.slice(0, pos);
                        this.scrollToBottom();
                        if (pos < len) {
                            requestAnimationFrame(tick);
                        } else {
                            resolve();
                        }
                    };
                    requestAnimationFrame(tick);
                });
            },

            renderResponse(chat) {
                if (!chat.ai_response && !chat.typing) return '';
                if (chat.typing) {
                    // Raw escaped text + blinking cursor while animating
                    const escaped = chat.ai_response
                        .replace(/&/g, '&amp;')
                        .replace(/</g, '&lt;')
                        .replace(/>/g, '&gt;');
                    return `<span style="white-space:pre-wrap">${escaped}</span><span class="lx-typing-cursor"></span>`;
                }
                // Full markdown render once animation is done
                if (typeof marked !== 'undefined') return marked.parse(chat.ai_response);
                return chat.ai_response
                    .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
                    .replace(/\n/g, '<br>');
            },

            scrollToBottom() {
                this.$nextTick(() => {
                    if (this.$refs.chatWindow) {
                        this.$refs.chatWindow.scrollTop = this.$refs.chatWindow.scrollHeight;
                    }
                });
            },
        };
    }
</script>
@endpush
