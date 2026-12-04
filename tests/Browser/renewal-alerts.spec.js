import { test, expect } from '@playwright/test';

test.use({ timezoneId: 'America/Los_Angeles' });

const labels = {
    attention: 'Rinnovo dell’abbonamento da verificare',
    uncertain: 'Esito del rinnovo da verificare',
    authorization_required: 'Autorizzazione al rinnovo da aggiornare',
};
const codes = { attention: 'billing_renewal_attention', uncertain: 'billing_renewal_uncertain', authorization_required: 'billing_renewal_authorization_required' };
const renewal = (state, provider = 'bancasella') => ({ state, provider, paid_until: '2027-01-01T00:00:00Z' });
const issue = state => ({ key: `billing:subscription:1:${codes[state]}`, code: codes[state], source: 'billing', entity_id: null, severity: 'critical', count: 1 });
const snapshot = value => {
    const issues = labels[value?.state] ? [issue(value.state)] : [];
    return { generated_at: '2026-12-04T12:00:00Z', thresholds: { heartbeat_stale_seconds: 30, pending_stale_seconds: 60, latency_window_hours: 24, latency_sample_limit: 500 }, summary: { status: issues.length ? 'attention' : 'idle', connections_total: 0, connections_online: 0, connections_attention: 0, issues_total: issues.length, uncertain_commands: 0, paper_failed: 0, pending_stale: 0 }, connections: [], issues, ...(value === undefined ? {} : { billing_renewal: value }) };
};
const billingResponse = value => ({ configured: true, providers: [{ code: 'stripe', name: 'Stripe', enabled: true, available: true, configured: true, mode: 'test', capabilities: { subscriptions: true, portal: false, cancel: false } }], plans: [{ id: 2, code: 'pro', name: 'Pro', monthly_price_cents: 1000, currency: 'eur', max_copy_pairs: 2, monthly_trade_limit: 200, supported_providers: ['stripe'] }], subscription: null, invoices: [], entitlement: { plan: { code: 'free', name: 'Free' }, max_copy_pairs: 1, enabled_pairs: 0, active_copy_pairs: 0, allowed_rule_ids: [], used: 0, reserved: 0, monthly_trade_limit: 60, remaining: 60, period_start: '2026-12-01', period_end: '2027-01-01', subscription_status: 'free' }, ...(value === undefined ? {} : { renewal: value }) });
const alert = (state, changes = {}) => ({ id: 31, code: codes[state], source: 'billing', entity_id: null, severity: 'critical', issue_count: 1, status: 'active', generation: 1, first_seen_at: '2026-12-04T11:58:00Z', last_seen_at: '2026-12-04T12:00:00Z', activated_at: '2026-12-04T12:00:00Z', resolved_at: null, read_at: null, ...changes });

async function mockRenewals(page, options = {}) {
    let items = options.alerts ?? [];
    const calls = { monitoring: 0, billing: 0, mutations: [], reads: [] };
    await page.route('**/api/v1/**', async route => {
        const request = route.request(), path = new URL(request.url()).pathname, method = request.method();
        if (method !== 'GET') calls.mutations.push({ path, method });
        if (path === '/api/v1/overview') return route.fulfill({ json: { user: { id: 1, name: 'Renewal Tester', email: 'renewal@example.test', email_verified_at: '2026-12-04T09:00:00Z', copy_paused: false }, accounts: [], rules: [], positions: [], stats: {} } });
        if (path === '/api/v1/executions' || path === '/api/v1/audit') return route.fulfill({ json: { data: [], next_cursor: null } });
        if (path === '/api/v1/monitoring') {
            const values = options.snapshots ?? [snapshot(renewal('attention'))];
            return route.fulfill({ json: values[Math.min(calls.monitoring++, values.length - 1)] });
        }
        if (path === '/api/v1/billing') {
            const values = options.billing ?? [billingResponse(renewal('attention'))];
            const value = values[Math.min(calls.billing++, values.length - 1)];
            if (value.status) return route.fulfill({ status: value.status, json: { message: 'La sessione è stata revocata. Accedi nuovamente.', csrf_token: 'csrf_renewal_revoked' } });
            return route.fulfill({ json: value });
        }
        if (path === '/api/v1/alerts') return route.fulfill({ json: { data: items, unread_count: items.filter(item => !item.read_at).length, next_cursor: null } });
        if (path === '/api/v1/alert-preferences') return route.fulfill({ json: { email_enabled: false, email_min_severity: 'critical', email_available: true } });
        if (/^\/api\/v1\/alerts\/\d+\/read$/.test(path) && method === 'PATCH') {
            const id = Number(path.split('/')[4]);
            calls.reads.push(request.postDataJSON());
            items = items.map(item => item.id === id ? { ...item, read_at: '2026-12-04T12:05:00Z' } : item);
            return route.fulfill({ json: { alert: items.find(item => item.id === id), unread_count: items.filter(item => !item.read_at).length } });
        }
        return route.fulfill({ status: 404, json: { message: `Unexpected request: ${path}` } });
    });
    return calls;
}

async function open(page, destination = 'Monitoraggio') {
    await page.clock.install({ time: new Date('2026-12-04T12:00:00Z') });
    await page.goto('/');
    await page.getByRole('button', { name: destination, exact: true }).click();
}

const renewalPanel = page => page.getByRole('region', { name: 'Verifica rinnovo abbonamento', exact: true });

