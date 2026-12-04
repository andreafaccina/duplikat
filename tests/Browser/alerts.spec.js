import { test, expect } from '@playwright/test';

const metric = () => ({ samples: 0, p50_ms: null, p95_ms: null, max_ms: null });
const snapshot = () => ({ generated_at: '2026-12-04T12:00:00Z', thresholds: { heartbeat_stale_seconds: 30, pending_stale_seconds: 60, latency_window_hours: 24, latency_sample_limit: 500 }, summary: { status: 'idle', connections_total: 0, connections_online: 0, connections_attention: 0, issues_total: 0, uncertain_commands: 0, paper_failed: 0, pending_stale: 0 }, connections: [], issues: [], latency: { source: 'terminal_commands', window_hours: 24, sample_limit: 500, samples: 0, queue_wait: metric(), confirmation: metric(), total: metric() } });
const notification = (changes = {}) => ({ id: 21, code: 'terminal_uncertain_commands', source: 'terminals', entity_id: null, severity: 'critical', issue_count: 2, status: 'active', generation: 3, first_seen_at: '2026-12-04T11:58:00Z', last_seen_at: '2026-12-04T12:00:00Z', activated_at: '2026-12-04T12:00:00Z', resolved_at: null, read_at: null, ...changes });

async function mockAlerts(page, options = {}) {
    let authenticated = options.authenticated ?? true;
    let items = options.items ?? [notification()];
    let preferences = { email_enabled: false, email_min_severity: 'critical', email_available: true, ...options.preferences };
    const calls = { inbox: 0, preferences: 0, snapshots: 0, reads: [], preferenceWrites: [], cursors: [], mutations: [] };
    await page.route('**/api/v1/**', async route => {
        const request = route.request(), url = new URL(request.url()), path = url.pathname, method = request.method();
        const body = method === 'GET' ? null : request.postDataJSON();
        const respond = result => result?.status ? route.fulfill({ status: result.status, json: { message: result.message || 'Servizio temporaneamente non disponibile.', ...(result.status === 401 ? { csrf_token: 'csrf_revoked' } : {}) } }) : route.fulfill({ json: result });
        if (method !== 'GET') calls.mutations.push({ path, method });
        if (path === '/api/v1/overview') return authenticated ? respond({ user: { id: 1, name: 'Alert Tester', email: 'alerts@example.test', email_verified_at: options.verified === false ? null : '2026-12-04T09:00:00Z', copy_paused: false }, accounts: [], rules: [], positions: [], stats: {} }) : respond({ status: 401 });
        if (path === '/api/v1/executions' || path === '/api/v1/audit') return respond({ data: [], next_cursor: null });
        if (path === '/api/v1/login') {
            if (options.challenge) return route.fulfill({ status: 202, json: { two_factor_required: true, csrf_token: 'csrf_challenge' } });
            authenticated = true; return respond({ user: { id: 1 }, csrf_token: 'csrf_signed_in' });
        }
        if (path === '/api/v1/two-factor/challenge') { authenticated = true; return respond({ user: { id: 1 }, csrf_token: 'csrf_signed_in' }); }
        if (path === '/api/v1/logout') { authenticated = false; return route.fulfill({ status: 204 }); }
        if (path === '/api/v1/monitoring') {
            const result = options.snapshots?.[Math.min(calls.snapshots, options.snapshots.length - 1)] ?? snapshot();
            calls.snapshots++; return respond(result);
        }
        if (path === '/api/v1/alerts') {
            const index = calls.inbox++;
            if (options.revoke && index > 0) return respond({ status: 401 });
            const result = options.inboxes?.[Math.min(index, options.inboxes.length - 1)];
            if (result) return respond(result);
            const cursor = url.searchParams.get('cursor'); calls.cursors.push(cursor);
            const data = cursor ? options.older ?? [] : items;
            return respond({ data, unread_count: items.filter(item => !item.read_at).length, next_cursor: !cursor ? options.nextCursor ?? null : null });
        }
        if (/^\/api\/v1\/alerts\/\d+\/read$/.test(path)) {
            calls.reads.push(body);
            if (options.conflict && calls.reads.length === 1) { items = [notification({ generation: 4, issue_count: 5 })]; return respond({ status: 409, message: 'La segnalazione è cambiata.' }); }
            const id = Number(path.split('/')[4]);
            items = items.map(item => item.id === id ? { ...item, read_at: '2026-12-04T12:05:00Z' } : item);
            return respond({ alert: items.find(item => item.id === id), unread_count: items.filter(item => !item.read_at).length });
        }
        if (path === '/api/v1/alert-preferences') {
            if (method === 'PATCH') { calls.preferenceWrites.push(body); preferences = { ...preferences, ...body }; return respond(preferences); }
            const result = options.preferenceResponses?.[Math.min(calls.preferences, options.preferenceResponses.length - 1)] ?? preferences;
            calls.preferences++; return respond(result);
        }
        return respond({ status: 404 });
    });
    return calls;
}

