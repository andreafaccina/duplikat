import { test, expect } from '@playwright/test';

test.use({ timezoneId: 'America/Los_Angeles' });

const metric = () => ({ samples: 0, p50_ms: null, p95_ms: null, max_ms: null });
const quota = (changes = {}) => ({ period_start: '2026-12-01', period_end: '2027-01-01', timezone: 'UTC', monthly_trade_limit: 60, used: 45, reserved: 3, remaining: 12, warning_percent: 80, warning_at: 48, state: 'near_limit', ...changes });
const issue = (changes = {}) => ({ key: 'billing:2026-12-01:billing_quota_near_limit', code: 'billing_quota_near_limit', source: 'billing', entity_id: null, severity: 'warning', count: 1, ...changes });
const snapshot = (changes = {}) => {
    const issues = changes.issues ?? [issue()];
    return { generated_at: '2026-12-04T12:00:00Z', thresholds: { heartbeat_stale_seconds: 30, pending_stale_seconds: 60, latency_window_hours: 24, latency_sample_limit: 500 }, summary: { status: issues.length ? 'attention' : 'idle', connections_total: 0, connections_online: 0, connections_attention: 0, issues_total: issues.reduce((count, item) => count + item.count, 0), uncertain_commands: 0, paper_failed: 0, pending_stale: 0 }, connections: [], issues, latency: { source: 'terminal_commands', window_hours: 24, sample_limit: 500, samples: 0, queue_wait: metric(), confirmation: metric(), total: metric() }, billing_quota: quota(), ...changes };
};
const alert = (changes = {}) => ({ id: 21, code: 'billing_quota_near_limit', source: 'billing', entity_id: null, severity: 'warning', issue_count: 1, status: 'active', generation: 1, first_seen_at: '2026-12-04T11:58:00Z', last_seen_at: '2026-12-04T12:00:00Z', activated_at: '2026-12-04T12:00:00Z', resolved_at: null, read_at: null, ...changes });
const billingResponse = (changes = {}) => ({ configured: false, providers: [], plans: [], subscription: null, invoices: [], entitlement: { plan: { code: 'free', name: 'Free' }, max_copy_pairs: 1, enabled_pairs: 0, active_copy_pairs: 0, allowed_rule_ids: [], used: 45, reserved: 3, monthly_trade_limit: 60, remaining: 12, period_start: '2026-12-01', period_end: '2027-01-01', subscription_status: 'free', ...changes } });

async function mockQuota(page, options = {}) {
    let items = options.alerts ?? [];
    const calls = { snapshots: 0, billing: 0, methods: [], reads: [], mutations: [] };
    await page.route('**/api/v1/**', async route => {
        const request = route.request(), path = new URL(request.url()).pathname, method = request.method();
        calls.methods.push(method);
        if (method !== 'GET') calls.mutations.push({ path, method });
        if (path === '/api/v1/overview') return route.fulfill({ json: { user: { id: 1, name: 'Quota Tester', email: 'quota@example.test', email_verified_at: '2026-12-04T09:00:00Z', copy_paused: false }, accounts: [], rules: [], positions: [], stats: {} } });
        if (path === '/api/v1/executions' || path === '/api/v1/audit') return route.fulfill({ json: { data: [], next_cursor: null } });
        if (path === '/api/v1/monitoring') {
            const snapshots = options.snapshots ?? [snapshot()];
            const result = snapshots[Math.min(calls.snapshots++, snapshots.length - 1)];
            return route.fulfill({ json: result });
        }
        if (path === '/api/v1/alerts') return route.fulfill({ json: { data: items, unread_count: items.filter(item => !item.read_at).length, next_cursor: null } });
        if (path === '/api/v1/alert-preferences') return route.fulfill({ json: { email_enabled: false, email_min_severity: 'critical', email_available: true } });
        if (/^\/api\/v1\/alerts\/\d+\/read$/.test(path) && method === 'PATCH') {
            const id = Number(path.split('/')[4]);
            calls.reads.push(request.postDataJSON());
            items = items.map(item => item.id === id ? { ...item, read_at: '2026-12-04T12:05:00Z' } : item);
            return route.fulfill({ json: { alert: items.find(item => item.id === id), unread_count: items.filter(item => !item.read_at).length } });
        }
        if (path === '/api/v1/billing' && method === 'GET') {
            const responses = options.billing ?? [billingResponse()];
            return route.fulfill({ json: responses[Math.min(calls.billing++, responses.length - 1)] });
        }
        return route.fulfill({ status: 404, json: { message: 'Unexpected request: ' + path } });
    });
    return calls;
}

