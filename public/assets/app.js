/*
 * Live job page: poll the JSON endpoint, update the status and the log,
 * then reload once when the job finishes.
 */
(() => {
    const panel = document.querySelector('[data-poll-url]');
    if (!panel) {
        return;
    }

    const url = panel.getAttribute('data-poll-url');
    const every = Math.max(1000, parseInt(panel.getAttribute('data-poll-ms') || '2000', 10));
    const logEl = document.querySelector('[data-job-log]');
    const statusEl = document.querySelector('[data-job-status]');
    const note = document.getElementById('poll-note');

    const tick = async () => {
        try {
            const response = await fetch(url, {
                headers: { Accept: 'application/json' },
                cache: 'no-store',
                credentials: 'same-origin'
            });

            if (!response.ok) {
                throw new Error('status ' + response.status);
            }

            const data = await response.json();

            if (logEl) {
                logEl.textContent = data.log || '(no log lines yet)';
                logEl.scrollTop = logEl.scrollHeight;
            }

            if (statusEl && data.status) {
                statusEl.textContent = data.status;
                statusEl.className = 'badge badge-' + data.status;
            }

            if (data.finished) {
                if (note) {
                    note.textContent = 'Job finished. Reloading…';
                }
                window.location.reload();
                return;
            }
        } catch (error) {
            if (note) {
                note.textContent = 'Cannot reach the server. Retrying…';
            }
        }

        window.setTimeout(tick, every);
    };

    window.setTimeout(tick, every);
})();
