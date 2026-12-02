import Sortable from 'sortablejs';

// Drag for every list of cards, by pointer, touch and keyboard. The card moves at once; the server has the last word.
const still = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;
const items = (list) => [...list.querySelectorAll(':scope > [data-task]')];

export function say(message, loudly = false) {
    const live = document.getElementById('announce');
    if (live) live.textContent = message;
    if (!loudly) return;

    document.querySelectorAll('.flash[data-said]').forEach((old) => old.remove());
    const flash = document.createElement('div');
    flash.className = 'flash';
    flash.dataset.said = '';
    flash.textContent = message;
    document.body.append(flash);
    setTimeout(() => flash.remove(), 6000);
}

function putBack({ item, from, oldDraggableIndex }) {
    from.insertBefore(item, items(from).filter((card) => card !== item)[oldDraggableIndex] ?? null);
}

const LOST = 'That did not save, so the card is back where it was. Check your connection and try again.';

// Livewire never settles a call whose request failed, so a move waits here for either the answer or the failure.
const waiting = new Set();

function saving(send, lost) {
    return new Promise((resolve) => {
        const give = () => {
            waiting.delete(give);
            lost();
            say(LOST, true);
            resolve({ ok: false });
        };
        waiting.add(give);
        send().then((answer) => {
            waiting.delete(give);
            resolve(answer);
        }, give);
    });
}

document.addEventListener('livewire:init', () => {
    window.Livewire.hook('request', ({ fail }) => {
        fail(({ preventDefault }) => {
            if (!waiting.size) return;
            preventDefault();
            [...waiting].forEach((give) => give());
        });
    });
});

function save(evt, send) {
    return saving(send, () => putBack(evt)).then((answer) => {
        if (answer?.ok === false && answer.message) say(answer.message);
    });
}

function sortable(element, { handle, canDrop, drop, keepOrder = false, sharing = 'cards', pressable = 'a, button, input, select, textarea' }) {
    let refused = null;
    const clear = () => {
        refused?.classList.remove('refuse');
        refused = null;
    };

    return Sortable.create(element, {
        group: sharing,
        sort: !keepOrder,
        draggable: '[data-task]',
        handle,
        filter: handle ? undefined : pressable,
        preventOnFilter: false,
        forceFallback: true,
        fallbackTolerance: 4,
        delay: 120,
        delayOnTouchOnly: true,
        touchStartThreshold: 4,
        animation: still() ? 0 : 150,
        easing: 'cubic-bezier(0.2, 0, 0, 1)',
        ghostClass: 'sortable-ghost',
        dragClass: 'sortable-drag',
        emptyInsertThreshold: 24,
        scroll: true,
        bubbleScroll: true,
        scrollSensitivity: 48,
        scrollSpeed: 12,
        onStart() {
            document.body.classList.add('dragging');
        },
        onMove(evt) {
            clear();
            const refusal = canDrop?.(evt.dragged, evt.to);
            if (!refusal) return true;
            refused = evt.to;
            refused.classList.add('refuse');
            say(refusal);
            return false;
        },
        onEnd(evt) {
            clear();
            document.body.classList.remove('dragging');
            const moved = evt.from !== evt.to || evt.oldDraggableIndex !== evt.newDraggableIndex;
            if (moved) drop(evt);
        },
    });
}

const nextId = (item) => {
    let next = item.nextElementSibling;
    while (next && !next.dataset?.task) next = next.nextElementSibling;
    if (next) return Number(next.dataset.task);

    // The end of a long list is only the end of what is drawn: the card goes before the first one still to come.
    const after = item.parentElement?.dataset.after;
    return after ? Number(after) : null;
};

const blockedFromDone = (card, list) => (list.dataset.category === 'done' && card.dataset.blocked !== undefined ? 'A blocked task cannot be finished yet.' : null);

// The tasks on screen come back every 20 seconds, unless someone is in the middle of something.
/* Reverb is optional: without it window.Echo is absent and the 20-second pulse keeps the board current. */
function boardLive(listId) {
    return {
        init() {
            window.Echo?.private(`task-list.${listId}`).listen('.board.updated', () => this.$wire.refreshBoard());
        },
        destroy() {
            window.Echo?.leave(`task-list.${listId}`);
        },
    };
}