for (const [state, provider] of [['attention', 'paypal'], ['uncertain', 'bancasella'], ['authorization_required', 'bancasella']]) {
    test(`${state} renewal notices explain saved state and only navigate to subscription details`, async ({ page }) => {
        const value = renewal(state, provider);
        const calls = await mockRenewals(page, { snapshots: [snapshot(value)], billing: [billingResponse(value)] });
        await open(page);

        const panel = renewalPanel(page);
        await expect(panel.getByRole('heading', { name: labels[state], exact: true })).toBeVisible();
        await expect(panel.getByText('Copertura registrata per questo rinnovo fino al 01/01/2027 · UTC.', { exact: true })).toBeVisible();
        await expect(panel.getByText('questa pagina non verifica l’esito presso il provider e non avvia addebiti.', { exact: false })).toBeVisible();
        await expect(page.getByRole('list', { name: 'Segnalazioni operative', exact: true }).getByText(labels[state], { exact: true })).toBeVisible();
        await panel.getByRole('button', { name: 'Apri Abbonamento', exact: true }).click();
        await expect(renewalPanel(page).getByRole('heading', { name: labels[state], exact: true })).toBeVisible();
        if (state === 'uncertain') {
            await expect(renewalPanel(page).getByText('Attendi la riconciliazione o la verifica del pagamento originale prima di avviare un nuovo acquisto.', { exact: false })).toBeVisible();
            await expect(page.getByRole('button', { name: 'Scegli piano', exact: true })).toBeDisabled();
            await expect(page.getByText('Verifica il rinnovo originale prima di avviare un nuovo acquisto.', { exact: true })).toBeVisible();
        }
        expect(calls.billing).toBe(1);
        expect(calls.mutations).toEqual([]);
    });
}

test('legacy and healthy renewal data show no warning and refresh removes a recovered issue on mobile', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    const calls = await mockRenewals(page, {
        snapshots: [snapshot(undefined), snapshot({ state: 'none', provider: null, paid_until: null }), snapshot(renewal('ok')), snapshot(renewal('attention')), snapshot(renewal('ok'))],
        billing: [billingResponse(renewal('attention')), billingResponse(renewal('ok'))],
    });
    await open(page);

    await expect(renewalPanel(page)).toHaveCount(0);
    const refresh = page.getByRole('button', { name: 'Aggiorna monitoraggio', exact: true });
    await refresh.click();
    await expect(renewalPanel(page)).toHaveCount(0);
    await refresh.click();
    await expect(renewalPanel(page)).toHaveCount(0);
    await refresh.click();
    await expect(renewalPanel(page).getByRole('heading', { name: labels.attention, exact: true })).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    await renewalPanel(page).getByRole('button', { name: 'Apri Abbonamento', exact: true }).click();
    await expect(renewalPanel(page)).toBeVisible();
    await page.getByRole('button', { name: 'Aggiorna piano', exact: true }).click();
    await expect(renewalPanel(page)).toHaveCount(0);
    await page.getByRole('button', { name: 'Monitoraggio', exact: true }).click();
    await expect(renewalPanel(page)).toHaveCount(0);
    expect(calls.monitoring).toBe(5);
    expect(calls.mutations).toEqual([]);
});

test('renewal inbox notifications preserve read and resolved states without changing billing', async ({ page }) => {
    const calls = await mockRenewals(page, { alerts: [alert('uncertain', { id: 32, generation: 2 }), alert('authorization_required', { status: 'resolved', resolved_at: '2026-12-04T12:01:00Z', read_at: '2026-12-04T12:02:00Z' })] });
    await open(page);

    const inbox = page.getByRole('region', { name: 'Centro notifiche', exact: true });
    const active = inbox.getByRole('listitem').filter({ hasText: labels.uncertain });
    const resolved = inbox.getByRole('listitem').filter({ hasText: labels.authorization_required });
    await expect(active.getByText('Da leggere', { exact: true })).toBeVisible();
    await expect(resolved.getByText('Rientrata', { exact: true })).toBeVisible();
    await active.getByRole('button', { name: 'Segna come letta', exact: true }).click();
    await expect(active.getByText('Letta', { exact: true })).toBeVisible();
    await expect(active.getByText('Attiva', { exact: true })).toBeVisible();
    await expect(page.getByLabel('Ricevi email per le nuove segnalazioni operative', { exact: true })).not.toBeChecked();
    await active.getByRole('button', { name: 'Verifica segnalazione', exact: true }).click();
    await expect(page.getByRole('heading', { name: 'Il tuo piano', exact: true })).toBeVisible();
    expect(calls.reads).toEqual([{ generation: 2 }]);
    expect(calls.mutations).toEqual([{ path: '/api/v1/alerts/32/read', method: 'PATCH' }]);
});

test('a revoked session removes renewal details and updates the CSRF token', async ({ page }) => {
    await mockRenewals(page, { billing: [billingResponse(renewal('authorization_required')), { status: 401 }] });
    await open(page, 'Abbonamento');
    await expect(renewalPanel(page)).toBeVisible();

    await page.getByRole('button', { name: 'Aggiorna piano', exact: true }).click();

    await expect(page.getByRole('button', { name: 'Accedi al cockpit', exact: true })).toBeVisible();
    await expect(renewalPanel(page)).toHaveCount(0);
    await expect(page.getByText('Copertura registrata per questo rinnovo', { exact: false })).toHaveCount(0);
    await expect(page.locator('meta[name="csrf-token"]')).toHaveAttribute('content', 'csrf_renewal_revoked');
});
