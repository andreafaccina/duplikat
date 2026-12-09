import { test, expect } from '@playwright/test';

const makeAccount = (id, name, mode, platform = 'mt5') => ({ id, config_version: 0, name, mode, platform, login: String(10000 + id), broker: mode === 'paper' ? 'Paper' : 'Broker-Demo', status: 'active', currency: 'EUR', account_type: 'HEDGED', ctrader_connection_id: mode === 'ctrader_demo' ? 100 : null, max_order_micros: 1000000, max_exposure_micros: 5000000 });
const initialAccounts = () => [makeAccount(1, 'Paper master', 'paper'), makeAccount(2, 'Paper follower', 'paper'), makeAccount(3, 'cTrader master', 'ctrader_demo', 'ctrader'), makeAccount(4, 'cTrader follower', 'ctrader_demo', 'ctrader'), makeAccount(5, 'Terminal master', 'terminal_demo', 'mt4'), makeAccount(6, 'Terminal follower', 'terminal_demo', 'mt5'), makeAccount(7, 'Pending terminal', 'terminal_pending', 'mt5')];
const makeLink = (account, status = 'online', lastSeen = null) => ({ id: account.id, trading_account_id: account.id, platform: account.platform, login: account.login, server: 'Broker-Demo', status, last_seen_at: lastSeen, account });
const fakeToken = 'dt_fake_one_time_agent_token_not_a_broker_password';

async function mockApi(page, options = {}) {
    let accounts = initialAccounts();
    let links = options.links || [makeLink(accounts[4]), makeLink(accounts[5]), makeLink(accounts[6], 'waiting')];
    let commands = options.commands || [];
    const calls = { creates: [], rotations: [], revocations: [], reevaluations: [] };
    await page.route('**/api/v1/**', async route => {
        const path = new URL(route.request().url()).pathname;
        const method = route.request().method();
        if (path === '/api/v1/overview') return route.fulfill({ json: { user: { id: 1, name: 'Terminal Tester', email: 'terminal@example.com', copy_paused: false }, accounts, rules: [], positions: [], stats: { accounts: accounts.length, active_rules: 0, open_positions: 0, pending: 0, simulated: 0, rejected: 0 } } });
        if (path === '/api/v1/executions') return route.fulfill({ json: { data: [], next_cursor: null } });
        if (path === '/api/v1/terminals' && method === 'GET') return route.fulfill({ json: { configured: true, links, commands, copies: options.copies || [] } });
        if (path === '/api/v1/terminals' && method === 'POST') {
            const body = route.request().postDataJSON();
            calls.creates.push(body);
            const account = { ...makeAccount(20, body.name, 'terminal_pending', body.platform), login: body.login, broker: body.server };
            const link = { ...makeLink(account, 'waiting'), server: body.server };
            accounts = [...accounts, account]; links = [...links, link];
            return route.fulfill({ status: 201, json: { link, agent_token: fakeToken } });
        }
        const rotation = path.match(/^\/api\/v1\/terminals\/(\d+)\/rotate$/);
        if (rotation && method === 'POST') {
            const id = Number(rotation[1]); calls.rotations.push(id);
            links = links.map(link => link.id === id ? { ...link, status: 'waiting', account: { ...link.account, mode: 'terminal_pending' } } : link);
            accounts = accounts.map(account => account.id === id ? { ...account, mode: 'terminal_pending' } : account);
            return route.fulfill({ json: { link: links.find(link => link.id === id), agent_token: `${fakeToken}_${calls.rotations.length}` } });
        }
        const revocation = path.match(/^\/api\/v1\/terminals\/(\d+)$/);
        if (revocation && method === 'DELETE') {
            const id = Number(revocation[1]); calls.revocations.push(id);
            links = links.map(link => link.id === id ? { ...link, status: 'revoked' } : link);
            return route.fulfill({ status: 204 });
        }
        const retry = path.match(/^\/api\/v1\/terminal-commands\/(\d+)\/retry$/);
        if (retry && method === 'POST') {
            const id = Number(retry[1]); calls.reevaluations.push(id);
            commands = commands.map(command => command.id === id ? { ...command, status: 'retry_requested' } : command);
            return route.fulfill({ status: 204 });
        }
        return route.fulfill({ status: 404, json: { message: 'Unexpected test request' } });
    });
    return calls;
}

