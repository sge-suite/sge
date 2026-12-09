const BASE_CLASS = 'pointer-events-none select-none absolute text-xs tabular-nums leading-none';
const INPUT_FLUX_CLASS = `${BASE_CLASS} inset-y-0 flex items-center`;
const COLOR_NORMAL = 'text-zinc-500 dark:text-zinc-400';
const COLOR_WARNING = 'text-amber-600 dark:text-amber-400';
const COLOR_LIMIT = 'text-red-600 dark:text-red-400';

let syncScheduled = false;
let livewireHooked = false;

function isEligibleField(element) {
    if (!(element instanceof HTMLInputElement || element instanceof HTMLTextAreaElement)) {
        return false;
    }

    if (element instanceof HTMLInputElement && element.type === 'hidden') {
        return false;
    }

    if (element.hasAttribute('data-no-char-counter')) {
        return false;
    }

    return element.maxLength > 0;
}

function getColorClass(length, max) {
    const ratio = max > 0 ? length / max : 0;

    if (ratio >= 1) {
        return COLOR_LIMIT;
    }

    if (ratio >= 0.9) {
        return COLOR_WARNING;
    }

    return COLOR_NORMAL;
}

function ensureRelativeParent(element) {
    if (!(element instanceof HTMLElement)) {
        return;
    }

    if (getComputedStyle(element).position === 'static') {
        element.style.position = 'relative';
    }
}

function findOrCreateCounter(container, afterElement, isFluxInput) {
    let counter = null;

    if (isFluxInput) {
        counter = container.querySelector(':scope > [data-sge-char-counter]');
    } else if (afterElement.nextElementSibling instanceof HTMLElement && afterElement.nextElementSibling.hasAttribute('data-sge-char-counter')) {
        counter = afterElement.nextElementSibling;
    }

    if (!(counter instanceof HTMLElement)) {
        counter = document.createElement('span');
        counter.setAttribute('data-sge-char-counter', '');
        counter.setAttribute('aria-hidden', 'true');

        if (isFluxInput) {
            container.appendChild(counter);
        } else {
            afterElement.insertAdjacentElement('afterend', counter);
        }
    }

    return counter;
}

function hasTrailingControl(fluxWrapper, field) {
    const controls = fluxWrapper.querySelectorAll('button, [data-flux-input-trailing]');
    for (const control of controls) {
        if (control === field) {
            continue;
        }

        // Ignore leading icons positioned on the left side of the input
        if (control instanceof HTMLElement && control.offsetLeft > fluxWrapper.clientWidth / 2) {
            return true;
        }
    }

    // Also check if Flux added a right-side button (e.g. viewable/clearable) even before layout measurement
    return fluxWrapper.querySelector('button[data-flux-viewable], button[data-flux-clear]') !== null;
}

function syncField(field) {
    if (!isEligibleField(field)) {
        return;
    }

    const fluxWrapper = field instanceof HTMLInputElement ? field.closest('[data-flux-input]') : null;
    const isFluxInput = fluxWrapper instanceof HTMLElement;
    const container = isFluxInput ? fluxWrapper : field.parentElement;

    if (!(container instanceof HTMLElement)) {
        return;
    }

    ensureRelativeParent(container);

    const counter = findOrCreateCounter(container, field, isFluxInput);
    const length = field.value.length;
    const max = field.maxLength;
    const colorClass = getColorClass(length, max);

    const nextText = `${length}/${max}`;
    if (counter.textContent !== nextText) {
        counter.textContent = nextText;
    }

    if (field instanceof HTMLTextAreaElement) {
        const nextClass = `${BASE_CLASS} ${colorClass}`;
        if (counter.className !== nextClass) {
            counter.className = nextClass;
        }

        counter.style.right = '12px';
        counter.style.top = `${Math.max(8, field.offsetTop + field.offsetHeight - 22)}px`;
        counter.style.transform = '';
        field.style.paddingBottom = '1.75rem';

        return;
    }

    if (isFluxInput) {
        const nextClass = `${INPUT_FLUX_CLASS} ${colorClass}`;
        if (counter.className !== nextClass) {
            counter.className = nextClass;
        }

        const rightOffset = hasTrailingControl(fluxWrapper, field) ? 40 : 12;
        counter.style.right = `${rightOffset}px`;
        counter.style.top = '';
        counter.style.transform = '';

        const counterWidth = counter.offsetWidth || 44;
        field.style.paddingRight = `${rightOffset + counterWidth + 10}px`;

        return;
    }

    // Plain <input> outside [data-flux-input]
    const nextClass = `${BASE_CLASS} ${colorClass}`;
    if (counter.className !== nextClass) {
        counter.className = nextClass;
    }

    counter.style.right = '12px';
    counter.style.top = `${field.offsetTop + field.offsetHeight / 2}px`;
    counter.style.transform = 'translateY(-50%)';

    const counterWidth = counter.offsetWidth || 44;
    field.style.paddingRight = `${12 + counterWidth + 10}px`;
}

function syncAllCounters() {
    document.querySelectorAll('input[maxlength], textarea[maxlength]').forEach(syncField);
}

function scheduleSync() {
    if (syncScheduled) {
        return;
    }

    syncScheduled = true;
    requestAnimationFrame(() => {
        syncScheduled = false;
        syncAllCounters();
    });
}

function attachLivewireHooks() {
    if (livewireHooked || typeof window.Livewire?.hook !== 'function') {
        return;
    }

    livewireHooked = true;
    window.Livewire.hook('morph.updated', () => {
        scheduleSync();
    });
}

document.addEventListener('input', event => {
    if (isEligibleField(event.target)) {
        syncField(event.target);
    }
}, true);

document.addEventListener('change', event => {
    if (isEligibleField(event.target)) {
        syncField(event.target);
    }
}, true);

document.addEventListener('DOMContentLoaded', () => {
    attachLivewireHooks();
    syncAllCounters();
});

document.addEventListener('livewire:init', () => {
    attachLivewireHooks();
    scheduleSync();
});

document.addEventListener('livewire:initialized', () => {
    attachLivewireHooks();
    syncAllCounters();
});

document.addEventListener('livewire:navigated', () => {
    attachLivewireHooks();
    syncAllCounters();
});

const observer = new MutationObserver(() => {
    scheduleSync();
});

if (document.body) {
    observer.observe(document.body, {
        childList: true,
        subtree: true,
        attributes: true,
        attributeFilter: ['maxlength', 'value'],
    });
    attachLivewireHooks();
    syncAllCounters();
} else {
    document.addEventListener('DOMContentLoaded', () => {
        observer.observe(document.body, {
            childList: true,
            subtree: true,
            attributes: true,
            attributeFilter: ['maxlength', 'value'],
        });
        attachLivewireHooks();
        syncAllCounters();
    }, { once: true });
}
