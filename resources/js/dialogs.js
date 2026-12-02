// EA-6 (X-01, X-02, X-03, X-05, X-08): one set of rules for every modal in the app (the task panel, New task, quick add,
// find and Columns), whichever screen opens it:
//   - focus moves into the dialog when it appears, and goes back to where it came from when it goes;
//   - Tab stays inside it, Escape closes it (by pressing its own veil, so each dialog closes the way it always did);
//   - a field with an error is marked invalid and tied to its message, the message is announced, and when a send is
//     refused the first bad field takes focus;
//   - the "Added to…" notice and the panel's "Saved" are read aloud.
// Dialogs are Livewire blocks that come and go, so this watches the page rather than being wired to each one.

const FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]):not([type=hidden]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';
const MODAL = '[role="dialog"][aria-modal="true"]:not(.dh-drawer__panel)';

const openers = new Map();
let announcer = null;

// The last thing focused outside any dialog is what a dialog gives focus back to. It is remembered as focus moves,
// because by the time a dialog is noticed its own field may already have taken focus (autofocus), and that is not
// where the person came from.
let lastOutside = null;
document.addEventListener('focusin', (event) => {
    const target = event.target;
    if (target instanceof HTMLElement && !target.closest(MODAL)) lastOutside = target;
}, true);

const shown = (element) => element.getClientRects().length > 0;
const topDialog = () => [...document.querySelectorAll(MODAL)].filter(shown).at(-1) ?? null;
const focusables = (root) => [...root.querySelectorAll(FOCUSABLE)].filter(shown);

function announce(text) {
    if (!text) return;
    if (!announcer) {
        announcer = document.createElement('div');
        announcer.className = 'sr';
        announcer.setAttribute('role', 'status');
        announcer.setAttribute('aria-live', 'polite');
        document.body.append(announcer);
    }
    // A repeated message is still read: clear first, then set on the next frame.
    announcer.textContent = '';
    requestAnimationFrame(() => { announcer.textContent = text; });
}

function enter(dialog) {
    openers.set(dialog, lastOutside?.isConnected ? lastOutside : (document.activeElement instanceof HTMLElement ? document.activeElement : null));
    requestAnimationFrame(() => {
        if (!dialog.isConnected || dialog.contains(document.activeElement)) return;
        const target = dialog.querySelector('[autofocus]')
            ?? (dialog.classList.contains('sheet') ? null : dialog.querySelector('input:not([type=hidden]), textarea, select'));
        if (target) {
            target.focus();
        } else {
            dialog.tabIndex = -1;
            dialog.focus();
        }
    });
}

function leave(dialog) {
    const opener = openers.get(dialog);
    openers.delete(dialog);
    requestAnimationFrame(() => {
        const idle = !document.activeElement || document.activeElement === document.body;
        if (opener && opener.isConnected && idle && !topDialog()) opener.focus();
    });
}

function markErrors() {
    document.querySelectorAll('.error').forEach((message, index) => {
        if (message.dataset.marked) return;
        message.dataset.marked = '1';
        message.id ||= `error-${Date.now().toString(36)}-${index}`;
        message.setAttribute('role', 'alert');
        const control = message.closest('.field, .sheet-title, form, div')?.querySelector('input:not([type=hidden]), textarea, select');
        if (control) {
            control.setAttribute('aria-invalid', 'true');
            const known = (control.getAttribute('aria-describedby') ?? '').split(' ').filter(Boolean);
            control.setAttribute('aria-describedby', [...new Set([...known, message.id])].join(' '));
            message.dataset.for = '1';
            // A refused send: the first field to blame takes focus, if focus was lost with the old buttons.
            const idle = !document.activeElement || document.activeElement === document.body || document.activeElement.disabled;
            if (idle && topDialog()?.contains(control)) control.focus();
        }
    });

    document.querySelectorAll('[aria-invalid="true"]').forEach((control) => {
        const ids = (control.getAttribute('aria-describedby') ?? '').split(' ').filter(Boolean);
        if (!ids.some((id) => document.getElementById(id)?.classList.contains('error'))) {
            control.removeAttribute('aria-invalid');
        }
    });
}

function markNotices() {
    document.querySelectorAll('.flash[role="status"]:not([data-announced])').forEach((notice) => {
        notice.dataset.announced = '1';
        announce(notice.textContent.replace(/\s+/g, ' ').trim());
    });
}

function sync() {
    const current = new Set([...document.querySelectorAll(MODAL)].filter(shown));
    current.forEach((dialog) => { if (!openers.has(dialog)) enter(dialog); });
    [...openers.keys()].forEach((dialog) => { if (!dialog.isConnected) leave(dialog); });
    markErrors();
    markNotices();
}

document.addEventListener('keydown', (event) => {
    const dialog = topDialog();
    if (!dialog || event.defaultPrevented) return;

    if (event.key === 'Escape') {
        const veil = dialog.previousElementSibling;
        if (veil?.classList.contains('veil')) {
            event.preventDefault();
            veil.click();
        }
        return;
    }

    if (event.key !== 'Tab') return;
    const inside = focusables(dialog);
    if (inside.length === 0) {
        event.preventDefault();
        return;
    }
    const first = inside[0];
    const last = inside.at(-1);
    if (!dialog.contains(document.activeElement)) {
        event.preventDefault();
        first.focus();
    } else if (event.shiftKey && (document.activeElement === first || document.activeElement === dialog)) {
        event.preventDefault();
        last.focus();
    } else if (!event.shiftKey && document.activeElement === last) {
        event.preventDefault();
        first.focus();
    }
}, true);

// The panel's own "Saved" (the server says panel-saved after each autosave).
window.addEventListener('panel-saved', () => {
    const slot = document.querySelector('[data-saved]');
    if (!slot) return;
    slot.textContent = 'Saved';
    clearTimeout(slot.timer);
    slot.timer = setTimeout(() => { slot.textContent = ''; }, 2500);
});

new MutationObserver(() => requestAnimationFrame(sync)).observe(document.documentElement, { childList: true, subtree: true });
document.addEventListener('DOMContentLoaded', sync);
