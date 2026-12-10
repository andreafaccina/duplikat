<script setup>
import { computed, onUnmounted, reactive, ref } from 'vue';
import { api } from './api';
const props = defineProps({ customerId: Number, ownerId: Number, sessionVersion: Number, contextCurrent: Function, verified: Boolean });
const emit = defineEmits(['session-expired', 'forbidden']);
const owner = props.ownerId, customer = props.customerId, session = props.sessionVersion;
const current = () => !disposed && props.contextCurrent({ ownerId: owner, customerId: customer, sessionVersion: session });
const invoices = ref([]), refunds = ref([]), loaded = ref(false), busy = ref(false), error = ref(''), notice = ref('');
const draft = reactive({ invoiceId: '', amount: '', reason: '', consent: false }), identities = new Map();
let disposed = false, generation = 0;
onUnmounted(() => { disposed = true; generation++; identities.clear(); });
const integer = value => Number.isSafeInteger(value) && value >= 0;
const validInvoice = item => item && integer(item.id) && item.id > 0 && item.user_id === customer && ['stripe', 'paypal', 'bancasella'].includes(item.provider) && integer(item.amount_paid) && integer(item.refunded_cents) && integer(item.reserved_refund_cents) && ['eur', 'usd', 'gbp'].includes(item.currency) && typeof item.status === 'string';
const validRefund = item => item && integer(item.id) && item.id > 0 && item.user_id === customer && integer(item.billing_invoice_id) && integer(item.amount_cents) && ['submitting', 'pending', 'unknown', 'succeeded', 'failed'].includes(item.status) && ['eur', 'usd', 'gbp'].includes(item.currency) && typeof item.reason === 'string';
const selected = computed(() => invoices.value.find(item => String(item.id) === String(draft.invoiceId)));
const remaining = item => Math.max(0, item.amount_paid - item.refunded_cents - item.reserved_refund_cents);
const parsedAmount = computed(() => {
    const match = draft.amount.trim().match(/^(\d{1,7})(?:[.,](\d{1,2}))?$/);
    if (!match) return null;
    const value = Number(match[1]) * 100 + Number((match[2] || '').padEnd(2, '0'));
    return value > 0 && value <= 100000000 ? value : null;
});
const canSubmit = computed(() => props.verified && selected.value?.status === 'paid' && parsedAmount.value !== null && parsedAmount.value <= remaining(selected.value) && draft.reason.trim().length >= 3 && draft.reason.trim().length <= 300 && draft.consent && !refunds.value.some(item => item.billing_invoice_id === selected.value.id && ['submitting', 'pending', 'unknown'].includes(item.status)));
const amount = (value, currency) => `${Math.floor(value / 100).toLocaleString('it-IT')},${String(value % 100).padStart(2, '0')} ${currency.toUpperCase()}`;
const providerName = value => ({ stripe: 'Stripe', paypal: 'PayPal', bancasella: 'Banca Sella / Axerve' }[value]);
const status = value => ({ submitting: 'Richiesta in corso', pending: 'In attesa del provider', unknown: 'Esito da verificare', succeeded: 'Rimborso confermato', failed: 'Rimborso non eseguito' }[value]);
async function execute(work) {
    if (busy.value || !current()) return;
    const version = ++generation, valid = () => current() && generation === version;
    busy.value = true; error.value = ''; notice.value = '';
    try { await work(valid); }
    catch (failure) { if (valid()) { if ([401, 403].includes(failure.status)) emit(failure.status === 401 ? 'session-expired' : 'forbidden', { ownerId: owner, customerId: customer, sessionVersion: session }); else error.value = failure.message || 'Operazione non riuscita.'; } }
    finally { if (valid()) busy.value = false; }
}
async function read(valid) {
    const result = await api(`/admin/billing-invoices?user_id=${customer}`, 'GET', undefined, valid);
    if (!valid()) return;
    if (!result || !Array.isArray(result.invoices) || !Array.isArray(result.refunds) || result.invoices.some(item => !validInvoice(item)) || result.refunds.some(item => !validRefund(item))) throw new Error('Dati dei pagamenti non verificabili. Aggiorna per riprovare.');
    invoices.value = result.invoices; refunds.value = result.refunds; loaded.value = true;
}
async function load() { await execute(read); }
async function submit() {
    if (!canSubmit.value) return;
    const invoice = selected.value, cents = parsedAmount.value, reason = draft.reason.trim(), identity = JSON.stringify([selected.value.id, parsedAmount.value, draft.reason.trim()]);
    if (!identities.has(identity)) identities.set(identity, crypto.randomUUID());
    await execute(async valid => {
        const result = await api(`/admin/billing-invoices/${invoice.id}/refunds`, 'POST', { amount_cents: cents, reason, idempotency_key: identities.get(identity) }, valid);
        if (!valid()) return;
        if (!validRefund(result?.refund)) throw new Error('La richiesta richiede una verifica. Aggiorna i pagamenti prima di procedere.');
        refunds.value = [result.refund, ...refunds.value.filter(item => item.id !== result.refund.id)]; draft.consent = false;
        notice.value = 'Richiesta registrata. Solo la conferma del provider attesta il rimborso; i diritti dell’abbonamento restano invariati.';
        await read(valid);
    });
}
async function refreshRefund(item) { await execute(async valid => { await api(`/admin/billing-refunds/${item.id}/refresh`, 'POST', undefined, valid); if (valid()) await read(valid); }); }
</script>

