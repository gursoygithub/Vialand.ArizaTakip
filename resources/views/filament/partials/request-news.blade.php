{{--
    Keeps the open request page live without loading it again:
    - "request-changed" (RequestNews): the page is drawn again in place, but
      never while a window with a form is open;
    - a link to this same request (a notice in the bell, a push): the page is
      brought up to date, then scrolled to the note, which flashes once;
    - a new note that is on the screen counts as read.

    @var int $ticketId
    @var string $pageId
--}}
@livewire('request-news', ['ticketId' => $ticketId], key('request-news-'.$ticketId))
<script>
    (() => {
        const pageId = @js($pageId);
        const activity = @js(\App\Models\Ticket::SECTION_ACTIVITY);
        const flashed = new Set();
        let due = false;
        let running = null;

        const page = () => window.Livewire?.find(pageId);
        const news = () => document.querySelector('[data-request-news]');
        const newIds = () => (news()?.dataset.requestNews || '').split(',').filter(Boolean).map(Number);
        const row = (id) => document.getElementById('not-' + id);
        const wait = (ms) => new Promise((done) => setTimeout(done, ms));
        const formOpen = () => ['mountedActions', 'mountedFormComponentActions', 'mountedInfolistActions']
            .some((name) => (page()?.get(name) || []).length > 0);

        const flash = (element) => element?.animate(
            [
                { backgroundColor: 'rgba(59,130,246,.22)', boxShadow: '0 0 0 6px rgba(59,130,246,.22)' },
                { backgroundColor: 'rgba(59,130,246,.22)', boxShadow: '0 0 0 6px rgba(59,130,246,.22)', offset: .4 },
                { backgroundColor: 'rgba(59,130,246,0)', boxShadow: '0 0 0 6px rgba(59,130,246,0)' },
            ],
            { duration: 2500, easing: 'ease-out' },
        );

        const markSeen = (ids) => {
            const component = news() && window.Livewire?.find(news().getAttribute('wire:id'));

            if (component && ids.length) {
                component.seen(Math.max(...ids));
            }
        };

        const onScreen = (element) => {
            const box = element?.getBoundingClientRect();

            return !! box && box.height > 0 && box.top >= 60 && box.bottom <= window.innerHeight;
        };

        // New rows the reader has in front of them flash once and are read.
        const settle = () => {
            const ids = newIds();

            if (! ids.length || document.hidden || document.querySelector('.fi-modal-open')) {
                return;
            }

            const visible = ids.filter((id) => onScreen(row(id)));
            visible.filter((id) => ! flashed.has(id)).forEach((id) => {
                flashed.add(id);
                flash(row(id));
            });

            if (visible.length === ids.length) {
                markSeen(ids);
            }
        };

        const refresh = async () => {
            if (formOpen()) {
                due = true;

                return;
            }

            due = false;
            running ??= (async () => {
                try {
                    await page()?.refreshRequest();
                    await wait(80);
                } catch (_) {
                    // Offline or signed out: the next change asks again.
                } finally {
                    running = null;
                }
            })();

            await running;
        };

        const goTo = async (anchor) => {
            const target = document.getElementById(anchor) || document.getElementById(activity);

            if (! anchor || ! target) {
                window.scrollTo({ top: 0, behavior: 'smooth' });

                return;
            }

            const section = target.closest('section.fi-section[id]');

            if (section?.classList.contains('fi-collapsed')) {
                window.dispatchEvent(new CustomEvent('open-section', { detail: { id: section.id } }));
                await wait(250);
            }

            target.scrollIntoView({ behavior: 'smooth', block: target === section ? 'start' : 'center' });
            await wait(500);

            const id = Number(target.id.replace('not-', ''));
            flashed.add(id);
            flash(target);
        };

        // Bring the page up to date, then go to the part.
        const open = async (anchor) => {
            window.dispatchEvent(new CustomEvent('close-modal', { detail: { id: 'database-notifications' } }));
            await refresh();
            history.replaceState(history.state, '', window.location.pathname + (anchor ? '#' + anchor : ''));
            await goTo(anchor);
            settle();
        };

        window.addEventListener('request-changed', async () => {
            await refresh();
            settle();
        });

        window.addEventListener('request-show-news', async () => {
            await refresh();
            const ids = newIds();

            if (ids.length) {
                await goTo('not-' + Math.max(...ids));
                markSeen(ids);
            }
        });

        document.addEventListener('click', (event) => {
            const link = event.target.closest?.('a[href]');

            if (! link || event.defaultPrevented || event.button || event.ctrlKey || event.metaKey || event.shiftKey || link.target === '_blank') {
                return;
            }

            const url = new URL(link.href, window.location.href);

            if (url.origin === window.location.origin && url.pathname === window.location.pathname && ! url.search) {
                event.preventDefault();
                open(url.hash.slice(1));
            }
        });

        // A push notice brings this same tab to another part.
        window.addEventListener('hashchange', () => open(window.location.hash.slice(1)));

        let scrolling = null;
        window.addEventListener('scroll', () => {
            clearTimeout(scrolling);
            scrolling = setTimeout(settle, 300);
        }, { passive: true });
        document.addEventListener('visibilitychange', settle);

        // What waited for a form comes as soon as the form is closed.
        setInterval(async () => {
            if (due && ! formOpen()) {
                await refresh();
                settle();
            }
        }, 1000);

        document.addEventListener('livewire:initialized', () => {
            if (window.location.hash.startsWith('#not-')) {
                setTimeout(() => goTo(window.location.hash.slice(1)), 300);
            }
        });
    })();
</script>
