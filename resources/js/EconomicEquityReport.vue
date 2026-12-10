<script setup>
import { computed, onUnmounted, ref, watch } from 'vue';
import { api } from './api';

const props = defineProps({ ownerId: { type: Number, required: true }, sessionVersion: { type: Number, required: true }, contextCurrent: { type: Function, required: true }, accounts: { type: Array, default: () => [] }, dateFrom: { type: String, required: true }, dateTo: { type: String, required: true } });
const emit = defineEmits(['session-expired']);
const accountId = ref(''), report = ref(null), loading = ref(false), error = ref('');
const owner = props.ownerId, session = props.sessionVersion;
let disposed = false, requestVersion = 0;
const currentOwner = () => !disposed && props.ownerId === owner && props.sessionVersion === session && props.contextCurrent({ ownerId: owner, sessionVersion: session });
const selectableAccounts = computed(() => props.accounts.filter(item => Number.isSafeInteger(item.id) && item.id > 0 && ['mt4', 'mt5', 'ctrader'].includes(item.platform)));
const selected = computed(() => selectableAccounts.value.find(item => item.id === Number(accountId.value)));
const reasons = {
    no_snapshots: 'Non sono disponibili osservazioni equity nel periodo.', insufficient_snapshots: 'Servono almeno due osservazioni in giorni diversi.',
    currency_mismatch: 'I dati comprendono valute diverse: non vengono convertiti o sommati.', source_mismatch: 'Le fonti del conto richiedono una verifica.',
    non_positive_equity: 'Una valutazione equity non è positiva.', invalid_snapshot: 'Una valutazione non è verificabile.',
    coverage_limit: 'La copertura contiene troppi intervalli: riduci il periodo.', coverage_incomplete: 'Lo storico economico non copre tutto il periodo osservato.',
    ledger_conflict: 'Il registro contiene movimenti in conflitto.', costs_incomplete: 'I costi di alcuni movimenti non sono verificati.',
    cashflow_boundary_unavailable: 'Sono presenti flussi di capitale senza valutazioni verificate immediatamente prima e dopo ciascun flusso.',
    unsupported_account: 'Questo conto non dispone di una fonte economica supportata.',
};
const amount = value => typeof value === 'string' && /^-?(?:0|[1-9][0-9]{0,31})\.[0-9]{8}$/.test(value);
const positive = value => amount(value) && !value.startsWith('-') && !/^0\.0+$/.test(value);
const stamp = value => typeof value === 'string' && /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?Z$/.test(value) && Number.isFinite(Date.parse(value));
const day = value => typeof value === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(value) && Number.isFinite(Date.parse(`${value}T00:00:00Z`)) && new Date(`${value}T00:00:00Z`).toISOString().slice(0, 10) === value;
const validRange = computed(() => day(props.dateFrom) && day(props.dateTo) && props.dateFrom >= '1970-01-01' && props.dateTo <= new Date().toISOString().slice(0, 10) && props.dateTo >= props.dateFrom && Date.parse(props.dateTo) - Date.parse(props.dateFrom) <= 365 * 86400000);
const money = value => {
    if (!amount(value)) return 'Non disponibile';
    const [whole, fraction] = value.split('.');
    return `${whole.replace(/\B(?=(\d{3})+(?!\d))/g, '.')},${fraction.replace(/0+$/, '').padEnd(2, '0')}`;
};
const utcTime = value => stamp(value) ? `${new Date(value).toLocaleString('it-IT', { timeZone: 'UTC' })} UTC` : 'Non disponibile';
const reset = () => { requestVersion++; report.value = null; loading.value = false; error.value = ''; };
watch([accountId, () => props.dateFrom, () => props.dateTo, () => props.ownerId, () => props.sessionVersion], reset);
watch(selected, value => { if (!value) reset(); });
onUnmounted(() => { disposed = true; requestVersion++; });

