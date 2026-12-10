import { test, expect } from '@playwright/test';

const plan = (id = 2, extra = {}) => ({ id, code: id === 2 ? 'standard' : 'plus', name: id === 2 ? 'Standard' : 'Plus', currency: 'eur', monthly_price_cents: id === 2 ? 1000 : 2000, max_copy_pairs: id === 2 ? 2 : 5, monthly_trade_limit: id === 2 ? 100 : 500, supported_providers: ['stripe', 'paypal', 'bancasella'], ...extra });
const change = (extra = {}) => ({ id: 8, provider: 'stripe', status: 'quoted', replacement: false, target_plan: plan(3), previous_plan: plan(), currency: 'eur', amount_due_cents: 500, quoted_total_cents: 500, effective_at: '2026-12-10T12:00:00Z', expires_at: '2026-12-10T12:15:00Z', applied_at: null, payment_url: null, ...extra });
async function mock(page, options = {}) {
    const state = { owner: 1, provider: options.provider || 'stripe', changes: options.changes || [], receipts: options.receipts || [], quoteCalls: [], stores: [], refreshes: [], checkouts: [], billingReads: 0, currentPlan: plan(), subscription: { provider: options.provider || 'stripe', status: 'active', paid_until: '2027-01-01T00:00:00Z', current_period_end: '2027-01-01T00:00:00Z', cancel_at_period_end: false, plan_snapshot: plan(), ...options.subscription } };
    await page.clock.install({ time: new Date('2026-12-10T12:00:00Z') });
    await page.route('**/api/v1/**', async route => {
        const path = new URL(route.request().url()).pathname, method = route.request().method();
        if (path === '/api/v1/overview') return route.fulfill({ json: { user: { id: state.owner, name: `Utente ${state.owner}`, email: 'lifecycle@example.test', email_verified_at: '2026-12-01T00:00:00Z', copy_paused: false }, accounts: [], rules: [], positions: [], stats: {} } });
        if (path === '/api/v1/executions') return route.fulfill({ json: { data: [], next_cursor: null } });
        if (path === '/api/v1/billing') {
            state.billingReads++;
            return route.fulfill({ json: { configured: true, plans: [plan(), plan(3)], providers: ['stripe', 'paypal', 'bancasella'].map(code => ({ code, name: code, configured: true, enabled: true, available: true, mode: 'test', capabilities: { subscriptions: true, portal: code === 'stripe', cancel: code !== 'stripe' } })),
                subscription: state.subscription, entitlement: { plan: state.currentPlan, max_copy_pairs: state.currentPlan.max_copy_pairs, monthly_trade_limit: state.currentPlan.monthly_trade_limit, used: 70, reserved: 3, remaining: state.currentPlan.monthly_trade_limit - 73, period_start: '2026-12-01', period_end: '2027-01-01', enabled_pairs: 2 }, invoices: [], pending_checkout: null, plan_changes: state.changes, receipts: state.receipts } });
        }
        if (path === '/api/v1/billing/plan-changes/quote') {
            state.quoteCalls.push(route.request().postDataJSON());
            return route.fulfill(await options.quote?.(state) || { json: { change: change({ provider: state.provider, replacement: state.provider !== 'stripe', ...(state.provider !== 'stripe' ? { effective_at: state.subscription.paid_until, amount_due_cents: 0, quoted_total_cents: 0 } : {}) }) } });
        }
        if (path === '/api/v1/billing/plan-changes' && method === 'POST') {
            state.stores.push(route.request().postDataJSON());
            if (options.store) return route.fulfill(await options.store(state));
            const result = change({ status: 'applied', applied_at: '2026-12-10T12:00:01Z' });
            state.changes = [result]; state.currentPlan = plan(3); state.subscription.plan_snapshot = plan(3);
            return route.fulfill({ json: { change: result } });
        }
        if (/\/billing\/plan-changes\/8\/refresh$/.test(path)) { state.refreshes.push(path); return route.fulfill({ json: { change: state.changes[0] } }); }
        if (path === '/api/v1/billing/plan-changes/8' && method === 'DELETE') { state.changes = state.changes.map(item => ({ ...item, status: 'cancelled' })); return route.fulfill({ json: { change: state.changes[0] } }); }
        if (path === '/api/v1/billing/checkout') { state.checkouts.push(route.request().postDataJSON()); return route.fulfill({ status: 503, json: { message: 'Fixture: nessun provider reale.' } }); }
        return route.fulfill({ status: 404, json: { message: 'Unexpected fixture request' } });
    });
    return state;
}
async function open(page) { await page.goto('/'); await page.getByRole('button', { name: 'Abbonamento', exact: true }).click(); return page.getByRole('region', { name: 'Cambio piano e ricevute', exact: true }); }
async function quote(page) { await page.getByLabel('Nuovo piano', { exact: true }).selectOption('3'); await page.getByRole('button', { name: 'Calcola condizioni del cambio', exact: true }).click(); }

