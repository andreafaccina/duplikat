import { test, expect } from '@playwright/test';

const emptyMetric = () => ({ samples: 0, p50_ms: null, p95_ms: null, max_ms: null });
const emptySnapshot = () => ({
    generated_at: '2026-12-04T10:00:00Z',
    thresholds: { heartbeat_stale_seconds: 30, pending_stale_seconds: 60, latency_window_hours: 24, latency_sample_limit: 500 },
    summary: { status: 'idle', connections_total: 0, connections_online: 0, connections_attention: 0, issues_total: 0, uncertain_commands: 0, paper_failed: 0, pending_stale: 0 },
    connections: [], issues: [],
    latency: { source: 'terminal_commands', window_hours: 24, sample_limit: 500, samples: 0, queue_wait: emptyMetric(), confirmation: emptyMetric(), total: emptyMetric() },
    ctrader_latency: { source: 'ctrader_commands', window_hours: 24, sample_limit: 500, samples: 0, queue_wait: emptyMetric(), confirmation: emptyMetric(), total: emptyMetric() },
});

function healthySnapshot() {
    const snapshot = emptySnapshot();
    snapshot.summary = { ...snapshot.summary, status: 'healthy', connections_total: 1, connections_online: 1 };
    snapshot.connections = [{ key: 'terminal:1', kind: 'mt5', name: 'Follower demo', status: 'online', last_seen_at: '2026-12-04T09:59:59Z', issues: [] }];
    snapshot.latency = { ...snapshot.latency, samples: 2, queue_wait: { samples: 2, p50_ms: 0, p95_ms: 12, max_ms: 12 }, confirmation: { samples: 2, p50_ms: 50, p95_ms: 120, max_ms: 120 }, total: { samples: 2, p50_ms: 50, p95_ms: 132, max_ms: 132 } };
    snapshot.ctrader_latency = { ...snapshot.ctrader_latency, samples: 3, queue_wait: { samples: 3, p50_ms: 0, p95_ms: 31, max_ms: 31 }, confirmation: { samples: 3, p50_ms: 400, p95_ms: 1000, max_ms: 1000 }, total: { samples: 3, p50_ms: 400, p95_ms: 1031, max_ms: 1031 } };
    return snapshot;
}

async function mockMonitoring(page, responses) {
    const calls = { monitoring: 0, methods: [], terminals: 0 };
    await page.route('**/api/v1/**', async route => {
        const path = new URL(route.request().url()).pathname;
        const method = route.request().method();
        calls.methods.push(method);
        if (path === '/api/v1/overview') return route.fulfill({ json: { user: { id: 1, name: 'Monitor Tester', email: 'monitor@example.test', email_verified_at: '2026-12-04T09:00:00Z', copy_paused: false }, accounts: [], rules: [], positions: [], stats: { accounts: 0, active_rules: 0, open_positions: 0, pending: 0, simulated: 0, rejected: 0, failed: 0 } } });
        if (path === '/api/v1/executions' || path === '/api/v1/audit') return route.fulfill({ json: { data: [], next_cursor: null } });
        if (path === '/api/v1/terminals') { calls.terminals++; return route.fulfill({ json: { configured: true, links: [], copies: [], commands: [] } }); }
        if (path === '/api/v1/monitoring') {
            const result = responses[Math.min(calls.monitoring++, responses.length - 1)];
            if (result.status) return route.fulfill({ status: result.status, json: { message: result.message || 'Servizio temporaneamente non disponibile.', ...(result.status === 401 ? { csrf_token: 'csrf_session_revoked' } : {}) } });
            return route.fulfill({ json: result });
        }
        return route.fulfill({ status: 404, json: { message: 'Unexpected request: ' + path } });
    });
    return calls;
}

async function openMonitoring(page) {
    await page.goto('/');
    await page.getByRole('button', { name: 'Monitoraggio', exact: true }).click();
}

