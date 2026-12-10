import { test, expect } from '@playwright/test';

const account = { id: 8, name: 'Conto storico', login: '1008', platform: 'ctrader', mode: 'ctrader_demo', ctrader_connection_id: 10, broker: 'Demo', currency: 'EUR', account_type: 'HEDGED', status: 'active', max_order_micros: 1000000, max_exposure_micros: 5000000, symbols: [] };

async function setup(page, options = {}) {
    let maintenance = null;
    const calls = [];
    await page.route('**/api/v1/**', async route => {
        const path = new URL(route.request().url()).pathname;
        if (path === '/api/v1/overview') return route.fulfill({ json: { user: { id: 1, name: 'Tester', email: 'test@example.com' }, accounts: [account], rules: [], positions: [], stats: {} } });
        if (path === '/api/v1/executions') return route.fulfill({ json: { data: [], next_cursor: null } });
        if (path === '/api/v1/ctrader/status') return route.fulfill({ json: { configured: true, environment: 'demo', live_enabled: false, connection: { id: 10, status: 'active', maintenance_state: maintenance }, accounts: [account], commands: [], copies: [] } });
        if (['/api/v1/ctrader/maintenance', '/api/v1/ctrader/financial-sync'].includes(path)) {
            calls.push({ path, data: route.request().postDataJSON() });
            if (options.action) return options.action(route, path);
            if (path.endsWith('maintenance')) { maintenance = 'requested'; return route.fulfill({ status: 202, json: { state: 'requested', connection_id: 10 } }); }
            return route.fulfill({ status: 202, json: { state: 'requested', account_id: 8 } });
        }
        return route.fulfill({ status: 404, json: { message: 'Unexpected test request' } });
    });
    await page.goto('/');
    await page.getByRole('button', { name: 'cTrader demo', exact: true }).click();
    await expect(page.getByRole('region', { name: 'Operazioni cTrader' })).toBeVisible();
    return calls;
}

test('maintenance is requested for this environment and disables duplicate requests while draining', async ({ page }) => {
    const calls = await setup(page);
    const button = page.getByRole('button', { name: 'Aggiorna conti in manutenzione', exact: true });
    await button.click();
    await expect(page.getByText('Richiesta in attesa del rilascio del worker', { exact: true })).toBeVisible();
    await expect(button).toBeDisabled();
    expect(calls).toEqual([{ path: '/api/v1/ctrader/maintenance', data: { environment: 'demo' } }]);
});

test('financial reread needs an owned account and never submits a trading instruction', async ({ page }) => {
    const calls = await setup(page);
    const button = page.getByRole('button', { name: 'Rileggi le ultime 24 ore', exact: true });
    await expect(button).toBeDisabled();
    await page.getByRole('combobox', { name: 'Conto per la rilettura dello storico' }).selectOption('8');
    await button.click();
    await expect(page.getByText('Importazione delle ultime 24 ore richiesta.', { exact: false })).toBeVisible();
    expect(calls).toEqual([{ path: '/api/v1/ctrader/financial-sync', data: { account_id: 8 } }]);
});

test('a late response after leaving cTrader cannot show its notice on the cockpit', async ({ page }) => {
    let release;
    const pending = new Promise(resolve => { release = resolve; });
    await setup(page, { action: async route => { await pending; return route.fulfill({ status: 202, json: { state: 'requested', connection_id: 10 } }); } });
    await page.getByRole('button', { name: 'Aggiorna conti in manutenzione', exact: true }).click();
    await page.getByRole('button', { name: 'Cockpit', exact: true }).click();
    release();
    await expect(page.getByRole('region', { name: 'Operazioni cTrader' })).toHaveCount(0);
    await expect(page.getByText('Manutenzione richiesta.', { exact: false })).toHaveCount(0);
});
