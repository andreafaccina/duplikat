<script setup>
import { computed, onUnmounted, ref, watch } from 'vue';
import { api } from './api';

const props = defineProps({ ownerId: { type: Number, required: true }, sessionVersion: { type: Number, required: true }, contextCurrent: { type: Function, required: true }, environment: { type: String, default: 'demo' }, connection: { type: Object, default: null }, accounts: { type: Array, default: () => [] }, actionsEnabled: { type: Boolean, default: true } });
const emit = defineEmits(['refresh', 'session-expired']);
const selected = ref(''), busy = ref(false), error = ref(''), notice = ref('');
let disposed = false, generation = 0;
const owner = props.ownerId, session = props.sessionVersion;
const key = () => `${props.environment}:${props.connection?.id || 0}`;
const current = (version, connection) => !disposed && generation === version && key() === connection && props.ownerId === owner && props.sessionVersion === session && props.contextCurrent({ ownerId: owner, sessionVersion: session });
const accounts = computed(() => props.accounts.filter(account => account.mode === `ctrader_${props.environment}` && account.ctrader_connection_id === props.connection?.id));
const connected = computed(() => Number.isSafeInteger(props.connection?.id) && props.connection.status !== 'revoked');
const maintenance = computed(() => ({ requested: 'Richiesta in attesa del rilascio del worker', running: 'Aggiornamento dei conti in corso', completed: 'Aggiornamento completato', failed: 'Aggiornamento non riuscito: verifica il collegamento' }[props.connection?.maintenance_state] || 'Nessuna manutenzione in corso'));
watch(key, () => { generation++; busy.value = false; error.value = ''; notice.value = ''; selected.value = ''; });
onUnmounted(() => { disposed = true; generation++; });

async function request(kind) {
    if (busy.value || !props.actionsEnabled || !connected.value || !['demo', 'live'].includes(props.environment)) return;
    const account = accounts.value.find(item => item.id === Number(selected.value));
    if (kind === 'financial' && !account) return;
    const version = ++generation, connection = key();
    const stillCurrent = () => current(version, connection);
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const result = await api(kind === 'maintenance' ? '/ctrader/maintenance' : '/ctrader/financial-sync', 'POST', kind === 'maintenance' ? { environment: props.environment } : { account_id: account.id }, stillCurrent);
        if (!stillCurrent()) return;
        if (!result || !['requested', 'running'].includes(result.state) || (kind === 'maintenance' ? result.connection_id !== props.connection.id : result.account_id !== account.id)) throw new Error('Risposta del server non verificabile.');
        notice.value = kind === 'maintenance' ? 'Manutenzione richiesta. La connessione riprenderà dopo il nuovo caricamento dei conti.' : 'Importazione delle ultime 24 ore richiesta. Consulta il report economico dopo il prossimo ciclo del worker.';
        emit('refresh');
    } catch (failure) {
        if (!stillCurrent()) return;
        if (failure.status === 401) emit('session-expired', { ownerId: owner, sessionVersion: session });
        else error.value = failure.message || 'Richiesta non riuscita.';
    } finally { if (stillCurrent()) busy.value = false; }
}
</script>

<template>
    <section v-if="connected" class="surface p-4 mt-4" aria-label="Operazioni cTrader">
        <h3>Manutenzione e storico</h3>
        <p class="text-secondary">Lo storico economico viene acquisito in background. La manutenzione sospende temporaneamente questa connessione e aggiorna conti e strumenti.</p>
        <p role="status">{{ maintenance }}</p>
        <div class="d-flex flex-wrap gap-2 mb-4">
            <button type="button" class="btn btn-outline-secondary" :disabled="busy || !actionsEnabled || ['requested', 'running'].includes(connection.maintenance_state)" @click="request('maintenance')">Aggiorna conti in manutenzione</button>
            <button type="button" class="btn btn-outline-secondary" :disabled="busy" @click="emit('refresh')">Verifica stato</button>
        </div>
        <form @submit.prevent="request('financial')">
            <label class="field">Conto per la rilettura dello storico<select v-model="selected" class="form-select" :disabled="busy || !actionsEnabled"><option value="">Seleziona un conto</option><option v-for="account in accounts" :key="account.id" :value="account.id">{{ account.name }} · {{ account.login }}</option></select></label>
            <button type="submit" class="btn btn-outline-secondary" :disabled="busy || !actionsEnabled || !accounts.some(account => account.id === Number(selected))">Rileggi le ultime 24 ore</button>
        </form>
        <p v-if="notice" class="alert alert-info mt-3 mb-0" role="status">{{ notice }}</p>
        <p v-if="error" class="alert alert-danger mt-3 mb-0" role="alert">{{ error }}</p>
    </section>
</template>