// EA-5 (P-03): every 20 seconds the page asks one cheap question (has anything on these tasks changed?) and reloads
// itself only when the answer is yes, instead of reloading the whole view every time.
function pulse(seconds = 20) {
    return {
        async init() {
            this.stamp = await this.$wire.boardStamp().catch(() => null);
            this.timer = setInterval(async () => {
                const busy = document.hidden || document.body.classList.contains('offline') || document.body.classList.contains('dragging') || document.activeElement?.matches('input, textarea, select');
                if (busy) return;
                const stamp = await this.$wire.boardStamp().catch(() => null);
                if (stamp === null || stamp !== this.stamp) {
                    this.stamp = stamp;
                    this.$wire.refreshBoard();
                }
            }, seconds * 1000);
            this.catchUp = () => this.$wire.refreshBoard();
            window.addEventListener('connection-back', this.catchUp);
        },
        destroy() {
            clearInterval(this.timer);
            window.removeEventListener('connection-back', this.catchUp);
        },
    };
}

// One column of the board.
function boardColumn() {
    return {
        init() {
            this.sorter = sortable(this.$el, {
                handle: this.$el.dataset.handle,
                keepOrder: this.$el.dataset.status === undefined,
                canDrop: blockedFromDone,
                drop: (evt) => (evt.to.dataset.board
                    ? toBoard(evt, this.$wire)
                    : save(evt, () => this.send(evt.item, evt.to, evt.item.dataset.status, nextId(evt.item)))),
            });
            boardDrops();
        },
        destroy() {
            this.sorter?.destroy();
        },
        send(card, list, from, before) {
            return this.$wire.place(Number(card.dataset.task), list.dataset.status ?? from, before, from, list.dataset.lane ?? null);
        },
        keys(event) {
            const card = event.target.closest('[data-task]');
            if (!card || !event.altKey || !event.key.startsWith('Arrow')) return;
            event.preventDefault();

            const here = this.$el;
            const lists = [...(here.closest('[data-rack]')?.querySelectorAll('[data-list]') ?? [])];
            const siblings = items(here);
            const index = siblings.indexOf(card);
            const step = { ArrowLeft: -1, ArrowRight: 1 }[event.key];
            let target = here;
            let before;

            if (!step && here.dataset.status === undefined) return;

            if (step) {
                target = lists[lists.indexOf(here) + step];
                if (!target) return;
                before = null;
            } else if (event.key === 'ArrowUp') {
                if (index === 0) return;
                before = Number(siblings[index - 1].dataset.task);
            } else {
                if (index === siblings.length - 1) return;
                before = siblings[index + 2] ? Number(siblings[index + 2].dataset.task) : null;
            }

            const refusal = blockedFromDone(card, target);
            if (refusal) return say(refusal, true);

            const id = card.dataset.task;
            const title = card.dataset.title;
            saving(() => this.send(card, target, card.dataset.status, before), () => {}).then((answer) => {
                if (answer?.ok === false) return answer.message && say(answer.message);
                say(step ? `${title} moved to ${target.dataset.name}.` : `${title} moved.`);
                this.$nextTick(() => {
                    const moved = document.querySelector(`[data-task="${id}"]`);
                    (moved?.querySelector('.grip') ?? moved)?.focus();
                });
            });
        },
    };
}

// The subtasks in the task panel.
function stepList(method) {
    return {
        init() {
            this.sorter = sortable(this.$el, {
                handle: '.grip',
                sharing: method,
                drop: (evt) => save(evt, () => this.$wire[method](Number(evt.item.dataset.task), nextId(evt.item))),
            });
        },
        destroy() {
            this.sorter?.destroy();
        },
        keys(event, id) {
            const step = { ArrowUp: -1, ArrowDown: 1 }[event.key];
            if (!step) return;
            event.preventDefault();

            const list = this.$root;
            const row = event.target.closest('[data-task]');
            const siblings = items(list);
            const index = siblings.indexOf(row);
            if (!siblings[index + step]) return;

            const before = step < 0 ? Number(siblings[index - 1].dataset.task) : (siblings[index + 2] ? Number(siblings[index + 2].dataset.task) : null);
            saving(() => this.$wire[method](id, before), () => {}).then((answer) => {
                if (answer?.ok === false) return;
                say('Moved.');
                this.$nextTick(() => list.querySelector(`[data-task="${id}"] .grip`)?.focus());
            });
        },
    };
}

