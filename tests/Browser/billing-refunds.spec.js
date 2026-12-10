import { test, expect } from '@playwright/test';

const customer = id => ({ id, name: `Cliente ${id}`, email: `cliente${id}@example.test`, email_verified: true, is_admin: false, mfa_enabled: true, copy_paused: false, admin_copy_paused: false, admin_copy_pause_version: 0, counts: { accounts: 2, rules_enabled: 1 }, created_at: '2026-12-01T10:00:00Z' });
const invoice = id => ({ id: 20, user_id: id, provider: 'stripe', provider_invoice_id: 'in_fixture', amount_paid: 1000, currency: 'eur', status: 'paid', paid_at: '2026-12-01T10:00:00Z', refunded_cents: 0, reserved_refund_cents: 0 });
const refund = (id, extra = {}) => ({ id: 12, user_id: id, billing_invoice_id: 20, provider: 'stripe', status: 'unknown', amount_cents: 500, currency: 'eur', reason: 'Richiesta cliente', request_key: 'fixture_key', ...extra });
async function mock(page, options = {}) {
    const state = { lists: [], stores: [], refreshes: [], refunds: [], invoices: [invoice(7)] };
    await page.route('**/api/v1/**', async route => {
        const request = route.request(), url = new URL(request.url()), path = url.pathname;
        if (path === '/api/v1/overview') return route.fulfill({ json: { user: { id: 1, name: 'Admin', email: 'admin@example.test', is_admin: true, email_verified_at: '2026-12-01T00:00:00Z', copy_paused: false }, accounts: [], rules: [], positions: [], stats: {} } });
        if (path === '/api/v1/executions') return route.fulfill({ json: { data: [], next_cursor: null } });
        if (path === '/api/v1/admin/customers') return route.fulfill({ json: { data: [customer(7), customer(8)], next_cursor: null, q: null } });
        if (/\/admin\/customers\/(7|8)$/.test(path)) return route.fulfill({ json: { customer: customer(Number(path.split('/').at(-1))), counts: { accounts: 2, rules_enabled: 1, terminal_links: 2, ctrader_connections: 0 }, plan: { code: 'free', name: 'Free', max_copy_pairs: 1 }, quota: { used: 2, reserved: 0, remaining: 58, monthly_trade_limit: 60, period_start: '2026-12-01', period_end: '2027-01-01' }, renewal: null } });
        if (path === '/api/v1/admin/billing-invoices') {
            state.lists.push(Number(url.searchParams.get('user_id')));
            return route.fulfill(await options.list?.(state, Number(url.searchParams.get('user_id'))) || { json: { invoices: state.invoices, refunds: state.refunds } });
        }
        if (path === '/api/v1/admin/billing-invoices/20/refunds') {
            state.stores.push(request.postDataJSON());
            if (options.store) return route.fulfill(await options.store(state));
            state.refunds = [refund(7)]; state.invoices[0].reserved_refund_cents = 500;
            return route.fulfill({ json: { refund: state.refunds[0] } });
        }
        if (path === '/api/v1/admin/billing-refunds/12/refresh') {
            state.refreshes.push(path); state.refunds = [refund(7, { status: 'succeeded' })]; state.invoices[0].refunded_cents = 500; state.invoices[0].reserved_refund_cents = 0;
            return route.fulfill({ json: { refund: state.refunds[0] } });
        }
        return route.fulfill({ status: 404, json: { message: 'Unexpected fixture request' } });
    });
    return state;
}
async function open(page) { await page.goto('/'); await page.getByRole('button', { name: 'Clienti', exact: true }).click(); await page.getByRole('button', { name: 'Dettaglio cliente', exact: true }).first().click(); return page.getByRole('region', { name: 'Pagamenti e rimborsi del cliente', exact: true }); }
async function draft(section, amount = '5,00') { await section.getByLabel('Pagamento da rimborsare', { exact: true }).selectOption('20'); await section.getByLabel('Importo del rimborso', { exact: true }).fill(amount); await section.getByLabel('Motivo del rimborso', { exact: true }).fill('Richiesta cliente'); }

