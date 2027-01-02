/*
 * Copy buttons for read-only paths.
 * Live job page: poll the JSON endpoint, update the status and the log,
 * then reload once when the job finishes.
 */
(() => {
    document.addEventListener('click', (event) => {
        const button = event.target instanceof Element ? event.target.closest('[data-copy-text]') : null;
        if (!button) {
            return;
        }

        const text = button.getAttribute('data-copy-text') || '';
        const reset = () => {
            const label = button.getAttribute('data-label') || 'Copy path';
            window.setTimeout(() => {
                button.textContent = label;
            }, 1500);
        };
        const fallback = () => {
            const input = button.closest('.share-path')?.querySelector('input');
            if (input) {
                input.focus();
                input.select();
            }
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(text).then(() => {
                    button.textContent = 'Copied';
                    reset();
                }, () => {
                    button.textContent = 'Select path';
                    reset();
                });
                return;
            }
            const area = document.createElement('textarea');
            area.value = text;
            area.setAttribute('readonly', '');
            area.style.position = 'fixed';
            area.style.opacity = '0';
            document.body.appendChild(area);
            area.select();
            let ok = false;
            try {
                ok = document.execCommand('copy');
            } catch (error) {
                ok = false;
            }
            area.remove();
            button.textContent = ok ? 'Copied' : 'Select path';
            reset();
        };

        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(text).then(() => {
                button.textContent = 'Copied';
                reset();
            }, fallback);
        } else {
            fallback();
        }
    });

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