async function openInbox(page) {
    await page.goto('/');
    await page.getByRole('button', { name: 'Monitoraggio', exact: true }).click();
}

const inbox = page => page.getByRole('region', { name: 'Centro notifiche', exact: true });
const preferencesForm = page => page.getByRole('form', { name: 'Preferenze email operative', exact: true });

test('notifications load on demand and reading an active alert does not resolve or retry it', async ({ page }) => {
    const calls = await mockAlerts(page, { items: [notification(), notification({ id: 20, code: 'paper_failed', source: 'activity', status: 'resolved', generation: 1, resolved_at: '2026-12-04T12:02:00Z', read_at: '2026-12-04T12:03:00Z' })] });
    await page.goto('/');
    await expect(page.getByRole('heading', { name: 'Cockpit', exact: true })).toBeVisible();
    expect(calls.inbox).toBe(0); expect(calls.preferences).toBe(0);
    await page.getByRole('button', { name: 'Monitoraggio', exact: true }).click();
    await expect(inbox(page).getByText('1 notifica da leggere.', { exact: false })).toBeVisible();
    const active = inbox(page).getByRole('listitem').filter({ hasText: 'Comandi MetaTrader con esito da riconciliare' });
    await expect(active.getByText('Attiva', { exact: true })).toBeVisible();
    await expect(inbox(page).getByText('Rientrata', { exact: true })).toBeVisible();
    await active.getByRole('button', { name: 'Segna come letta', exact: true }).click();
    await expect(active.getByText('Letta', { exact: true })).toBeVisible();
    await expect(active.getByText('Attiva', { exact: true })).toBeVisible();
    await expect(inbox(page).getByText('0 notifiche da leggere.', { exact: false })).toBeVisible();
    expect(calls.reads).toEqual([{ generation: 3 }]);
    expect(calls.mutations).toEqual([{ path: '/api/v1/alerts/21/read', method: 'PATCH' }]);
});

test('cursor pagination keeps earlier notifications visible', async ({ page }) => {
    const cursor = 'older/page+encoded=';
    const calls = await mockAlerts(page, { nextCursor: cursor, older: [notification({ id: 12, code: 'paper_failed', source: 'activity', status: 'resolved', resolved_at: '2026-12-04T11:00:00Z', read_at: '2026-12-04T11:10:00Z' })] });
    await openInbox(page);
    await inbox(page).getByRole('button', { name: 'Carica notifiche precedenti', exact: true }).click();
    await expect(inbox(page).getByRole('listitem')).toHaveCount(2);
    await expect(inbox(page).getByText('Comandi MetaTrader con esito da riconciliare', { exact: true })).toBeVisible();
    await expect(inbox(page).getByText('Operazioni paper con elaborazione interrotta', { exact: true })).toBeVisible();
    expect(calls.cursors).toEqual([null, cursor]);
    await expect(inbox(page).getByRole('button', { name: 'Carica notifiche precedenti', exact: true })).toHaveCount(0);
});

test('an occurrence conflict refreshes the new unread alert before another read attempt', async ({ page }) => {
    const calls = await mockAlerts(page, { conflict: true });
    await openInbox(page);
    const read = inbox(page).getByRole('button', { name: 'Segna come letta', exact: true });
    await read.click();
    await expect(inbox(page).getByText('La segnalazione è cambiata.', { exact: false })).toBeVisible();
    await expect(inbox(page).getByText('5 segnalazioni nell’ultima rilevazione', { exact: true })).toBeVisible();
    await expect(inbox(page).getByText('Da leggere', { exact: true })).toBeVisible();
    await read.click();
    await expect(inbox(page).getByText('Letta', { exact: true })).toBeVisible();
    expect(calls.reads).toEqual([{ generation: 3 }, { generation: 4 }]);
});

test('notifications remain available without a snapshot and failed refreshes preserve previous panels', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    const first = { data: [notification()], unread_count: 1, next_cursor: null };
    await mockAlerts(page, { snapshots: [{ status: 503 }, snapshot()], inboxes: [first, { status: 503 }], preferenceResponses: [{ email_enabled: false, email_min_severity: 'critical', email_available: false }, { status: 503 }] });
    await openInbox(page);
    await expect(page.getByText('Monitoraggio non disponibile.', { exact: false })).toBeVisible();
    await expect(inbox(page).getByText('Comandi MetaTrader con esito da riconciliare', { exact: true })).toBeVisible();
    await expect(preferencesForm(page)).toBeVisible();
    await page.getByRole('button', { name: 'Aggiorna monitoraggio', exact: true }).click();
    await expect(page.getByText('Nessuna connessione attiva', { exact: true })).toBeVisible();
    await expect(inbox(page).getByText('Aggiornamento delle notifiche non riuscito.', { exact: false })).toBeVisible();
    await expect(inbox(page).getByRole('listitem')).toHaveCount(1);
    await expect(page.getByText('Preferenze non aggiornate.', { exact: false })).toBeVisible();
    await expect(inbox(page).getByText('Nessuna notifica registrata.', { exact: false })).toHaveCount(0);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
});

