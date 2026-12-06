import { test, expect } from '@playwright/test';

const execution = (id = 10, changes = {}) => ({ id, created_at: '2026-12-05T10:00:00Z', status: 'failed', reason: 'queue_attempts_exhausted', volume_micros: 0, dispatch_generation: 4, event: { position_ref: 'position_' + id, kind: 'open', side: 'buy', symbol: 'EURUSD' }, rule: { follower_account_id: 2 }, ...changes });
const account = (id, name) => ({ id, config_version: 0, name, platform: 'paper', mode: 'paper', status: 'active', broker: 'Paper', login: String(id) });

async function mockRecovery(page, options = {}) {
    let rows = options.executions ?? [execution()];
    const calls = { posts: [], loads: 0, pauses: [], closes: [] };
    await page.route('**/api/v1/**', async route => {
        const request = route.request(), path = new URL(request.url()).pathname, method = request.method();
        if (path === '/api/v1/overview') return route.fulfill({ json: { user: { id: 1, name: 'Paper Tester', email: 'paper@example.test', email_verified_at: '2026-12-01T00:00:00Z', copy_paused: options.paused ?? false, admin_copy_paused: options.hold ?? false }, accounts: [account(1, 'Master'), account(2, 'Follower')], rules: [], positions: options.hold ? [{ id: 1, position_ref: 'position_existing', follower_account_id: 2, master_account_id: 1, symbol: 'EURUSD', side: 'buy', volume_micros: 100000, master_volume_micros: 100000 }] : [], stats: {} } });
        if (path === '/api/v1/executions') { calls.loads++; return route.fulfill({ json: { data: rows, next_cursor: null } }); }
        if (path === '/api/v1/audit') return route.fulfill({ json: { data: [], next_cursor: null } });
        if (/^\/api\/v1\/paper-executions\/\d+\/retry$/.test(path) && method === 'POST') {
            const id = Number(path.split('/')[4]); calls.posts.push({ id, body: request.postDataJSON() });
            if (options.failure) return route.fulfill({ status: options.failure, json: { message: options.failure === 409 ? 'La posizione master è già stata chiusa. Nessuna apertura è stata accodata.' : 'La sessione è stata revocata.', ...(options.failure === 401 ? { csrf_token: 'csrf_paper_revoked' } : {}) } });
            rows = rows.map(row => row.id === id ? { ...row, status: 'pending', reason: null, dispatch_generation: (row.dispatch_generation ?? 1) + 1 } : row);
            return route.fulfill({ status: 202, json: { execution: rows.find(row => row.id === id), replayed: false } });
        }
        if (path === '/api/v1/copy-pause') { calls.pauses.push(request.postDataJSON()); return route.fulfill({ json: {} }); }
        if (path === '/api/v1/paper-events') { calls.closes.push(request.postDataJSON()); return route.fulfill({ status: 202, json: {} }); }
        return route.fulfill({ status: 404, json: { message: 'Unexpected request: ' + path } });
    });
    return calls;
}

async function openRegister(page) {
    await page.goto('/');
    await page.getByRole('button', { name: 'Registro operazioni', exact: true }).click();
}