<template>
    <section class="border-top py-4 mt-4" aria-label="Pagamenti e rimborsi del cliente">
        <div class="d-flex justify-content-between gap-3 flex-wrap mb-3"><div><h3 class="fs-5">Pagamenti e rimborsi</h3><p class="help-text mb-0">Verifica i pagamenti del cliente prima di richiedere un rimborso totale o parziale.</p></div><button class="btn btn-outline-secondary btn-sm align-self-start" :disabled="busy" @click="load">{{ loaded ? 'Aggiorna pagamenti cliente' : 'Carica pagamenti cliente' }}</button></div>
        <p v-if="!loaded" class="help-text">I dati di pagamento vengono caricati soltanto su richiesta.</p>
        <div v-if="error" class="alert alert-danger" role="alert" aria-label="Errore rimborsi">{{ error }}</div><p v-if="notice" class="help-text" role="status">{{ notice }}</p>
        <template v-if="loaded">
            <p class="help-text">Ultimi 50 pagamenti e 50 richieste. Un esito incerto riserva l’importo e richiede riconciliazione: non creare una seconda richiesta.</p>
            <p v-if="!invoices.length">Nessun pagamento registrato per questo cliente.</p>
            <form v-else aria-label="Richiesta rimborso cliente" @submit.prevent="submit"><label class="field">Pagamento da rimborsare<select v-model="draft.invoiceId" class="form-select" aria-label="Pagamento da rimborsare" :disabled="busy" @change="draft.consent = false"><option value="">Seleziona un pagamento</option><option v-for="item in invoices" :key="item.id" :value="String(item.id)">#{{ item.id }} · {{ providerName(item.provider) }} · {{ amount(item.amount_paid, item.currency) }}</option></select></label>
                <p v-if="selected" class="help-text">Già rimborsato: {{ amount(selected.refunded_cents, selected.currency) }}. Riservato per richieste in corso: {{ amount(selected.reserved_refund_cents, selected.currency) }}. Residuo: {{ amount(remaining(selected), selected.currency) }}.</p>
                <label class="field">Importo del rimborso<input v-model="draft.amount" class="form-control" inputmode="decimal" maxlength="11" placeholder="Es. 5,00" :disabled="busy" @input="draft.consent = false"></label><p v-if="draft.amount && parsedAmount === null" class="help-text text-warning">Usa un importo positivo con al massimo due decimali.</p>
                <label class="field">Motivo del rimborso<textarea v-model="draft.reason" class="form-control" minlength="3" maxlength="300" rows="2" :disabled="busy" @input="draft.consent = false"></textarea></label>
                <label class="d-flex gap-2 align-items-start"><input v-model="draft.consent" type="checkbox" class="form-check-input" :disabled="busy || !verified"><span>Confermo il rimborso di {{ selected && parsedAmount !== null ? amount(parsedAmount, selected.currency) : 'un importo da verificare' }} al metodo di pagamento originale. Il rimborso non annulla il rinnovo e non modifica il piano.</span></label>
                <p v-if="!verified" class="help-text">Verifica la tua email prima di richiedere un rimborso.</p><button class="btn btn-outline-danger mt-3" :disabled="busy || !canSubmit">Richiedi rimborso</button>
            </form>
            <ul class="list-unstyled mt-4"><li v-for="item in refunds" :key="item.id" class="border-top pt-3 mt-3"><strong>#{{ item.id }} · {{ status(item.status) }} · {{ amount(item.amount_cents, item.currency) }}</strong><p class="help-text mb-2">Pagamento #{{ item.billing_invoice_id }} · {{ item.reason }}</p><button v-if="['submitting', 'pending', 'unknown'].includes(item.status)" class="btn btn-outline-secondary btn-sm" :disabled="busy" @click="refreshRefund(item)">Verifica esito rimborso</button></li></ul>
        </template>
    </section>
</template>
