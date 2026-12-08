const dirtyRoots = new Set();
let allowUnload = false;

function findRoot(target) {
    if (!(target instanceof Element) || target.getAttribute('role') === 'combobox' || target.closest('[data-unsaved-ignore]')) {
        return null;
    }

    const root = target.closest('[data-unsaved-changes]');
    if (!root || root.dataset.unsavedEnabled === 'false') {
        return null;
    }

    const dialog = root.closest('dialog');
    return !dialog || dialog.open ? root : null;
}

function hasDirtyRoot() {
    for (const root of dirtyRoots) {
        if (!root.isConnected || root.dataset.unsavedEnabled === 'false') {
            dirtyRoots.delete(root);
        }
    }

    return dirtyRoots.size > 0;
}

function markDirty(event) {
    const root = findRoot(event.target);
    if (root) {
        allowUnload = false;
        dirtyRoots.add(root);
    }
}

document.addEventListener('input', markDirty, true);
document.addEventListener('change', markDirty, true);

document.addEventListener('submit', event => {
    if (event.defaultPrevented) return;
    allowUnload = true;
    dirtyRoots.delete(event.target);
}, true);

window.addEventListener('form-saved', event => {
    const scope = event.detail?.scope;
    for (const root of dirtyRoots) {
        if (!scope || root.dataset.unsavedChanges === scope) {
            dirtyRoots.delete(root);
        }
    }
});

window.addEventListener('beforeunload', event => {
    if (allowUnload || !hasDirtyRoot()) return;
    event.preventDefault();
    event.returnValue = '';
});

document.addEventListener('livewire:navigated', () => {
    allowUnload = false;
    dirtyRoots.clear();
});

window.addEventListener('pageshow', () => {
    allowUnload = false;
    dirtyRoots.clear();
});