test('verified users explicitly opt in and choose the severity of future email alerts', async ({ page }) => {
    const calls = await mockAlerts(page);
    await openInbox(page);
    const form = preferencesForm(page);
    const consent = form.getByLabel('Ricevi email per le nuove segnalazioni operative', { exact: true });
    await expect(consent).not.toBeChecked();
    await consent.check();
    await form.getByLabel('Quali notifiche inviare', { exact: true }).selectOption('warning');
    await form.getByRole('button', { name: 'Salva preferenze email', exact: true }).click();
    await expect(page.getByText('Preferenza email salvata per le nuove segnalazioni.', { exact: true })).toBeVisible();
    expect(calls.preferenceWrites).toEqual([{ email_enabled: true, email_min_severity: 'warning' }]);
    await consent.uncheck();
    await form.getByRole('button', { name: 'Salva preferenze email', exact: true }).click();
    await expect(page.getByText('Invio delle email operative disattivato.', { exact: true })).toBeVisible();
    expect(calls.preferenceWrites[1]).toEqual({ email_enabled: false, email_min_severity: 'warning' });
});

test('email can always be disabled when delivery is unavailable and the address is unverified', async ({ page }) => {
    const calls = await mockAlerts(page, { verified: false, preferences: { email_enabled: true, email_available: false } });
    await openInbox(page);
    const form = preferencesForm(page);
    await expect(form.getByText('Il servizio email per gli avvisi operativi non è ancora disponibile.', { exact: false })).toBeVisible();
    await expect(form.getByRole('button', { name: 'Apri Sicurezza account', exact: true })).toBeVisible();
    const consent = form.getByLabel('Ricevi email per le nuove segnalazioni operative', { exact: true });
    await expect(consent).toBeEnabled();
    await consent.uncheck();
    await expect(consent).toBeDisabled();
    await form.getByRole('button', { name: 'Salva preferenze email', exact: true }).click();
    await expect(page.getByText('Invio delle email operative disattivato.', { exact: true })).toBeVisible();
    expect(calls.preferenceWrites).toEqual([{ email_enabled: false, email_min_severity: 'critical' }]);
});

test('an alert link waits for authentication and MFA before opening private notification data', async ({ page }) => {
    const calls = await mockAlerts(page, { authenticated: false, challenge: true });
    await page.goto('/?alerts=1');
    await expect(page).toHaveURL('http://127.0.0.1:8011/');
    expect(calls.inbox).toBe(0);
    await page.getByLabel('Email', { exact: true }).fill('alerts@example.test');
    await page.getByLabel('Password', { exact: true }).fill('AlertPassword123!');
    await page.getByRole('button', { name: 'Accedi al cockpit', exact: true }).click();
    await expect(page.getByRole('heading', { name: 'Conferma il tuo accesso.', exact: true })).toBeVisible();
    expect(calls.inbox).toBe(0); expect(calls.preferences).toBe(0); expect(calls.snapshots).toBe(0);
    await page.getByLabel('Codice di autenticazione', { exact: true }).fill('123456');
    await page.getByRole('button', { name: 'Verifica e accedi', exact: true }).click();
    await expect(page.getByRole('heading', { name: 'Monitoraggio', exact: true })).toBeVisible();
    await expect(inbox(page).getByRole('listitem')).toHaveCount(1);
    expect(await page.evaluate(() => [localStorage.length, sessionStorage.length])).toEqual([0, 0]);
});

test('a revoked session removes private notifications and preferences from the screen', async ({ page }) => {
    await mockAlerts(page, { revoke: true });
    await openInbox(page);
    await expect(inbox(page).getByRole('listitem')).toHaveCount(1);
    await inbox(page).getByRole('button', { name: 'Aggiorna notifiche', exact: true }).click();
    await expect(page.getByRole('button', { name: 'Accedi al cockpit', exact: true })).toBeVisible();
    await expect(page.getByRole('region', { name: 'Centro notifiche', exact: true })).toHaveCount(0);
    await expect(page.locator('meta[name="csrf-token"]')).toHaveAttribute('content', 'csrf_revoked');
});
