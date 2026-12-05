/* Network install selection and five-second progress refresh. */
(() => {
    'use strict';
    // A background tab must stop extending the admin's session even if a job never finishes.
    const pollDeadline = Date.now() + 20 * 60 * 1000;
    const pollInterval = 5000;

    for (const form of document.querySelectorAll('[data-li-pick]')) {
        const all = form.querySelector('[data-li-all]');
        const boxes = Array.from(form.elements).filter(input => input.name === 'node_ids[]');
        const sync = () => {
            const count = boxes.filter(box => box.checked).length;
            all.checked = count > 0 && count === boxes.length;
            all.indeterminate = count > 0 && count < boxes.length;
        };
        all.disabled = boxes.length === 0;
        all.addEventListener('change', () => {
            for (const box of boxes) box.checked = all.checked;
            sync();
        });
        for (const box of boxes) box.addEventListener('change', sync);
        sync();
    }

    const panels = new Map();
    for (const panel of document.querySelectorAll('[data-li-status][data-li-done="0"]')) {
        const job = panel.dataset.liStatus;
        if (!panels.has(job)) panels.set(job, []);
        panels.get(job).push(...panel.querySelectorAll('[data-li-ip]'));
    }
    for (const chip of document.querySelectorAll('[data-li-chip]')) {
        panels.get(chip.dataset.liChip)?.push(chip);
    }
    for (const [job, elements] of panels) {
        const poll = async () => {
            if (Date.now() >= pollDeadline) return;
            try {
                const response = await fetch('network.php?li_status=' + encodeURIComponent(job), { cache: 'no-store' });
                if (!response.ok) return;
                const status = await response.json();
                if (typeof status.done !== 'boolean' || !Array.isArray(status.targets)) return;
                const targets = new Map();
                for (const target of status.targets) {
                    if (!target || !['ip', 'label', 'cls', 'text'].every(key => typeof target[key] === 'string')) return;
                    if (targets.has(target.ip)) return;
                    targets.set(target.ip, target);
                }
                if (elements.some(element => !targets.has(element.dataset.liIp))) return;
                for (const element of elements) {
                    const target = targets.get(element.dataset.liIp);
                    const label = element.querySelector('[data-li-label]');
                    const explanation = element.querySelector('[data-li-text]');
                    if (label.textContent !== target.label) label.textContent = target.label;
                    if (label.className !== target.cls) label.className = target.cls;
                    if (explanation.textContent !== target.text) explanation.textContent = target.text;
                }
                if (!status.done && Date.now() + pollInterval < pollDeadline) window.setTimeout(poll, pollInterval);
            } catch {
                // Keep the last reported state if the connection or response fails.
            }
        };
        window.setTimeout(poll, pollInterval);
    }
})();
