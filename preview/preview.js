'use strict';

const entry = document.querySelector('[data-link-entry]');
const link = /^#access=([a-f0-9]{32})\.([a-f0-9]{64})$/.exec(location.hash);
if (entry && link) {
    history.replaceState(null, '', location.pathname + location.search);
    entry.textContent = 'Opening your private preview…';
    fetch('?access=1', {
        method: 'POST',
        body: new URLSearchParams({ access: link[1] + '.' + link[2] }),
        cache: 'no-store',
    }).then((response) => {
        if (response.status === 204) {
            location.replace('?p=' + link[1]);
        } else {
            entry.textContent = response.status === 404
                ? 'This private preview is unavailable.'
                : 'The preview is temporarily unavailable.';
        }
    }).catch(() => {
        entry.textContent = 'The preview is temporarily unavailable.';
    });
}

document.querySelectorAll('[data-copy]').forEach((button) => {
    button.addEventListener('click', async () => {
        const input = button.parentElement.querySelector('input');
        const status = button.parentElement.querySelector('[role=status]');
        try {
            await navigator.clipboard.writeText(input.value);
            status.textContent = 'Copied';
        } catch {
            input.select();
            status.textContent = 'Link selected. Copy it from this field.';
        }
    });
});
document.querySelectorAll('[data-revoke]').forEach((button) => {
    button.addEventListener('click', (event) => {
        if (!window.confirm('Revoke this link? The recipient will lose access.')) {
            event.preventDefault();
        }
    });
});

const timer = document.querySelector('[data-remaining]');
if (timer) {
    const campaignQuery = '?p=' + new URLSearchParams(location.search).get('p');
    const now = () => performance.now();
    let deadline = now() + Number(timer.dataset.remaining) * 1000;
    let nextCheck = now() + 20000;
    let retryAfter = 0;
    let checking = false;

    function tick() {
        const seconds = Math.max(0, Math.ceil((deadline - now()) / 1000));
        const hours = Math.floor(seconds / 3600);
        const minutes = Math.floor(seconds / 60) % 60;
        timer.textContent = seconds > 0
            ? hours + 'h ' + String(minutes).padStart(2, '0') + 'm ' + String(seconds % 60).padStart(2, '0') + 's left'
            : 'Checking access…';
        if (seconds === 0) document.body.style.visibility = 'hidden';
        if (document.visibilityState === 'visible' && now() >= retryAfter && (now() >= nextCheck || seconds === 0)) checkAccess();
    }

    async function checkAccess() {
        if (checking || document.visibilityState !== 'visible') return;
        checking = true;
        try {
            const response = await fetch(campaignQuery + '&status=1', { cache: 'no-store' });
            if (!response.ok) {
                location.reload();
                return;
            }
            const { remaining } = await response.json();
            deadline = now() + remaining * 1000;
            retryAfter = 0;
            nextCheck = now() + 20000;
            document.body.style.visibility = '';
            tick();
        } catch {
            retryAfter = now() + 5000;
        } finally {
            checking = false;
        }
    }

    function onVisible() {
        if (document.visibilityState !== 'visible') return;
        tick();
        checkAccess();
    }
    document.addEventListener('visibilitychange', onVisible);
    window.addEventListener('pagehide', () => { document.body.style.visibility = 'hidden'; });
    window.addEventListener('pageshow', onVisible);
    setInterval(tick, 1000);
    tick();
    onVisible();

}

const conceptScript = document.querySelector('script[data-preview-concept]');
if (conceptScript) {
    document.addEventListener('submit', (event) => {
        if (!(event.target instanceof HTMLFormElement)) return;
        event.preventDefault();
        event.stopImmediatePropagation();
        let status = event.target.querySelector('[data-demo-form-status]');
        if (!status) {
            status = document.createElement('p');
            status.dataset.demoFormStatus = '';
            status.setAttribute('role', 'status');
            event.target.append(status);
        }
        const contact = document.createElement('a');
        contact.href = 'mailto:hello@webgirl.studio?subject=Private%20preview';
        contact.textContent = 'Contact Liana at Web Girl Studio';
        status.replaceChildren('Demo only. ', contact, ' to discuss the concept.');
    }, true);
    const grant = conceptScript.dataset.engagement;
    if (grant && !navigator.webdriver) trackEngagement(grant);
}