async function open(page, destination = 'Monitoraggio') {
    await page.clock.install({ time: new Date('2026-12-04T12:00:00Z') });
    await page.goto('/');
    await page.getByRole('button', { name: destination, exact: true }).click();
}

const quotaPanel = page => page.getByRole('region', { name: 'Quota mensile di copia', exact: true });
const value = (panel, name) => panel.locator('.billing-usage-values > div').filter({ hasText: name }).locator('strong');

test('a near quota shows confirmed and reserved openings with UTC dates and only navigates to billing', async ({ page }) => {
    const calls = await mockQuota(page);
    await open(page);

    const panel = quotaPanel(page);
    await expect(panel.getByText('Quota mensile vicina al limite', { exact: true })).toBeVisible();
    await expect(value(panel, 'Aperture confermate')).toHaveText('45');
    await expect(value(panel, 'Aperture prenotate')).toHaveText('3');
    await expect(value(panel, 'Limite mensile')).toHaveText('60');
    await expect(value(panel, 'Aperture ancora disponibili')).toHaveText('12');
    await expect(panel.getByText('Mese dal 01/12/2026. Rinnovo del contatore il 01/01/2027 · UTC.', { exact: true })).toBeVisible();
    await expect(panel.getByText('Hai occupato almeno l’80% della quota mensile.', { exact: true })).toBeVisible();
    const issues = page.getByRole('list', { name: 'Segnalazioni operative', exact: true });
    await expect(issues.getByText('Quota mensile vicina al limite', { exact: true })).toBeVisible();
    await issues.getByRole('button', { name: 'Apri Abbonamento', exact: true }).click();
    await expect(page.getByRole('heading', { name: 'Il tuo piano', exact: true })).toBeVisible();
    expect(calls.billing).toBe(1);
    expect(calls.methods.every(method => method === 'GET')).toBe(true);
});

test('an exhausted quota explains existing position management and its shortcut does not create a checkout', async ({ page }) => {
    const calls = await mockQuota(page, {
        snapshots: [snapshot({ billing_quota: quota({ used: 57, remaining: 0, state: 'exhausted' }), issues: [issue({ code: 'billing_quota_exhausted', severity: 'critical' })] })],
        billing: [billingResponse({ used: 57, reserved: 3, remaining: 0 })],
    });
    await open(page);

    const panel = quotaPanel(page);
    await expect(panel.getByText('Quota mensile esaurita o prenotata', { exact: true })).toBeVisible();
    await expect(value(panel, 'Aperture ancora disponibili')).toHaveText('0');
    await expect(panel.getByText('Le nuove aperture richiedono quota disponibile.', { exact: false })).toBeVisible();
    await expect(panel.getByText('il limite non chiude le posizioni.', { exact: false })).toBeVisible();
    await expect(page.getByRole('list', { name: 'Segnalazioni operative' }).getByText('Verifica necessaria', { exact: true })).toBeVisible();
    await panel.getByRole('button', { name: 'Apri Abbonamento', exact: true }).click();
    await expect(page.getByRole('alert')).toContainText('Quota mensile raggiunta o interamente prenotata.');
    expect(calls.mutations).toEqual([]);
});

