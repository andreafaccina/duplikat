import { test, expect } from '@playwright/test';

const account = (id, name, mode, changes = {}) => ({ id, config_version: 0, name, mode, platform: mode === 'ctrader_demo' ? 'ctrader' : 'mt5', broker: 'Demo', login: String(id), ctrader_connection_id: mode === 'ctrader_demo' ? 10 : null, status: 'active', max_order_micros: 1000000, max_exposure_micros: 5000000, max_symbol_exposure_micros: 1250000, max_open_positions: 3, ...changes });
const accounts = [account(1, 'Paper master', 'paper'), account(2, 'Paper follower', 'paper'), account(3, 'MT master', 'terminal_demo'), account(4, 'MT follower', 'terminal_demo'), account(5, 'MT in attesa', 'terminal_pending'), account(6, 'cTrader master', 'ctrader_demo'), account(7, 'cTrader follower', 'ctrader_demo'), account(8, 'Ambiente sconosciuto', '__proto__')];
const copyRule = (id, master, follower, changes = {}) => ({ id, config_version: 7, master_account_id: master, follower_account_id: follower, multiplier_bps: 10000, fixed_volume_micros: null, symbols: ['EURUSD'], opening_policy: null, enabled: true, ...changes });
const rules = [copyRule(11, 1, 2), copyRule(12, 3, 4), copyRule(13, 6, 7), copyRule(14, 1, 4)];
const filtersFor = query => {
    const filters = { source: query.get('source'), date_from: query.get('date_from'), date_to: query.get('date_to'), status: query.get('status') || null };
    for (const key of ['account_id', 'rule_id']) if (query.has(key)) filters[key] = Number(query.get(key));
    if (query.has('source_symbol')) filters.source_symbol = query.get('source_symbol');
    return filters;
};
const exportItem = changes => ({ id: 3, filters: { source: 'paper', date_from: '2026-12-01', date_to: '2026-12-06', account_id: 1, status: null }, status: 'pending', rows: null, bytes: null, created_at: '2026-12-06T09:00:00Z', completed_at: null, expires_at: '2026-12-07T09:00:00Z', error_code: null, ...changes });

async function mockContext(page, options = {}) {
    const state = { accounts: structuredClone(options.accounts || accounts), rules: structuredClone(options.rules || rules), overviews: 0, reports: [], creates: [], lists: 0, downloads: [], mutations: [] };
    state.snapshot = () => structuredClone({ user: { id: 1, name: 'Context Tester', email: 'context@example.test', email_verified_at: '2026-12-01T10:00:00Z', copy_paused: false, admin_copy_paused: false, ...options.user }, accounts: state.accounts, rules: state.rules, positions: [], stats: {} });
    await page.route('**/api/v1/**', async route => {
        const request = route.request(), url = new URL(request.url()), path = url.pathname;
        if (path === '/api/v1/overview') { state.overviews++; return route.fulfill(await options.overview?.(state, state.overviews) || { json: state.snapshot() }); }
        if (path === '/api/v1/audit' || path === '/api/v1/executions') return route.fulfill({ json: { data: [], next_cursor: null } });
        if (path === '/api/v1/execution-reports') {
            state.reports.push(Object.fromEntries(url.searchParams));
            return route.fulfill(await options.report?.(state, url.searchParams) || { json: { data: [], next_cursor: options.cursor && url.searchParams.has('source_symbol') && !url.searchParams.has('cursor') ? 'old_cursor' : null, filters: filtersFor(url.searchParams), statuses: url.searchParams.get('source') === 'paper' ? ['pending', 'simulated', 'rejected', 'failed'] : ['queued', 'filled', 'unknown', 'rejected'], export_limit: 10000 } });
        }
        if (path === '/api/v1/execution-reports/export') {
            state.downloads.push(Object.fromEntries(url.searchParams));
            return route.fulfill({ headers: { 'Content-Type': 'text/csv; charset=UTF-8' }, body: '\uFEFFid,source\r\n' });
        }
        if (path === '/api/v1/report-exports' && request.method() === 'GET') {
            state.lists++;
            return route.fulfill(await options.list?.(state, state.lists) || { json: { data: [], limits: { max_rows: 100000, active_per_user: 2, ttl_hours: 24 } } });
        }
        if (path === '/api/v1/report-exports' && request.method() === 'POST') {
            state.creates.push(request.postDataJSON());
            return route.fulfill({ status: 503, json: { message: 'Preparazione non confermata.' } });
        }
        if (path === '/api/v1/symbol-mappings') return route.fulfill({ json: { supported: true, mapping_locked: false, symbols: ['EURUSD', 'GBPUSD'].map(canonical => ({ canonical, master_symbols: [{ name: canonical, base_currency: canonical.slice(0, 3), quote_currency: 'USD', contract_size: '100000', digits: 5 }], follower_symbols: [{ name: canonical, base_currency: canonical.slice(0, 3), quote_currency: 'USD', contract_size: '100000', digits: 5 }] })) } });
        if (path === '/api/v1/rule-templates') return route.fulfill({ json: { data: [{ id: 21, name: 'Solo SELL', multiplier_bps: 5000, fixed_volume_micros: 100000, symbols: ['EURUSD'], opening_policy: { sides: ['sell'], windows: null }, created_at: '2026-12-06T09:00:00Z' }], limit: 20 } });
        if (request.method() !== 'GET') state.mutations.push({ path, method: request.method(), body: request.postDataJSON() });
        return route.fulfill({ status: 404, json: { message: 'Unexpected test request: ' + path } });
    });
    return state;
}

