import { test, expect } from '@playwright/test';

const customer = (id = 7, changes = {}) => ({ id, name: 'Andrea cliente', email: 'andrea@example.test', email_verified: true, is_admin: false, mfa_enabled: true, copy_paused: true, admin_copy_paused: false, admin_copy_pause_version: 0, created_at: '2026-12-01T10:00:00Z', counts: { accounts: 2, rules_enabled: 1 }, ...changes });
const detail = value => ({ customer: value, counts: { accounts: 2, rules_enabled: 1, terminal_links: 2, ctrader_connections: 1 }, plan: { code: 'free', name: 'Free', max_copy_pairs: 1 }, quota: { used: 12, reserved: 2, remaining: 46, monthly_trade_limit: 60, period_start: '2026-12-01', period_end: '2027-01-01' }, renewal: { state: 'none', provider: null, paid_until: null } });

async function mockCustomers(page, options = {}) {
    let actor = { id: 1, name: 'Amministratore', email: 'admin@example.test', email_verified_at: '2026-12-01T00:00:00Z', is_admin: options.admin ?? true, copy_paused: false, admin_copy_paused: false };
    let selected = customer(options.customerId ?? 7, options.customer);
    if (selected.id === actor.id) actor = { ...actor, copy_paused: selected.copy_paused, admin_copy_paused: selected.admin_copy_paused };
    const calls = { list: [], details: [], patches: [], overviews: 0, releaseOverview: null };
    await page.route('**/api/v1/**', async route => {
        const request = route.request(), url = new URL(request.url()), path = url.pathname, method = request.method();
        if (path === '/api/v1/overview') {
            calls.overviews++;
            const snapshot = { ...actor };
            if (options.deferTimerOverview && calls.overviews === 2) await new Promise(resolve => { calls.releaseOverview = resolve; });
            return route.fulfill({ json: { user: snapshot, accounts: [], rules: [], positions: [], stats: {} } });
        }
        if (path === '/api/v1/executions' || path === '/api/v1/audit') return route.fulfill({ json: { data: [], next_cursor: null } });
        if (path === '/api/v1/admin/customers') {
            calls.list.push(Object.fromEntries(url.searchParams));
            const q = url.searchParams.get('q') || null;
            return route.fulfill({ json: { data: url.searchParams.has('cursor') ? [selected, customer(8, { name: 'Altro cliente', email: 'altro@example.test' })] : [selected], next_cursor: !q && !url.searchParams.has('cursor') ? 'cursor_next_customers' : null, q } });
        }
        if (/^\/api\/v1\/admin\/customers\/\d+$/.test(path)) {
            calls.details.push(Number(path.split('/').at(-1)));
            if (options.detailFailure) {
                if (options.detailFailure === 403) actor = { ...actor, is_admin: false };
                return route.fulfill({ status: options.detailFailure, json: { message: 'Accesso amministrativo revocato.', ...(options.detailFailure === 401 ? { csrf_token: 'csrf_admin_revoked' } : {}) } });
            }
            return route.fulfill({ json: detail(selected) });
        }
        if (/^\/api\/v1\/admin\/customers\/\d+\/copy-pause$/.test(path) && method === 'PATCH') {
            const body = request.postDataJSON(); calls.patches.push(body);
            if (options.conflict) { selected = { ...selected, admin_copy_paused: true, admin_copy_pause_version: 3 }; return route.fulfill({ status: 409, json: { message: 'Stato amministrativo cambiato.' } }); }
            selected = { ...selected, admin_copy_paused: body.paused, admin_copy_pause_version: selected.admin_copy_pause_version + 1 };
            if (selected.id === actor.id) actor = { ...actor, admin_copy_paused: selected.admin_copy_paused };
            return route.fulfill({ json: { customer: selected, changed: true, replayed: false } });
        }
        return route.fulfill({ status: 404, json: { message: 'Unexpected request: ' + path } });
    });
    return calls;
}