// The Mine / Team / Business tabs: arrow keys, Home and End move between them, as a tab list does.
function tabKeys() {
    return {
        keys(event) {
            const move = { ArrowRight: 1, ArrowLeft: -1, Home: 'first', End: 'last' }[event.key];
            if (!move) return;
            const tabs = [...this.$el.querySelectorAll('[role="tab"]')];
            const at = tabs.indexOf(document.activeElement);
            if (at < 0) return;
            event.preventDefault();
            const next = move === 'first' ? tabs[0] : move === 'last' ? tabs[tabs.length - 1] : tabs[(at + move + tabs.length) % tabs.length];
            next.focus();
            next.click();
        },
    };
}

const shifted = (date, days) => {
    const moved = new Date(`${date}T12:00:00Z`);
    moved.setUTCDate(moved.getUTCDate() + days);
    return moved.toISOString().slice(0, 10);
};

// One day of the calendar. Cards keep no order inside a day: the date is what moves.
function dayList() {
    return {
        init() {
            this.sorter = sortable(this.$el, {
                keepOrder: true,
                sharing: 'days',
                drop: (evt) => save(evt, () => this.$wire.reschedule(Number(evt.item.dataset.task), evt.to.dataset.date || null, evt.item.dataset.date || null)),
            });
        },
        destroy() {
            this.sorter?.destroy();
        },
        keys(event) {
            const card = event.target.closest('[data-task]');
            const step = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7 }[event.key];
            if (!card || !event.altKey || !step || !card.dataset.date) return;
            event.preventDefault();

            const id = card.dataset.task;
            const date = shifted(card.dataset.date, step);
            saving(() => this.$wire.reschedule(Number(id), date, card.dataset.date), () => {}).then((answer) => {
                if (answer?.ok === false) return answer.message && say(answer.message);
                say(`${card.dataset.title} moved to ${date}.`);
                this.$nextTick(() => document.querySelector(`[data-task="${id}"]`)?.focus());
            });
        },
    };
}

// Bars on the timeline: drag the middle to move, an end to change the length, or Alt and the arrows to do either.
function timeline(dayWidth) {
    return {
        held: null,
        down(event) {
            const bar = event.target.closest('[data-bar]');
            if (!bar || event.button !== 0) return;

            const edge = event.target.closest('[data-edge]')?.dataset.edge ?? null;
            this.held = { bar, edge, x: event.clientX, left: bar.offsetLeft, width: bar.offsetWidth, days: 0, id: event.pointerId };
            bar.setPointerCapture(event.pointerId);
            document.body.classList.add('dragging');
        },
        move(event) {
            const held = this.held;
            if (!held || event.pointerId !== held.id) return;

            const span = Math.round(held.width / dayWidth);
            let days = Math.round((event.clientX - held.x) / dayWidth);
            if (held.edge === 'start') days = Math.min(days, span - 1);
            if (held.edge === 'due') days = Math.max(days, 1 - span);
            held.days = days;

            held.bar.classList.toggle('moving', days !== 0);
            held.bar.style.left = `${held.left + (held.edge === 'due' ? 0 : days * dayWidth)}px`;
            held.bar.style.width = `${held.width + (held.edge === 'start' ? -days : held.edge === 'due' ? days : 0) * dayWidth}px`;
        },
        up(event) {
            const held = this.held;
            if (!held || event.pointerId !== held.id) return;

            this.held = null;
            document.body.classList.remove('dragging');
            held.bar.classList.remove('moving');
            if (held.days === 0) return this.$dispatch('open-task', { taskId: Number(held.bar.dataset.task) });

            const put = () => {
                held.bar.style.left = `${held.left}px`;
                held.bar.style.width = `${held.width}px`;
            };
            this.commit(held.bar, held.edge, held.days, put);
        },
        commit(bar, edge, days, put) {
            const { task, start, due } = bar.dataset;
            const nextStart = edge === 'due' ? start : shifted(start, days);
            const nextDue = edge === 'start' ? due : shifted(due, days);

            return saving(() => this.$wire.setDates(Number(task), nextStart, nextDue, start, due), put).then((answer) => {
                if (answer?.ok === false) return answer.message && say(answer.message);
                say(`${bar.dataset.title} runs ${nextStart} to ${nextDue}.`);
                this.$nextTick(() => document.querySelector(`[data-bar][data-task="${task}"]`)?.focus());
            });
        },
        keys(event) {
            const bar = event.target.closest('[data-bar]');
            const step = { ArrowLeft: -1, ArrowRight: 1 }[event.key];
            if (bar && !event.altKey && (event.key === 'Enter' || event.key === ' ')) {
                event.preventDefault();
                return this.$dispatch('open-task', { taskId: Number(bar.dataset.task) });
            }
            if (!bar || !event.altKey || !step) return;
            event.preventDefault();

            if (event.shiftKey && step < 0 && bar.dataset.start === bar.dataset.due) return;
            this.commit(bar, event.shiftKey ? 'due' : null, step, () => {});
        },
    };
}