test('terminal pairing reveals the agent token once and never persists it in browser storage', async ({ page }) => {
    const calls = await mockApi(page, { links: [] });
    const consoleMessages = [];
    page.on('console', message => consoleMessages.push(message.text()));
    await page.goto('/');
    await page.getByRole('button', { name: 'MT4 / MT5 demo', exact: true }).click();
    await expect(page.getByRole('link', { name: 'Scarica EA MT4 (.mq4)', exact: true })).toHaveAttribute('href', '/api/v1/terminals/download/mt4');
    await expect(page.getByRole('link', { name: 'Scarica include comune (.mqh)', exact: true })).toHaveAttribute('href', '/api/v1/terminals/download/common');
    await page.getByRole('button', { name: 'Aggiungi terminale demo', exact: true }).click();
    await page.getByLabel('Nome del terminale').fill('Nuovo follower demo');
    await page.getByLabel('Piattaforma del terminale', { exact: true }).selectOption('mt4');
    await page.getByLabel('Login del conto demo').fill('123456');
    await page.getByLabel('Server esatto del conto').fill('ExactBroker-Demo');
    await page.getByRole('button', { name: 'Crea collegamento e token', exact: true }).click();

    await expect(page.getByLabel('Token dell’agente', { exact: true })).toHaveValue(fakeToken);
    await expect(page.getByText('Questo token viene mostrato una sola volta.', { exact: false })).toBeVisible();
    expect(calls.creates).toEqual([{ name: 'Nuovo follower demo', platform: 'mt4', login: '123456', server: 'ExactBroker-Demo', max_order_micros: 1000000, max_exposure_micros: 5000000 }]);
    expect(await page.evaluate(token => [...Object.values(localStorage), ...Object.values(sessionStorage)].some(value => value.includes(token)), fakeToken)).toBe(false);
    expect(page.url()).not.toContain(fakeToken);
    expect(consoleMessages.some(message => message.includes(fakeToken))).toBe(false);
    await page.getByRole('button', { name: 'Ho salvato il token', exact: true }).click();
    await expect(page.getByLabel('Token dell’agente', { exact: true })).toHaveCount(0);
    await expect(page.getByText('In attesa del terminale', { exact: true })).toBeVisible();
    await page.getByRole('button', { name: 'Cockpit', exact: true }).click();
    await page.getByRole('button', { name: 'MT4 / MT5 demo', exact: true }).click();
    await expect(page.getByLabel('Token dell’agente', { exact: true })).toHaveCount(0);
});

test('copy configuration allows cross demo accounts while keeping pending terminals and paper separate', async ({ page }) => {
    await mockApi(page);
    await page.goto('/');
    await page.getByRole('button', { name: 'Impostazioni copia', exact: true }).click();
    await page.getByRole('button', { name: 'Nuova regola', exact: true }).first().click();
    const master = page.getByLabel('Conto master', { exact: true });
    const follower = page.getByLabel('Conto follower', { exact: true });
    await expect(master.getByRole('option', { name: 'Pending terminal', exact: false })).toHaveCount(0);
    await master.selectOption({ label: 'Terminal master · MT4 demo' });
    await expect(follower.getByRole('option')).toHaveText(['Seleziona il follower', 'cTrader master · cTrader demo', 'cTrader follower · cTrader demo', 'Terminal follower · MT5 demo']);
    await master.selectOption({ label: 'cTrader master · cTrader demo' });
    await expect(follower.getByRole('option')).toHaveText(['Seleziona il follower', 'cTrader follower · cTrader demo', 'Terminal master · MT4 demo', 'Terminal follower · MT5 demo']);
    await master.selectOption({ label: 'Paper master' });
    await expect(follower.getByRole('option')).toHaveText(['Seleziona il follower', 'Paper follower']);
    await page.getByRole('button', { name: 'Chiudi pannello', exact: true }).click();
    await page.getByRole('button', { name: 'Simula un trade', exact: true }).click();
    await expect(page.getByLabel('Conto master').getByRole('option')).toHaveText(['Seleziona', 'Paper master', 'Paper follower']);
});

test('terminal actions require confirmation and a revoked link can receive a new one-time token', async ({ page }) => {
    const onlyLink = makeLink(initialAccounts()[4]);
    const calls = await mockApi(page, { links: [onlyLink] });
    await page.goto('/');
    await page.getByRole('button', { name: 'MT4 / MT5 demo', exact: true }).click();
    page.once('dialog', async dialog => { expect(dialog.message()).toContain('non verranno chiuse'); await dialog.dismiss(); });
    await page.getByRole('button', { name: 'Rigenera token', exact: true }).click();
    expect(calls.rotations).toEqual([]);
    page.once('dialog', dialog => dialog.accept());
    await page.getByRole('button', { name: 'Revoca', exact: true }).click();
    await expect(page.getByText('Revocato', { exact: true })).toBeVisible();
    expect(calls.revocations).toEqual([5]);
    page.once('dialog', dialog => dialog.accept());
    await page.getByRole('button', { name: 'Genera nuovo token', exact: true }).click();
    await expect(page.getByLabel('Token dell’agente', { exact: true })).toHaveValue(`${fakeToken}_1`);
    expect(calls.rotations).toEqual([5]);
    await page.getByRole('button', { name: 'Chiudi pannello', exact: true }).click();
    await expect(page.getByText('In attesa del terminale', { exact: true })).toBeVisible();
});