test('a Stripe quote requires explicit consent and only confirmed server rights update limits without clearing usage', async ({ page }) => {
    const state = await mock(page);
    const section = await open(page); expect(state.quoteCalls).toEqual([]); expect(state.stores).toEqual([]);
    await quote(page);
    await expect(section.getByLabel('Condizioni cambio piano')).toContainText('5,00 EUR');
    await expect(section.getByRole('button', { name: 'Conferma cambio piano' })).toBeDisabled();
    await expect(page.locator('.billing-summary')).toContainText('Standard');
    await section.getByRole('checkbox').check();
    await section.getByRole('button', { name: 'Conferma cambio piano' }).click();
    await expect(page.locator('.billing-summary')).toContainText('Plus');
    expect(state.stores).toHaveLength(1);
    expect(state.stores[0]).toMatchObject({ plan_id: 3, quote_id: 8, consent_amount_cents: 500, consent_currency: 'eur' });
    expect(Object.keys(state.stores[0]).sort()).toEqual(['consent_amount_cents', 'consent_currency', 'idempotency_key', 'plan_id', 'quote_id']);
    await expect(page.locator('.billing-usage')).toContainText('70'); await expect(page.locator('.billing-usage')).toContainText('3');
    expect(state.checkouts).toEqual([]);
});

test('uncertain confirmation reuses its original identity without creating a checkout', async ({ page }) => {
    const state = await mock(page, { store: state => state.stores.length === 1 ? { status: 503, json: { message: 'Verifica il pagamento originale.' } } : { json: { change: change({ status: 'unknown' }) } } });
    const section = await open(page); await quote(page); await section.getByRole('checkbox').check();
    await section.getByRole('button', { name: 'Conferma cambio piano' }).click();
    await expect(section.getByRole('alert')).toContainText('Verifica il pagamento originale');
    await section.getByRole('button', { name: 'Conferma cambio piano' }).click();
    expect(state.stores[0].idempotency_key).toBe(state.stores[1].idempotency_key); expect(state.checkouts).toEqual([]);
});

test('PayPal replacement explains the final checkout and never charges or cancels automatically when viewing conditions', async ({ page }) => {
    const state = await mock(page, { provider: 'paypal', store: state => {
        state.subscription.cancel_at_period_end = true;
        state.changes = [change({ provider: 'paypal', replacement: true, status: 'scheduled', effective_at: state.subscription.paid_until, amount_due_cents: 0, quoted_total_cents: 0 })];
        return { json: { change: state.changes[0] } };
    } });
    const section = await open(page); await quote(page);
    await expect(section.getByLabel('Condizioni cambio piano')).toContainText('nuovo checkout');
    expect(state.stores).toEqual([]); expect(state.checkouts).toEqual([]);
    await section.getByRole('checkbox').check(); await section.getByRole('button', { name: 'Conferma cambio piano' }).click();
    await expect(section).toContainText('Cambio previsto alla scadenza');
    expect(state.stores[0].consent_amount_cents).toBe(2000); expect(state.checkouts).toEqual([]);
    await section.getByRole('button', { name: 'Aggiorna stato cambio' }).click(); expect(state.refreshes).toHaveLength(1); expect(state.checkouts).toEqual([]);
    await section.getByRole('button', { name: 'Annulla richiesta di cambio' }).click();
    await expect(section).toContainText('Richiesta annullata'); await expect(page.locator('.billing-summary')).toContainText('Rinnovo annullato');
});