// A drop on a board in the sidebar moves the card there.
function boardDrops() {
    document.querySelectorAll('[data-board]').forEach((link) => {
        if (link.dataset.dropReady) return;
        link.dataset.dropReady = '1';
        Sortable.create(link, { group: { name: 'cards', pull: false, put: true }, draggable: '.nothing' });
    });
}

const toBoard = (evt, $wire) => {
    const { item, to } = evt;
    const home = () => putBack(evt);
    return saving(() => $wire.moveToBoard(Number(item.dataset.task), Number(to.dataset.board)), home).then((answer) => {
        if (answer?.ok === false) {
            home();
            return say(answer.message ?? LOST);
        }
        item.remove();
        say(`${item.dataset.title} moved to ${to.textContent.trim()}.`);
    });
};

// My Day: the ordered plan, the lists it is filled from, and the days of the week rack.
function dayPlan() {
    return {
        init() {
            const planned = this.$el.dataset.plan !== undefined;
            this.sorter = sortable(this.$el, {
                keepOrder: !planned,
                pressable: '.tick, .icon-btn',
                sharing: { name: 'day', pull: true, put: planned ? true : (to, from) => from.el.dataset.plan !== undefined },
                drop: (evt) => {
                    const id = Number(evt.item.dataset.task);
                    if (evt.to.dataset.plan !== undefined) return save(evt, () => this.$wire.planIt(id, nextId(evt.item)));
                    if (evt.to.dataset.date !== undefined) return save(evt, () => this.$wire.reschedule(id, evt.to.dataset.date, evt.item.dataset.date || null));
                    return save(evt, () => this.$wire.unplan(id));
                },
            });
        },
        destroy() {
            this.sorter?.destroy();
        },
        keys(event) {
            const card = event.target.closest('[data-task]');
            const step = { ArrowUp: -1, ArrowDown: 1 }[event.key];
            if (!card || !event.altKey || !step) return;
            event.preventDefault();

            const siblings = items(this.$root);
            const index = siblings.indexOf(card);
            if (!siblings[index + step]) return;

            const id = card.dataset.task;
            const before = step < 0 ? Number(siblings[index - 1].dataset.task) : (siblings[index + 2] ? Number(siblings[index + 2].dataset.task) : null);
            saving(() => this.$wire.planIt(Number(id), before), () => {}).then((answer) => {
                if (answer?.ok === false) return;
                say(`${card.dataset.title} moved.`);
                this.$nextTick(() => document.querySelector(`[data-plan] [data-task="${id}"] .grip`)?.focus());
            });
        },
    };
}

function rackDay() {
    return {
        init() {
            this.sorter = Sortable.create(this.$el, {
                group: { name: 'day', pull: false, put: true },
                draggable: '.nothing',
            });
        },
        destroy() {
            this.sorter?.destroy();
        },
    };
}

// One person on the Team page.
function personList() {
    return {
        init() {
            this.sorter = sortable(this.$el, {
                keepOrder: true,
                sharing: 'people',
                drop: (evt) => save(evt, () => this.$wire.reassign(Number(evt.item.dataset.task), evt.to.dataset.person, evt.item.dataset.person)),
            });
        },
        destroy() {
            this.sorter?.destroy();
        },
        keys(event) {
            const card = event.target.closest('[data-task]');
            const step = { ArrowLeft: -1, ArrowRight: 1 }[event.key];
            if (!card || !event.altKey || !step) return;
            event.preventDefault();

            const lists = [...this.$el.closest('[data-rack]').querySelectorAll('[data-list]')];
            const target = lists[lists.indexOf(this.$el) + step];
            if (!target) return;

            const id = card.dataset.task;
            saving(() => this.$wire.reassign(Number(id), target.dataset.person, card.dataset.person), () => {}).then((answer) => {
                if (answer?.ok === false) return answer.message && say(answer.message);
                say(`${card.dataset.title} handed to ${target.dataset.name}.`);
                this.$nextTick(() => document.querySelector(`[data-task="${id}"]`)?.focus());
            });
        },
    };
}

