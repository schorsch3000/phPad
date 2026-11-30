// Presentation: the presenter (holder of the control token) changes slides; everyone else with the link follows.
// The slides are the pad's text split at "---" lines and update live while the pad is edited.
// The presenter can open a speaker view (?speaker, a second window for the laptop screen): the slide, the
// next one, the speaker notes ("Note:" in a slide) and a clock. Both windows control the presentation.

import { api, clientId } from '../api.js';
import { h, icon, toast } from '../dom.js';
import { getPresenterToken } from '../local.js';
import { navigate } from '../router.js';
import { renderInto, slideNotes, splitSlides } from '../markdown.js';
import { siteTitle } from '../sitestyle.js';
import { PadSync } from '../sync.js';
import { showTitleInUrl, titleOf } from '../titlehash.js';

const HEARTBEAT = 10_000;
const PRESENTER_TIMEOUT = 35_000; // the server's 30 s plus some slack

export function presentView(root, me, padId, pid) {
    const token = getPresenterToken(pid);
    const isPresenter = token !== null;
    const speaker = isPresenter && new URLSearchParams(location.search).has('speaker');
    const sync = new PadSync(padId, { canWrite: false });
    const timers = [];
    let events = null;

    let slides = [''];
    let current = 0; // slide shown here
    let presenterSlide = 0; // slide the presenter is on
    let follow = true;
    let lastBeat = Date.now();
    let ended = false;

    const slideEl = h('section', { class: 'slide markdown', 'aria-live': 'polite' });
    const counter = h('span', { class: 'counter' });
    const followBox = h('input', { type: 'checkbox', id: 'follow', checked: true });
    const liveLabel = h(
        'span',
        { class: 'live' },
        h('span', { class: 'dot live', 'aria-hidden': 'true' }),
        isPresenter ? 'You are presenting' : 'Live',
    );

    // the speaker view's side panel: the next slide, the notes, the time since it opened
    const nextEl = h('section', { class: 'slide markdown' });
    const notesEl = h('div', { class: 'speaker-notes markdown' });
    const clock = h('span', { class: 'speaker-clock' }, '0:00');
    const startedAt = Date.now();
    const side = speaker
        ? h(
              'aside',
              { class: 'speaker-side' },
              h('div', { class: 'speaker-label' }, 'Next'),
              h('div', { class: 'speaker-next' }, nextEl),
              h('div', { class: 'speaker-label' }, 'Notes ', clock),
              notesEl,
          )
        : null;

    const controls = isPresenter
        ? [
              !speaker &&
                  h(
                      'button',
                      {
                          class: 'btn on-dark',
                          onclick: openSpeakerView,
                          title: 'A second window with the notes and the next slide, for your own screen',
                      },
                      'Speaker view',
                  ),
              h('button', { class: 'btn on-dark', onclick: copyLink }, icon('link', 14), 'Copy viewer link'),
              h('button', { class: 'btn on-dark', onclick: end }, 'End presentation'),
          ]
        : [h('label', { class: 'follow', for: 'follow' }, followBox, 'Follow presenter')];

    const fullscreenBtn = h(
        'button',
        {
            class: 'icon-btn on-dark',
            'aria-label': 'Fullscreen (F)',
            title: 'Fullscreen (F)',
            onclick: toggleFullscreen,
        },
        icon('fullscreen'),
    );
    const presentEl = h(
        'div',
        { class: speaker ? 'present speaker' : 'present' },
        h('div', { class: 'stage' }, slideEl),
        side,
        h(
            'footer',
            { class: 'present-foot' },
            liveLabel,
            h(
                'div',
                { class: 'nav' },
                h(
                    'button',
                    { class: 'icon-btn on-dark', 'aria-label': 'Previous slide', onclick: () => go(current - 1) },
                    icon('prev'),
                ),
                counter,
                h(
                    'button',
                    { class: 'icon-btn on-dark', 'aria-label': 'Next slide', onclick: () => go(current + 1) },
                    icon('next'),
                ),
            ),
            h('div', { class: 'row-8' }, controls, fullscreenBtn),
        ),
    );
    root.append(presentEl);

    function toggleFullscreen() {
        if (document.fullscreenElement) document.exitFullscreen().catch(() => {});
        else document.documentElement.requestFullscreen?.().catch(() => {});
    }

    // the controls fade out while the mouse rests, so the slide gets the whole screen
    let idleTimer = 0;
    function wake() {
        presentEl.classList.remove('idle');
        clearTimeout(idleTimer);
        idleTimer = setTimeout(() => presentEl.classList.add('idle'), 2500);
    }
    for (const type of ['mousemove', 'pointerdown', 'touchstart'])
        presentEl.addEventListener(type, wake, { passive: true });
    wake();

    function renderSlide() {
        current = Math.max(0, Math.min(current, slides.length - 1));
        const { body, notes } = slideNotes(slides[current] ?? '');
        renderInto(slideEl, body);
        counter.textContent = `${current + 1} / ${slides.length}`;
        if (speaker) {
            if (current + 1 < slides.length) renderInto(nextEl, slideNotes(slides[current + 1]).body);
            else nextEl.replaceChildren(h('p', { class: 'muted' }, 'End of the presentation'));
            if (notes) renderInto(notesEl, notes);
            else
                notesEl.replaceChildren(
                    h('p', { class: 'muted' }, 'No notes for this slide. Start them with "Note:".'),
                );
        }
    }

    function openSpeakerView() {
        // the new window gets a copy of this tab's sessionStorage, and with it the control token
        const w = window.open(`${location.pathname}?speaker`, `phpad-speaker-${pid}`, 'popup,width=1100,height=700');
        if (!w) toast('The browser blocked the window: allow pop-ups for this site');
    }
    if (speaker) {
        timers.push(
            setInterval(() => {
                const s = Math.floor((Date.now() - startedAt) / 1000);
                clock.textContent = `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
            }, 1000),
        );
    }

    /** Local navigation: the presenter publishes it, a viewer stops following. */
    function go(index) {
        if (ended) return;
        const next = Math.max(0, Math.min(index, slides.length - 1));
        if (next === current) return;
        current = next;
        renderSlide();
        if (isPresenter) {
            api(`/api/presentations/${pid}/slide`, { method: 'POST', json: { token, slide: current } }).catch(
                handleControlError,
            );
        } else if (follow) {
            follow = false;
            followBox.checked = false;
        }
    }

    followBox.addEventListener('change', () => {
        follow = followBox.checked;
        if (follow) {
            current = presenterSlide;
            renderSlide();
        }
    });

    function onKey(e) {
        if (e.target.closest('input, textarea, [contenteditable]')) return;
        if (['ArrowRight', 'PageDown', ' '].includes(e.key)) go(current + 1);
        else if (['ArrowLeft', 'PageUp'].includes(e.key)) go(current - 1);
        else if (e.key === 'Home') go(0);
        else if (e.key === 'End') go(slides.length - 1);
        else if (e.key === 'f' || e.key === 'F') toggleFullscreen();
        else return;
        e.preventDefault();
    }
    document.addEventListener('keydown', onKey);
    window.addEventListener('themechange', renderSlide); // diagrams are drawn in the mode's colors

    // pad content, live
    sync.text.observe(() => {
        slides = splitSlides(sync.text.toString());
        showTitleInUrl(titleOf(sync.text.toString())); // so the copied viewer link has context
        renderSlide();
    });
    sync.addEventListener('loaded', () => {
        slides = splitSlides(sync.text.toString());
        showTitleInUrl(titleOf(sync.text.toString())); // so the copied viewer link has context
        renderSlide();
    });
    sync.connect();

    // presentation state
    async function loadState() {
        try {
            const state = await api(`/api/presentations/${pid}`);
            if (state.pad_id !== padId) throw new Error('wrong pad');
            presenterSlide = state.slide;
            if (state.ended) return showEnded();
            if (follow || isPresenter) {
                current = state.slide;
                renderSlide();
            }
        } catch {
            showEnded();
        }
    }

    events = new EventSource(`/events/presentation/${pid}`);
    events.onopen = loadState;
    events.onmessage = (e) => {
        const msg = JSON.parse(e.data);
        lastBeat = Date.now();
        if (msg.type === 'slide') {
            presenterSlide = msg.slide;
            // the presenter's other window (speaker view, or the slides) changed the slide: follow it
            if (isPresenter ? msg.client !== clientId && msg.slide !== current : follow) {
                current = msg.slide;
                renderSlide();
            }
        } else if (msg.type === 'ended') {
            showEnded();
        }
    };

    if (isPresenter) {
        timers.push(
            setInterval(() => {
                api(`/api/presentations/${pid}/heartbeat`, { method: 'POST', json: { token } }).catch(
                    handleControlError,
                );
            }, HEARTBEAT),
        );
    } else {
        // no news from the presenter for a while: ask the server whether the presentation is over
        timers.push(
            setInterval(() => {
                if (!ended && Date.now() - lastBeat > PRESENTER_TIMEOUT) {
                    lastBeat = Date.now();
                    loadState();
                }
            }, 5_000),
        );
    }

    function handleControlError(err) {
        if (err.status === 410 || err.status === 403) showEnded();
    }

    async function copyLink() {
        try {
            await navigator.clipboard.writeText(location.href);
            toast('Viewer link copied');
        } catch {
            prompt('Viewer link', location.href);
        }
    }

    async function end() {
        try {
            await api(`/api/presentations/${pid}/end`, { method: 'POST', json: { token } });
        } catch {
            // ends by timeout anyway
        }
        navigate(`/p/${padId}`);
    }

    function showEnded() {
        if (ended) return;
        ended = true;
        events?.close();
        root.append(
            h(
                'div',
                { class: 'overlay' },
                h(
                    'div',
                    { class: 'card' },
                    h('h1', {}, 'The presentation has ended'),
                    h(
                        'div',
                        { class: 'actions' },
                        h(
                            'a',
                            {
                                class: 'btn primary',
                                href: `/p/${padId}`,
                                onclick: (e) => {
                                    e.preventDefault();
                                    navigate(`/p/${padId}`);
                                },
                            },
                            'Open the pad',
                        ),
                    ),
                ),
            ),
        );
    }

    renderSlide();
    document.title = `Presentation · ${siteTitle()}`;

    return () => {
        clearTimeout(idleTimer);
        if (document.fullscreenElement) document.exitFullscreen().catch(() => {});
        document.removeEventListener('keydown', onKey);
        window.removeEventListener('themechange', renderSlide);
        timers.forEach(clearInterval);
        events?.close();
        sync.disconnect();
        document.title = siteTitle();
    };
}
