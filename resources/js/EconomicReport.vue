<script setup>
import { computed, onMounted, onUnmounted, reactive, ref } from 'vue';
import { api, download } from './api';
import EconomicEquityReport from './EconomicEquityReport.vue';

const props = defineProps({ ownerId: { type: Number, required: true }, sessionVersion: { type: Number, required: true }, contextCurrent: { type: Function, required: true }, accounts: { type: Array, default: () => [] }, rules: { type: Array, default: () => [] } });
const emit = defineEmits(['session-expired']);
const today = () => new Date().toISOString().slice(0, 10);
const initialDate = today();
const filters = reactive({ date_from: `${initialDate.slice(0, 7)}-01`, date_to: initialDate, source: 'all', account_id: '', rule_id: '', symbol: '', currency: '', scope: 'all' });
const applied = ref(null), summary = ref(null), deals = ref([]), dealsGeneratedAt = ref(null), nextCursor = ref(null), currentCursor = ref(null), previousCursors = ref([]);
const loading = ref(false), paging = ref(false), exporting = ref(false), failed = ref(false), error = ref(''), exportError = ref(''), notice = ref(''), chartCurrency = ref('');
let disposed = false, requestVersion = 0, pageVersion = 0, exportVersion = 0;
const owner = props.ownerId, session = props.sessionVersion;
const ownerCurrent = () => !disposed && props.ownerId === owner && props.sessionVersion === session && props.contextCurrent({ ownerId: owner, sessionVersion: session });
onUnmounted(() => { disposed = true; requestVersion++; pageVersion++; exportVersion++; });