test('quota notifications keep unread and resolved states and reading them does not resolve or change billing', async ({ page }) => {
    const calls = await mockQuota(page, { alerts: [
        alert({ id: 22, code: 'billing_quota_exhausted', severity: 'critical', generation: 2 }),
        alert({ status: 'resolved', resolved_at: '2026-12-04T12:01:00Z', read_at: '2026-12-04T12:02:00Z' }),
    ] });
    await open(page);

    const inbox = page.getByRole('region', { name: 'Centro notifiche', exact: true });
    const active = inbox.getByRole('listitem').filter({ hasText: 'Quota mensile esaurita o prenotata' });
    const resolved = inbox.getByRole('listitem').filter({ hasText: 'Quota mensile vicina al limite' });
    await expect(active.getByText('Da leggere', { exact: true })).toBeVisible();
    await expect(resolved.getByText('Rientrata', { exact: true })).toBeVisible();
    await expect(resolved.getByText('Letta', { exact: true })).toBeVisible();
    await active.getByRole('button', { name: 'Segna come letta', exact: true }).click();
    await expect(active.getByText('Letta', { exact: true })).toBeVisible();
    await expect(active.getByText('Attiva', { exact: true })).toBeVisible();
    await expect(inbox.getByText('0 notifiche da leggere.', { exact: false })).toBeVisible();
    await expect(page.getByLabel('Ricevi email per le nuove segnalazioni operative', { exact: true })).not.toBeChecked();
    await active.getByRole('button', { name: 'Verifica segnalazione', exact: true }).click();
    await expect(page.getByRole('heading', { name: 'Il tuo piano', exact: true })).toBeVisible();
    expect(calls.reads).toEqual([{ generation: 2 }]);
    expect(calls.mutations).toEqual([{ path: '/api/v1/alerts/22/read', method: 'PATCH' }]);
    expect(calls.billing).toBe(1);
});

test('legacy snapshots omit the quota panel and refresh handles unlimited and zero usage on mobile', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    const legacy = snapshot({ issues: [], summary: { ...snapshot().summary, status: 'idle', issues_total: 0 } });
    delete legacy.billing_quota;
    const calls = await mockQuota(page, { snapshots: [legacy,
        snapshot({ issues: [], billing_quota: quota({ monthly_trade_limit: null, used: 80, reserved: 9, remaining: null, warning_at: null, state: 'unlimited' }) }),
        snapshot({ issues: [], billing_quota: quota({ used: 0, reserved: 0, remaining: 60, state: 'available' }) }),
    ] });
    await open(page);

    await expect(quotaPanel(page)).toHaveCount(0);
    await page.getByRole('button', { name: 'Aggiorna monitoraggio', exact: true }).click();
    await expect(quotaPanel(page).getByText('Aperture illimitate', { exact: true })).toBeVisible();
    await expect(value(quotaPanel(page), 'Limite mensile')).toHaveText('Illimitato');
    await expect(value(quotaPanel(page), 'Aperture ancora disponibili')).toHaveText('Illimitate');
    await expect(value(quotaPanel(page), 'Aperture prenotate')).toHaveText('9');
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    await page.getByRole('button', { name: 'Aggiorna monitoraggio', exact: true }).click();
    await expect(quotaPanel(page).getByText('Quota disponibile', { exact: true })).toBeVisible();
    await expect(value(quotaPanel(page), 'Aperture confermate')).toHaveText('0');
    await expect(value(quotaPanel(page), 'Aperture prenotate')).toHaveText('0');
    await expect(value(quotaPanel(page), 'Aperture ancora disponibili')).toHaveText('60');
    await expect(page.getByRole('list', { name: 'Segnalazioni operative' })).toHaveCount(0);
    expect(calls.methods.every(method => method === 'GET')).toBe(true);
});

test('billing uses the exact eighty percent threshold even when the displayed bar rounds up', async ({ page }) => {
    const calls = await mockQuota(page, { billing: [
        billingResponse({ used: 79, reserved: 0, monthly_trade_limit: 99, remaining: 20 }),
        billingResponse({ used: 79, reserved: 1, monthly_trade_limit: 99, remaining: 19 }),
        billingResponse({ used: 79, reserved: 1, monthly_trade_limit: null, remaining: null }),
    ] });
    await open(page, 'Abbonamento');

    await expect(page.locator('.billing-quota-label').getByText('80%', { exact: true })).toBeVisible();
    await expect(page.getByText('Stai per raggiungere la quota mensile.', { exact: false })).toHaveCount(0);
    await page.getByRole('button', { name: 'Aggiorna piano', exact: true }).click();
    await expect(page.getByText('Stai per raggiungere la quota mensile.', { exact: false })).toBeVisible();
    await expect(page.getByText('Hai utilizzato o prenotato 80 delle 99 aperture incluse.', { exact: false })).toBeVisible();
    await page.getByRole('button', { name: 'Aggiorna piano', exact: true }).click();
    await expect(page.getByText('Stai per raggiungere la quota mensile.', { exact: false })).toHaveCount(0);
    await expect(page.getByText('Il piano non applica un limite mensile di aperture.', { exact: true })).toBeVisible();
    expect(calls.billing).toBe(3);
    expect(calls.mutations).toEqual([]);
});