test('only exhausted paper failures offer recovery, which requires confirmation and submits the current generation', async ({ page }) => {
    const calls = await mockRecovery(page, { executions: [execution(), execution(11, { status: 'rejected', reason: 'global_pause' }), execution(12, { status: 'pending', reason: null }), execution(13, { reason: 'another_failure' }), execution(14, { status: 'simulated', reason: null })] });
    await openRegister(page);
    await expect(page.getByRole('button', { name: 'Riprova paper', exact: true })).toHaveCount(1);
    page.once('dialog', async dialog => { expect(dialog.message()).toContain('quota del mese UTC'); await dialog.dismiss(); });
    await page.getByRole('button', { name: 'Riprova paper', exact: true }).click();
    expect(calls.posts).toEqual([]);
    page.once('dialog', dialog => dialog.accept());
    await page.getByRole('button', { name: 'Riprova paper', exact: true }).click();
    await expect(page.getByText('Richiesta di recupero paper registrata.', { exact: false })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Riprova paper', exact: true })).toHaveCount(0);
    expect(calls.posts).toEqual([{ id: 10, body: { generation: 4 } }]);
    expect(calls.loads).toBe(3);
});

test('legacy paper records use generation one and a completed request refreshes the register', async ({ page }) => {
    const legacy = execution(); delete legacy.dispatch_generation;
    const calls = await mockRecovery(page, { executions: [legacy] });
    await openRegister(page);
    page.once('dialog', dialog => dialog.accept());
    await page.getByRole('button', { name: 'Riprova paper', exact: true }).click();
    await expect(page.getByRole('table', { name: 'Registro esecuzioni paper' }).getByText('In coda', { exact: true })).toBeVisible();
    expect(calls.posts).toEqual([{ id: 10, body: { generation: 1 } }]);
});

test('a rejected recovery refreshes the register without retrying the request automatically', async ({ page }) => {
    const calls = await mockRecovery(page, { failure: 409 });
    await openRegister(page);
    page.once('dialog', dialog => dialog.accept());
    await page.getByRole('button', { name: 'Riprova paper', exact: true }).click();
    await expect(page.getByRole('alert')).toContainText('La posizione master è già stata chiusa');
    expect(calls.posts).toHaveLength(1);
    expect(calls.loads).toBe(3);
    await expect(page.getByText('Richiesta di recupero paper registrata.', { exact: false })).toHaveCount(0);
});

test('revoked recovery sessions clear the workspace and update CSRF', async ({ page }) => {
    await mockRecovery(page, { failure: 401 });
    await openRegister(page);
    page.once('dialog', dialog => dialog.accept());
    await page.getByRole('button', { name: 'Riprova paper', exact: true }).click();
    await expect(page.getByRole('button', { name: 'Accedi al cockpit', exact: true })).toBeVisible();
    await expect(page.getByText('position_10', { exact: true })).toHaveCount(0);
    await expect(page.locator('meta[name="csrf-token"]')).toHaveAttribute('content', 'csrf_paper_revoked');
});

test('administrative pause prevents personal resume and opening recovery but preserves closing management', async ({ page }) => {
    const close = execution(20, { event: { position_ref: 'position_close', kind: 'close', side: 'buy', symbol: 'EURUSD' }, dispatch_generation: 2 });
    const calls = await mockRecovery(page, { hold: true, paused: true, executions: [execution(), close] });
    await page.goto('/');
    await expect(page.getByRole('status', { name: 'Pausa amministrativa', exact: true })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Riprendi copia', exact: true })).toBeDisabled();
    await expect(page.getByRole('button', { name: 'Simula un trade', exact: true })).toBeDisabled();
    await expect(page.getByRole('button', { name: 'Simula apertura', exact: true })).toBeDisabled();
    await expect(page.getByRole('button', { name: 'Chiudi master', exact: true })).toBeEnabled();
    await page.getByRole('button', { name: 'Registro operazioni', exact: true }).click();
    const table = page.getByRole('table', { name: 'Registro esecuzioni paper' });
    await expect(table.getByRole('row').filter({ hasText: 'position_10' }).getByRole('button')).toBeDisabled();
    const closing = table.getByRole('row').filter({ hasText: 'position_close' }).getByRole('button');
    await expect(closing).toBeEnabled();
    page.once('dialog', dialog => dialog.accept());
    await closing.click();
    await expect(page.getByText('Richiesta di recupero paper registrata.', { exact: false })).toBeVisible();
    expect(calls.posts).toEqual([{ id: 20, body: { generation: 2 } }]);
    expect(calls.pauses).toEqual([]);
    await page.setViewportSize({ width: 390, height: 844 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
});