test('refund administration loads on demand and validates exact cents consent remaining amount and uncertain reconciliation', async ({ page }) => {
    const state = await mock(page), section = await open(page);
    expect(state.lists).toEqual([]); expect(state.stores).toEqual([]);
    await section.getByRole('button', { name: 'Carica pagamenti cliente' }).click();
    await draft(section, '5,001'); await section.getByRole('checkbox').check();
    await expect(section.getByRole('button', { name: 'Richiedi rimborso' })).toBeDisabled();
    await section.getByLabel('Importo del rimborso', { exact: true }).fill('10,01'); await section.getByRole('checkbox').check();
    await expect(section.getByRole('button', { name: 'Richiedi rimborso' })).toBeDisabled();
    await section.getByLabel('Importo del rimborso', { exact: true }).fill('5,00'); await section.getByRole('checkbox').check();
    await section.getByRole('button', { name: 'Richiedi rimborso' }).click();
    await expect(section).toContainText('Esito da verificare'); await expect(section).toContainText('Riservato per richieste in corso: 5,00 EUR');
    expect(state.stores).toHaveLength(1); expect(state.stores[0]).toMatchObject({ amount_cents: 500, reason: 'Richiesta cliente' });
    await section.getByRole('checkbox').check(); await expect(section.getByRole('button', { name: 'Richiedi rimborso' })).toBeDisabled();
    await section.getByRole('button', { name: 'Verifica esito rimborso' }).click(); await expect(section).toContainText('Rimborso confermato');
    expect(state.stores).toHaveLength(1); expect(state.refreshes).toHaveLength(1);
});

test('a refund request with a lost response keeps its original identity and never invents success', async ({ page }) => {
    const state = await mock(page, { store: () => ({ status: 503, json: { message: 'Verifica il rimborso originale.' } }) }), section = await open(page);
    await section.getByRole('button', { name: 'Carica pagamenti cliente' }).click(); await draft(section); await section.getByRole('checkbox').check();
    await section.getByRole('button', { name: 'Richiedi rimborso' }).click(); await expect(section.getByRole('alert')).toContainText('Verifica il rimborso originale');
    await section.getByRole('button', { name: 'Richiedi rimborso' }).click();
    expect(state.stores[0].idempotency_key).toBe(state.stores[1].idempotency_key);
    await expect(section.getByText('Rimborso confermato', { exact: false })).toHaveCount(0);
});

test('late administrative errors cannot clear the newly selected customer while current forbidden responses revoke the view', async ({ page }) => {
    let release;
    const state = await mock(page, { list: (state, id) => id === 7 ? new Promise(resolve => { release = () => resolve({ status: 403, json: { message: 'Vecchio amministratore.', csrf_token: 'csrf_old_refund' } }); }) : state.lists.length > 2 ? { status: 403, json: { message: 'Permesso revocato.' } } : { json: { invoices: [invoice(8)], refunds: [] } } });
    let section = await open(page); await section.getByRole('button', { name: 'Carica pagamenti cliente' }).click();
    await expect.poll(() => typeof release).toBe('function');
    await page.getByRole('button', { name: 'Dettaglio cliente', exact: true }).nth(1).click(); section = page.getByRole('region', { name: 'Pagamenti e rimborsi del cliente', exact: true });
    await section.getByRole('button', { name: 'Carica pagamenti cliente' }).click(); await expect(section.getByLabel('Pagamento da rimborsare', { exact: true })).toBeVisible();
    const response = page.waitForResponse('**/api/v1/admin/billing-invoices?user_id=7'); release(); await (await response).finished();
    await expect(page.getByRole('heading', { name: 'Cliente 8', exact: true })).toBeVisible(); await expect(page.getByRole('button', { name: 'Clienti', exact: true })).toBeVisible();
    await expect(page.locator('meta[name="csrf-token"]')).not.toHaveAttribute('content', 'csrf_old_refund'); expect(state.stores).toEqual([]);
    await section.getByRole('button', { name: 'Aggiorna pagamenti cliente' }).click();
    await expect(page.getByRole('button', { name: 'Clienti', exact: true })).toHaveCount(0);
    await expect(page.getByRole('region', { name: 'Pagamenti e rimborsi del cliente', exact: true })).toHaveCount(0);
});
