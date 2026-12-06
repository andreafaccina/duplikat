import { test, expect } from '@playwright/test';

const account = (id, name, mode = 'paper') => ({ id, config_version: 0, name, mode, platform: 'ctrader', broker: mode === 'paper' ? 'Paper Broker' : 'cTrader demo', login: String(id), broker_account_id: mode === 'paper' ? null : String(1000 + id), ctrader_connection_id: mode === 'paper' ? null : 10, currency: 'EUR', account_type: 'HEDGED', status: 'active', max_order_micros: 1000000, max_exposure_micros: 5000000 });
const accounts = [account(1, 'Paper master'), account(2, 'Paper follower'), account(3, 'Demo master', 'ctrader_demo'), account(4, 'Demo follower', 'ctrader_demo')];

async function mockApi(page, options = {}) {
    let status = options.status || { configured: false, connection: null, accounts: [], commands: [] };
    let disconnects = 0;
    const reevaluations = [];
    await page.route('**/api/v1/**', async route => {
        const path = new URL(route.request().url()).pathname;
        if (path === '/api/v1/overview') return route.fulfill({ json: { user: { id: 1, name: 'Demo Tester', email: 'demo@example.com', copy_paused: false }, accounts: options.accounts || accounts, rules: [], positions: [], stats: { accounts: 4, active_rules: 0, open_positions: 0, pending: 0, simulated: 0, rejected: 0 } } });
        if (path === '/api/v1/executions') return route.fulfill({ json: { data: [], next_cursor: null } });
        if (path === '/api/v1/ctrader/status') return route.fulfill({ json: status });
        const retry = path.match(/^\/api\/v1\/ctrader\/commands\/(\d+)\/retry$/);
        if (retry && route.request().method() === 'POST') {
            reevaluations.push(Number(retry[1]));
            status = { ...status, commands: status.commands.map(command => command.id === Number(retry[1]) ? { ...command, status: 'superseded' } : command) };
            return route.fulfill({ status: 204 });
        }
        if (path === '/api/v1/ctrader/connection' && route.request().method() === 'DELETE') {
            disconnects++;
            status = { ...status, connection: { ...status.connection, status: 'revoked' } };
            return route.fulfill({ status: 204 });
        }
        return route.fulfill({ status: 404, json: { message: 'Unexpected test request' } });
    });
    return { disconnects: () => disconnects, reevaluations: () => reevaluations };
}

test('cTrader page requests server setup without exposing secret inputs', async ({ page }) => {
    await mockApi(page, { accounts: accounts.slice(0, 2) });
    await page.goto('/');
    await page.getByRole('button', { name: 'cTrader demo', exact: true }).click();
    await expect(page.getByRole('heading', { name: 'Configura l’app cTrader sul server' })).toBeVisible();
    await expect(page.getByText('Configurazione richiesta', { exact: true })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Collega cTrader demo', exact: true })).toHaveCount(0);
    await expect(page.locator('input[type="password"]')).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Configura copia demo', exact: true })).toBeDisabled();
});

test('authorization without heartbeat is not shown as a running connector and disconnect requires confirmation', async ({ page }) => {
    const calls = await mockApi(page, { status: { configured: true, connection: { id: 10, status: 'connected', last_heartbeat_at: null, last_error: null, expires_at: '2030-01-01T00:00:00Z' }, accounts: accounts.slice(2), commands: [{ id: 1, command_id: 'uncertain-demo-command', kind: 'open', status: 'unknown', error_code: 'REQUEST_TIMEOUT', created_at: '2026-12-01T10:00:00Z' }] } });
    await page.goto('/');
    await page.getByRole('button', { name: 'cTrader demo', exact: true }).click();
    await expect(page.getByText('Autorizzazione attiva', { exact: true })).toBeVisible();
    await expect(page.getByText('Connettore da verificare', { exact: true })).toBeVisible();
    await expect(page.getByText('Esito da verificare', { exact: true })).toBeVisible();
    await expect(page.getByText('REQUEST_TIMEOUT', { exact: true })).toBeVisible();
    page.once('dialog', async dialog => { expect(dialog.message()).toContain('non verranno chiuse'); await dialog.dismiss(); });
    await page.getByRole('button', { name: 'Disconnetti', exact: true }).click();
    expect(calls.disconnects()).toBe(0);
    page.once('dialog', dialog => dialog.accept());
    await page.getByRole('button', { name: 'Disconnetti', exact: true }).click();
    await expect(page.getByText('Autorizzazione rimossa', { exact: true })).toBeVisible();
    expect(calls.disconnects()).toBe(1);
});

test('copy rule choices keep paper and broker demo accounts separate', async ({ page }) => {
    await mockApi(page);
    await page.goto('/');
    await page.getByRole('button', { name: 'Impostazioni copia', exact: true }).click();
    await page.getByRole('button', { name: 'Nuova regola', exact: true }).first().click();
    await page.getByLabel('Conto master', { exact: true }).selectOption({ label: 'Demo master · cTrader demo' });
    await expect(page.getByLabel('Conto follower', { exact: true }).getByRole('option')).toHaveText(['Seleziona il follower', 'Demo follower · cTrader demo']);
    await page.getByLabel('Conto master', { exact: true }).selectOption({ label: 'Paper master' });
    await expect(page.getByLabel('Conto follower', { exact: true }).getByRole('option')).toHaveText(['Seleziona il follower', 'Paper follower']);
    await page.getByRole('button', { name: 'Chiudi pannello', exact: true }).click();
    await page.getByRole('button', { name: 'Simula un trade', exact: true }).click();
    await expect(page.getByLabel('Conto master').getByRole('option')).toHaveText(['Seleziona', 'Paper master', 'Paper follower']);
});

test('OAuth authorized callback displays broker units and only rejected close or amend commands can be reevaluated', async ({ page }) => {
    const command = (id, kind, status) => ({ id, command_id: `demo-${id}`, kind, status, error_code: status === 'rejected' ? 'broker_rejected' : null, created_at: '2026-12-01T10:00:00Z' });
    const calls = await mockApi(page, { status: { configured: true, connection: { id: 10, status: 'connected', last_heartbeat_at: null }, accounts: accounts.slice(2), copies: [{ id: 1, copy_rule_id: 1, master_position_id: 'master-position-1', follower_position_id: 'follower-position-1', symbol: 'EURUSD', follower_volume: 200000, status: 'open', rule: { follower_account_id: 4 } }], commands: [command(2, 'close', 'rejected'), command(3, 'close', 'unknown'), command(4, 'open', 'rejected')] } });
    await page.goto('/?ctrader=authorized');
    await expect(page.getByRole('heading', { name: 'cTrader demo', exact: true })).toBeVisible();
    await expect(page.getByText('Autorizzazione cTrader salvata.', { exact: false })).toBeVisible();
    await expect(page.getByRole('cell', { name: /^2\.?000$/ })).toBeVisible();
    await expect(page.getByRole('cell', { name: 'follower-position-1', exact: true })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Rivaluta', exact: true })).toHaveCount(1);
    await page.getByRole('button', { name: 'Rivaluta', exact: true }).click();
    await expect(page.getByText('Rivalutazione abilitata.', { exact: false })).toBeVisible();
    expect(calls.reevaluations()).toEqual([2]);
    await expect(page.getByRole('button', { name: 'Rivaluta', exact: true })).toHaveCount(0);
});
