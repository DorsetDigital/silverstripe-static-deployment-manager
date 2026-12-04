(function ($) {
    'use strict';
    let timer, running = false, marker, previous;
    function schedule(delay) {
        clearTimeout(timer);
        if (marker && document.contains(marker) && !document.hidden) {
            timer = setTimeout(poll, delay);
        }
    }
    async function poll() {
        if (running || !marker || !document.contains(marker) || document.hidden) return;
        const current = marker;
        running = true;
        let delay = 60000;
        try {
            const response = await fetch(current.dataset.url, { credentials: 'same-origin', cache: 'no-store' });
            if (!response.ok) throw new Error('Queue state unavailable');
            const state = await response.json();
            if (marker !== current || !document.contains(current)) return;
            const form = $(current).closest('form');
            for (const [key, name] of [['pending', 'PendingRequests'], ['history', 'DeploymentHistory']]) {
                if (!previous || previous[key] !== state[key]) {
                    const grid = form.find('.ss-gridfield').filter(function () {
                        return this.id.endsWith('_' + name);
                    });
                    if (grid.length && typeof grid.reload === 'function') {
                        await new Promise((resolve) => {
                            grid.reload({}, resolve);
                        });
                    }
                }
            }
            previous = state;
            delay = state.active ? 15000 : 60000;
        } catch (error) {
            delay = 60000;
        } finally {
            running = false;
            schedule(marker === current ? delay : 0);
        }
    }
    $.entwine('ss', function ($) {
        $('.deployment-poll-marker').entwine({
            onmatch: function () {
                marker = this[0];
                previous = null;
                schedule(0);
                this._super();
            },
            onunmatch: function () {
                if (marker === this[0]) {
                    clearTimeout(timer);
                    marker = null;
                }
                this._super();
            }
        });
    });
    document.addEventListener('visibilitychange', function () {
        clearTimeout(timer);
        if (!document.hidden) schedule(0);
    });
})(jQuery);