async function start(page, time = '2026-12-06T10:00:00Z') {
    await page.clock.install({ time: new Date(time) });
    await page.goto('/');
}

test('account activity uses the engine family including pending terminals and UTC dates while unknown environments stay disabled', async ({ page }) => {
    const state = await mockContext(page);
    await start(page, '2026-12-31T23:30:00Z');
    for (const [name, id, source] of [['Paper master', 1, 'paper'], ['MT master', 3, 'terminals'], ['MT in attesa', 5, 'terminals'], ['cTrader master', 6, 'ctrader']]) {
        await page.getByRole('button', { name: 'Conti di trading', exact: true }).click();
        await page.getByRole('row').filter({ hasText: name }).getByRole('button', { name: 'Vedi attività', exact: true }).click();
        await expect(page.getByRole('heading', { name: 'Report attività', exact: true })).toBeVisible();
        await expect(page.getByRole('button', { name: 'Esporta CSV', exact: true })).toBeEnabled();
        expect(state.reports.at(-1)).toEqual({ source, date_from: '2026-12-01', date_to: '2026-12-31', account_id: String(id) });
    }
    await page.getByRole('button', { name: 'Conti di trading', exact: true }).click();
    await expect(page.getByRole('row').filter({ hasText: 'Ambiente sconosciuto' }).getByRole('button', { name: 'Vedi attività', exact: true })).toBeDisabled();
    expect(state.creates).toEqual([]);
    expect(state.mutations).toEqual([]);
});

