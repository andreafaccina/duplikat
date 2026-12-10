<script setup>
import { computed, onUnmounted, ref, watch } from 'vue';
import { api } from './api';

const props = defineProps({ billing: { type: Object, required: true }, ownerId: { type: Number, required: true }, sessionVersion: { type: Number, required: true }, contextCurrent: { type: Function, required: true } });
const emit = defineEmits(['refresh', 'session-expired']);
const planId = ref(''), quote = ref(null), consent = ref(false), busy = ref(false), error = ref(''), notice = ref('');
let disposed = false, generation = 0, requestKey = null;
const owner = props.ownerId, session = props.sessionVersion;
const current = () => !disposed && props.ownerId === owner && props.sessionVersion === session && props.contextCurrent({ ownerId: owner, sessionVersion: session });
onUnmounted(() => { disposed = true; generation++; });
const changes = computed(() => (Array.isArray(props.billing.plan_changes) ? props.billing.plan_changes : []).filter(validChange));
const active = computed(() => changes.value.find(item => ['submitting', 'awaiting_payment', 'scheduled', 'awaiting_checkout', 'unknown'].includes(item.status)));
const availablePlans = computed(() => (props.billing.plans || []).filter(plan => plan.code !== 'free' && plan.code !== props.billing.entitlement?.plan?.code && plan.currency === props.billing.entitlement?.plan?.currency && (plan.supported_providers || ['stripe']).includes(props.billing.subscription?.provider || 'stripe')));
const canChange = computed(() => props.billing.subscription?.status === 'active' && props.billing.entitlement?.plan?.code !== 'free' && !props.billing.subscription.cancel_at_period_end && !active.value);
const cents = value => Number.isSafeInteger(value) && Math.abs(value) <= 100000000;
function validChange(item) {
    return !!item && Number.isSafeInteger(item.id) && item.id > 0 && ['stripe', 'paypal', 'bancasella'].includes(item.provider) && ['quoted', 'submitting', 'awaiting_payment', 'scheduled', 'awaiting_checkout', 'applied', 'unknown', 'cancelled'].includes(item.status)
        && typeof item.replacement === 'boolean' && cents(item.amount_due_cents) && item.amount_due_cents >= 0 && cents(item.quoted_total_cents)
        && ['eur', 'usd', 'gbp'].includes(item.currency) && item.target_plan && typeof item.target_plan.name === 'string' && typeof item.target_plan.code === 'string'
        && cents(item.target_plan.monthly_price_cents) && typeof item.effective_at === 'string' && Number.isFinite(Date.parse(item.effective_at))
        && typeof item.expires_at === 'string' && Number.isFinite(Date.parse(item.expires_at));
}
const amount = (value, currency) => cents(value) ? `${value < 0 ? '−' : ''}${Math.floor(Math.abs(value) / 100).toLocaleString('it-IT')},${String(Math.abs(value) % 100).padStart(2, '0')} ${String(currency).toUpperCase()}` : 'Non disponibile';
const when = value => new Date(value).toLocaleString('it-IT', { timeZone: 'UTC' }) + ' UTC';
const status = value => ({ submitting: 'Richiesta in corso', awaiting_payment: 'Pagamento da confermare', scheduled: 'Cambio previsto alla scadenza', awaiting_checkout: 'Completa il nuovo acquisto', applied: 'Cambio confermato', unknown: 'Esito da verificare', cancelled: 'Richiesta annullata', quoted: 'Preventivo' }[value]);
function paymentUrl(item) {
    if (item.provider !== 'stripe' || item.status !== 'awaiting_payment') return null;
    try { const url = new URL(item.payment_url); return url.protocol === 'https:' && url.hostname === 'invoice.stripe.com' && !url.username && !url.password && !url.port ? url.href : null; }
    catch { return null; }
}
watch(planId, () => { generation++; quote.value = null; consent.value = false; error.value = ''; requestKey = null; });
watch(() => JSON.stringify(props.billing.subscription?.plan_snapshot || null), () => { if (!busy.value) { generation++; quote.value = null; consent.value = false; requestKey = null; } });
async function execute(work) {
    if (busy.value || !current()) return;
    const version = ++generation, valid = () => current() && generation === version;
    busy.value = true; error.value = ''; notice.value = '';
    try { await work(valid); }
    catch (failure) { if (valid()) { if (failure.status === 401) emit('session-expired', { ownerId: owner, sessionVersion: session }); else error.value = failure.message || 'Aggiornamento non riuscito.'; } }
    finally { if (valid()) busy.value = false; }
}
async function getQuote() {
    if (!canChange.value || !availablePlans.value.some(plan => String(plan.id) === String(planId.value))) return;
    await execute(async valid => {
        quote.value = null; consent.value = false; requestKey = null;
        const result = await api('/billing/plan-changes/quote', 'POST', { plan_id: Number(planId.value) }, valid);
        if (!valid()) return;
        if (!validChange(result?.change) || result.change.status !== 'quoted') throw new Error('Preventivo non disponibile. Riprova.');
        quote.value = result.change; requestKey = crypto.randomUUID();
    });
}
async function confirm() {
    if (!quote.value || !consent.value || !requestKey) return;
    if (Date.parse(quote.value.expires_at) <= Date.now()) { error.value = 'Preventivo scaduto. Ricalcola le condizioni prima di confermare.'; consent.value = false; return; }
    const selected = quote.value;
    await execute(async valid => {
        const result = await api('/billing/plan-changes', 'POST', { plan_id: Number(planId.value), quote_id: selected.id, idempotency_key: requestKey,
            consent_amount_cents: selected.replacement ? selected.target_plan.monthly_price_cents : selected.amount_due_cents, consent_currency: selected.currency }, valid);
        if (!valid()) return;
        if (!validChange(result?.change)) throw new Error('La conferma richiede una verifica. Aggiorna lo stato prima di procedere.');
        quote.value = null; consent.value = false; notice.value = 'Richiesta registrata. I diritti cambiano soltanto dopo la conferma del pagamento.'; emit('refresh');
    });
}
async function update(item, cancel = false) {
    await execute(async valid => {
        await api(`/billing/plan-changes/${item.id}${cancel ? '' : '/refresh'}`, cancel ? 'DELETE' : 'POST', undefined, valid);
        if (valid()) { notice.value = cancel ? 'Richiesta annullata. Un rinnovo già disdetto rimane disdetto.' : 'Stato del cambio aggiornato.'; emit('refresh'); }
    });
}
const receipts = computed(() => (Array.isArray(props.billing.receipts) ? props.billing.receipts : []).filter(item => item && Number.isSafeInteger(item.id) && item.id > 0 && cents(item.amount_cents) && item.amount_cents >= 0 && typeof item.currency === 'string' && typeof item.provider_reference === 'string'));
</script>