test('terminal heartbeat is separate from pairing and only known rejected close or amend commands can be reevaluated', async ({ page }) => {
    const command = (id, kind, status) => ({ id, kind, status, requested_volume_micros: 50000, error_code: status === 'unknown' ? 'TERMINAL_TIMEOUT' : null, created_at: '2026-12-01T10:00:00Z' });
    const calls = await mockApi(page, { links: [makeLink(initialAccounts()[4], 'online', null)], commands: [command(10, 'close', 'rejected'), command(11, 'open', 'rejected'), command(12, 'close', 'unknown')], copies: [
        { id: 1, copy_rule_id: 1, source_position_ref: 'master-ref-1', follower_ticket: '12345', symbol: 'EURUSD.m', target_symbol: 'EURUSD.a', status: 'open', follower_volume_micros: 50000, rule: { symbol_mappings: { EURUSD: { master: 'EURUSD.m', follower: 'EURUSD.changed' } } } },
        { id: 2, copy_rule_id: 2, source_position_ref: 'master-ref-legacy', follower_ticket: '12346', symbol: 'GBPUSD', target_symbol: null, status: 'open', follower_volume_micros: 25000 },
    ] });
    await page.goto('/');
    await page.getByRole('button', { name: 'MT4 / MT5 demo', exact: true }).click();
    await expect(page.getByText('Terminale da verificare', { exact: true })).toBeVisible();
    await expect(page.getByText('Snapshot recente', { exact: true })).toHaveCount(0);
    await expect(page.getByRole('cell', { name: '12345', exact: true })).toBeVisible();
    await expect(page.getByRole('cell', { name: 'EURUSD.m → EURUSD.a', exact: true })).toBeVisible();
    await expect(page.getByRole('cell', { name: 'GBPUSD → GBPUSD', exact: true })).toBeVisible();
    await expect(page.getByText('EURUSD.changed', { exact: false })).toHaveCount(0);
    await expect(page.getByRole('cell', { name: '0,05', exact: true })).toHaveCount(4);
    await expect(page.getByRole('button', { name: 'Rivaluta', exact: true })).toHaveCount(1);
    await page.getByRole('button', { name: 'Rivaluta', exact: true }).click();
    await expect(page.getByText('Rivalutazione richiesta', { exact: true })).toBeVisible();
    expect(calls.reevaluations).toEqual([10]);
    await expect(page.getByRole('button', { name: 'Rivaluta', exact: true })).toHaveCount(0);
});

test('fresh snapshots with uncertain continuity or disabled trading do not appear healthy', async ({ page }) => {
    await page.addInitScript(() => { Date.now = () => Date.parse('2026-12-01T10:00:00Z'); });
    const accounts = initialAccounts();
    await mockApi(page, { links: [
        { ...makeLink(accounts[4], 'online', '2026-12-01T10:00:00Z'), continuity_ok: false, trade_allowed: true },
        { ...makeLink(accounts[5], 'online', '2026-12-01T10:00:00Z'), continuity_ok: true, trade_allowed: false },
    ] });
    await page.goto('/');
    await page.getByRole('button', { name: 'MT4 / MT5 demo', exact: true }).click();

    await expect(page.getByText('Continuità da verificare', { exact: true })).toBeVisible();
    await expect(page.getByText('Trading disabilitato', { exact: true })).toBeVisible();
    await expect(page.getByText('Snapshot recente', { exact: true })).toHaveCount(0);
    await expect(page.getByRole('alert').filter({ hasText: 'non cancellare journal per forzare retry' })).toBeVisible();
    await expect(page.getByRole('alert').filter({ hasText: 'Permessi di trading disabilitati' })).toBeVisible();
});

test('terminal command timings preserve zero milliseconds and distinguish unavailable measurements', async ({ page }) => {
    const command = (id, kind, queueWait, confirmation) => ({ id, kind, status: 'filled', requested_volume_micros: 50000, error_code: null, created_at: '2026-12-02T10:00:00Z', queue_wait_ms: queueWait, confirmation_ms: confirmation });
    await mockApi(page, { commands: [command(10, 'open', 0, 0), command(11, 'close', null, null), command(12, 'amend', 125, 250)] });
    await page.goto('/');
    await page.getByRole('button', { name: 'MT4 / MT5 demo', exact: true }).click();

    const commands = page.locator('section').filter({ has: page.getByRole('heading', { name: 'Comandi MetaTrader', exact: true }) });
    await expect(commands.getByRole('columnheader', { name: 'Coda / conferma', exact: true })).toBeVisible();
    const opening = commands.getByRole('row').filter({ has: page.getByRole('cell', { name: 'Apertura', exact: true }) });
    await expect(opening.getByText('Coda: 0 ms', { exact: true })).toBeVisible();
    await expect(opening.getByText('Conferma: 0 ms', { exact: true })).toBeVisible();
    const closing = commands.getByRole('row').filter({ has: page.getByRole('cell', { name: 'Chiusura', exact: true }) });
    await expect(closing.getByText('Coda: —', { exact: true })).toBeVisible();
    await expect(closing.getByText('Conferma: —', { exact: true })).toBeVisible();
    const amendment = commands.getByRole('row').filter({ has: page.getByRole('cell', { name: 'Modifica SL/TP', exact: true }) });
    await expect(amendment.getByText('Coda: 125 ms', { exact: true })).toBeVisible();
    await expect(amendment.getByText('Conferma: 250 ms', { exact: true })).toBeVisible();
    await expect(commands).not.toContainText(/NaN|undefined/);
});