test('contextual activity resets old filters cursors and downloads while uncertain exports retain identities only for identical filters', async ({ page }) => {
    const state = await mockContext(page, { cursor: true });
    await start(page);
    await page.getByRole('button', { name: 'Report attività', exact: true }).click();
    await page.getByLabel('Dal giorno (UTC)', { exact: true }).fill('2026-11-01');
    await page.getByLabel('Al giorno (UTC)', { exact: true }).fill('2026-11-04');
    await page.getByLabel('Conto nel report', { exact: true }).selectOption('2');
    await page.getByLabel('Regola nel report', { exact: true }).selectOption('11');
    await page.getByLabel('Simbolo master esatto', { exact: true }).fill('EURUSD.m');
    await page.getByRole('button', { name: 'Applica filtri', exact: true }).click();
    await page.getByRole('button', { name: 'Carica attività precedenti', exact: true }).click();
    await page.getByRole('button', { name: 'Prepara CSV in background', exact: true }).click();
    await expect(page.getByRole('alert', { name: 'Errore esportazioni', exact: true })).toBeVisible();

    await page.getByRole('button', { name: 'Conti di trading', exact: true }).click();
    await page.getByRole('row').filter({ hasText: 'Paper master' }).getByRole('button', { name: 'Vedi attività', exact: true }).click();

    await expect(page.getByRole('button', { name: 'Esporta CSV', exact: true })).toBeEnabled();
    const accountFilters = { source: 'paper', date_from: '2026-12-01', date_to: '2026-12-06', account_id: '1' };
    expect(state.reports.at(-1)).toEqual(accountFilters);
    await expect(page.getByLabel('Regola nel report', { exact: true })).toHaveValue('');
    await expect(page.getByLabel('Simbolo master esatto', { exact: true })).toHaveValue('');
    await expect(page.getByRole('button', { name: 'Carica attività precedenti', exact: true })).toHaveCount(0);
    await page.getByRole('button', { name: 'Prepara CSV in background', exact: true }).click();
    await expect(page.getByRole('alert', { name: 'Errore esportazioni', exact: true })).toBeVisible();
    const previousKey = state.creates.at(-1).idempotency_key;
    expect(previousKey).not.toBe(state.creates[0].idempotency_key);
    await page.getByRole('button', { name: 'Conti di trading', exact: true }).click();
    await page.getByRole('row').filter({ hasText: 'Paper master' }).getByRole('button', { name: 'Vedi attività', exact: true }).click();
    await page.getByRole('button', { name: 'Prepara CSV in background', exact: true }).click();
    await expect(page.getByRole('alert', { name: 'Errore esportazioni', exact: true })).toBeVisible();
    expect(state.creates.at(-1).idempotency_key).toBe(previousKey);
    const [download] = await Promise.all([page.waitForEvent('download'), page.getByRole('button', { name: 'Esporta CSV', exact: true }).click()]);
    expect(download.suggestedFilename()).toContain('duplikat-paper');
    expect(state.downloads).toEqual([accountFilters]);
    for (const [name, id, source] of [['Paper master', 11, 'paper'], ['MT master', 12, 'terminals'], ['cTrader master', 13, 'ctrader']]) {
        await page.getByRole('button', { name: 'Impostazioni copia', exact: true }).click();
        await page.getByRole('row').filter({ hasText: name }).filter({ has: page.getByRole('cell', { name: name, exact: true }) }).first().getByRole('button', { name: 'Vedi attività', exact: true }).click();
        await expect(page.getByRole('button', { name: 'Esporta CSV', exact: true })).toBeEnabled();
        expect(state.reports.at(-1)).toEqual({ source, date_from: '2026-12-01', date_to: '2026-12-06', rule_id: String(id) });
        await page.getByRole('button', { name: 'Prepara CSV in background', exact: true }).click();
        await expect(page.getByRole('alert', { name: 'Errore esportazioni', exact: true })).toBeVisible();
        expect(state.creates.at(-1)).toMatchObject({ source, rule_id: id });
        expect(state.creates.at(-1).idempotency_key).not.toBe(previousKey);
    }
    await page.getByRole('button', { name: 'Impostazioni copia', exact: true }).click();
    await expect(page.getByRole('row').filter({ hasText: 'Paper master' }).filter({ hasText: 'MT follower' }).getByRole('button', { name: 'Vedi attività', exact: true })).toBeDisabled();
    expect(state.mutations).toEqual([]);
});