test('zero due credits remain distinct from cash refunds and background refresh preserves the displayed quote consent', async ({ page }) => {
    const state = await mock(page, { quote: () => ({ json: { change: change({ amount_due_cents: 0, quoted_total_cents: -250 }) } }) });
    const section = await open(page); await quote(page); await section.getByRole('checkbox').check();
    await expect(section.getByLabel('Condizioni cambio piano')).toContainText('−2,50 EUR');
    await expect(section.getByLabel('Condizioni cambio piano')).toContainText('non un rimborso automatico');
    await page.clock.runFor(7100);
    await expect.poll(() => state.billingReads).toBeGreaterThan(1);
    await expect(section.getByRole('checkbox')).toBeChecked(); await expect(section.getByRole('button', { name: 'Conferma cambio piano' })).toBeEnabled();
    expect(state.stores).toEqual([]);
});

test('unsafe hosted URLs cannot become payment controls and receipts remain private application links', async ({ page }) => {
    await mock(page, { changes: [change({ status: 'awaiting_payment', payment_url: 'https://invoice.stripe.com.evil.example/pay' })], receipts: [{ id: 5, provider: 'paypal', provider_reference: '<img src=x onerror=alert(1)>', amount_cents: 1000, currency: 'eur', delivery_status: 'unknown' }] });
    const section = await open(page);
    await expect(section.getByRole('link', { name: 'Completa pagamento Stripe' })).toHaveCount(0);
    await expect(section.getByRole('link', { name: 'Apri ricevuta #5', exact: true })).toHaveAttribute('href', '/api/v1/billing/receipts/5');
    await expect(section).toContainText('non sono fatture fiscali'); await expect(section).toContainText('Consegna email da verificare');
    await expect(section.locator('img')).toHaveCount(0);
});

test('malformed monetary quote values never become consent or a charge request', async ({ page }) => {
    const state = await mock(page, { quote: () => ({ json: { change: change({ amount_due_cents: '500' }) } }) });
    const section = await open(page); await quote(page);
    await expect(section.getByRole('alert')).toContainText('Preventivo non disponibile');
    await expect(section.getByRole('button', { name: 'Conferma cambio piano' })).toHaveCount(0);
    expect(state.stores).toEqual([]); expect(state.checkouts).toEqual([]);
});

test('an expired quote asks for new conditions before submitting any payment change', async ({ page }) => {
    const state = await mock(page), section = await open(page); await quote(page); await section.getByRole('checkbox').check();
    await page.clock.fastForward(16 * 60 * 1000);
    await section.getByRole('button', { name: 'Conferma cambio piano' }).click();
    await expect(section.getByRole('alert')).toContainText('Preventivo scaduto');
    expect(state.stores).toEqual([]); expect(state.checkouts).toEqual([]);
});

test('stale financial responses cannot expire another owner session or restore private receipts', async ({ page }) => {
    let release;
    const state = await mock(page, { quote: () => new Promise(resolve => { release = () => resolve({ status: 401, json: { message: 'Sessione precedente', csrf_token: 'csrf_old_billing' } }); }) });
    await open(page); await page.getByLabel('Nuovo piano', { exact: true }).selectOption('3');
    await page.getByRole('button', { name: 'Calcola condizioni del cambio', exact: true }).click();
    await expect.poll(() => typeof release).toBe('function');
    state.owner = 2; state.receipts = [];
    await page.clock.runFor(7100);
    await expect(page.locator('.sidebar-bottom')).toContainText('Utente 2');
    const response = page.waitForResponse('**/api/v1/billing/plan-changes/quote'); release(); await (await response).finished();
    await expect(page.getByRole('heading', { name: 'Il tuo piano', exact: true })).toBeVisible();
    await expect(page.locator('meta[name="csrf-token"]')).not.toHaveAttribute('content', 'csrf_old_billing');
    await expect(page.getByText('Sessione precedente', { exact: true })).toHaveCount(0);
});
