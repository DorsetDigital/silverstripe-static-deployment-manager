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
                    const grid = form.find('.grid-field').filter(function () {
                        return this.id.endsWith('_' + name);
                    });
                    const nativeGrid = grid.entwine('ss');
                    if (!grid.length || typeof nativeGrid.reload !== 'function') {
                        throw new Error('Deployment GridField unavailable');
                    }
                    await new Promise((resolve, reject) => {
                        nativeGrid.reload({
                            data: [{ triggerChange: false }],
                            timeout: 15000,
                            error: reject
                        }, resolve);
                    });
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
    function chooseDate(callback) {
        const dialog = document.createElement('dialog');
        dialog.innerHTML = '<form method="dialog"><h3>Schedule deployment</h3><label>Choose date and time <input type="datetime-local" required></label><div class="mt-3"><button class="btn btn-secondary" value="cancel" formnovalidate>Cancel</button> <button class="btn btn-primary" value="schedule">Schedule</button></div></form>';
        document.body.appendChild(dialog);
        dialog.addEventListener('close', function () {
            const value = dialog.querySelector('input').value;
            if (dialog.returnValue === 'schedule' && value) callback(value);
            dialog.remove();
        });
        dialog.showModal();
    }
    document.addEventListener('click', function (event) {
        const button = event.target.closest('.deployment-row-action, .deployment-schedule');
        if (!button) return;
        const form = button.closest('form');
        if (!form || !form.querySelector('.deployment-poll-marker')) return;
        event.preventDefault();
        event.stopImmediatePropagation();
        const action = button.dataset.action || 'doSchedule';
        const set = (name, value) => { form.elements.namedItem(name).value = value; };
        const submit = () => {
            const target = form.querySelector('[name="action_' + action + '"]');
            if (target) {
                target.classList.remove('deployment-schedule');
                target.click();
                if (action === 'doSchedule') target.classList.add('deployment-schedule');
            }
        };
        set('RequestID', '');
        set('DeploymentID', '');
        set('ConfirmUnknown', '');
        set('ScheduledFor', '');
        if (action === 'doCancelRequest' || action === 'doReschedule') set('RequestID', button.dataset.record);
        if (action === 'doCancelDeployment' || action === 'doRetry') set('DeploymentID', button.dataset.record);
        if (action === 'doRetry' && button.dataset.unknown === '1') {
            if (!window.confirm('The previous submission may have succeeded. Retrying may duplicate a build. Continue?')) return;
            set('ConfirmUnknown', '1');
        }
        if (action.startsWith('doCancel') && !window.confirm('Cancel this deployment?')) return;
        if (action === 'doSchedule' || action === 'doReschedule') {
            chooseDate(value => { set('ScheduledFor', value); submit(); });
        } else submit();
    }, true);
    document.addEventListener('visibilitychange', function () {
        clearTimeout(timer);
        if (!document.hidden) schedule(0);
    });
})(jQuery);
