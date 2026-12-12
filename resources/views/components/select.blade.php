@props([
    'label', 'options' => [], 'groups' => [], 'name' => '', 'value' => '', 'selectedLabel' => '', 'searchModel' => null,
    'placeholder' => 'Selecione uma opção', 'searchable' => false, 'searchSource' => null,
    'disabled' => false, 'required' => false, 'invalid' => false, 'error' => '', 'openOnMount' => false,
    'empty' => 'Nenhuma opção encontrada.',
    'searchUnavailable' => false, 'searchRetry' => null, 'searchTarget' => null,
    'icon' => null, 'optionIcons' => [], 'creatable' => false, 'maxLength' => 5000,
])

@php($selectId = $attributes->get('id') ?? 'select-'.md5($name.$label.$attributes->wire('model')->value()))

<flux:field class="w-full min-w-0" :wire:key="($attributes->get('wire:key') ?? $selectId).'-'.md5((string) $value)">
    <flux:label :for="$selectId" :required="$required" :class="$disabled ? '' : 'opacity-100!'">{{ $label }}</flux:label>
    <div
        {{ $attributes->whereStartsWith(['wire:model', 'x-model']) }}
        {{ $attributes->only('class')->class('relative w-full min-w-0') }}
        x-data="{
        value: String(@js((string) $value)),
        openOnMount: @js($openOnMount),
        query: '',
        searchSource: @js($searchSource),
        remoteOptions: [],
        selectedOption: { value: String(@js((string) $value)), label: @js($selectedLabel ?: ($options[$value] ?? '')) },
        remoteLoading: false,
        remoteError: false,
        remoteHasMore: false,
        remoteIncomplete: false,
        remoteSequence: 0,
        remoteTimer: null,
        open: false,
        upwards: false,
        panelStyle: '',
        listMaxHeight: '15rem',
        repositionHandler: null,
        activeValue: '',
        missing: false,
        errorCleared: false,
        labelOverflows: false,
        labelScrollDistance: '0px',
        labelResizeObserver: null,
        optionsRevision: 0,
        optionsObserver: null,

        init() {
            if (this.searchSource) this.$watch('query', () => this.queueRemoteSearch());
            this.$watch('value', () => {
                this.missing = false;
                this.errorCleared = true;
                if (!this.open) this.close(false);
                this.measureLabel();
                this.syncNativeValue();
            });
            this.$nextTick(() => {
                const owner = document.documentElement;
                if (owner.dataset.selectRefocus === this.$refs.trigger?.id) {
                    delete owner.dataset.selectRefocus;
                    if (document.activeElement === document.body) this.$refs.trigger.focus({ preventScroll: true });
                }
                this.optionsObserver = new MutationObserver(() => {
                    this.optionsRevision++;
                    const options = this.options();
                    if (!options.some(option => option.dataset.value === this.activeValue)) {
                        this.activeValue = options.find(option => option.dataset.value === String(this.value))?.dataset.value
                            ?? '';
                    }
                    this.measureLabel();
                });
                if (!this.listElement()) return;
                this.optionsObserver.observe(this.listElement(), {
                    childList: true,
                    subtree: true,
                    attributes: true,
                    attributeFilter: ['data-value', 'data-label', 'disabled'],
                });

                this.labelResizeObserver = new ResizeObserver(() => this.measureLabel());
                this.labelResizeObserver.observe(this.$refs.labelViewport);
                this.labelResizeObserver.observe(this.$refs.labelText);
                this.measureLabel();
                this.syncNativeValue();
                if (this.openOnMount) this.show(true);
            });
        },

        destroy() {
            clearTimeout(this.remoteTimer);
            this.remoteSequence++;
            this.detachPositionListeners();
            try { this.$refs.panel?.hidePopover?.(); } catch {}
            this.optionsObserver?.disconnect();
            this.labelResizeObserver?.disconnect();
        },

        positionPanel() {
            const trigger = this.$refs.trigger;
            if (!trigger) return;
            const rect = trigger.getBoundingClientRect();
            const gap = 4;
            const margin = 12;
            const viewportHeight = window.innerHeight;
            const viewportWidth = window.innerWidth;
            const spaceBelow = Math.max(0, viewportHeight - rect.bottom - margin - gap);
            const spaceAbove = Math.max(0, rect.top - margin - gap);
            const searchHeight = this.$refs.search ? this.$refs.search.offsetHeight + 8 : 0;
            this.upwards = spaceBelow < 260 && spaceAbove > spaceBelow;
            const available = this.upwards ? spaceAbove : spaceBelow;
            const maxList = Math.max(120, Math.min(280, available - searchHeight - 12));
            this.listMaxHeight = `${maxList}px`;
            const width = Math.min(rect.width, viewportWidth - 16);
            const left = Math.max(8, Math.min(rect.left, viewportWidth - width - 8));
            if (this.upwards) {
                const bottom = Math.max(margin, viewportHeight - rect.top + gap);
                this.panelStyle = `position: fixed; left: ${left}px; width: ${width}px; bottom: ${bottom}px; top: auto;`;
            } else {
                const top = Math.max(margin, rect.bottom + gap);
                this.panelStyle = `position: fixed; left: ${left}px; width: ${width}px; top: ${top}px; bottom: auto;`;
            }
        },

        attachPositionListeners() {
            this.detachPositionListeners();
            this.repositionHandler = () => {
                if (this.open) this.positionPanel();
            };
            window.addEventListener('resize', this.repositionHandler, { passive: true });
            window.addEventListener('scroll', this.repositionHandler, { passive: true, capture: true });
        },

        detachPositionListeners() {
            if (!this.repositionHandler) return;
            window.removeEventListener('resize', this.repositionHandler);
            window.removeEventListener('scroll', this.repositionHandler, { capture: true });
            this.repositionHandler = null;
        },

        syncNativeValue() {
            if (this.searchSource) this.$nextTick(() => {
                if (this.$refs.native) this.$refs.native.value = String(this.value);
            });
        },

        measureLabel() {
            this.$nextTick(() => {
                const viewport = this.$refs.labelViewport;
                const text = this.$refs.labelText;

                if (!viewport || !text) return;

                const range = document.createRange();
                range.selectNodeContents(text);

                const textBounds = range.getBoundingClientRect();
                const distance = Math.ceil(Math.max(0, textBounds.width - viewport.clientWidth));

                this.labelOverflows = distance > 1;
                this.labelScrollDistance = `-${distance}px`;
            });
        },

        normalize(text) {
            return text.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLocaleLowerCase('pt-BR');
        },

        queueRemoteSearch() {
            clearTimeout(this.remoteTimer);
            const sequence = ++this.remoteSequence;
            const term = this.query.trim();
            this.remoteError = false;
            this.remoteHasMore = false;
            this.remoteIncomplete = false;
            this.remoteOptions = [];
            this.remoteLoading = true;
            this.remoteTimer = setTimeout(() => this.searchRemoteOptions(term, sequence), 350);
        },

        async searchRemoteOptions(term, sequence) {
            try {
                const result = await this.$wire.searchSelectOptions(this.searchSource, term);
                if (sequence !== this.remoteSequence || !this.$el.isConnected) return;
                if (result.unavailable) {
                    this.remoteError = true;
                    return;
                }
                this.remoteOptions = result.options;
                this.remoteHasMore = result.hasMore;
                this.remoteIncomplete = Boolean(result.incomplete);
                this.optionsRevision++;
            } catch {
                if (sequence === this.remoteSequence) this.remoteError = true;
            } finally {
                if (sequence === this.remoteSequence) this.remoteLoading = false;
            }
        },

        matches(label, optionValue = '') {
            if (this.searchSource) return !/^\d+$/.test(String(optionValue)) || this.remoteOptions.some(option => option.value === String(optionValue));
            return this.normalize(label).includes(this.normalize(this.query.trim()));
        },

        listElement() {
            return this.$refs.list ?? this.$root.querySelector('[data-select-list]');
        },

        options() {
            this.optionsRevision;
            return Array.from(this.listElement()?.querySelectorAll('[data-select-option]') ?? [])
                .filter(option => !option.disabled && (!option.hasAttribute('data-select-create') || this.canCreate()) && this.matches(option.dataset.label, option.dataset.value));
        },

        canCreate() {
            if (!@js($creatable) || !this.query.trim()) return false;
            const query = this.normalize(this.query.trim());
            return !Array.from(this.listElement()?.querySelectorAll('[data-select-option]:not([data-select-create])') ?? [])
                .some(option => this.normalize(option.dataset.value) === query || this.normalize(option.dataset.label) === query);
        },

        label() {
            this.optionsRevision;
            const option = Array.from(this.listElement()?.querySelectorAll('[data-select-option]') ?? [])
                .find(option => option.dataset.value === String(this.value));

            if (option) return option.dataset.label;
            if (this.searchSource && String(this.value) === this.selectedOption.value && this.selectedOption.label) return this.selectedOption.label;
            if (@js($creatable) && this.value) return String(this.value);
            if (this.value && String(this.value) === this.$root.dataset.selectedValue) {
                return this.$root.dataset.selectedLabel;
            }

            return this.$root.dataset.placeholder;
        },

        show(focusTrigger = false) {
            if (this.$refs.trigger.disabled) return;
            this.positionPanel();
            this.open = true;
            if (this.searchSource) this.queueRemoteSearch();
            this.$nextTick(() => {
                try {
                    if (this.$refs.panel && typeof this.$refs.panel.showPopover === 'function' && !this.$refs.panel.matches(':popover-open')) {
                        this.$refs.panel.showPopover();
                    }
                } catch {}
                this.positionPanel();
                this.attachPositionListeners();
                const options = this.options();
                const selected = options.find(option => option.dataset.value === String(this.value));
                this.activeValue = selected?.dataset.value ?? '';
                const focusTarget = focusTrigger
                    ? this.$refs.trigger
                    : (this.$refs.search?.querySelector('input') ?? this.listElement());
                requestAnimationFrame(() => {
                    this.positionPanel();
                    focusTarget.focus({ preventScroll: true });
                    const list = this.listElement();
                    if (selected && list) {
                        const listRect = list.getBoundingClientRect();
                        const itemRect = selected.getBoundingClientRect();
                        list.scrollTop += (itemRect.top - listRect.top) - (list.clientHeight - itemRect.height) / 2;
                    }
                });
            });
        },

        close(refocus = true) {
            this.detachPositionListeners();
            try {
                if (this.$refs.panel && typeof this.$refs.panel.hidePopover === 'function' && this.$refs.panel.matches(':popover-open')) {
                    this.$refs.panel.hidePopover();
                }
            } catch {}
            this.open = false;
            if (refocus) this.$refs.trigger.focus();
        },

        move(direction) {
            if (!this.open) return this.show();
            const options = this.options();
            if (!options.length) return;
            const index = options.findIndex(option => option.dataset.value === this.activeValue);
            const nextIndex = index === -1
                ? (direction > 0 ? 0 : options.length - 1)
                : Math.max(0, Math.min(index + direction, options.length - 1));
            this.moveTo(nextIndex);
        },

        moveTo(index) {
            if (!this.open) return this.show();
            const options = this.options();
            if (!options.length) return;
            const clamped = Math.max(0, Math.min(index, options.length - 1));
            const next = options[clamped];
            this.activeValue = next.dataset.value;
            next.scrollIntoView({ block: 'nearest' });
            next.focus();
        },

        tab(event) {
            if (!this.open) return;
            const options = this.options();
            const index = options.indexOf(event.target);
            if (!event.shiftKey && index < options.length - 1 && options.length) {
                event.preventDefault();
                const next = options[index + 1];
                this.activeValue = next.dataset.value;
                next.focus();
                next.scrollIntoView({ block: 'nearest' });
            } else if (event.shiftKey && index >= 0) {
                event.preventDefault();
                if (index > 0) {
                    this.activeValue = options[index - 1].dataset.value;
                    options[index - 1].focus();
                } else {
                    this.activeValue = '';
                    (this.$refs.search?.querySelector('input') ?? this.$refs.trigger).focus();
                }
            } else {
                this.close(false);
            }
        },

        choose(option) {
            if (!option || option.disabled) return;
            if (@js($attributes->wire('model')->hasModifier('live')) && String(this.value) !== option.dataset.value) {
                document.documentElement.dataset.selectRefocus = this.$refs.trigger.id;
            }
            this.selectedOption = { value: option.dataset.value, label: option.dataset.label };
            this.value = option.dataset.value;
            this.query = '';
            this.missing = false;
            this.close();
        },

        chooseActive() {
            const options = this.options();
            this.choose(options.find(option => option.dataset.value === this.activeValue) ?? options[0]);
        },

        activeId() {
            return this.options().find(option => option.dataset.value === this.activeValue)?.id ?? '';
        },
    }" x-modelable="value"
        data-selected-value="{{ $value }}" data-selected-label="{{ $selectedLabel }}" data-placeholder="{{ $placeholder }}"
        x-on:click.outside="close(false)"
        x-on:keydown.escape.stop.prevent="close()"
        x-on:keydown="
            if ($event.key === 'ArrowDown') { $event.preventDefault(); move(1); }
            else if ($event.key === 'ArrowUp') { $event.preventDefault(); move(-1); }
            else if ($event.key === 'Home' && open && $event.target.tagName !== 'INPUT') { $event.preventDefault(); moveTo(0); }
            else if ($event.key === 'End' && open && $event.target.tagName !== 'INPUT') { $event.preventDefault(); moveTo(options().length - 1); }
            else if ($event.key === ' ' && !open && $event.target === $refs.trigger) { $event.preventDefault(); show(); }
        "
        x-on:keydown.enter="if (open) { $event.preventDefault(); $event.stopPropagation(); chooseActive(); }"
        x-on:keydown.tab="tab($event)"
    >
        @if ($creatable)
            <input type="hidden" name="{{ $name }}" x-bind:value="value" @disabled($disabled) />
        @else
        @if ($searchSource)
            <input type="hidden" name="{{ $name }}" x-bind:value="value" @disabled($disabled) />
        @endif
        <select name="{{ $searchSource ? '' : $name }}" x-ref="native" x-model="value" tabindex="-1" aria-hidden="true" class="sr-only" @required($required) @disabled($disabled)
            x-on:invalid.prevent="missing = true; show()">
            <option value=""></option>
            @if (! $searchSource && $value !== '' && ! array_key_exists($value, $options))
                <option value="{{ $value }}" selected>{{ $selectedLabel }}</option>
            @endif
            @foreach ($options as $optionValue => $optionLabel)
                @continue($searchSource && ctype_digit((string) $optionValue))
                <option wire:key="{{ $selectId }}-native-{{ $optionValue }}" value="{{ $optionValue }}" @selected((string) $value === (string) $optionValue)>{{ $optionLabel }}</option>
            @endforeach
            @if ($searchSource)
                <template x-if="value && /^\d+$/.test(String(value))">
                    <option x-bind:value="value" x-text="label()" selected></option>
                </template>
            @endif
        </select>
        @endif
        <flux:tooltip class="block w-full" label>
            <button type="button" id="{{ $selectId }}" x-ref="trigger" data-flux-control
                {{ $attributes->whereStartsWith('wire:')->except(['wire:key'])->whereDoesntStartWith('wire:model') }}
                @disabled($disabled) aria-haspopup="listbox" aria-expanded="false" x-bind:aria-expanded="open"
                x-bind:aria-label="label()"
                aria-controls="{{ $selectId }}-list"
                x-bind:aria-invalid="missing || (!errorCleared && @js((bool) $invalid))" @if($error !== '') aria-describedby="{{ $selectId }}-error" @endif
                class="select-trigger flex h-10 w-full min-w-0 items-center justify-between gap-3 rounded-lg border bg-white px-3 text-start text-sm shadow-xs outline-hidden disabled:cursor-not-allowed disabled:opacity-50 dark:bg-white/10 dark:text-white"
                x-bind:class="{
                    'text-zinc-400 dark:text-zinc-400': !value,
                    'border-red-500 ring-2 ring-red-500': missing,
                    'border-red-500 dark:border-red-400': !missing && !errorCleared && @js((bool) $invalid),
                    'border-zinc-200 hover:border-zinc-300 dark:border-white/10 dark:hover:border-white/20': !missing && (errorCleared || !@js((bool) $invalid)),
                }"
                x-on:click="open ? close() : show()"
            >
                <span class="flex min-w-0 flex-1 items-center gap-2">
                    @foreach ($optionIcons as $optionValue => $optionIcon)
                        <span x-cloak x-show="String(value) === @js((string) $optionValue)" class="shrink-0">
                            <flux:icon :name="$optionIcon" variant="mini" class="text-zinc-500 dark:text-zinc-300" />
                        </span>
                    @endforeach
                    @if ($icon)
                        <span x-cloak x-show="!Object.hasOwn(@js($optionIcons), String(value))" class="shrink-0">
                            <flux:icon :name="$icon" variant="mini" class="text-zinc-400 dark:text-zinc-400" />
                        </span>
                    @endif
                    <span
                        x-ref="labelViewport"
                        x-bind:class="labelOverflows && !open ? 'select-label-fade' : ''"
                        class="select-label-viewport block min-w-0 flex-1 overflow-hidden"
                    >
                        <span
                            x-ref="labelText"
                            x-bind:class="labelOverflows && !open ? 'select-label-marquee' : ''"
                            x-bind:style="'--select-label-distance: ' + labelScrollDistance"
                            class="block w-max whitespace-nowrap"
                            x-text="label()"
                        >{{ $selectedLabel ?: ($options[$value] ?? $placeholder) }}</span>
                    </span>
                </span>
                <flux:icon.chevron-down variant="micro" class="shrink-0 text-zinc-400" />
            </button>
            <flux:tooltip.content x-text="label()"></flux:tooltip.content>
        </flux:tooltip>
        <div x-ref="panel" popover="manual" x-cloak x-show="open" x-transition.opacity.duration.100ms
            x-bind:style="panelStyle"
            class="select-panel z-50 overflow-hidden rounded-lg border border-zinc-200 bg-white shadow-lg dark:border-zinc-600 dark:bg-zinc-700 motion-reduce:transition-none">
            @if ($searchable || $searchSource || isset($search))
                <div x-ref="search" wire:key="{{ $selectId }}-search" class="select-search border-b border-zinc-200/80 px-1 py-1 dark:border-zinc-600" x-on:input="activeValue = ''">
                    @isset($search)
                        {{ $search }}
                    @else
                        @if ($searchModel)
                            <flux:input x-model="query" wire:model.live.debounce.400ms="{{ $searchModel }}" wire:ignore.self size="sm" icon="magnifying-glass" placeholder="Buscar opção…" aria-label="Buscar {{ mb_strtolower($label) }}"
                                role="combobox" aria-autocomplete="list" x-bind:aria-busy="remoteLoading" x-bind:aria-expanded="open" aria-controls="{{ $selectId }}-list" x-bind:aria-activedescendant="activeId()" />
                        @else
                            <flux:input x-model="query" wire:ignore.self size="sm" icon="magnifying-glass" :maxlength="$creatable ? $maxLength : ($searchSource ? 255 : null)" :placeholder="$creatable ? 'Buscar ou digitar uma nova opção…' : 'Buscar opção…'" aria-label="Buscar {{ mb_strtolower($label) }}"
                                role="combobox" aria-autocomplete="list" x-bind:aria-busy="remoteLoading" x-bind:aria-expanded="open" aria-controls="{{ $selectId }}-list" x-bind:aria-activedescendant="activeId()" />
                        @endif
                    @endisset
                    @if ($searchSource)
                        <p x-cloak x-show="remoteLoading" class="px-2 py-1 text-xs text-zinc-500 dark:text-zinc-400" role="status">Buscando opções…</p>
                        <p x-cloak x-show="remoteHasMore && !remoteIncomplete && !remoteLoading" class="px-2 py-1 text-xs text-zinc-500 dark:text-zinc-400" role="status">Exibindo até 20 resultados. Continue digitando para refinar.</p>
                        <p x-cloak x-show="remoteIncomplete && !remoteLoading" class="px-2 py-1 text-xs text-zinc-500 dark:text-zinc-400" role="status">A busca foi limitada. Refine o termo para confirmar as opções disponíveis.</p>
                        <div x-cloak x-show="remoteError" class="px-2 py-1 text-xs text-red-600 dark:text-red-400" role="alert">
                            Não foi possível buscar.
                            <button type="button" class="underline" x-on:click="queueRemoteSearch()">Tentar novamente</button>
                        </div>
                    @endif
                </div>
            @endif
            <div id="{{ $selectId }}-list" x-ref="list" data-select-list role="listbox" aria-label="{{ $label }}" tabindex="-1"
                x-bind:aria-activedescendant="activeId()" x-bind:style="'max-height: ' + listMaxHeight" class="select-options overflow-y-auto p-1 outline-hidden">
                @if ($groups !== [])
                    @foreach ($groups as $groupLabel => $groupOptions)
                        <div
                            wire:key="{{ $name ?: $label }}-group-{{ $loop->index }}"
                            x-show="@js(array_values($groupOptions)).some(label => matches(label))"
                            class="{{ $loop->first ? '' : 'mt-1.5 border-t border-zinc-200/80 pt-1.5 dark:border-zinc-600/80' }}"
                        >
                            <div class="px-2 py-1 text-xs font-semibold uppercase tracking-wide text-zinc-500 dark:text-zinc-400">
                                {{ $groupLabel }}
                            </div>
                            @foreach ($groupOptions as $optionValue => $optionLabel)
                                <button type="button" role="option" tabindex="-1" id="{{ $selectId }}-option-{{ $loop->parent->index }}-{{ $loop->index }}"
                                    wire:key="{{ $name ?: $label }}-option-{{ $optionValue }}" data-select-option data-value="{{ $optionValue }}" data-label="{{ $optionLabel }}"
                                    aria-selected="{{ (string) $value === (string) $optionValue ? 'true' : 'false' }}"
                                    x-bind:aria-selected="String(value) === @js((string) $optionValue)" x-show="matches(@js($optionLabel), @js((string) $optionValue))"
                                    x-bind:class="{ 'bg-zinc-200 dark:bg-white/15': activeValue === @js((string) $optionValue) }"
                                    class="flex w-full min-w-0 items-center justify-between gap-3 rounded-md px-2 py-1.5 text-start text-sm text-zinc-800 outline-none hover:bg-zinc-200 focus:outline-none focus-visible:outline-none focus-visible:ring-0 dark:text-zinc-100 dark:hover:bg-white/15"
                                    x-on:focus="activeValue = @js((string) $optionValue)" x-on:mouseenter="activeValue = @js((string) $optionValue)" x-on:click="choose($el)">
                                    <span class="flex min-w-0 flex-1 items-start gap-2">
                                        @if (isset($optionIcons[$optionValue]))
                                            <flux:icon :name="$optionIcons[$optionValue]" variant="mini" class="shrink-0 text-zinc-500 dark:text-zinc-300" />
                                        @endif
                                        <span class="min-w-0 whitespace-normal wrap-break-word">{{ $optionLabel }}</span>
                                    </span>
                                    <span class="flex size-4 shrink-0 items-center justify-center">
                                        <span x-show="String(value) === @js((string) $optionValue)">
                                            <flux:icon.check variant="micro" />
                                        </span>
                                    </span>
                                </button>
                            @endforeach
                        </div>
                    @endforeach
                @else
                @foreach ($options as $optionValue => $optionLabel)
                    @continue($searchSource && ctype_digit((string) $optionValue))
                    <button type="button" role="option" tabindex="-1" id="{{ $selectId }}-option-{{ $loop->index }}"
                        wire:key="{{ $name ?: $label }}-option-{{ $optionValue }}" data-select-option data-value="{{ $optionValue }}" data-label="{{ $optionLabel }}"
                        aria-selected="{{ (string) $value === (string) $optionValue ? 'true' : 'false' }}"
                        x-bind:aria-selected="String(value) === @js((string) $optionValue)" x-show="matches(@js($optionLabel), @js((string) $optionValue))"
                        x-bind:class="{ 'bg-zinc-200 dark:bg-white/15': activeValue === @js((string) $optionValue) }"
                        class="flex w-full min-w-0 items-center justify-between gap-3 rounded-md px-2 py-1.5 text-start text-sm text-zinc-800 outline-none hover:bg-zinc-200 focus:outline-none focus-visible:outline-none focus-visible:ring-0 dark:text-zinc-100 dark:hover:bg-white/15"
                        x-on:focus="activeValue = @js((string) $optionValue)" x-on:mouseenter="activeValue = @js((string) $optionValue)" x-on:click="choose($el)">
                        <span class="flex min-w-0 flex-1 items-start gap-2">
                            @if (isset($optionIcons[$optionValue]))
                                <flux:icon :name="$optionIcons[$optionValue]" variant="mini" class="shrink-0 text-zinc-500 dark:text-zinc-300" />
                            @endif
                            <span class="min-w-0 whitespace-normal wrap-break-word">{{ $optionLabel }}</span>
                        </span>
                        <span class="flex size-4 shrink-0 items-center justify-center">
                            <span x-show="String(value) === @js((string) $optionValue)">
                                <flux:icon.check variant="micro" />
                            </span>
                        </span>
                    </button>
                @endforeach
                @endif
                @if ($searchSource)
                    <template x-for="option in remoteOptions" :key="option.value">
                        <button type="button" role="option" tabindex="-1" data-select-option
                            x-bind:id="@js($selectId) + '-remote-' + option.value"
                            x-bind:data-value="option.value" x-bind:data-label="option.label"
                            x-bind:aria-selected="String(value) === option.value"
                            x-bind:class="{ 'bg-zinc-200 dark:bg-white/15': activeValue === option.value }"
                            class="flex w-full min-w-0 items-center justify-between gap-3 rounded-md px-2 py-1.5 text-start text-sm text-zinc-800 outline-none hover:bg-zinc-200 focus:outline-none focus-visible:outline-none focus-visible:ring-0 dark:text-zinc-100 dark:hover:bg-white/15"
                            x-on:focus="activeValue = option.value" x-on:mouseenter="activeValue = option.value" x-on:click="choose($el)">
                            <span class="min-w-0 whitespace-normal wrap-break-word" x-text="option.label"></span>
                            <span class="flex size-4 shrink-0 items-center justify-center"><span x-show="String(value) === option.value"><flux:icon.check variant="micro" /></span></span>
                        </button>
                    </template>
                @endif
                @if ($creatable)
                    <button type="button" role="option" tabindex="-1" id="{{ $selectId }}-create" data-select-option data-select-create
                        x-cloak x-show="canCreate()" x-bind:data-value="query.trim()" x-bind:data-label="query.trim()"
                        x-bind:aria-selected="String(value) === query.trim()"
                        x-bind:class="{ 'bg-zinc-200 dark:bg-white/15': activeValue === query.trim() }"
                        x-on:focus="activeValue = query.trim()" x-on:mouseenter="activeValue = query.trim()" x-on:click="choose($el)"
                        class="flex w-full items-center gap-2 rounded-md px-2 py-2 text-start text-sm text-zinc-800 hover:bg-zinc-200 dark:text-zinc-100 dark:hover:bg-white/15">
                        <flux:icon.plus variant="micro" class="shrink-0" /><span class="min-w-0 wrap-break-word">Usar “<span x-text="query.trim()"></span>”</span>
                    </button>
                @endif
                @if (! $searchUnavailable)
                    <p x-cloak x-show="!remoteLoading && !remoteError && !remoteIncomplete && (searchSource ? remoteOptions.length === 0 : options().length === 0)" @if ($searchTarget) wire:loading.remove wire:target="{{ $searchTarget }}" @endif class="px-2 py-3 text-sm text-zinc-500 dark:text-zinc-400" role="status">{{ $empty }}</p>
                @endif
            </div>
        </div>
        <p x-cloak x-show="missing" class="mt-2 text-sm text-red-500 dark:text-red-400" role="alert">Selecione uma opção.</p>
    </div>
    @if ($searchUnavailable && $searchRetry)
        <x-search-unavailable :retry="$searchRetry" />
    @endif
    @if ($error !== '')
        <div x-show="!errorCleared">
            <flux:error id="{{ $selectId }}-error" :message="$error" />
        </div>
    @endif
</flux:field>