<template>
    <section class="surface mb-4" aria-label="Cambio piano e ricevute">
        <div class="section-heading"><div><h2>Cambia piano</h2><p>Consumi e aperture già prenotate restano nel mese UTC corrente. Il cambio non azzera il contatore.</p></div></div>
        <div class="px-4 pb-4">
            <div v-if="error" class="alert alert-danger" role="alert" aria-label="Errore cambio piano">{{ error }}</div>
            <p v-if="notice" class="help-text" role="status">{{ notice }}</p>
            <form v-if="canChange && availablePlans.length" aria-label="Preventivo cambio piano" @submit.prevent="getQuote"><label class="field">Nuovo piano<select v-model="planId" class="form-select" aria-label="Nuovo piano" :disabled="busy"><option value="">Seleziona un piano</option><option v-for="plan in availablePlans" :key="plan.id" :value="String(plan.id)">{{ plan.name }} · {{ amount(plan.monthly_price_cents, plan.currency) }} / mese</option></select></label><button class="btn btn-outline-secondary" :disabled="busy || !planId">Calcola condizioni del cambio</button></form>
            <p v-else-if="!active" class="help-text">I cambi sono disponibili per un piano a pagamento attivo, con rinnovo ancora attivo e un altro piano compatibile.</p>
            <div v-if="quote" class="alert alert-info mt-3" aria-label="Condizioni cambio piano">
                <h3 class="fs-6">{{ quote.target_plan.name }} · {{ amount(quote.target_plan.monthly_price_cents, quote.currency) }} / mese</h3>
                <template v-if="!quote.replacement"><p>Prorata del periodo: {{ amount(quote.quoted_total_cents, quote.currency) }}. Importo da pagare adesso: <strong>{{ amount(quote.amount_due_cents, quote.currency) }}</strong>. Un importo negativo è un credito presso il provider, non un rimborso automatico.</p><p>Il piano cambia dopo la conferma del pagamento. Le eventuali coppie oltre il nuovo limite non riceveranno nuove aperture; le posizioni esistenti continuano a essere gestite.</p></template>
                <p v-else>Il vecchio rinnovo verrà disdetto. La copertura già pagata resta fino al {{ when(quote.effective_at) }}. Da quella data dovrai completare un nuovo checkout e autorizzare il nuovo abbonamento: il cambio non avvia addebiti automatici. Se non completi l’acquisto, valgono i limiti gratuiti alla scadenza.</p>
                <p class="small">Condizioni valide fino al {{ when(quote.expires_at) }}.</p>
                <label class="d-flex gap-2 align-items-start"><input v-model="consent" type="checkbox" class="form-check-input" :disabled="busy"><span>Ho letto le condizioni e confermo il cambio a {{ amount(quote.target_plan.monthly_price_cents, quote.currency) }} al mese{{ quote.replacement ? ' con nuovo acquisto alla scadenza' : ` e il pagamento attuale di ${amount(quote.amount_due_cents, quote.currency)}` }}.</span></label>
                <button class="btn btn-primary mt-3" :disabled="busy || !consent" @click="confirm">Conferma cambio piano</button>
            </div>
            <div v-for="item in changes" :key="item.id" class="border-top pt-3 mt-3"><h3 class="fs-6">{{ item.target_plan.name }} · {{ status(item.status) }}</h3><p v-if="['scheduled', 'awaiting_checkout'].includes(item.status)" class="help-text">Scadenza della copertura precedente: {{ when(item.effective_at) }}. Aggiorna lo stato alla scadenza e scegli questo piano in Piani disponibili per completare un nuovo checkout. Il rinnovo precedente rimane disdetto anche se annulli questa richiesta.</p><p v-if="['unknown', 'awaiting_payment', 'submitting'].includes(item.status)" class="help-text">Non avviare un secondo pagamento: verifica l’esito originale. I limiti confermati restano quelli del piano attuale.</p><div class="d-flex flex-wrap gap-2"><a v-if="paymentUrl(item)" class="btn btn-outline-primary btn-sm" :href="paymentUrl(item)" target="_blank" rel="noopener noreferrer">Completa pagamento Stripe</a><button v-if="!['applied', 'cancelled'].includes(item.status)" class="btn btn-outline-secondary btn-sm" :disabled="busy" @click="update(item)">Aggiorna stato cambio</button><button v-if="['scheduled', 'awaiting_checkout'].includes(item.status)" class="btn btn-outline-secondary btn-sm" :disabled="busy" @click="update(item, true)">Annulla richiesta di cambio</button></div></div>
        </div>
        <div class="section-heading border-top"><div><h2>Ricevute di pagamento</h2><p>Riepiloghi dei pagamenti verificati presso il provider. Le ricevute Duplikat non sono fatture fiscali.</p></div></div>
        <div class="px-4 pb-4"><p v-if="!receipts.length" class="help-text">Nessuna ricevuta disponibile.</p><ul v-else class="list-unstyled"><li v-for="item in receipts" :key="item.id" class="mb-3"><strong>{{ amount(item.amount_cents, item.currency) }}</strong> · {{ item.provider_reference }} <a :href="`/api/v1/billing/receipts/${item.id}`" target="_blank" rel="noopener noreferrer">Apri ricevuta #{{ item.id }}</a><small class="d-block text-secondary">{{ item.delivery_status === 'sent' ? 'Email inviata' : ['unknown', 'sending'].includes(item.delivery_status) ? 'Consegna email da verificare; ricevuta disponibile qui' : item.delivery_status === 'unavailable' ? 'Email non disponibile; ricevuta disponibile qui' : 'Email in preparazione' }}</small></li></ul></div>
    </section>
</template>