// EA-5 (P-04): the list sends each cell select with only its chosen option. The full list comes from one shared
// <template> the moment the control is touched (pointer, keyboard or focus, before the browser opens it).
function fillLazySelect(select) {
    if (select.dataset.filled === '1') return;
    const source = document.querySelector(`template[data-lazy-options="${select.dataset.lazy}"]`);
    if (!source) return;
    const value = select.value;
    select.replaceChildren(...[...source.content.children].map((option) => {
        const copy = option.cloneNode(true);
        copy.selected = copy.value === value;
        return copy;
    }));
    select.dataset.filled = '1';
}
['pointerdown', 'focusin', 'keydown'].forEach((type) => document.addEventListener(type, (event) => {
    const select = event.target instanceof Element ? event.target.closest('select[data-lazy]') : null;
    if (select) fillLazySelect(select);
}, true));

// EA-5 (U-01): a form that talks to the server cannot be sent twice. From the first send its buttons are off and a
// second send is swallowed until the answer arrives (or 15 seconds pass, if it never does), so a slow connection and a
// second tap no longer make a duplicate task, comment or column.
const busyForms = new Set();

function releaseForms() {
    busyForms.forEach((form) => {
        form.removeAttribute('aria-busy');
        form.querySelectorAll('button[data-busy-off]').forEach((button) => {
            button.disabled = false;
            delete button.dataset.busyOff;
        });
    });
    busyForms.clear();
}

// EA-8 (U-04): an ordinary form that posts to the server (create board) is sent once; a second press while the page is on its
// way is swallowed, and the page itself comes back with the buttons live again.
document.addEventListener('submit', (event) => {
    const plain = event.target;
    if (plain instanceof HTMLFormElement && plain.method.toLowerCase() === 'post' && ![...plain.attributes].some((attribute) => attribute.name.startsWith('wire:')) && !plain.hasAttribute('data-allow-repeat')) {
        if (plain.dataset.sent === '1') {
            event.preventDefault();
            return;
        }
        plain.dataset.sent = '1';
        // Disabled after the browser has read the form, so the button's own value is still sent.
        setTimeout(() => plain.querySelectorAll('button[type=submit], button:not([type])').forEach((button) => { button.disabled = true; }), 0);
        return;
    }
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || ![...form.attributes].some((attribute) => attribute.name.startsWith('wire:submit'))) return;
    if (busyForms.has(form)) {
        event.preventDefault();
        event.stopImmediatePropagation();
        return;
    }
    busyForms.add(form);
    form.setAttribute('aria-busy', 'true');
    form.querySelectorAll('button:not([type=button]):not([disabled])').forEach((button) => {
        button.disabled = true;
        button.dataset.busyOff = '1';
    });
    setTimeout(releaseForms, 15000);
}, true);

// A page restored from the back button is a fresh page: its forms can be sent again.
window.addEventListener('pageshow', (event) => {
    if (!event.persisted) return;
    document.querySelectorAll('form[data-sent="1"]').forEach((form) => {
        delete form.dataset.sent;
        form.querySelectorAll('button[disabled]').forEach((button) => { button.disabled = false; });
    });
});

document.addEventListener('livewire:init', () => {
    window.Livewire.hook('commit', ({ respond }) => respond(() => releaseForms()));
});

document.addEventListener('alpine:init', () => {
    window.Alpine.data('dayPlan', dayPlan);
    window.Alpine.data('rackDay', rackDay);
    window.Alpine.data('personList', personList);
    window.Alpine.data('dayList', dayList);
    window.Alpine.data('timeline', timeline);
    window.Alpine.data('boardColumn', boardColumn);
    window.Alpine.data('stepList', stepList);
    window.Alpine.data('tabKeys', tabKeys);
    window.Alpine.data('pulse', pulse);
    window.Alpine.data('boardLive', boardLive);
});