test('a late export list from the previous report context cannot replace the current list', async ({ page }) => {
    let releaseList;
    await mockContext(page, { list: (state, count) => count === 2 ? new Promise(resolve => { releaseList = () => resolve({ json: { data: [exportItem({ id: 2 })] } }); }) : { json: { data: count >= 3 ? [exportItem()] : [] } } });
    await start(page);
    await page.getByRole('button', { name: 'Report attività', exact: true }).click();
    await page.getByRole('button', { name: 'Aggiorna esportazioni', exact: true }).click();
    await expect.poll(() => typeof releaseList).toBe('function');
    await page.getByRole('button', { name: 'Conti di trading', exact: true }).click();
    await page.getByRole('row').filter({ hasText: 'Paper master' }).getByRole('button', { name: 'Vedi attività', exact: true }).click();
    const table = page.getByRole('table', { name: 'Esportazioni CSV private', exact: true });
    await expect(table.getByRole('cell', { name: /^#3\b/ })).toBeVisible();

    const response = page.waitForResponse('**/api/v1/report-exports'); releaseList(); await (await response).finished();

    await expect(table.getByRole('cell', { name: /^#3\b/ })).toBeVisible();
    await expect(table.getByRole('cell', { name: /^#2\b/ })).toHaveCount(0);
});

test('the rule drawer shows the selected pair exact follower limits and all recorded pauses without applying a model to the accounts', async ({ page }) => {
    const state = await mockContext(page, { accounts: [accounts[0], { ...accounts[1], status: 'paused' }], rules: [copyRule(11, 1, 2, { enabled: false })], user: { admin_copy_paused: true, copy_paused: true } });
    await start(page);
    await page.getByRole('button', { name: 'Impostazioni copia', exact: true }).click();
    await page.getByRole('button', { name: 'Configura', exact: true }).click();
    const dialog = page.getByRole('dialog'), summary = dialog.getByRole('region', { name: 'Riepilogo della coppia', exact: true });
    await expect(summary).toContainText('Paper master → Follower Paper follower');
    await expect(summary).toContainText('Ambiente: Paper');
    await expect(summary.getByText('1,25 lotti', { exact: true })).toBeVisible();
    await expect(summary).toContainText('sospese dall’amministrazione');
    await expect(summary).toContainText('pausa personale');
    await expect(summary).toContainText('La regola è sospesa');
    await expect(summary).toContainText('Il conto follower è sospeso');
    await dialog.getByRole('button', { name: 'Mostra modelli', exact: true }).click();
    await dialog.getByLabel('Modello da usare', { exact: true }).selectOption('21');

    await dialog.getByRole('button', { name: 'Applica alla bozza', exact: true }).click();

    await expect(dialog.getByLabel('Lotto fisso follower', { exact: true })).toHaveValue('0.1');
    await expect(summary).toContainText('Paper master → Follower Paper follower');
    await expect(summary.getByText('1,25 lotti', { exact: true })).toBeVisible();
    await page.setViewportSize({ width: 390, height: 844 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    expect(state.mutations).toEqual([]);
});

test('pair changes refresh the summary and missing limits or pause states stay unavailable', async ({ page }) => {
    await mockContext(page, { accounts: [accounts[0], accounts[1], account(9, 'Follower senza dettagli', 'paper', { max_order_micros: undefined, max_exposure_micros: undefined, max_symbol_exposure_micros: undefined, max_open_positions: undefined })], rules: [], user: { copy_paused: undefined, admin_copy_paused: undefined } });
    await start(page);
    await page.getByRole('button', { name: 'Impostazioni copia', exact: true }).click();
    await page.getByRole('button', { name: 'Nuova regola', exact: true }).first().click();
    const dialog = page.getByRole('dialog'), summary = dialog.getByRole('region', { name: 'Riepilogo della coppia', exact: true });
    await expect(summary).toContainText('Non selezionato');
    await dialog.getByLabel('Conto master', { exact: true }).selectOption('1');
    await dialog.getByLabel('Conto follower', { exact: true }).selectOption('2');
    await expect(summary.getByText('1,25 lotti', { exact: true })).toBeVisible();

    await dialog.getByLabel('Conto follower', { exact: true }).selectOption('9');

    await expect(summary).toContainText('Follower senza dettagli');
    await expect(summary.getByRole('definition')).toHaveText(['Non disponibile', 'Non disponibile', 'Non disponibile', 'Non disponibile']);
    await expect(summary).toContainText('Lo stato completo delle pause personali e amministrative non è disponibile');
    await expect(summary).not.toContainText('0 lotti');
    await expect(summary).not.toContainText('Non risultano pause');
});

test('a contextual report response cannot restore activity after session revocation', async ({ page }) => {
    let releaseOverview, releaseReport;
    await mockContext(page, {
        overview: (state, count) => count === 2 ? new Promise(resolve => { releaseOverview = () => resolve({ status: 401, json: { message: 'Sessione revocata.' } }); }) : undefined,
        report: (state, query) => new Promise(resolve => { releaseReport = () => resolve({ json: { data: [{ id: 1, source: 'paper', occurred_at: '2026-12-06T09:00:00Z', rule_id: 11, action: 'open', status: 'simulated', master_name: 'Dato privato tardivo', follower_name: 'Follower privato', source_symbol: 'EURUSD', target_symbol: 'EURUSD', side: 'buy', volume: '0.1', volume_unit: 'lots' }], next_cursor: null, filters: filtersFor(query), statuses: [], export_limit: 10000 } }); }),
    });
    await start(page); await expect(page.getByRole('heading', { name: 'Cockpit', exact: true })).toBeVisible(); await page.clock.runFor(7000);
    await expect.poll(() => typeof releaseOverview).toBe('function');
    await page.getByRole('button', { name: 'Conti di trading', exact: true }).click();
    await page.getByRole('row').filter({ hasText: 'Paper master' }).getByRole('button', { name: 'Vedi attività', exact: true }).click();
    await expect.poll(() => typeof releaseReport).toBe('function');

    releaseOverview(); await expect(page.getByRole('heading', { name: 'Il tuo cockpit ti aspetta.', exact: true })).toBeVisible();
    const response = page.waitForResponse(response => response.url().includes('/api/v1/execution-reports?')); releaseReport(); await (await response).finished();

    await expect(page.getByRole('table', { name: 'Report attività di copia', exact: true })).toHaveCount(0);
    await expect(page.getByText('Dato privato tardivo', { exact: true })).toHaveCount(0);
});