function validReport(value, expected) {
    if (!value || !stamp(value.generated_at) || !value.filters || value.filters.account_id !== expected.account_id || value.filters.date_from !== expected.date_from || value.filters.date_to !== expected.date_to
        || !value.account || value.account.id !== expected.account_id || typeof value.account.name !== 'string' || !/^[A-Z][A-Z0-9]{2,11}$/.test(value.account.currency) || !['mt4', 'mt5', 'ctrader'].includes(value.account.source)
        || !value.sampling || value.sampling.unit !== 'utc_day' || value.sampling.strategy !== 'last_observation' || value.sampling.interpolated !== false
        || !Array.isArray(value.series) || value.series.length > 366 || !value.coverage || typeof value.coverage.complete !== 'boolean' || typeof value.coverage.limited !== 'boolean'
        || !value.calculation_period || !value.cashflow_check_period || value.cashflow_check_period.guard_seconds !== 5 || !value.twr || !value.observed_drawdown || value.observed_drawdown.currency !== value.account.currency) return false;
    let previous = '';
    for (const point of value.series) {
        if (!point || !day(point.date) || point.date <= previous || point.date < expected.date_from || point.date > expected.date_to || !stamp(point.observed_at)
            || point.observed_at.slice(0, 10) !== point.date || !['balance', 'equity', 'unrealized_pnl'].every(key => amount(point[key]))) return false;
        previous = point.date;
    }
    if (value.calculation_period.from !== (value.series[0]?.observed_at ?? null) || value.calculation_period.to !== (value.series.at(-1)?.observed_at ?? null)) return false;
    if (value.series.length) {
        if (!stamp(value.cashflow_check_period.from) || !stamp(value.cashflow_check_period.to)
            || Date.parse(value.cashflow_check_period.from) !== Math.max(0, Date.parse(`${value.series[0].date}T00:00:00Z`) - 5000)
            || Date.parse(value.cashflow_check_period.to) !== Date.parse(`${value.series.at(-1).date}T00:00:00Z`) + 86400000 + 4999) return false;
    } else if (value.cashflow_check_period.from !== null || value.cashflow_check_period.to !== null) return false;
    if (value.twr.state === 'calculated') return value.twr.reason === null && amount(value.twr.percent) && value.coverage.complete && !value.coverage.limited && value.series.length >= 2 && value.series.every(point => positive(point.equity)) && amount(value.observed_drawdown.amount) && !value.observed_drawdown.amount.startsWith('-');
    return value.twr.state === 'unavailable' && Object.hasOwn(reasons, value.twr.reason) && value.twr.percent === null && value.observed_drawdown.amount === null;
}
async function load() {
    if (!currentOwner() || !selected.value || !validRange.value) return;
    const expected = { account_id: selected.value.id, date_from: props.dateFrom, date_to: props.dateTo }, version = ++requestVersion;
    const current = () => currentOwner() && version === requestVersion && Number(accountId.value) === expected.account_id && props.dateFrom === expected.date_from && props.dateTo === expected.date_to;
    loading.value = true; error.value = ''; report.value = null;
    try {
        const value = await api(`/economic-reports/equity?${new URLSearchParams(expected)}`, 'GET', undefined, current);
        if (!current()) return;
        if (!validReport(value, expected)) throw new Error('invalid_equity');
        report.value = value;
    } catch (failure) {
        if (!current()) return;
        if (failure.status === 401) emit('session-expired', { ownerId: owner, sessionVersion: session });
        else error.value = failure.status === 422 ? failure.message : 'Le osservazioni equity non sono disponibili o non sono verificabili. Riprova.';
    } finally { if (current()) loading.value = false; }
}
const chartPoints = computed(() => {
    if (!report.value?.series.length) return [];
    const rows = report.value.series;
    const exact = value => BigInt(value.replace('.', ''));
    const values = rows.map(point => exact(point.equity));
    const low = values.reduce((first, second) => first < second ? first : second), high = values.reduce((first, second) => first > second ? first : second);
    const first = BigInt(Date.parse(rows[0].observed_at)), last = BigInt(Date.parse(rows.at(-1).observed_at));
    return rows.map((point, index) => ({ ...point, x: first === last ? 500 : 40 + Number((BigInt(Date.parse(point.observed_at)) - first) * 920n / (last - first)), y: low === high ? 120 : 210 - Number((values[index] - low) * 180n / (high - low)) }));
});
</script>