const sources = { all: 'Tutti i connettori', mt4: 'MetaTrader 4', mt5: 'MetaTrader 5', ctrader: 'cTrader' };
const moneyKeys = ['gross_profit', 'commission', 'swap', 'fee', 'cashflow', 'net_profit'];
const amount = value => typeof value === 'string' && /^-?(?:0|[1-9][0-9]{0,31})(?:\.[0-9]{1,8})?$/.test(value);
const optionalAmount = value => value === null || amount(value);
const priceAmount = value => typeof value === 'string' && /^(?:0|[1-9][0-9]{0,17})(?:\.[0-9]{1,10})?$/.test(value);
const optionalPrice = value => value === null || priceAmount(value);
const currencyCode = value => typeof value === 'string' && /^[A-Z][A-Z0-9]{2,11}$/.test(value);
const identifier = value => Number.isSafeInteger(value) && value > 0;
const count = value => Number.isSafeInteger(value) && value >= 0;
const day = value => typeof value === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(value) && Number.isFinite(Date.parse(`${value}T00:00:00Z`)) && new Date(`${value}T00:00:00Z`).toISOString().slice(0, 10) === value;
const timestamp = value => typeof value === 'string' && /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/.test(value) && Number.isFinite(Date.parse(value));
const formatDecimal = (value, valid) => {
    if (!valid(value)) return 'Non disponibile';
    const negative = value.startsWith('-'), [whole, fraction = ''] = (negative ? value.slice(1) : value).split('.');
    const decimals = fraction.replace(/0+$/, '').padEnd(2, '0');
    return `${negative ? '−' : ''}${whole.replace(/\B(?=(\d{3})+(?!\d))/g, '.')},${decimals}`;
};
const formatNumber = value => formatDecimal(value, amount);
const formatPrice = value => formatDecimal(value, priceAmount);
const money = (value, currency) => amount(value) ? `${formatNumber(value)} ${currency}` : 'Non disponibile';
const dealCost = (item, key) => item.costs_complete && !item.conflicted ? money(item[key], item.currency) : 'Non verificato';
const utcTime = value => timestamp(value) ? new Date(value).toLocaleString('it-IT', { timeZone: 'UTC' }) : 'Non disponibile';
const utcDay = value => day(value) ? value.split('-').reverse().join('/') : 'Non disponibile';
const accountName = id => props.accounts.find(item => item.id === id)?.name || `Conto #${id}`;
const accountMetadata = id => summary.value?.accounts.find(item => item.id === id);
const normalize = value => ({ date_from: value.date_from, date_to: value.date_to, source: value.source || 'all', account_id: value.account_id === '' || value.account_id == null ? null : Number(value.account_id), rule_id: value.rule_id === '' || value.rule_id == null ? null : Number(value.rule_id), symbol: String(value.symbol || '').trim() || null, currency: String(value.currency || '').trim().toUpperCase() || null, scope: value.scope || 'all' });
const filterKey = value => JSON.stringify(normalize(value));
const dirty = computed(() => !applied.value || filterKey(filters) !== filterKey(applied.value));
const filterError = computed(() => {
    if (!day(filters.date_from) || !day(filters.date_to)) return 'Scegli due date valide in UTC.';
    if (filters.date_from < '1970-01-01' || filters.date_to > today()) return 'Seleziona un periodo dal 1970 fino al giorno UTC corrente.';
    const days = (Date.parse(`${filters.date_to}T00:00:00Z`) - Date.parse(`${filters.date_from}T00:00:00Z`)) / 86400000 + 1;
    if (days < 1 || days > 366) return 'Il periodo deve comprendere da 1 a 366 giorni.';
    for (const key of ['account_id', 'rule_id']) if (filters[key] !== '' && !identifier(Number(filters[key]))) return 'Scegli un conto e una regola validi, oppure lascia il filtro vuoto.';
    if (filters.symbol.trim() && !/^[A-Za-z0-9_.#-]{1,40}$/.test(filters.symbol.trim())) return 'Usa il simbolo esatto del broker, fino a 40 caratteri senza spazi o wildcard.';
    if (filters.currency.trim() && !currencyCode(filters.currency.trim().toUpperCase())) return 'La valuta deve iniziare con una lettera e avere da 3 a 12 lettere maiuscole o cifre.';
    return '';
});
const totalDeals = computed(() => summary.value?.currencies.reduce((total, item) => total + item.deal_count, 0) || 0);
const canExport = computed(() => !!summary.value && !summary.value.limited && !dirty.value && !failed.value && !loading.value && !paging.value && !exporting.value && totalDeals.value <= summary.value.limits.csv_rows);
const selectedCurrency = computed(() => summary.value?.currencies.find(item => item.currency === chartCurrency.value) || null);
const chartAvailable = computed(() => !!selectedCurrency.value?.curve.length && selectedCurrency.value.curve.every(item => amount(item.cumulative_net_profit) && amount(item.drawdown)));
const hasPartialNet = item => !item.complete_costs || item.net_profit === null;
const coverageLabel = complete => complete ? 'Copertura confermata' : 'Storico incompleto';
const coverageReason = value => ({ unsupported_source: 'Connettore non supportato per questo storico', paper_unsupported: 'I conti paper non hanno un rendiconto economico del broker', history_incomplete: 'Lo storico importato non copre tutto il periodo', history_unavailable: 'Storico del broker non disponibile', dependency_unavailable: 'Dati aggiuntivi del broker non disponibili', dependency_incomplete: 'Dati aggiuntivi del broker incompleti' }[value] || 'La copertura dello storico richiede una verifica');
const kindLabel = value => ({ trade: 'Operazione', open: 'Ingresso', close: 'Uscita', adjustment: 'Rettifica / interessi', cashflow: 'Movimento di cassa', balance: 'Movimento di cassa', commission: 'Commissione', fee: 'Costo', swap: 'Swap', deposit: 'Versamento', withdrawal: 'Prelievo' }[value] || 'Movimento broker');

function validSummary(value, expected) {
    if (!value || !timestamp(value.generated_at) || !value.filters || filterKey(value.filters) !== filterKey(expected) || typeof value.coverage_complete !== 'boolean' || typeof value.limited !== 'boolean'
        || !Array.isArray(value.currencies) || !Array.isArray(value.accounts) || !Array.isArray(value.account_results) || !Array.isArray(value.notes) || value.notes.some(item => typeof item !== 'string')
        || !value.limits || !count(value.limits.max_days) || value.limits.max_days > 366 || !count(value.limits.max_rows) || !count(value.limits.csv_rows)) return false;
    const validTotals = item => item && currencyCode(item.currency) && count(item.deal_count) && optionalAmount(item.gross_profit) && optionalAmount(item.adjustments) && optionalAmount(item.cashflow) && amount(item.observed_net_profit)
        && ['commission', 'swap', 'fee', 'net_profit'].every(key => optionalAmount(item[key])) && typeof item.complete_costs === 'boolean' && typeof item.coverage_complete === 'boolean'
        && (item.complete_costs || item.net_profit === null);
    if (value.currencies.some(item => !validTotals(item) || !['closed_deals', 'winning_closed_deals', 'losing_closed_deals', 'flat_closed_deals', 'unverified_deals', 'conflict_deals'].every(key => count(item[key]))
        || !optionalAmount(item.win_rate) || !optionalAmount(item.profit_factor) || !optionalAmount(item.max_drawdown) || !Array.isArray(item.curve)
        || item.curve.some(point => !point || !day(point.date) || point.date < expected.date_from || point.date > expected.date_to || !optionalAmount(point.gross_profit) || !optionalAmount(point.adjustments) || !amount(point.observed_net_profit) || !['net_profit', 'cumulative_net_profit', 'drawdown'].every(key => optionalAmount(point[key])))
        || new Set(item.curve.map(point => point.date)).size !== item.curve.length)) return false;
    if (new Set(value.currencies.map(item => item.currency)).size !== value.currencies.length) return false;
    if (value.account_results.some(item => !validTotals(item) || !identifier(item.account_id))) return false;
    return !value.accounts.some(item => !item || !identifier(item.id) || typeof item.name !== 'string' || !Array.isArray(item.coverage)
        || item.coverage.some(period => !period || typeof period.complete !== 'boolean')
        || (item.snapshot !== null && (!item.snapshot || !currencyCode(item.snapshot.currency) || !timestamp(item.snapshot.observed_at) || typeof item.snapshot.stale !== 'boolean'
            || !['balance', 'equity', 'unrealized_pnl'].every(key => optionalAmount(item.snapshot[key])))));
}
function validDeals(value, expected) {
    return !!value && timestamp(value.generated_at) && !!value.filters && filterKey(value.filters) === filterKey(expected) && Array.isArray(value.data) && value.data.length <= 50
        && (value.next_cursor === null || typeof value.next_cursor === 'string') && !value.data.some(item => !item || !identifier(item.id) || !identifier(item.account_id)
            || !['mt4', 'mt5', 'ctrader'].includes(item.source) || typeof item.external_id !== 'string' || !timestamp(item.occurred_at) || typeof item.account_name !== 'string'
            || (item.rule_id !== null && !identifier(item.rule_id)) || !['copied', 'unattributed'].includes(item.attribution) || !['deal_cashflow', 'closed_trade'].includes(item.basis)
            || !currencyCode(item.currency) || !moneyKeys.every(key => optionalAmount(item[key])) || !optionalAmount(item.volume) || !optionalPrice(item.price)
            || !['lots', 'broker_units', null].includes(item.volume_unit) || typeof item.costs_complete !== 'boolean' || typeof item.conflicted !== 'boolean'
            || ((!item.costs_complete || item.conflicted) && item.net_profit !== null));
}
function query(value, cursor) {
    const normalized = normalize(value), params = new URLSearchParams({ date_from: normalized.date_from, date_to: normalized.date_to, source: normalized.source, scope: normalized.scope });
    for (const key of ['account_id', 'rule_id', 'symbol', 'currency']) if (normalized[key] !== null) params.set(key, normalized[key]);
    if (cursor) params.set('cursor', cursor);
    return params.toString();
}
function expire(failure, current) {
    if (failure.status === 401 && current()) { emit('session-expired', { ownerId: owner, sessionVersion: session }); return true; }
    return false;
}
async function applyFilters() {
    if (!ownerCurrent() || filterError.value || exporting.value) return;
    const expected = normalize(filters), version = ++requestVersion;
    pageVersion++; exportVersion++; loading.value = true; paging.value = false; error.value = ''; exportError.value = ''; notice.value = '';
    const current = () => ownerCurrent() && version === requestVersion;
    try {
        const [totals, page] = await Promise.all([api(`/economic-reports/summary?${query(expected)}`, 'GET', undefined, current), api(`/economic-reports/deals?${query(expected)}`, 'GET', undefined, current)]);
        if (!current()) return;
        if (!validSummary(totals, expected) || !validDeals(page, expected)) throw new Error('invalid_report');
        summary.value = totals; deals.value = page.data; dealsGeneratedAt.value = page.generated_at; nextCursor.value = page.next_cursor; currentCursor.value = null; previousCursors.value = []; applied.value = expected; failed.value = false;
        if (!totals.currencies.some(item => item.currency === chartCurrency.value)) chartCurrency.value = totals.currencies[0]?.currency || '';
    } catch (failure) {
        if (expire(failure, current) || !current()) return;
        failed.value = true;
        error.value = failure.status === 422 ? failure.message : summary.value ? 'Aggiornamento non riuscito. Restano visibili i dati dei filtri applicati in precedenza; il CSV è sospeso fino a un aggiornamento riuscito.' : 'Il report economico non è disponibile. Verifica i filtri e riprova.';
    } finally { if (current()) loading.value = false; }
}
async function changePage(direction) {
    if (!ownerCurrent() || !applied.value || dirty.value || loading.value || paging.value || failed.value || exporting.value) return;
    const cursor = direction === 'next' ? nextCursor.value : previousCursors.value.at(-1);
    if (direction === 'next' && !cursor || direction === 'previous' && !previousCursors.value.length) return;
    const version = ++pageVersion, reportVersion = requestVersion, expected = { ...applied.value };
    const current = () => ownerCurrent() && version === pageVersion && reportVersion === requestVersion;
    paging.value = true; error.value = ''; exportError.value = '';
    try {
        const result = await api(`/economic-reports/deals?${query(expected, cursor)}`, 'GET', undefined, current);
        if (!current()) return;
        if (!validDeals(result, expected)) throw new Error('invalid_report');
        if (direction === 'next') previousCursors.value.push(currentCursor.value); else previousCursors.value.pop();
        currentCursor.value = cursor; deals.value = result.data; dealsGeneratedAt.value = result.generated_at; nextCursor.value = result.next_cursor;
    } catch (failure) {
        if (expire(failure, current) || !current()) return;
        error.value = 'Impossibile cambiare pagina. I dati correnti sono conservati; puoi riprovare.';
    } finally { if (current()) paging.value = false; }
}
async function exportCsv() {
    if (!canExport.value || !ownerCurrent()) return;
    const version = ++exportVersion, reportVersion = requestVersion, expected = { ...applied.value };
    const current = () => ownerCurrent() && version === exportVersion && reportVersion === requestVersion;
    exporting.value = true; exportError.value = ''; notice.value = '';
    try {
        const result = await download(`/economic-reports/export?${query(expected)}`, `duplikat-economic-report-${today()}.csv`, current);
        if (!current() || dirty.value) return;
        const url = URL.createObjectURL(result.blob), anchor = document.createElement('a');
        try { anchor.href = url; anchor.download = result.filename; document.body.appendChild(anchor); anchor.click(); }
        finally { anchor.remove(); URL.revokeObjectURL(url); }
        notice.value = 'CSV scaricato con tutti i deal dei filtri applicati.';
    } catch (failure) {
        if (expire(failure, current) || !current()) return;
        exportError.value = failure.status === 422 ? failure.message : 'Impossibile scaricare il CSV. I dati del report sono conservati.';
    } finally { if (current()) exporting.value = false; }
}

function scaled(value) {
    const negative = value.startsWith('-'), [whole, fraction = ''] = (negative ? value.slice(1) : value).split('.');
    return (BigInt(whole) * 100000000n + BigInt(fraction.padEnd(8, '0'))) * (negative ? -1n : 1n);
}
function chart(key) {
    if (!chartAvailable.value) return { points: '', zero: 190, singleY: 95, entries: [] };
    const entries = selectedCurrency.value.curve.map(item => ({ date: item.date, value: item[key], scaled: scaled(item[key]) }));
    const minimum = entries.reduce((result, item) => item.scaled < result ? item.scaled : result, 0n), maximum = entries.reduce((result, item) => item.scaled > result ? item.scaled : result, 0n), range = maximum - minimum || 1n;
    const firstDate = Date.parse(`${entries[0].date}T00:00:00Z`), lastDate = Date.parse(`${entries.at(-1).date}T00:00:00Z`);
    const y = value => String(16n + (maximum - value) * 158n / range);
    return { points: entries.map(item => `${entries.length === 1 ? 300 : 16 + Math.floor((Date.parse(`${item.date}T00:00:00Z`) - firstDate) * 568 / (lastDate - firstDate))},${y(item.scaled)}`).join(' '), zero: y(0n), singleY: y(entries[0].scaled), entries };
}
const realizedChart = computed(() => chart('cumulative_net_profit')), drawdownChart = computed(() => chart('drawdown'));
onMounted(() => { void applyFilters(); });
</script>

<template>
    <div class="economic-report">
        <section class="surface mb-4" aria-label="Filtri report economico">
            <div class="section-heading"><div><h2>Risultati economici importati</h2><p>Importi del broker, separati per valuta. Nessuna conversione valutaria automatica.</p></div><button class="btn btn-outline-secondary btn-sm" :disabled="!canExport" @click="exportCsv">{{ exporting ? 'Preparazione CSV…' : 'Scarica CSV economico' }}</button></div>
            <form class="p-4 pt-0" @submit.prevent="applyFilters">
                <div class="row g-3">
                    <label class="field col-6 col-lg-3 mb-0">Dal giorno (UTC)<input v-model="filters.date_from" class="form-control" type="date" aria-label="Dal giorno economico (UTC)" required></label>
                    <label class="field col-6 col-lg-3 mb-0">Al giorno (UTC)<input v-model="filters.date_to" class="form-control" type="date" aria-label="Al giorno economico (UTC)" required></label>
                    <label class="field col-6 col-lg-3 mb-0">Connettore<select v-model="filters.source" class="form-select" aria-label="Connettore economico"><option v-for="(label, value) in sources" :key="value" :value="value">{{ label }}</option></select></label>
                    <label class="field col-6 col-lg-3 mb-0">Ambito<select v-model="filters.scope" class="form-select" aria-label="Ambito economico"><option value="all">Tutti i deal importati</option><option value="copied">Solo copie attribuite</option></select></label>
                    <label class="field col-12 col-md-6 mb-0">Conto<select v-model="filters.account_id" class="form-select" aria-label="Conto economico"><option value="">Tutti i miei conti</option><option v-for="item in accounts" :key="item.id" :value="item.id">{{ item.name }} (#{{ item.id }}){{ item.mode === 'paper' ? ' · paper' : '' }}</option></select></label>
                    <label class="field col-12 col-md-6 mb-0">Regola<select v-model="filters.rule_id" class="form-select" aria-label="Regola economica"><option value="">Tutte le regole</option><option v-for="item in rules" :key="item.id" :value="item.id">#{{ item.id }} · {{ accountName(item.master_account_id) }} → {{ accountName(item.follower_account_id) }}</option></select></label>
                    <label class="field col-12 col-md-6 mb-0">Simbolo esatto del broker<input v-model="filters.symbol" class="form-control" maxlength="40" autocomplete="off" spellcheck="false" placeholder="Es. EURUSD.m"></label>
                    <label class="field col-12 col-md-6 mb-0">Valuta<input v-model="filters.currency" class="form-control text-uppercase" maxlength="12" autocomplete="off" spellcheck="false" placeholder="Tutte le valute"></label>
                </div>
                <p class="help-text mt-3 mb-2">Periodo massimo 366 giorni. Il filtro regola e l’ambito copie includono soltanto attribuzioni dimostrate dallo storico.</p>
                <p v-if="filterError" class="text-warning small" role="status">{{ filterError }}</p>
                <div class="d-flex flex-wrap gap-2"><button class="btn btn-primary" type="submit" :disabled="!!filterError || loading || exporting">{{ loading ? 'Caricamento…' : 'Applica filtri economici' }}</button><button class="btn btn-outline-secondary" type="button" :disabled="!!filterError || loading || exporting" @click="applyFilters">Aggiorna report economico</button></div>
            </form>
        </section>
        <div v-if="error" class="alert alert-warning" role="alert" aria-label="Errore report economico">{{ error }}</div>
        <div v-if="exportError" class="alert alert-warning" role="alert" aria-label="Errore CSV economico">{{ exportError }}</div>
        <p v-if="notice" class="text-secondary" role="status">{{ notice }}</p>
        <p v-if="summary && dirty" class="text-secondary" role="status">I filtri sono stati modificati. I risultati restano quelli applicati in precedenza; applica i nuovi filtri per aggiornare il report e il CSV.</p>
        <template v-if="summary">
            <div class="economic-context mb-4"><strong>Periodo applicato: {{ utcDay(applied.date_from) }} – {{ utcDay(applied.date_to) }} · UTC</strong><small>Riepilogo del {{ utcTime(summary.generated_at) }} · Elenco del {{ utcTime(dealsGeneratedAt) }}. Le due estrazioni sono indipendenti.</small></div>
            <div v-if="!summary.coverage_complete || summary.limited" class="alert alert-warning" role="status"><strong>{{ summary.limited ? 'Raccolta limitata.' : 'Storico incompleto.' }}</strong> I valori riguardano soltanto i deal importati. Dati mancanti non equivalgono a risultato zero e il periodo potrebbe non essere coperto interamente.</div>
            <p v-if="!summary.currencies.length" class="surface p-4" role="status">Nessun risultato economico importato per questi filtri. I conti paper non producono un rendiconto economico del broker.</p>
            <section v-for="item in summary.currencies" :key="item.currency" class="surface mb-4" :aria-label="`Risultati in ${item.currency}`">
                <div class="section-heading"><div><h2>{{ item.currency }} · Risultato del periodo</h2><p>{{ item.deal_count }} deal importati · {{ coverageLabel(item.coverage_complete) }}</p></div><span :class="['status-tag', hasPartialNet(item) ? 'disabled' : 'enabled']">{{ hasPartialNet(item) ? 'Netto da verificare' : 'Costi verificati' }}</span></div>
                <dl class="economic-kpis px-4"><div><dt>Risultato lordo delle operazioni</dt><dd>{{ money(item.gross_profit, item.currency) }}</dd></div><div><dt>Rettifiche / interessi</dt><dd>{{ money(item.adjustments, item.currency) }}</dd></div><div><dt>Risultato netto verificato</dt><dd>{{ money(item.net_profit, item.currency) }}</dd></div><div><dt>Commissioni</dt><dd>{{ money(item.commission, item.currency) }}</dd></div><div><dt>Swap</dt><dd>{{ money(item.swap, item.currency) }}</dd></div><div><dt>Altri costi</dt><dd>{{ money(item.fee, item.currency) }}</dd></div><div><dt>Movimenti di cassa</dt><dd>{{ money(item.cashflow, item.currency) }}</dd></div></dl>
                <p v-if="hasPartialNet(item)" class="px-4 help-text" role="status">Netto osservato, parziale: <strong>{{ money(item.observed_net_profit, item.currency) }}</strong>. Costi mancanti o dati in conflitto impediscono di confermare il netto e il drawdown.</p>
                <div class="px-4 pb-4"><p class="help-text">Il netto include lordo, rettifiche e costi con il segno del broker: addebiti negativi, rimborsi positivi. Le rettifiche comprendono interessi, imposte e dividendi quando disponibili; i movimenti di cassa restano separati. Il risultato realizzato può includere costi di ingresso prima della chiusura.</p><dl class="economic-ratios"><div><dt>Chiusure lorde (singoli deal)</dt><dd>{{ item.closed_deals }}</dd></div><div><dt>Chiusure positive / negative / pari</dt><dd>{{ item.winning_closed_deals }} / {{ item.losing_closed_deals }} / {{ item.flat_closed_deals }}</dd></div><div><dt>Percentuale positiva sulle chiusure lorde</dt><dd>{{ item.win_rate === null ? 'Non disponibile' : formatNumber(item.win_rate) + '%' }}</dd></div><div><dt>Profit factor sulle chiusure lorde</dt><dd>{{ item.profit_factor === null ? 'Non disponibile' : formatNumber(item.profit_factor) }}</dd></div><div><dt>Massimo drawdown realizzato a fine giornata</dt><dd>{{ money(item.max_drawdown, item.currency) }}</dd></div></dl><p v-if="item.unverified_deals || item.conflict_deals" class="help-text">Deal con costi non verificati: {{ item.unverified_deals }} · Deal in conflitto: {{ item.conflict_deals }}.</p></div>
            </section>
            <section v-if="summary.currencies.length" class="surface mb-4" aria-label="Andamento economico">
                <div class="section-heading"><div><h2>Risultato realizzato e drawdown</h2><p>Cumulato dall’inizio del periodo, con origine zero. Non è una curva dell’equity del conto.</p></div></div>
                <div class="px-4 pb-4"><label class="field">Valuta del grafico<select v-model="chartCurrency" class="form-select" aria-label="Valuta del grafico economico"><option v-for="item in summary.currencies" :key="item.currency" :value="item.currency">{{ item.currency }}</option></select></label>
                    <p class="help-text">Sono esclusi il capitale iniziale, i movimenti di cassa e il risultato delle posizioni aperte. Le commissioni dei deal d’ingresso possono precedere le chiusure. Il drawdown riguarda questo cumulato a fine giornata nel solo periodo selezionato; non misura minimi intragiornalieri o percentuali di perdita sul capitale.</p>
                    <div v-if="chartAvailable" class="row g-4"><figure class="col-12 col-xl-6 mb-0"><figcaption>Risultato realizzato cumulato · {{ chartCurrency }}</figcaption><svg viewBox="0 0 600 190" role="img" :aria-label="`Risultato realizzato cumulato in ${chartCurrency}`"><line x1="16" :y1="realizedChart.zero" x2="584" :y2="realizedChart.zero" stroke="#c5d5d1" stroke-dasharray="4 4"/><polyline :points="realizedChart.points" fill="none" stroke="#10785f" stroke-width="3"/><circle v-if="selectedCurrency.curve.length === 1" cx="300" :cy="realizedChart.singleY" r="4" fill="#10785f"/><title>{{ realizedChart.entries.map(item => `${item.date}: ${item.value} ${chartCurrency}`).join('; ') }}</title></svg></figure><figure class="col-12 col-xl-6 mb-0"><figcaption>Drawdown del risultato realizzato · {{ chartCurrency }}</figcaption><svg viewBox="0 0 600 190" role="img" :aria-label="`Drawdown realizzato in ${chartCurrency}`"><line x1="16" :y1="drawdownChart.zero" x2="584" :y2="drawdownChart.zero" stroke="#c5d5d1" stroke-dasharray="4 4"/><polyline :points="drawdownChart.points" fill="none" stroke="#9b5b28" stroke-width="3"/><circle v-if="selectedCurrency.curve.length === 1" cx="300" :cy="drawdownChart.singleY" r="4" fill="#9b5b28"/><title>{{ drawdownChart.entries.map(item => `${item.date}: ${item.value} ${chartCurrency}`).join('; ') }}</title></svg></figure></div>
                    <p v-else class="help-text" role="status">Grafico netto non disponibile: mancano dati giornalieri verificati oppure i costi o i deal richiedono una verifica.</p>
                </div>
                <div v-if="selectedCurrency?.curve.length" class="table-responsive"><table class="table" aria-label="Risultati economici giornalieri"><thead><tr><th>Giorno UTC</th><th>Lordo</th><th>Rettifiche / interessi</th><th>Netto verificato</th><th>Netto osservato, parziale</th><th>Netto cumulato</th><th>Drawdown</th></tr></thead><tbody><tr v-for="point in selectedCurrency.curve" :key="point.date"><td>{{ utcDay(point.date) }}</td><td>{{ money(point.gross_profit, chartCurrency) }}</td><td>{{ money(point.adjustments, chartCurrency) }}</td><td>{{ money(point.net_profit, chartCurrency) }}</td><td>{{ money(point.observed_net_profit, chartCurrency) }}</td><td>{{ money(point.cumulative_net_profit, chartCurrency) }}</td><td>{{ money(point.drawdown, chartCurrency) }}</td></tr></tbody></table></div>
            </section>
            <section class="surface mb-4" aria-label="Risultati economici per conto"><div class="section-heading"><div><h2>Risultati del periodo per conto</h2><p>Ogni conto e valuta rimangono separati.</p></div></div><div v-if="!summary.account_results.length" class="compact-empty">Nessun risultato del periodo disponibile per conto.</div><div v-else class="table-responsive"><table class="table" aria-label="Riepilogo economico per conto"><thead><tr><th>Conto / valuta</th><th>Deal</th><th>Lordo</th><th>Rettifiche / interessi</th><th>Commissioni</th><th>Swap</th><th>Altri costi</th><th>Netto verificato</th><th>Netto osservato, parziale</th><th>Movimenti di cassa</th><th>Copertura</th></tr></thead><tbody><tr v-for="item in summary.account_results" :key="`${item.account_id}:${item.currency}`"><td><strong>{{ accountMetadata(item.account_id)?.name || accountName(item.account_id) }}</strong><small class="d-block text-secondary">{{ item.currency }}</small></td><td>{{ item.deal_count }}</td><td>{{ money(item.gross_profit, item.currency) }}</td><td>{{ money(item.adjustments, item.currency) }}</td><td>{{ money(item.commission, item.currency) }}</td><td>{{ money(item.swap, item.currency) }}</td><td>{{ money(item.fee, item.currency) }}</td><td>{{ money(item.net_profit, item.currency) }}</td><td>{{ money(item.observed_net_profit, item.currency) }}</td><td>{{ money(item.cashflow, item.currency) }}</td><td>{{ coverageLabel(item.coverage_complete) }}<small v-if="!item.complete_costs" class="d-block text-secondary">Costi da verificare</small></td></tr></tbody></table></div></section>
            <section class="surface mb-4" aria-label="Copertura e snapshot economici"><div class="section-heading"><div><h2>Copertura dello storico e dati attuali</h2><p>Gli snapshot correnti del conto sono distinti dai risultati del periodo e dalla curva.</p></div></div><div v-if="!summary.accounts.length" class="compact-empty">Nessun conto disponibile per questi filtri.</div><div v-for="item in summary.accounts" :key="item.id" class="economic-account px-4 pb-4"><h3 class="fs-6 text-break">{{ item.name }} <small class="text-secondary">#{{ item.id }}</small></h3><p v-if="item.mode === 'paper'" class="help-text">Conto paper: nessun rendiconto economico del broker.</p><ul v-if="item.coverage.length" class="small ps-3"><li v-for="(period, index) in item.coverage" :key="index">{{ utcTime(period.from) }} – {{ utcTime(period.to) }} UTC · {{ coverageLabel(period.complete) }}<span v-if="!period.complete"> · {{ coverageReason(period.reason) }}</span></li></ul><p v-else class="help-text">Copertura dello storico non disponibile.</p><dl v-if="item.snapshot" class="economic-ratios"><div><dt>Saldo attuale</dt><dd>{{ money(item.snapshot.balance, item.snapshot.currency) }}</dd></div><div><dt>Equity attuale</dt><dd>{{ money(item.snapshot.equity, item.snapshot.currency) }}</dd></div><div><dt>Risultato flottante attuale</dt><dd>{{ money(item.snapshot.unrealized_pnl, item.snapshot.currency) }}</dd></div></dl><p class="help-text">{{ item.snapshot ? `Snapshot del ${utcTime(item.snapshot.observed_at)} UTC · ${item.snapshot.stale ? 'Dati non aggiornati' : 'Dati recenti'}.` : 'Snapshot economico attuale non disponibile.' }}</p></div></section>
            <section class="surface" aria-label="Deal economici importati"><div class="section-heading"><div><h2>Deal e operazioni importati</h2><p>Fino a 50 righe per pagina. Un deal può essere un’esecuzione parziale; non equivale necessariamente a una posizione completa.</p></div></div><div v-if="!deals.length" class="compact-empty">Nessun deal economico importato per questi filtri.</div><div v-else class="table-responsive"><table class="table" aria-label="Registro economico dei deal"><thead><tr><th>Data UTC / riferimento</th><th>Conto / attribuzione</th><th>Movimento / simbolo</th><th>Volume / prezzo</th><th>Lordo / rettifica</th><th>Commissioni / swap / altri costi</th><th>Netto verificato</th><th>Cassa</th></tr></thead><tbody><tr v-for="item in deals" :key="item.id"><td><time :datetime="item.occurred_at">{{ utcTime(item.occurred_at) }}</time><small class="d-block text-secondary text-break">{{ item.external_id }} · {{ sources[item.source] }}</small></td><td><strong class="text-break">{{ item.account_name }}</strong><small class="d-block text-secondary">{{ item.attribution === 'copied' ? 'Copia attribuita' : 'Senza attribuzione alla copia' }}{{ item.rule_id ? ` · Regola #${item.rule_id}` : '' }}</small></td><td>{{ kindLabel(item.kind) }}<small class="d-block text-secondary">{{ item.symbol || '—' }} · {{ item.side === 'buy' ? 'BUY' : item.side === 'sell' ? 'SELL' : '—' }}</small><small class="d-block text-secondary">{{ item.basis === 'closed_trade' ? 'Operazione chiusa MT4' : 'Movimento economico del deal' }}</small></td><td>{{ item.volume === null ? '—' : formatNumber(item.volume) + (item.volume_unit === 'lots' ? ' lotti' : item.volume_unit === 'broker_units' ? ' unità broker' : '') }}<small class="d-block text-secondary">Prezzo: {{ item.price === null ? 'Non disponibile' : formatPrice(item.price) }}</small></td><td>{{ money(item.gross_profit, item.currency) }}<small v-if="item.kind === 'adjustment'" class="d-block text-secondary">Rettifica / interessi</small></td><td>{{ dealCost(item, 'commission') }}<small class="d-block text-secondary">Swap: {{ dealCost(item, 'swap') }}</small><small class="d-block text-secondary">Altri: {{ dealCost(item, 'fee') }}</small></td><td>{{ money(item.net_profit, item.currency) }}<small v-if="item.conflicted || !item.costs_complete" class="d-block text-warning">{{ item.conflicted ? 'Dati in conflitto' : 'Costi da verificare' }}</small></td><td>{{ money(item.cashflow, item.currency) }}</td></tr></tbody></table></div><div class="p-3 d-flex flex-wrap justify-content-between gap-2"><button class="btn btn-outline-secondary btn-sm" :disabled="!previousCursors.length || dirty || loading || paging || failed || exporting" @click="changePage('previous')">Deal precedenti nella navigazione</button><span class="text-secondary small align-self-center">Pagina {{ previousCursors.length + 1 }}{{ paging ? ' · Caricamento…' : '' }}</span><button class="btn btn-outline-secondary btn-sm" :disabled="!nextCursor || dirty || loading || paging || failed || exporting" @click="changePage('next')">Deal meno recenti</button></div></section>
            <p v-if="totalDeals > summary.limits.csv_rows" class="help-text mt-3" role="status">Il CSV comprende al massimo {{ summary.limits.csv_rows }} deal. Restringi i filtri; il server non produce file parziali.</p>
            <ul v-if="summary.notes.length" class="help-text mt-3 ps-3" aria-label="Note del report economico"><li v-for="(item, index) in summary.notes" :key="index">{{ item }}</li></ul>
        </template>
        <EconomicEquityReport :owner-id="ownerId" :session-version="sessionVersion" :context-current="contextCurrent" :accounts="accounts" :date-from="applied?.date_from || filters.date_from" :date-to="applied?.date_to || filters.date_to" @session-expired="emit('session-expired', $event)" />
    </div>
</template>

<style scoped>
.economic-report{min-width:0}.economic-report .surface{overflow:hidden}.economic-report .field{min-width:0}.economic-report .table th,.economic-report .table td{vertical-align:top}.economic-report .table td{font-variant-numeric:tabular-nums}.economic-context{display:flex;flex-direction:column;gap:.4rem;color:var(--muted)}.economic-context strong{color:var(--ink)}.economic-kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,180px),1fr));gap:1.2rem}.economic-kpis dt,.economic-ratios dt{font-size:.8rem;color:var(--muted);font-weight:500}.economic-kpis dd{font-weight:650;font-size:1.2rem;line-height:1.5;overflow-wrap:anywhere;font-variant-numeric:tabular-nums}.economic-ratios{display:flex;flex-wrap:wrap;gap:1rem 2rem}.economic-ratios dd{margin-bottom:0;font-variant-numeric:tabular-nums;overflow-wrap:anywhere}.economic-account+.economic-account{border-top:1px solid var(--line);padding-top:1.5rem}.economic-report svg{display:block;width:100%;height:auto;min-width:0}.economic-report figcaption{font-size:.85rem;color:var(--muted);margin-bottom:.5rem}.economic-report .help-text{overflow-wrap:anywhere}
</style>