test('monitoring loads only on demand and an empty workspace has no invented latency', async ({ page }) => {
    await page.clock.install({ time: new Date('2026-12-04T10:00:00Z') });
    const calls = await mockMonitoring(page, [emptySnapshot()]);
    await page.goto('/');
    await expect(page.getByRole('heading', { name: 'Cockpit', exact: true })).toBeVisible();
    expect(calls.monitoring).toBe(0);
    await page.getByRole('button', { name: 'Monitoraggio', exact: true }).click();
    await expect(page.getByText('Nessuna connessione attiva', { exact: true })).toBeVisible();
    await expect(page.getByText('Nessun collegamento demo configurato.', { exact: false })).toBeVisible();
    await expect(page.getByRole('table', { name: 'Tempi di consegna MetaTrader' }).getByText('Dati insufficienti')).toHaveCount(9);
    await expect(page.getByRole('table', { name: 'Tempi di copia cTrader' }).getByText('Dati insufficienti')).toHaveCount(9);
    expect(calls.monitoring).toBe(1);
    await page.getByRole('button', { name: 'Cockpit', exact: true }).click();
    await page.clock.runFor(16000);
    expect(calls.monitoring).toBe(1);
});

test('healthy connections show measured percentiles and a zero duration remains a valid measure', async ({ page }) => {
    await mockMonitoring(page, [healthySnapshot()]);
    await openMonitoring(page);
    await expect(page.getByText('Nessuna anomalia rilevata', { exact: true })).toBeVisible();
    const connections = page.getByRole('table', { name: 'Stato connessioni' });
    await expect(connections.getByText('Follower demo', { exact: true })).toBeVisible();
    await expect(connections.getByText('Online', { exact: true })).toBeVisible();
    const row = page.getByRole('table', { name: 'Tempi di consegna MetaTrader' }).getByRole('row').filter({ hasText: 'Attesa in coda' });
    await expect(row.getByRole('cell').nth(2)).toHaveText('0 ms');
    await expect(row.getByRole('cell').nth(3)).toHaveText('12 ms');
    await expect(page.locator('time')).toHaveAttribute('datetime', '2026-12-04T10:00:00Z');
    const metaTraderPanel = page.locator('section').filter({ has: page.getByRole('heading', { name: 'Tempi misurati MT4 / MT5', exact: true }) });
    await expect(metaTraderPanel.getByText('Fino a 500 comandi confermati nelle ultime 24 ore.', { exact: false })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Tempi misurati cTrader', exact: true })).toBeVisible();
    const navigation = page.getByRole('navigation', { name: 'Navigazione principale' });
    const logout = page.getByRole('button', { name: 'Esci', exact: true });
    for (const height of [900, 768]) {
        await page.setViewportSize({ width: 1440, height });
        await expect(logout).toBeInViewport({ ratio: 1 });
        const lastItem = navigation.getByRole('button', { name: 'Audit configurazione', exact: true });
        await logout.focus();
        await lastItem.focus();
        await expect(lastItem).toBeInViewport({ ratio: 1 });
        await expect(logout).toBeInViewport({ ratio: 1 });
    }
});

test('cTrader timings keep their own sample and percentiles while zero remains a measured duration', async ({ page }) => {
    await mockMonitoring(page, [healthySnapshot()]);

    await openMonitoring(page);

    const ctraderPanel = page.locator('section').filter({ has: page.getByRole('heading', { name: 'Tempi misurati cTrader', exact: true }) });
    const ctraderTable = ctraderPanel.getByRole('table', { name: 'Tempi di copia cTrader' });
    const preparation = ctraderTable.getByRole('row').filter({ hasText: 'Preparazione' });
    const confirmation = ctraderTable.getByRole('row').filter({ hasText: 'Conferma o riconciliazione' });
    await expect(ctraderPanel.getByText('Campione disponibile: 3 comandi.', { exact: false })).toBeVisible();
    await expect(preparation.getByRole('cell').nth(1)).toHaveText('3');
    await expect(preparation.getByRole('cell').nth(2)).toHaveText('0 ms');
    await expect(preparation.getByRole('cell').nth(3)).toHaveText('31 ms');
    await expect(confirmation.getByRole('cell').nth(2)).toHaveText('400 ms');
    await expect(confirmation.getByRole('cell').nth(3)).toHaveText('1000 ms');
    await expect(ctraderTable.getByRole('row').filter({ hasText: 'Tempo complessivo' }).getByRole('cell').nth(3)).toHaveText('1031 ms');
    await expect(ctraderTable.getByText('Dati insufficienti')).toHaveCount(0);
    const terminal = page.getByRole('table', { name: 'Tempi di consegna MetaTrader' }).getByRole('row').filter({ hasText: 'Conferma dal terminale' });
    await expect(terminal.getByRole('cell').nth(1)).toHaveText('2');
    await expect(terminal.getByRole('cell').nth(2)).toHaveText('50 ms');
    await expect(ctraderPanel.getByText('Tempi del server: comprendono le attese interne, i limiti API e la riconciliazione.', { exact: false })).toBeVisible();
    await expect(ctraderPanel.getByText('Non includono il ritardo precedente all’osservazione della variazione sul master', { exact: false })).toBeVisible();
    await page.setViewportSize({ width: 390, height: 844 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
});

test('a legacy monitoring response leaves cTrader timings empty without reusing MetaTrader values', async ({ page }) => {
    const legacy = healthySnapshot();
    delete legacy.ctrader_latency;
    await mockMonitoring(page, [legacy]);

    await openMonitoring(page);

    const ctraderPanel = page.locator('section').filter({ has: page.getByRole('heading', { name: 'Tempi misurati cTrader', exact: true }) });
    await expect(ctraderPanel.getByText('Campione disponibile: 0 comandi.', { exact: false })).toBeVisible();
    await expect(ctraderPanel.getByRole('table', { name: 'Tempi di copia cTrader' }).getByText('Dati insufficienti')).toHaveCount(9);
    const terminal = page.getByRole('table', { name: 'Tempi di consegna MetaTrader' }).getByRole('row').filter({ hasText: 'Conferma dal terminale' });
    await expect(terminal.getByRole('cell').nth(2)).toHaveText('50 ms');
});

test('critical issues escape connection names and navigation never retries trading operations', async ({ page }) => {
    const snapshot = healthySnapshot();
    const name = '<img src=x onerror="window.__monitorXss=true">';
    snapshot.summary = { ...snapshot.summary, status: 'attention', connections_online: 0, connections_attention: 1, issues_total: 5, uncertain_commands: 2, paper_failed: 1 };
    snapshot.connections[0] = { ...snapshot.connections[0], name, status: 'offline', issues: ['connection_offline', 'terminal_broker_disconnected'] };
    snapshot.issues = [
        { key: 'terminal:1:offline', severity: 'warning', code: 'connection_offline', source: 'terminals', entity_id: 1, count: 1 },
        { key: 'terminal:1:broker', severity: 'warning', code: 'terminal_broker_disconnected', source: 'terminals', entity_id: 1, count: 1 },
        { key: 'terminal_uncertain_commands', severity: 'critical', code: 'terminal_uncertain_commands', source: 'terminals', entity_id: null, count: 2 },
        { key: 'paper_failed', severity: 'critical', code: 'paper_failed', source: 'activity', entity_id: null, count: 1 },
    ];
    const calls = await mockMonitoring(page, [snapshot]);
    await openMonitoring(page);
    await expect(page.getByText('Richiede attenzione', { exact: true })).toBeVisible();
    const issues = page.getByRole('list', { name: 'Segnalazioni operative', exact: true });
    await expect(issues.getByText('Comandi MetaTrader con esito da riconciliare', { exact: true })).toBeVisible();
    await expect(issues.getByText('Operazioni paper con elaborazione interrotta', { exact: true })).toBeVisible();
    await expect(issues.getByText('Broker non connesso: controlla la connessione nel terminale', { exact: true })).toBeVisible();
    await expect(page.getByRole('table', { name: 'Stato connessioni' }).getByText(name, { exact: true })).toBeVisible();
    await expect(page.locator('img[onerror]')).toHaveCount(0);
    expect(await page.evaluate(() => window.__monitorXss)).toBeUndefined();
    await page.setViewportSize({ width: 390, height: 844 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    await issues.getByRole('button', { name: 'Apri MT4 / MT5 demo', exact: true }).first().click();
    await expect(page.getByRole('heading', { name: 'MT4 / MT5 demo', exact: true })).toBeVisible();
    expect(calls.terminals).toBe(1);
    expect(calls.methods.every(method => method === 'GET')).toBe(true);
});

test('a failed refresh preserves the last snapshot and a successful retry replaces it', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    const replacement = emptySnapshot();
    replacement.generated_at = '2026-12-04T10:05:00Z';
    const failureMessage = 'Servizio non disponibile: C:\\Temp\\duplikat-' + 'a'.repeat(220) + '\\paper.sqlite';
    const calls = await mockMonitoring(page, [healthySnapshot(), { status: 503, message: failureMessage }, replacement]);
    await openMonitoring(page);
    await expect(page.getByText('Nessuna anomalia rilevata', { exact: true })).toBeVisible();
    const ctraderConfirmation = page.getByRole('table', { name: 'Tempi di copia cTrader' }).getByRole('row').filter({ hasText: 'Conferma o riconciliazione' });
    await expect(ctraderConfirmation.getByRole('cell').nth(2)).toHaveText('400 ms');
    const refresh = page.getByRole('button', { name: 'Aggiorna monitoraggio', exact: true });
    await refresh.click();
    await expect(page.getByText('Aggiornamento non riuscito.', { exact: false })).toBeVisible();
    await expect(page.getByRole('alert')).toHaveText(failureMessage);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    await expect(page.getByText('Follower demo', { exact: true })).toBeVisible();
    await expect(ctraderConfirmation.getByRole('cell').nth(2)).toHaveText('400 ms');
    await expect(page.locator('time')).toHaveAttribute('datetime', '2026-12-04T10:00:00Z');
    await refresh.click();
    await expect(page.getByText('Nessuna connessione attiva', { exact: true })).toBeVisible();
    await expect(page.getByRole('table', { name: 'Tempi di copia cTrader' }).getByText('Dati insufficienti')).toHaveCount(9);
    await expect(page.locator('time')).toHaveAttribute('datetime', '2026-12-04T10:05:00Z');
    await expect(page.getByText('Aggiornamento non riuscito.', { exact: false })).toHaveCount(0);
    expect(calls.monitoring).toBe(3);
});

test('an initial request failure offers a working retry without claiming an empty healthy workspace', async ({ page }) => {
    await mockMonitoring(page, [{ status: 503 }, emptySnapshot()]);
    await openMonitoring(page);
    await expect(page.getByText('Monitoraggio non disponibile.', { exact: false })).toBeVisible();
    await expect(page.getByRole('table', { name: 'Stato connessioni' })).toHaveCount(0);
    await expect(page.getByText('Nessuna anomalia rilevata', { exact: true })).toHaveCount(0);
    await page.getByRole('button', { name: 'Aggiorna monitoraggio', exact: true }).click();
    await expect(page.getByText('Nessuna connessione attiva', { exact: true })).toBeVisible();
});

test('a revoked session removes private monitoring data and updates the CSRF token', async ({ page }) => {
    await mockMonitoring(page, [healthySnapshot(), { status: 401, message: 'La sessione è stata revocata. Accedi nuovamente.' }]);
    await openMonitoring(page);
    await expect(page.getByText('Follower demo', { exact: true })).toBeVisible();
    await page.getByRole('button', { name: 'Aggiorna monitoraggio', exact: true }).click();
    await expect(page.getByRole('button', { name: 'Accedi al cockpit', exact: true })).toBeVisible();
    await expect(page.getByText('Follower demo', { exact: true })).toHaveCount(0);
    await expect(page.getByRole('table', { name: 'Tempi di copia cTrader' })).toHaveCount(0);
    await expect(page.locator('meta[name="csrf-token"]')).toHaveAttribute('content', 'csrf_session_revoked');
});
