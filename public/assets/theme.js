/*
 * Theme choice: light, dark or system. Dark is the default.
 * The value lives in localStorage; CSS does the rest through data-theme on <html>.
 * This script runs in <head>, so the correct theme is set before the first paint.
 */
(() => {
    const KEY = 'siteanvil-theme';
    const choices = ['system', 'light', 'dark'];

    const read = () => {
        try {
            const saved = localStorage.getItem(KEY);
            return choices.includes(saved) ? saved : 'dark';
        } catch (error) {
            return 'dark';
        }
    };

    const apply = (choice) => {
        document.documentElement.setAttribute('data-theme', choice);

        const picker = document.querySelector('[data-theme-pick]');
        if (picker) {
            picker.value = choice;
        }
    };

    apply(read());

    document.addEventListener('DOMContentLoaded', () => {
        const picker = document.querySelector('[data-theme-pick]');
        if (!picker) {
            return;
        }

        picker.value = read();
        picker.addEventListener('change', () => {
            const choice = choices.includes(picker.value) ? picker.value : 'system';

            try {
                localStorage.setItem(KEY, choice);
            } catch (error) {
                // A private window may refuse storage. The choice still applies on this page.
            }

            apply(choice);
        });
    });

    // Keep other open tabs in step.
    window.addEventListener('storage', (event) => {
        if (event.key === KEY) {
            apply(read());
        }
    });
})();
