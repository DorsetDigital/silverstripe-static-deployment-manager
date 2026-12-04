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
    function chooseDate(callback, title, actionLabel) {
        const dialog = $('<div class="deployment-date-dialog"/>').appendTo('body');
        const form = $('<form/>').appendTo(dialog);
        const field = $('<div class="form-group"/>').appendTo(form);
        $('<label for="deployment-date-input">Deployment date and time</label>').appendTo(field);
        const input = $('<input id="deployment-date-input" type="datetime-local" class="form-control" required/>').appendTo(field);
        let selected = null;
        form.on('submit', function (event) {
            event.preventDefault();
            if (!form[0].reportValidity()) return;
            selected = input.val();
            dialog.dialog('close');
        });
        dialog.dialog({
            title: title,
            modal: true,
            resizable: false,
            width: Math.min(480, window.innerWidth - 32),
            buttons: [
                { text: 'Cancel', class: 'btn btn-outline-secondary', click: function () { dialog.dialog('close'); } },
                { text: actionLabel, class: 'btn btn-primary text-white', click: function () { form[0].requestSubmit(); } }
            ],
            close: function () {
                dialog.dialog('destroy').remove();
                if (selected) callback(selected);
            }
        });
    }
    function confirmBuildNow(callback) {
        const dialog = $('<div class="deployment-build-dialog"/>').appendTo('body');
        dialog.append(
            $('<p/>').text('This will submit a build request immediately, combining any pending deployments that are due.'),
            $('<p/>').text('Deployments scheduled for a future date will remain in the pending queue.'),
            $('<p/>').text('Combined requests will be removed from the pending list and the submitted build will appear in the deployment history.'),
            $('<p/>').text('The build provider will determine when the build starts.')
        );
        let confirmed = false;
        dialog.dialog({
            title: 'Build website now?',
            modal: true,
            resizable: false,
            width: Math.min(480, window.innerWidth - 32),
            buttons: [
                { text: 'Cancel', class: 'btn btn-outline-secondary', click: function () { dialog.dialog('close'); } },
                { text: 'Build now', class: 'btn btn-primary text-white', click: function () {
                    confirmed = true;
                    dialog.dialog('close');
                } }
            ],
            close: function () {
                dialog.dialog('destroy').remove();
                if (confirmed) callback();
            }
        });
    }
    let confirmedBuildButton = null;
    document.addEventListener('click', function (event) {
        const buildButton = event.target.closest('[name="action_doBuildNow"]');
        if (buildButton && buildButton.closest('form')?.querySelector('.deployment-poll-marker')) {
            if (confirmedBuildButton === buildButton) return;
            event.preventDefault();
            event.stopImmediatePropagation();
            confirmBuildNow(() => {
                if (!document.contains(buildButton)) return;
                confirmedBuildButton = buildButton;
                try {
                    buildButton.click();
                } finally {
                    confirmedBuildButton = null;
                }
            });
            return;
        }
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
            chooseDate(value => { set('ScheduledFor', value); submit(); },
                action === 'doReschedule' ? 'Reschedule deployment' : 'Schedule deployment',
                action === 'doReschedule' ? 'Reschedule' : 'Schedule');
        } else submit();
    }, true);
    document.addEventListener('visibilitychange', function () {
        clearTimeout(timer);
        if (!document.hidden) schedule(0);
    });
})(jQuery);