function trackEngagement(grant) {
    const id = new URLSearchParams(location.search).get('p');
    const endpoint = '?p=' + id;
    const storageKey = 'wgs-preview-engagement:' + id;
    const idleSession = 30 * 60 * 1000;
    const idleViewing = 30 * 1000;
    const newClicks = () => ({ details: 0, contact: 0, selector: 0, source: 0 });
    const foreground = () => document.visibilityState === 'visible' && document.hasFocus();
    let lastSample = performance.now();
    let lastAttention = lastSample;
    let lastFlush = lastSample;
    let activeMs = 0;
    let depth = 0;
    let clicks = newClicks();
    let session = null;
    let sent = '';

    function updateSession() {
        const now = Date.now();
        if (session === null) {
            try {
                const previous = JSON.parse(sessionStorage.getItem(storageKey));
                if (previous && typeof previous.id === 'string' && Number.isFinite(previous.touched)) {
                    session = previous;
                }
            } catch {
                // The current page can still track a session when browser storage is unavailable.
            }
        }
        if (session === null || now - session.touched >= idleSession) {
            flush();
            const bytes = crypto.getRandomValues(new Uint8Array(16));
            session = { id: Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('') };
            activeMs = 0;
            depth = 0;
            clicks = newClicks();
            sent = '';
        }
        session.touched = now;
        try {
            sessionStorage.setItem(storageKey, JSON.stringify(session));
        } catch {
            // Keep session state in memory for this page.
        }
    }

    function sample() {
        const now = performance.now();
        if (foreground() && now - lastAttention <= idleViewing) {
            updateSession();
            activeMs += Math.min(now - lastSample, 1500);
            updateDepth();
        }
        lastSample = now;
    }

    function updateDepth() {
        const available = document.documentElement.scrollHeight - innerHeight;
        const progress = available <= 0 ? 100 : Math.min(100, Math.max(0, Math.round(scrollY / available * 100)));
        depth = Math.max(depth, progress);
    }

    function flush() {
        const seconds = Math.floor(activeMs / 1000);
        if (session === null || (seconds < 3 && !Object.values(clicks).some(Boolean))) return;
        const payload = JSON.stringify({ grant, session: session.id, seconds, depth, clicks });
        if (payload === sent) return;
        sent = payload;
        fetch(endpoint, {
            method: 'POST',
            body: payload,
            headers: { 'Content-Type': 'application/json' },
            cache: 'no-store',
            keepalive: true,
        }).then((response) => {
            if (response.status >= 500 && sent === payload) sent = '';
        }).catch(() => {
            if (sent === payload) sent = '';
        });
    }

    function attention() {
        const now = performance.now();
        if (now - lastAttention >= idleViewing || !foreground()) lastSample = now;
        lastAttention = now;
    }

    function trackClick(event) {
        if (!event.isTrusted || !foreground() || (event.type === 'auxclick' && event.button !== 1)) return;
        const control = event.target.closest('a, button, [data-preview-cta]');
        if (!control) return;
        const href = control.getAttribute('href') || '';
        const label = control.dataset.previewCta;
        let type;
        if (/^mailto:hello@webgirl\.studio(?:\?|$)/i.test(href)) type = 'contact';
        else if (control.matches('[data-length]') || label === 'selector') type = 'selector';
        else if ((control.matches('footer a') || label === 'source') && href.startsWith('https://')) type = 'source';
        else if (href === '#details' || label === 'details' || control.matches('a.cta[href^="#"]')) type = 'details';
        if (!type) return;
        attention();
        sample();
        clicks[type]++;
        flush();
    }

    for (const type of ['pointerdown', 'keydown', 'wheel', 'touchstart']) {
        window.addEventListener(type, (event) => {
            if (event.isTrusted && foreground()) attention();
        }, { passive: true });
    }
    window.addEventListener('scroll', () => {
        if (foreground() && session !== null) updateDepth();
    }, { passive: true });
    window.addEventListener('focus', () => { lastSample = performance.now(); attention(); });
    window.addEventListener('blur', () => { flush(); lastSample = performance.now(); });
    document.addEventListener('visibilitychange', () => {
        lastSample = performance.now();
        if (foreground()) attention();
        else flush();
    });
    window.addEventListener('pagehide', flush);
    document.addEventListener('click', trackClick, true);
    document.addEventListener('auxclick', trackClick, true);
    setInterval(() => {
        sample();
        const now = performance.now();
        const seconds = Math.floor(activeMs / 1000);
        if ((sent === '' && seconds >= 3) || now - lastFlush >= 15000) {
            flush();
            lastFlush = now;
        }
    }, 1000);
}

const bulkForm = document.querySelector('#bulk-campaigns');
if (bulkForm) {
    const selectPage = bulkForm.querySelector('[data-select-page]');
    const rows = [...document.querySelectorAll('input[name="ids[]"][form="bulk-campaigns"]')];
    selectPage.addEventListener('change', () => {
        rows.forEach((row) => { row.checked = selectPage.checked; });
    });
    rows.forEach((row) => row.addEventListener('change', () => {
        const selected = rows.filter((item) => item.checked).length;
        selectPage.checked = selected === rows.length;
        selectPage.indeterminate = selected > 0 && selected < rows.length;
    }));
    bulkForm.addEventListener('submit', (event) => {
        const action = bulkForm.elements.operation.value;
        if (!rows.some((row) => row.checked)) {
            event.preventDefault();
            selectPage.focus();
            return;
        }
        if (['expire', 'revoke', 'archive'].includes(action) &&
            !window.confirm('Withdraw access for the selected campaigns?')) {
            event.preventDefault();
        }
    });
}