async function openCustomers(page) {
    await page.goto('/');
    await page.getByRole('button', { name: 'Clienti', exact: true }).click();
    await expect(page.getByRole('table', { name: 'Elenco clienti' })).toBeVisible();
}

test('only administrators see customer navigation and ordinary browsing makes no customer requests', async ({ page }) => {
    const calls = await mockCustomers(page, { admin: false });
    await page.goto('/');
    await expect(page.getByRole('heading', { name: 'Cockpit', exact: true })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Clienti', exact: true })).toHaveCount(0);
    expect(calls.list).toEqual([]);
    expect(calls.details).toEqual([]);
});

test('customer prefix search resets the cursor and pagination deduplicates results', async ({ page }) => {
    const calls = await mockCustomers(page);
    await openCustomers(page);
    await page.getByRole('button', { name: 'Carica altri clienti', exact: true }).click();
    await expect(page.getByRole('table', { name: 'Elenco clienti' }).getByRole('row')).toHaveCount(3);
    await page.getByRole('textbox', { name: 'Nome o email del cliente', exact: true }).fill('An%');
    await page.getByRole('button', { name: 'Cerca clienti', exact: true }).click();
    await expect(page.getByRole('table', { name: 'Elenco clienti' }).getByRole('row')).toHaveCount(2);
    expect(calls.list).toEqual([{}, { cursor: 'cursor_next_customers' }, { q: 'An%' }]);
});

test('customer detail escapes names and administrative pause requires reason and confirmation', async ({ page }) => {
    const dangerousName = '<img src=x onerror="window.__customerXss=true">';
    const calls = await mockCustomers(page, { customer: { name: dangerousName } });
    await openCustomers(page);
    await page.getByRole('button', { name: 'Dettaglio cliente', exact: true }).first().click();
    const panel = page.getByRole('region', { name: 'Dettaglio cliente', exact: true });
    await expect(panel.getByRole('heading', { name: dangerousName, exact: true })).toBeVisible();
    await expect(panel.getByText('12 confermate · 2 prenotate', { exact: true })).toBeVisible();
    await expect(page.locator('img[onerror]')).toHaveCount(0);
    await expect(panel.getByRole('button', { name: 'Sospendi nuove aperture', exact: true })).toBeDisabled();
    await panel.getByRole('textbox', { name: 'Motivo della pausa (visibile nell’audit cliente)', exact: true }).fill('Verifica operativa richiesta');
    page.once('dialog', async dialog => { expect(dialog.message()).toContain('già inviate'); await dialog.dismiss(); });
    await panel.getByRole('button', { name: 'Sospendi nuove aperture', exact: true }).click();
    expect(calls.patches).toEqual([]);
    page.once('dialog', dialog => dialog.accept());
    await panel.getByRole('button', { name: 'Sospendi nuove aperture', exact: true }).click();
    await expect(panel.getByText('Pausa amministrativa attiva', { exact: true })).toBeVisible();
    await expect(panel.getByText('Pausa personale attiva', { exact: true })).toBeVisible();
    page.once('dialog', dialog => dialog.accept());
    await panel.getByRole('button', { name: 'Rimuovi pausa amministrativa', exact: true }).click();
    await expect(panel.getByText('Nessuna pausa amministrativa', { exact: true })).toBeVisible();
    expect(calls.patches).toEqual([{ paused: true, expected_version: 0, reason: 'Verifica operativa richiesta' }, { paused: false, expected_version: 1 }]);
    expect(await page.evaluate(() => window.__customerXss)).toBeUndefined();
    await page.setViewportSize({ width: 390, height: 844 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
});

test('a stale pause version refreshes the selected detail without another automatic mutation', async ({ page }) => {
    const calls = await mockCustomers(page, { conflict: true });
    await openCustomers(page);
    await page.getByRole('button', { name: 'Dettaglio cliente', exact: true }).first().click();
    const panel = page.getByRole('region', { name: 'Dettaglio cliente', exact: true });
    await panel.getByRole('textbox').fill('Verifica richiesta');
    page.once('dialog', dialog => dialog.accept());
    await panel.getByRole('button', { name: 'Sospendi nuove aperture', exact: true }).click();
    await expect(page.getByRole('alert')).toContainText('Lo stato del cliente è cambiato');
    await expect(panel.getByRole('button', { name: 'Rimuovi pausa amministrativa', exact: true })).toBeVisible();
    expect(calls.patches).toHaveLength(1);
    expect(calls.details).toEqual([7, 7]);
    await expect(page.getByText('Stato della pausa amministrativa aggiornato.', { exact: false })).toHaveCount(0);
});

test('pausing the administrators own account refreshes public flags while preserving verified authentication', async ({ page }) => {
    const calls = await mockCustomers(page, { customerId: 1 });
    await openCustomers(page);
    await page.getByRole('button', { name: 'Dettaglio cliente', exact: true }).first().click();
    const panel = page.getByRole('region', { name: 'Dettaglio cliente', exact: true });
    await panel.getByRole('textbox').fill('Verifica del mio account');
    page.once('dialog', dialog => dialog.accept());
    await panel.getByRole('button', { name: 'Sospendi nuove aperture', exact: true }).click();
    await expect(page.getByRole('status', { name: 'Pausa amministrativa', exact: true })).toBeVisible();
    await expect(panel.getByRole('button', { name: 'Rimuovi pausa amministrativa', exact: true })).toBeEnabled();
    await expect(panel.getByText('Verifica la tua email prima di modificare la pausa di un cliente.', { exact: true })).toHaveCount(0);
    page.once('dialog', dialog => dialog.accept());
    await panel.getByRole('button', { name: 'Rimuovi pausa amministrativa', exact: true }).click();
    await expect(page.getByRole('status', { name: 'Pausa amministrativa', exact: true })).toHaveCount(0);
    await page.getByRole('button', { name: 'Cockpit', exact: true }).click();
    await expect(page.getByRole('button', { name: 'Riprendi copia', exact: true })).toBeEnabled();
    expect(calls.patches).toEqual([{ paused: true, expected_version: 0, reason: 'Verifica del mio account' }, { paused: false, expected_version: 1 }]);
});

test('revoked administrative rights discard customer data and hide administrative navigation', async ({ page }) => {
    await page.clock.install();
    const calls = await mockCustomers(page, { detailFailure: 403, deferTimerOverview: true });
    await openCustomers(page);
    await page.clock.runFor(7000);
    await expect.poll(() => typeof calls.releaseOverview).toBe('function');
    await page.getByRole('button', { name: 'Dettaglio cliente', exact: true }).first().click();
    await expect(page.getByRole('heading', { name: 'Cockpit', exact: true })).toBeVisible();
    const lateResponse = page.waitForResponse('**/api/v1/overview'); calls.releaseOverview();
    await (await lateResponse).finished(); await page.clock.runFor(100);
    await expect(page.getByRole('button', { name: 'Clienti', exact: true })).toHaveCount(0);
    await expect(page.getByText('andrea@example.test', { exact: true })).toHaveCount(0);
});

test('revoked sessions remove customer data and update the browser CSRF token', async ({ page }) => {
    await page.clock.install();
    const calls = await mockCustomers(page, { detailFailure: 401, deferTimerOverview: true });
    await openCustomers(page);
    await page.clock.runFor(7000);
    await expect.poll(() => typeof calls.releaseOverview).toBe('function');
    await page.getByRole('button', { name: 'Dettaglio cliente', exact: true }).first().click();
    await expect(page.getByRole('button', { name: 'Accedi al cockpit', exact: true })).toBeVisible();
    const lateResponse = page.waitForResponse('**/api/v1/overview'); calls.releaseOverview();
    await (await lateResponse).finished(); await page.clock.runFor(100);
    await expect(page.getByRole('button', { name: 'Accedi al cockpit', exact: true })).toBeVisible();
    await expect(page.getByText('andrea@example.test', { exact: true })).toHaveCount(0);
    await expect(page.locator('meta[name="csrf-token"]')).toHaveAttribute('content', 'csrf_admin_revoked');
});
