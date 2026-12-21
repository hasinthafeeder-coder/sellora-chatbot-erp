import Alpine from 'alpinejs';

/**
 * Minimal workspace JavaScript.
 * Alpine is for local interaction only — not a SPA or domain layer.
 */

const FOCUSABLE_SELECTOR =
    'button:not([disabled]), [href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

function focusableWithin(container) {
    if (!container) {
        return [];
    }

    return [...container.querySelectorAll(FOCUSABLE_SELECTOR)].filter((el) => {
        if (el.getAttribute('aria-hidden') === 'true') {
            return false;
        }

        return el.offsetWidth > 0 || el.offsetHeight > 0 || el.getClientRects().length > 0;
    });
}

function isUsableFocusTarget(el) {
    if (!el || typeof el.focus !== 'function' || !document.contains(el)) {
        return false;
    }

    if (el.disabled || el.getAttribute('aria-hidden') === 'true') {
        return false;
    }

    const style = window.getComputedStyle(el);
    if (style.visibility === 'hidden' || style.display === 'none') {
        return false;
    }

    return true;
}

document.addEventListener('alpine:init', () => {
    Alpine.data('appShell', (storageKey = 'sellora.sidebarCollapsed') => ({
        mobileOpen: false,
        collapsed: false,
        storageKey,

        init() {
            try {
                this.collapsed =
                    window.localStorage.getItem(this.storageKey) === '1';
            } catch {
                this.collapsed = false;
            }

            this.$watch('collapsed', (value) => {
                try {
                    window.localStorage.setItem(
                        this.storageKey,
                        value ? '1' : '0',
                    );
                } catch {
                    // Ignore storage failures (private mode, etc.)
                }
            });

            this.$watch('mobileOpen', (open) => {
                document.body.style.overflow = open ? 'hidden' : '';
            });
        },

        openMobile() {
            this.mobileOpen = true;
            this.$nextTick(() => {
                const drawer = this.$refs.mobileDrawer;
                const focusable = focusableWithin(drawer)[0];
                focusable?.focus();
            });
        },

        closeMobile() {
            this.mobileOpen = false;
            this.$nextTick(() => {
                const trigger = this.$refs.mobileMenuTrigger;
                if (isUsableFocusTarget(trigger)) {
                    trigger.focus();
                }
            });
        },

        toggleCollapsed() {
            this.collapsed = !this.collapsed;
        },

        onShellKeydown(event) {
            if (!this.mobileOpen) {
                return;
            }

            if (event.key === 'Escape') {
                event.preventDefault();
                this.closeMobile();
                return;
            }

            if (event.key !== 'Tab') {
                return;
            }

            const drawer = this.$refs.mobileDrawer;
            if (!drawer) {
                return;
            }

            const items = focusableWithin(drawer);

            if (items.length === 0) {
                return;
            }

            const first = items[0];
            const last = items[items.length - 1];

            if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        },
    }));

    Alpine.data('dropdown', () => ({
        open: false,

        toggle() {
            this.open = !this.open;
        },

        close() {
            this.open = false;
        },
    }));

    Alpine.data('dialog', () => ({
        open: false,
        _triggerEl: null,

        init() {
            this.$watch('open', (isOpen) => {
                document.body.style.overflow = isOpen ? 'hidden' : '';

                if (isOpen) {
                    this.$nextTick(() => this.focusInitial());
                } else {
                    this.restoreFocus();
                }
            });
        },

        show() {
            const active = document.activeElement;
            this._triggerEl =
                active &&
                active !== document.body &&
                !this.$refs.dialogRoot?.contains(active)
                    ? active
                    : null;

            this.open = true;
        },

        hide() {
            this.open = false;
        },

        focusInitial() {
            const panel = this.$refs.dialogPanel;
            const root = this.$refs.dialogRoot;
            const scope = panel ?? root;
            if (!scope) {
                return;
            }

            if (root?.contains(document.activeElement) && document.activeElement !== root) {
                return;
            }

            const designated = scope.querySelector('[data-dialog-initial-focus]');
            if (designated && isUsableFocusTarget(designated)) {
                designated.focus();
                return;
            }

            const first = focusableWithin(scope)[0];
            if (first) {
                first.focus();
                return;
            }

            if (typeof scope.focus === 'function') {
                scope.focus();
            }
        },

        restoreFocus() {
            const trigger = this._triggerEl;
            this._triggerEl = null;

            if (isUsableFocusTarget(trigger)) {
                trigger.focus();
            }
        },

        onWindowKeydown(event) {
            if (!this.open) {
                return;
            }

            if (event.key === 'Escape') {
                event.preventDefault();
                this.hide();
                return;
            }

            if (event.key !== 'Tab') {
                return;
            }

            const root = this.$refs.dialogRoot;
            if (!root) {
                return;
            }

            const items = focusableWithin(root);

            if (items.length === 0) {
                event.preventDefault();
                root.focus();
                return;
            }

            const first = items[0];
            const last = items[items.length - 1];
            const active = document.activeElement;

            if (!root.contains(active)) {
                event.preventDefault();
                (event.shiftKey ? last : first).focus();
                return;
            }

            if (event.shiftKey && active === first) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && active === last) {
                event.preventDefault();
                first.focus();
            }
        },
    }));

    Alpine.data('flashToast', (durationMs = 4000) => ({
        visible: true,

        init() {
            window.setTimeout(() => {
                this.visible = false;
            }, durationMs);
        },

        dismiss() {
            this.visible = false;
        },
    }));

    /**
     * Top-bar workspace search. Display only: the server scopes results to the
     * active business and to the types the user may view; this component just
     * debounces the request, renders groups and handles keyboard navigation.
     */
    Alpine.data('workspaceSearch', (endpoint, debounceMs = 250, minLength = 2) => ({
        endpoint,
        query: '',
        open: false,
        loading: false,
        error: false,
        groups: [],
        activeIndex: -1,
        _timer: null,
        _controller: null,
        _requestId: 0,

        get trimmed() {
            return this.query.trim();
        },

        get tooShort() {
            return this.trimmed.length < minLength;
        },

        get items() {
            return this.groups.flatMap((group) => group.items);
        },

        get hasResults() {
            return this.items.length > 0;
        },

        get status() {
            if (this.loading) return 'Searching…';
            if (this.error) return 'Search is unavailable right now. Try again.';
            if (this.tooShort) return `Type at least ${minLength} characters to search.`;
            if (!this.hasResults) return `No results for “${this.trimmed}”.`;

            return `${this.items.length} result${this.items.length === 1 ? '' : 's'} found.`;
        },

        optionId(item) {
            const group = this.groups.find((candidate) => candidate.items.includes(item));

            return `workspace-search-${group ? group.key : 'item'}-${item.id}`;
        },

        isActive(item) {
            return this.activeIndex >= 0 && this.items[this.activeIndex] === item;
        },

        get activeDescendant() {
            const item = this.items[this.activeIndex];

            return item ? this.optionId(item) : null;
        },

        onInput() {
            this.open = true;
            this.activeIndex = -1;
            window.clearTimeout(this._timer);

            if (this._controller) {
                this._controller.abort();
                this._controller = null;
            }

            this._requestId += 1;
            this.error = false;

            if (this.tooShort) {
                this.groups = [];
                this.loading = false;

                return;
            }

            this.loading = true;
            this._timer = window.setTimeout(() => this.fetchResults(), debounceMs);
        },

        async fetchResults() {
            const requestId = this._requestId;
            const controller = new AbortController();
            this._controller = controller;

            try {
                const url = `${this.endpoint}?${new URLSearchParams({ q: this.trimmed })}`;
                const response = await fetch(url, {
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'same-origin',
                    signal: controller.signal,
                });

                if (!response.ok) {
                    throw new Error(`Search failed (${response.status})`);
                }

                const payload = await response.json();

                if (requestId !== this._requestId) return;

                this.groups = Array.isArray(payload.groups) ? payload.groups : [];
                this.error = false;
            } catch (exception) {
                if (exception && exception.name === 'AbortError') return;
                if (requestId !== this._requestId) return;

                this.groups = [];
                this.error = true;
            } finally {
                if (requestId === this._requestId) {
                    this.loading = false;
                    this._controller = null;
                }
            }
        },

        openPanel() {
            if (this.trimmed.length > 0) {
                this.open = true;
            }
        },

        close() {
            this.open = false;
            this.activeIndex = -1;
        },

        clear() {
            this.query = '';
            this.groups = [];
            this.error = false;
            this.loading = false;
            this._requestId += 1;
            window.clearTimeout(this._timer);

            if (this._controller) {
                this._controller.abort();
                this._controller = null;
            }

            this.close();
            this.$refs.input?.focus();
        },

        onEscape() {
            if (this.open) {
                this.close();
            } else if (this.query !== '') {
                this.clear();
            }
        },

        move(delta) {
            const count = this.items.length;

            if (!this.open) {
                this.openPanel();
            }

            if (count === 0) return;

            if (this.activeIndex === -1) {
                this.activeIndex = delta > 0 ? 0 : count - 1;
            } else {
                this.activeIndex = (this.activeIndex + delta + count) % count;
            }

            this.$nextTick(() => {
                document.getElementById(this.activeDescendant)?.scrollIntoView({ block: 'nearest' });
            });
        },

        onEnter(event) {
            const item = this.items[this.activeIndex];

            if (item) {
                event.preventDefault();
                window.location.assign(item.url);
            } else if (this.items.length > 0 && !this.loading) {
                event.preventDefault();
                window.location.assign(this.items[0].url);
            } else {
                event.preventDefault();
            }
        },
    }));

    /**
     * Draft order line editor. Estimated totals are display-only;
     * the server recalculates prices from the catalog on submit.
     */
    Alpine.data('orderDraftForm', (variants, initialLines, currency) => ({
        variants,
        currency,
        lines: initialLines.length
            ? initialLines
            : [{ product_variant_id: '', quantity: 1 }],

        addLine() {
            this.lines.push({ product_variant_id: '', quantity: 1 });
        },

        removeLine(index) {
            if (this.lines.length === 1) {
                return;
            }

            this.lines.splice(index, 1);
        },

        linePrice(line) {
            const match = this.variants.find(
                (variant) => String(variant.id) === String(line.product_variant_id),
            );

            return match ? match.price : null;
        },

        estimatedTotal() {
            let cents = 0;

            for (const line of this.lines) {
                const price = this.linePrice(line);

                if (!price) {
                    continue;
                }

                const qty = Number(line.quantity) || 0;
                const [whole, frac = '00'] = String(price).split('.');
                const priceCents =
                    Number(whole) * 100 + Number((frac + '00').slice(0, 2));
                cents += priceCents * qty;
            }

            // Integer cents → decimal string (no binary float division).
            const sign = cents < 0 ? '-' : '';
            const abs = Math.abs(cents);
            const whole = Math.floor(abs / 100);
            const frac = String(abs % 100).padStart(2, '0');

            return `${sign}${whole}.${frac}`;
        },

        formatMoney(amount) {
            if (amount === null || amount === undefined) {
                return '—';
            }

            const raw = String(amount).trim();
            const match = raw.match(/^(-?)(\d+)(?:\.(\d+))?$/);

            if (!match) {
                return `${this.currency} ${raw}`;
            }

            const [, sign, whole, frac = ''] = match;
            const fraction = (frac + '00').slice(0, 2);
            const grouped = whole.replace(/\B(?=(\d{3})+(?!\d))/g, ',');

            return `${this.currency} ${sign}${grouped}.${fraction}`;
        },
    }));

    /**
     * Purchase draft form — unit_cost is entered (purchase cost ≠ selling price).
     * Server re-validates money with fixed-precision decimals.
     */
    Alpine.data('purchaseDraftForm', (variants, initialLines, currency) => ({
        variants,
        currency,
        lines: initialLines.length
            ? initialLines
            : [{ product_variant_id: '', quantity: 1, unit_cost: '' }],

        addLine() {
            this.lines.push({ product_variant_id: '', quantity: 1, unit_cost: '' });
        },

        removeLine(index) {
            if (this.lines.length === 1) {
                return;
            }

            this.lines.splice(index, 1);
        },

        suggestCost(line) {
            if (line.unit_cost !== '' && line.unit_cost !== null) {
                return;
            }

            const match = this.variants.find(
                (variant) => String(variant.id) === String(line.product_variant_id),
            );

            if (match?.cost_price) {
                line.unit_cost = String(match.cost_price);
            }
        },

        estimatedTotal() {
            let cents = 0;

            for (const line of this.lines) {
                const cost = String(line.unit_cost || '').trim();

                if (!cost || !/^-?\d+(?:\.\d+)?$/.test(cost)) {
                    continue;
                }

                const qty = Number(line.quantity) || 0;
                const [whole, frac = '00'] = cost.split('.');
                const costCents =
                    Number(whole) * 100 + Number((frac + '00').slice(0, 2));
                cents += costCents * qty;
            }

            const sign = cents < 0 ? '-' : '';
            const abs = Math.abs(cents);
            const whole = Math.floor(abs / 100);
            const frac = String(abs % 100).padStart(2, '0');

            return `${sign}${whole}.${frac}`;
        },

        formatMoney(amount) {
            if (amount === null || amount === undefined) {
                return '—';
            }

            const raw = String(amount).trim();
            const match = raw.match(/^(-?)(\d+)(?:\.(\d+))?$/);

            if (!match) {
                return `${this.currency} ${raw}`;
            }

            const [, sign, whole, frac = ''] = match;
            const fraction = (frac + '00').slice(0, 2);
            const grouped = whole.replace(/\B(?=(\d{3})+(?!\d))/g, ',');

            return `${this.currency} ${sign}${grouped}.${fraction}`;
        },
    }));

    Alpine.data('salesProofChat', () => ({
        conversationId: null,
        messages: [],
        input: '',
        booting: true,
        sending: false,
        error: null,

        async init() {
            await this.startConversation();
        },

        csrfToken() {
            return (
                document
                    .querySelector('meta[name="csrf-token"]')
                    ?.getAttribute('content') ?? ''
            );
        },

        businessHeaders() {
            const businessId = document
                .querySelector('meta[name="sellora-business-id"]')
                ?.getAttribute('content');

            const headers = {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': this.csrfToken(),
            };

            if (businessId) {
                headers['X-Business-Id'] = businessId;
            }

            return headers;
        },

        async startConversation() {
            this.booting = true;
            this.error = null;

            try {
                const response = await fetch('/api/chat/conversations', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: this.businessHeaders(),
                    body: JSON.stringify({}),
                });

                if (!response.ok) {
                    throw new Error(await this.readError(response, 'Could not start a test conversation.'));
                }

                const data = await response.json();
                this.conversationId = data.id;
                this.messages = data.messages ?? [];
            } catch (err) {
                this.error =
                    err instanceof Error
                        ? err.message
                        : 'Could not start a test conversation.';
            } finally {
                this.booting = false;
            }
        },

        async sendMessage() {
            const text = this.input.trim();
            if (!text || this.conversationId === null || this.sending) {
                return;
            }

            this.sending = true;
            this.error = null;

            const optimisticId = -Date.now();
            const optimisticCustomer = {
                id: optimisticId,
                conversation_id: this.conversationId,
                role: 'customer',
                content: text,
                created_at: new Date().toISOString(),
            };

            this.messages = [...this.messages, optimisticCustomer];
            this.input = '';
            this.scrollToBottom();

            try {
                const sendResponse = await fetch(
                    `/api/chat/conversations/${this.conversationId}/messages`,
                    {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: this.businessHeaders(),
                        body: JSON.stringify({ message: text }),
                    },
                );

                if (!sendResponse.ok) {
                    throw new Error(
                        await this.readError(sendResponse, 'Failed to send message.'),
                    );
                }

                const conversationResponse = await fetch(
                    `/api/chat/conversations/${this.conversationId}`,
                    {
                        method: 'GET',
                        credentials: 'same-origin',
                        headers: this.businessHeaders(),
                    },
                );

                if (conversationResponse.ok) {
                    const conversation = await conversationResponse.json();
                    this.messages = conversation.messages ?? this.messages;
                }
            } catch (err) {
                this.error =
                    err instanceof Error ? err.message : 'Failed to send message.';

                try {
                    const conversationResponse = await fetch(
                        `/api/chat/conversations/${this.conversationId}`,
                        {
                            method: 'GET',
                            credentials: 'same-origin',
                            headers: this.businessHeaders(),
                        },
                    );

                    if (conversationResponse.ok) {
                        const conversation = await conversationResponse.json();
                        this.messages = conversation.messages ?? [];
                    } else {
                        this.messages = this.messages.filter(
                            (message) => message.id !== optimisticId,
                        );
                    }
                } catch {
                    this.messages = this.messages.filter(
                        (message) => message.id !== optimisticId,
                    );
                }
            } finally {
                this.sending = false;
                this.scrollToBottom();
            }
        },

        async readError(response, fallback) {
            try {
                const data = await response.json();
                if (data?.error) {
                    return `${data.message ?? fallback} ${data.error}`;
                }
                if (data?.message) {
                    return data.message;
                }
            } catch {
                // Ignore JSON parse failures.
            }

            return fallback;
        },

        scrollToBottom() {
            this.$nextTick(() => {
                this.$refs.bottom?.scrollIntoView({ behavior: 'smooth' });
            });
        },
    }));
});

window.Alpine = Alpine;
Alpine.start();