<template>
    <section class="surface mb-4" aria-label="Equity osservata del conto">
        <div class="section-heading"><div><h2>Equity osservata</h2><p>Ultima osservazione disponibile di ogni giorno UTC, nella valuta del conto.</p></div></div>
        <div class="px-4 pb-4">
            <p class="help-text">Periodo dei filtri applicati: {{ dateFrom }} – {{ dateTo }}. Scegli un conto per leggere i campioni; i giorni mancanti restano vuoti.</p>
            <form class="d-flex flex-wrap gap-3 align-items-end mb-3" @submit.prevent="load">
                <label class="field mb-0">Conto per equity osservata<select v-model="accountId" class="form-select" aria-label="Conto per equity osservata"><option value="">Seleziona un conto</option><option v-for="account in selectableAccounts" :key="account.id" :value="String(account.id)">{{ account.name }}</option></select></label>
                <button class="btn btn-outline-primary" :disabled="!selected || !validRange || loading">{{ loading ? 'Caricamento equity…' : 'Carica equity osservata' }}</button>
            </form>
            <div v-if="error" class="alert alert-danger" role="alert" aria-label="Errore equity osservata">{{ error }}</div>
            <template v-if="report">
                <div class="border rounded p-3 mb-3" role="region" aria-label="Rendimento osservato">
                    <p class="mb-1"><strong>TWR nel periodo osservato: </strong>{{ report.twr.state === 'calculated' ? `${money(report.twr.percent)}%` : 'Non disponibile' }}</p>
                    <p v-if="report.twr.state === 'unavailable'" class="help-text mb-1">{{ reasons[report.twr.reason] }}</p>
                    <p v-if="report.calculation_period.from" class="help-text mb-1">Da {{ utcTime(report.calculation_period.from) }} a {{ utcTime(report.calculation_period.to) }}. Questo intervallo può essere più breve del filtro.</p>
                    <p v-if="report.cashflow_check_period.from" class="help-text mb-1">Verifica dei flussi da {{ utcTime(report.cashflow_check_period.from) }} a {{ utcTime(report.cashflow_check_period.to) }}, con cinque secondi di margine operativo. Le osservazioni non sono sincronizzate atomicamente con il broker: il rendimento sui campioni non è certificato.</p>
                    <p v-if="report.observed_drawdown.amount !== null" class="help-text mb-0">Drawdown tra i campioni: {{ money(report.observed_drawdown.amount) }} {{ report.account.currency }}. I movimenti intraday non sono misurati.</p>
                </div>
                <svg v-if="chartPoints.length" viewBox="0 0 1000 240" class="equity-observed-chart" role="img" :aria-label="`Campioni equity osservati in ${report.account.currency}`"><circle v-for="point in chartPoints" :key="point.date" :cx="point.x" :cy="point.y" r="5"><title>{{ utcTime(point.observed_at) }}: {{ money(point.equity) }} {{ report.account.currency }}</title></circle></svg>
                <p v-if="!report.series.length" class="help-text">Nessun campione equity disponibile per questo conto nel periodo.</p>
                <div v-else class="table-responsive"><table class="table align-middle" aria-label="Storico equity osservata"><thead><tr><th>Osservata in UTC</th><th>Saldo</th><th>Equity</th><th>Risultato flottante</th></tr></thead><tbody><tr v-for="point in report.series" :key="point.date"><td>{{ utcTime(point.observed_at) }}</td><td>{{ money(point.balance) }} {{ report.account.currency }}</td><td>{{ money(point.equity) }} {{ report.account.currency }}</td><td>{{ money(point.unrealized_pnl) }} {{ report.account.currency }}</td></tr></tbody></table></div>
                <p class="help-text mb-0">Rendimento disponibile solo con copertura verificata, costi completi e assenza di flussi di capitale nel periodo osservato. Nessuna conversione valutaria. Dati riletti il {{ utcTime(report.generated_at) }}.</p>
            </template>
        </div>
    </section>
</template>

<style scoped>
.equity-observed-chart { display: block; width: 100%; max-height: 260px; background: var(--bs-tertiary-bg, #f8f9fa); border-radius: .5rem; margin-bottom: 1rem; }
.equity-observed-chart circle { fill: var(--bs-primary, #0d6efd); }
td { overflow-wrap: anywhere; min-width: 9rem; }
</style>
