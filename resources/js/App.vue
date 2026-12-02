<script setup>
import { computed, nextTick, onMounted, onUnmounted, reactive, ref, watch } from 'vue';
import { api } from './api';
const user = ref(null), loading = ref(true), busy = ref(false), error = ref(''), success = ref('');
const page = ref('cockpit'), register = ref(false), panel = ref(null), editId = ref(null);
const data = ref({ accounts: [], rules: [], positions: [], stats: {} });
const ctrader = ref({ configured: false, connection: null, accounts: [], commands: [], copies: [] });
const ctraderLoaded = ref(false);
const terminals = ref({ configured: true, links: [], copies: [], commands: [] });
const terminalsLoaded = ref(false), terminalToken = ref('');
const terminal = reactive({ name: '', platform: 'mt5', login: '', server: '', maxOrder: 1, maxExposure: 5 });
const terminalServerUrl = window.location.origin;
const executions = ref([]), nextExecutions = ref(null), audits = ref([]), nextAudit = ref(null);
const auth = reactive({ name: '', email: '', password: '', password_confirmation: '' });
const account = reactive({ name: '', platform: 'mt5', broker: '', login: '', mode: 'paper', maxOrder: 1, maxExposure: 5 });
const rule = reactive({ master_account_id: '', follower_account_id: '', multiplier: 1, symbols: ['EURUSD', 'GBPUSD'] });
const event = reactive({ master_account_id: '', position_ref: '', symbol: 'EURUSD', side: 'buy', lots: 0.1 });
const symbols = ['EURUSD', 'GBPUSD'];
const nav = [{ key: 'cockpit', label: 'Cockpit', icon: 'grid-1x2' }, { key: 'accounts', label: 'Conti di trading', icon: 'wallet2' }, { key: 'ctrader', label: 'cTrader demo', icon: 'plug' }, { key: 'terminals', label: 'MT4 / MT5 demo', icon: 'pc-display' }, { key: 'rules', label: 'Impostazioni copia', icon: 'sliders' }, { key: 'activity', label: 'Registro operazioni', icon: 'activity' }, { key: 'audit', label: 'Audit configurazione', icon: 'shield-check' }];
const title = computed(() => nav.find(n => n.key === page.value)?.label);
const accountName = id => data.value.accounts.find(a => a.id === id)?.name || `Conto #${id}`;
const lots = micros => (Number(micros || 0) / 1000000).toLocaleString('it-IT', { maximumFractionDigits: 4 });
const time = value => new Date(value).toLocaleString('it-IT');
const brokerUnits = volume => (Number(volume || 0) / 100).toLocaleString('it-IT', { maximumFractionDigits: 2 });
const masters = computed(() => data.value.accounts.filter(a => ['paper', 'ctrader_demo', 'terminal_demo'].includes(a.mode) && !data.value.rules.some(r => r.follower_account_id === a.id)));
const paperMasters = computed(() => masters.value.filter(a => a.mode === 'paper'));
const demoAccounts = computed(() => data.value.accounts.filter(a => a.mode === 'ctrader_demo'));
const terminalAccounts = computed(() => data.value.accounts.filter(a => a.mode === 'terminal_demo'));
const hasDemoAccounts = computed(() => demoAccounts.value.length > 0 || terminalAccounts.value.length > 0);
const ruleMaster = computed(() => data.value.accounts.find(a => a.id === Number(rule.master_account_id)));
const demoRule = computed(() => ruleMaster.value?.mode === 'ctrader_demo');
const terminalRule = computed(() => ruleMaster.value?.mode === 'terminal_demo');
const followers = computed(() => data.value.accounts.filter(a => {
    if (!ruleMaster.value || a.id === Number(rule.master_account_id) || data.value.rules.some(r => r.follower_account_id === a.id || r.master_account_id === a.id)) return false;
    return a.mode === ruleMaster.value.mode && (a.mode !== 'ctrader_demo' || a.ctrader_connection_id === ruleMaster.value.ctrader_connection_id);
}));
const heartbeatFresh = computed(() => {
    const heartbeat = ctrader.value.connection?.last_heartbeat_at;
    return heartbeat && Date.now() - new Date(heartbeat).getTime() < 30000;
});
const unresolvedCommands = computed(() => (ctrader.value.commands || []).filter(command => ['unknown', 'submitting'].includes(command.status)));
const modeLabel = mode => ({ ctrader_demo: 'CTRADER DEMO', terminal_demo: 'TERMINALE DEMO', terminal_pending: 'IN ATTESA DEL TERMINALE', paper: 'PAPER' }[mode] || 'DA VERIFICARE');
const ruleAccountLabel = a => a.name + (a.mode === 'ctrader_demo' ? ' · cTrader demo' : a.mode === 'terminal_demo' ? ` · ${a.platform.toUpperCase()} demo` : '');
const commandStatus = { queued: 'In coda', prepared: 'Preparato', submitting: 'Invio in corso', dispatched: 'Consegnato al terminale', submitted: 'Inviato', accepted: 'Accettato', partially_filled: 'Eseguito in parte', filled: 'Eseguito', unknown: 'Esito da verificare', rejected: 'Rifiutato', cancelled: 'Annullato', superseded: 'Sostituito', retry_requested: 'Rivalutazione richiesta' };
const copyStatus = { observing: 'In osservazione', open: 'Aperta', closed: 'Chiusa', externally_closed: 'Chiusa sul broker', ignored: 'Esclusa', rejected: 'Rifiutata', blocked: 'Bloccata', unknown: 'Da verificare', needs_review: 'Verifica richiesta', source_increased: 'Incremento master non copiato' };
const commandKind = { open: 'Apertura', close: 'Chiusura', amend: 'Modifica SL/TP' };
const connectionStatus = { connected: 'Autorizzazione attiva', disconnected: 'Disconnesso', error: 'Intervento richiesto', revoked: 'Autorizzazione rimossa' };
const terminalStatus = link => {
    if (link.status === 'revoked') return 'Revocato';
    if (link.continuity_ok === false) return 'Continuità da verificare';
    if (link.trade_allowed === false) return 'Trading disabilitato';
    if (link.account?.mode === 'terminal_pending') return 'In attesa del terminale';
    const age = link.last_seen_at ? Date.now() - new Date(link.last_seen_at).getTime() : Infinity;
    return link.status === 'online' && age >= -5000 && age < 15000 ? 'Snapshot recente' : 'Terminale da verificare';
};
const terminalUncertainCommands = computed(() => terminals.value.commands.filter(command => ['unknown', 'dispatched'].includes(command.status)));
const reason = { global_pause: 'Copia sospesa', rule_disabled: 'Regola disattivata', account_paused: 'Conto sospeso', symbol_filtered: 'Simbolo escluso', below_minimum_volume: 'Volume inferiore al minimo', max_order_exceeded: 'Limite per ordine superato', max_exposure_exceeded: 'Esposizione massima superata', no_open_position: 'Nessuna posizione copiata' };
let timer, pendingEvent, lastFocus;
const drawer = ref(null);
watch(panel, async (value, previous) => {
    if (previous === 'terminal-token' && value !== 'terminal-token') terminalToken.value = '';
    document.body.style.overflow = value ? 'hidden' : '';
    if (value) {
        lastFocus = document.activeElement;
        await nextTick();
        (drawer.value?.querySelector('input, select, button') || drawer.value)?.focus();
    } else { await nextTick(); lastFocus?.focus(); }
});
watch(page, () => { terminalToken.value = ''; if (panel.value === 'terminal-token') panel.value = null; });
watch(user, value => { if (!value) { terminalToken.value = ''; panel.value = null; } });
async function refresh() { data.value = await api('/overview'); user.value = data.value.user; }
async function loadCtrader() { ctrader.value = await api('/ctrader/status'); ctraderLoaded.value = true; }
async function loadTerminals() { terminals.value = await api('/terminals'); terminalsLoaded.value = true; }
async function saveTerminal() {
    await run(async () => {
        const result = await api('/terminals', 'POST', { name: terminal.name, platform: terminal.platform, login: terminal.login, server: terminal.server, max_order_micros: Math.round(terminal.maxOrder * 1000000), max_exposure_micros: Math.round(terminal.maxExposure * 1000000) });
        terminalToken.value = result.agent_token; panel.value = 'terminal-token';
        await refresh(); await loadTerminals();
    }, 'Collegamento creato. Salva il token e configura l’Expert Advisor nel terminale demo.');
}
async function rotateTerminal(link) {
    if (!window.confirm('Rigenerare il token del terminale? Il token attuale smetterà di funzionare. Le posizioni già aperte non verranno chiuse; la loro gestione riprenderà solo dopo aver configurato il nuovo token nell’Expert Advisor.')) return;
    await run(async () => {
        const result = await api(`/terminals/${link.id}/rotate`, 'POST');
        terminalToken.value = result.agent_token; panel.value = 'terminal-token';
        await refresh(); await loadTerminals();
    }, 'Nuovo token generato. Aggiorna l’Expert Advisor prima di riprendere la copia.');
}
async function revokeTerminal(link) {
    if (!window.confirm('Revocare questo collegamento? Le posizioni già aperte non verranno chiuse e il terminale non riceverà nuovi comandi di Duplikat.')) return;
    await run(async () => { await api(`/terminals/${link.id}`, 'DELETE'); await refresh(); await loadTerminals(); }, 'Collegamento revocato. Le posizioni sul broker non sono state chiuse.');
}
async function retryTerminalCommand(command) {
    await run(async () => { await api(`/terminal-commands/${command.id}/retry`, 'POST'); await loadTerminals(); }, 'Rivalutazione richiesta sullo stato corrente al prossimo scambio con il terminale.');
}
async function copyTerminalToken() {
    try { await navigator.clipboard.writeText(terminalToken.value); success.value = 'Token copiato negli appunti.'; }
    catch { error.value = 'Copia automatica non disponibile. Seleziona e copia il token dal campo.'; }
}
function connectCtrader() { if (ctrader.value.configured && !busy.value) window.location.assign('/api/v1/ctrader/connect'); }
async function syncCtrader() {
    await run(async () => { await api('/ctrader/sync', 'POST'); await refresh(); await loadCtrader(); }, 'Conti demo e specifiche sincronizzati. Configura una regola per avviare la copia.');
}
async function disconnectCtrader() {
    if (!window.confirm('Disconnettere cTrader demo? Le posizioni già aperte non verranno chiuse e non potranno più essere gestite da Duplikat fino a una nuova autorizzazione.')) return;
    await run(async () => { await api('/ctrader/connection', 'DELETE'); await refresh(); await loadCtrader(); }, 'Collegamento cTrader rimosso. Le posizioni presenti sul broker non sono state chiuse.');
}
async function retryCtraderCommand(command) {
    await run(async () => { await api(`/ctrader/commands/${command.id}/retry`, 'POST'); await loadCtrader(); }, 'Rivalutazione abilitata. Il prossimo ciclo userà lo stato corrente della posizione, senza reinviare il vecchio comando.');
}
async function loadActivity(append = false) {
    const result = await api(`/executions${append && nextExecutions.value ? `?cursor=${encodeURIComponent(nextExecutions.value)}` : ''}`);
    executions.value = append ? [...executions.value, ...result.data] : result.data; nextExecutions.value = result.next_cursor;
}
async function loadAudit(append = false) {
    const result = await api(`/audit${append && nextAudit.value ? `?cursor=${encodeURIComponent(nextAudit.value)}` : ''}`);
    audits.value = append ? [...audits.value, ...result.data] : result.data; nextAudit.value = result.next_cursor;
}
async function run(fn, message = '') {
    if (busy.value) return;
    busy.value = true; error.value = ''; success.value = '';
    try { await fn(); success.value = message; }
    catch (e) { error.value = e.message; if (e.status === 401) user.value = null; }
    finally { busy.value = false; }
}
async function navigate(key) { page.value = key; await run(async () => { if (key === 'activity') await loadActivity(); if (key === 'audit') await loadAudit(); if (key === 'ctrader') await loadCtrader(); if (key === 'terminals') await loadTerminals(); }); }
async function signIn() {
    await run(async () => { await api(register.value ? '/register' : '/login', 'POST', auth); auth.password = ''; auth.password_confirmation = ''; await refresh(); await loadActivity(); });
}
async function logout() { await run(async () => { await api('/logout', 'POST'); window.location.reload(); }); }
function showPanel(type, item = null) {
    panel.value = type; editId.value = item?.id || null; error.value = ''; success.value = '';
    if (type === 'account') Object.assign(account, { name: item?.name || '', platform: item?.platform || 'mt5', broker: item?.broker || '', login: item?.login || '', mode: item?.mode || 'paper', maxOrder: (item?.max_order_micros ?? 1000000) / 1000000, maxExposure: (item?.max_exposure_micros ?? 5000000) / 1000000 });
    if (type === 'rule') Object.assign(rule, { master_account_id: item?.master_account_id || '', follower_account_id: item?.follower_account_id || '', multiplier: (item?.multiplier_bps ?? 10000) / 10000, symbols: [...(item?.symbols || symbols)] });
    if (type === 'event') Object.assign(event, { master_account_id: paperMasters.value[0]?.id || '', position_ref: `paper-${Date.now()}`, symbol: 'EURUSD', side: 'buy', lots: 0.1 });
    if (type === 'terminal') Object.assign(terminal, { name: '', platform: 'mt5', login: '', server: '', maxOrder: 1, maxExposure: 5 });
}
async function saveAccount() {
    await run(async () => {
        const limits = { max_order_micros: Math.round(account.maxOrder * 1000000), max_exposure_micros: Math.round(account.maxExposure * 1000000) };
        await api(editId.value ? `/accounts/${editId.value}` : '/accounts', editId.value ? 'PATCH' : 'POST', editId.value ? limits : { name: account.name, platform: account.platform, broker: account.broker, login: account.login, ...limits });
        panel.value = null; await refresh();
    }, editId.value ? 'Limiti del conto salvati.' : 'Conto paper salvato.');
}
async function saveRule() {
    await run(async () => {
        const config = { multiplier_bps: Math.round(rule.multiplier * 10000), symbols: rule.symbols };
        await api(editId.value ? `/rules/${editId.value}` : '/rules', editId.value ? 'PATCH' : 'POST', editId.value ? config : { ...config, master_account_id: Number(rule.master_account_id), follower_account_id: Number(rule.follower_account_id) });
        panel.value = null; await refresh();
    }, 'Impostazioni salvate.');
}
async function toggleRule(r) { await run(async () => { await api(`/rules/${r.id}`, 'PATCH', { enabled: !r.enabled }); await refresh(); }); }
async function toggleAccount(a) { await run(async () => { await api(`/accounts/${a.id}`, 'PATCH', { status: a.status === 'active' ? 'paused' : 'active' }); await refresh(); }); }
async function togglePause() { await run(async () => { await api('/copy-pause', 'PUT', { paused: !user.value.copy_paused }); await refresh(); }); }
async function sendEvent() { await submitEvent({ master_account_id: Number(event.master_account_id), position_ref: event.position_ref, kind: 'open', symbol: event.symbol, side: event.side, volume_micros: Math.round(event.lots * 1000000) }); }
async function submitEvent(payload) {
    await run(async () => {
        const signature = JSON.stringify(payload);
        if (!pendingEvent || pendingEvent.signature !== signature) pendingEvent = { signature, payload: { ...payload, event_id: crypto.randomUUID() } };
        await api('/paper-events', 'POST', pendingEvent.payload); pendingEvent = null; panel.value = null;
        await refresh(); await loadActivity();
    }, 'Evento accodato. Il worker elaborerà la simulazione.');
}
async function closePosition(p) { await submitEvent({ master_account_id: p.master_account_id, position_ref: p.position_ref, kind: 'close', symbol: p.symbol, side: p.side, volume_micros: p.master_volume_micros }); }
function onKey(e) {
    if (!panel.value) return;
    if (e.key === 'Escape' && !busy.value) panel.value = null;
    if (e.key === 'Tab') {
        const items = [...drawer.value.querySelectorAll('button:not(:disabled), input:not(:disabled), select:not(:disabled)')].filter(el => el.getClientRects().length);
        const first = items[0], last = items[items.length - 1];
        if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last?.focus(); }
        else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first?.focus(); }
    }
}
onMounted(async () => {
    try { await refresh(); await loadActivity(); } catch (e) { if (e.status !== 401) error.value = e.message; } finally { loading.value = false; }
    const callbackResult = new URLSearchParams(window.location.search).get('ctrader');
    if (callbackResult && user.value) {
        page.value = 'ctrader';
        await run(() => loadCtrader());
        if (['authorized', 'connected'].includes(callbackResult)) success.value = 'Autorizzazione cTrader salvata. Sincronizza i conti demo e verifica lo stato del connettore.';
        else error.value = 'Autorizzazione cTrader non completata. Riprova il collegamento.';
        window.history.replaceState({}, '', window.location.pathname);
    }
    window.addEventListener('keydown', onKey);
    timer = setInterval(async () => { if (!user.value || busy.value || document.hidden || panel.value) return; try { await refresh(); if (page.value === 'ctrader') await loadCtrader(); if (page.value === 'terminals') await loadTerminals(); } catch (e) { if (e.status === 401) user.value = null; } }, 7000);
});
onUnmounted(() => { clearInterval(timer); window.removeEventListener('keydown', onKey); });
</script>

<template>
    <div v-if="loading" class="loading-screen"><span class="brand-mark">d</span><p>Caricamento di Duplikat…</p></div>
    <div v-else-if="!user" class="auth-layout">
        <aside class="auth-story">
            <a class="brand text-white" href="/"><span class="brand-mark">d</span>duplikat<span class="brand-dot">.</span></a>
            <div class="auth-message"><span class="eyebrow text-mint">IL TUO TRADING. IN SINTONIA.</span><h1>Un cockpit.<br>Tutti i tuoi conti.</h1><p>Configura le tue regole di copia, controlla il rischio e segui ogni operazione da un unico spazio.</p>
                <div class="flow-preview"><div><i aria-hidden="true" class="bi bi-broadcast"></i><span>Master account</span><b>MT5</b></div><div class="flow-line"></div><div><i aria-hidden="true" class="bi bi-diagram-3"></i><span>Le tue regole</span><b>× 1.00</b></div><div class="flow-line"></div><div><i aria-hidden="true" class="bi bi-wallet2"></i><span>Follower accounts</span><b>MT4 · cTrader</b></div></div>
            </div><small>Duplikat Trade Copier · Ambiente di simulazione</small>
        </aside>
        <main class="auth-main"><div class="auth-form"><span class="eyebrow">BENVENUTO IN DUPLIKAT</span><h2>{{ register ? 'Crea il tuo spazio.' : 'Il tuo cockpit ti aspetta.' }}</h2><p class="text-secondary mb-4">{{ register ? 'Configura la tua prima copia in modalità paper.' : 'Accedi per gestire conti e impostazioni di copia.' }}</p>
            <div v-if="error" class="alert alert-danger" role="alert">{{ error }}</div>
            <form @submit.prevent="signIn"><label v-if="register" class="field">Nome<input v-model="auth.name" class="form-control" required maxlength="80" autocomplete="name"></label><label class="field">Email<input v-model="auth.email" type="email" class="form-control" required autocomplete="username" placeholder="nome@azienda.it"></label><label class="field">Password<input v-model="auth.password" type="password" class="form-control" required :minlength="register ? 12 : 1" :autocomplete="register ? 'new-password' : 'current-password'"></label><template v-if="register"><small class="text-secondary d-block mb-3">Almeno 12 caratteri, con lettere e numeri.</small><label class="field">Conferma password<input v-model="auth.password_confirmation" type="password" class="form-control" required autocomplete="new-password"></label></template><button class="btn btn-primary w-100 py-3" :disabled="busy">{{ busy ? 'Attendi…' : register ? 'Crea account' : 'Accedi al cockpit' }}</button></form>
            <p class="mt-4 text-secondary">{{ register ? 'Hai già un account?' : 'Prima volta qui?' }} <button class="btn-link-inline" @click="register = !register; error = ''">{{ register ? 'Accedi' : 'Crea un account' }}</button></p><div class="auth-note"><i aria-hidden="true" class="bi bi-shield-check"></i><span>Ambiente paper: nessun ordine viene inviato ai broker.</span></div>
        </div></main>
    </div>
    <div v-else class="app-layout">
        <aside class="sidebar" :inert="panel ? true : undefined"><a class="brand" href="/"><span class="brand-mark">d</span>duplikat<span class="brand-dot">.</span></a><div class="workspace-label">IL TUO WORKSPACE</div><nav aria-label="Navigazione principale"><button v-for="n in nav" :key="n.key" :class="['nav-item', { active: page === n.key }]" @click="navigate(n.key)"><i aria-hidden="true" :class="`bi bi-${n.icon}`"></i>{{ n.label }}</button></nav><div class="sidebar-note"><i aria-hidden="true" class="bi bi-bezier2"></i><strong>Prova la tua configurazione</strong><p>Apri una posizione paper e verifica la copia sui follower.</p><button class="btn btn-outline-light btn-sm" @click="showPanel('event')">Simula un trade</button></div><div class="sidebar-bottom"><span class="avatar">{{ user.name.slice(0, 1).toUpperCase() }}</span><div><strong>{{ user.name }}</strong><small>Workspace personale</small></div><button class="icon-btn" aria-label="Esci" :disabled="busy" @click="logout"><i aria-hidden="true" class="bi bi-box-arrow-right"></i></button></div></aside>
        <div class="main-shell" :inert="panel ? true : undefined"><header class="topbar"><div class="breadcrumb-custom">Workspace <span>/</span> <strong>{{ title }}</strong></div><div class="d-flex align-items-center gap-3"><span class="paper-badge"><i aria-hidden="true" class="bi bi-circle-fill"></i> {{ hasDemoAccounts ? 'PAPER + DEMO' : 'PAPER MODE' }}</span><span class="topbar-email">{{ user.email }}</span></div></header>
            <main class="workspace"><div class="page-heading"><div><span class="eyebrow">TRADE COPIER</span><h1>{{ title }}</h1><p>{{ page === 'cockpit' ? 'Una visione chiara della tua rete di copia.' : page === 'accounts' ? 'Gestisci i conti e i limiti di esposizione.' : page === 'rules' ? 'Definisci cosa copiare, dove e con quale dimensione.' : page === 'ctrader' ? 'Autorizzazione, conti demo e stato delle esecuzioni.' : page === 'terminals' ? 'Collega gli Expert Advisor ai tuoi conti MetaTrader demo.' : 'Ogni evento, con una traccia verificabile.' }}</p></div><button v-if="!['ctrader', 'terminals'].includes(page)" class="btn btn-primary" @click="showPanel(page === 'rules' ? 'rule' : 'account')"><i aria-hidden="true" class="bi bi-plus-lg me-2"></i>{{ page === 'rules' ? 'Nuova regola' : 'Aggiungi conto' }}</button></div>
                <div v-if="error" class="alert alert-danger" role="alert">{{ error }}</div><div v-if="success" class="alert alert-success" role="status">{{ success }}</div><div class="simulation-banner"><i aria-hidden="true" class="bi bi-info-circle"></i><span v-if="hasDemoAccounts || ['ctrader', 'terminals'].includes(page)"><strong>Paper e conti demo.</strong> Solo i conti autorizzati tramite i connettori possono inviare ordini demo al broker. Il trading live è escluso.</span><span v-else><strong>Ambiente di simulazione.</strong> I conti paper non sono collegati ai broker. Per autorizzare conti demo usa la sezione del connettore.</span></div>
                <template v-if="page === 'cockpit'">
                    <div class="stats-grid"><div class="stat-card"><span>Conti configurati<i aria-hidden="true" class="bi bi-wallet2"></i></span><strong>{{ data.stats.accounts }}</strong><small>MT4, MT5, cTrader e paper</small></div><div class="stat-card"><span>Regole attive<i aria-hidden="true" class="bi bi-diagram-3"></i></span><strong>{{ data.stats.active_rules }}</strong><small>Collegamenti master / follower</small></div><div class="stat-card"><span>Posizioni aperte<i aria-hidden="true" class="bi bi-bar-chart-line"></i></span><strong>{{ data.stats.open_positions }}</strong><small>Posizioni simulate sui follower</small></div><div class="stat-card"><span>In elaborazione<i aria-hidden="true" class="bi bi-hourglass-split"></i></span><strong>{{ data.stats.pending }}</strong><small>{{ data.stats.simulated }} simulate · {{ data.stats.rejected }} rifiutate</small></div></div>
                    <div class="control-strip"><div class="control-icon" :class="{ paused: user.copy_paused }"><i aria-hidden="true" :class="`bi bi-${user.copy_paused ? 'pause' : 'play'}-fill`"></i></div><div><strong>{{ user.copy_paused ? 'Nuove aperture sospese' : hasDemoAccounts ? 'Copia paper e demo abilitata' : 'Copia paper abilitata' }}</strong><p>Le chiusure restano consentite anche durante la sospensione.</p></div><button class="btn btn-outline-secondary ms-auto" :disabled="busy" @click="togglePause">{{ user.copy_paused ? 'Riprendi copia' : 'Sospendi aperture' }}</button></div>
                    <section class="surface"><div class="section-heading"><div><h2>La tua rete di copia</h2><p>Dal conto master ai tuoi follower.</p></div><button class="btn btn-outline-secondary btn-sm" @click="showPanel('rule')">Aggiungi regola</button></div><div v-if="!data.rules.length" class="empty-state"><i aria-hidden="true" class="bi bi-diagram-3"></i><h3>La tua prima connessione parte da qui.</h3><p>Aggiungi almeno due conti paper e collega un master a un follower.</p><button class="btn btn-primary" @click="showPanel(data.accounts.length < 2 ? 'account' : 'rule')">{{ data.accounts.length < 2 ? 'Aggiungi un conto' : 'Configura la copia' }}</button></div><div v-for="r in data.rules" :key="r.id" class="network-row"><div class="account-node"><span class="platform-icon">M</span><div><small>MASTER</small><strong>{{ accountName(r.master_account_id) }}</strong></div></div><div class="network-link"><span :class="['status-tag', r.enabled ? 'enabled' : 'disabled']">{{ r.enabled ? 'Abilitata' : 'Sospesa' }} · ×{{ (r.multiplier_bps / 10000).toFixed(2) }}</span><div class="connection-line"></div></div><div class="account-node"><span class="platform-icon follower-icon">F</span><div><small>FOLLOWER</small><strong>{{ accountName(r.follower_account_id) }}</strong></div></div><button class="icon-btn" aria-label="Modifica regola" @click="showPanel('rule', r)"><i aria-hidden="true" class="bi bi-sliders"></i></button></div></section>
                    <section class="surface"><div class="section-heading"><div><h2>Posizioni paper aperte</h2><p>La chiusura master si propaga a tutti i follower coinvolti.</p></div><button class="btn btn-primary btn-sm" @click="showPanel('event')">Simula apertura</button></div><div v-if="!data.positions.length" class="compact-empty">Nessuna posizione aperta. Simula un trade dopo aver configurato una regola.</div><div v-else class="table-responsive"><table class="table"><thead><tr><th>Riferimento</th><th>Follower</th><th>Simbolo</th><th>Lato</th><th>Lotti</th><th></th></tr></thead><tbody><tr v-for="p in data.positions" :key="p.id"><td>{{ p.position_ref }}</td><td>{{ accountName(p.follower_account_id) }}</td><td class="fw-semibold">{{ p.symbol }}</td><td>{{ p.side.toUpperCase() }}</td><td>{{ lots(p.volume_micros) }}</td><td><button class="btn btn-sm btn-outline-secondary" :disabled="busy" @click="closePosition(p)">Chiudi master</button></td></tr></tbody></table></div></section>
                </template>
                
                <template v-if="page === 'ctrader'">
                    <section class="surface ctrader-overview">
                        <div class="section-heading"><div><h2>Collegamento cTrader demo</h2><p>Autorizza il tuo cTrader ID e importa soltanto conti demo. Le password dei conti non vengono richieste.</p></div><span class="status-tag demo-tag">SOLO DEMO</span></div>
                        <div v-if="!ctraderLoaded" class="compact-empty">Caricamento dello stato cTrader…</div>
                        <div v-else-if="!ctrader.configured" class="ctrader-setup">
                            <span class="ctrader-setup-icon"><i aria-hidden="true" class="bi bi-plug"></i></span>
                            <div><h3>Configura l’app cTrader sul server</h3><p>Per attivare il collegamento servono un’app Open API cTrader e il relativo URL di callback. Le credenziali dell’app vengono configurate sul server e non devono essere inserite nel browser.</p><span class="status-tag disabled">Configurazione richiesta</span></div>
                        </div>
                        <div v-else class="ctrader-connection-body">
                            <div class="ctrader-connection-status">
                                <div><span class="eyebrow">AUTORIZZAZIONE</span><strong>{{ ctrader.connection ? connectionStatus[ctrader.connection.status] || ctrader.connection.status : 'Nessun cTrader ID collegato' }}</strong><p v-if="ctrader.connection?.expires_at">Scadenza token: {{ time(ctrader.connection.expires_at) }}</p><p v-else>Autorizza l’accesso ai conti demo da utilizzare come master e follower.</p></div>
                                <div class="ctrader-actions"><button class="btn btn-primary" :disabled="busy" @click="connectCtrader">{{ ctrader.connection && ctrader.connection.status !== 'revoked' ? 'Riautorizza cTrader' : 'Collega cTrader demo' }}</button><button v-if="ctrader.connection && ctrader.connection.status !== 'revoked'" class="btn btn-outline-secondary" :disabled="busy" @click="syncCtrader">Sincronizza conti demo</button></div>
                            </div>
                            <div v-if="ctrader.connection" class="ctrader-health">
                                <div><i aria-hidden="true" class="bi bi-heart-pulse"></i><span><strong>{{ heartbeatFresh ? 'Connettore aggiornato di recente' : 'Connettore da verificare' }}</strong><small>{{ ctrader.connection.last_heartbeat_at ? 'Ultimo aggiornamento: ' + time(ctrader.connection.last_heartbeat_at) : 'Nessun heartbeat ricevuto dal worker.' }}</small></span></div>
                                <button v-if="ctrader.connection.status !== 'revoked'" class="btn btn-sm btn-outline-secondary" :disabled="busy" @click="disconnectCtrader">Disconnetti</button>
                            </div>
                            <div v-if="ctrader.connection?.last_error" class="alert alert-warning mt-3 mb-0" role="status">Il collegamento richiede attenzione: {{ ctrader.connection.last_error }}</div>
                            <p class="help-text mb-0 mt-3">L’autorizzazione permette l’accesso ai conti; il worker mantiene la connessione e applica le regole di copia. Un’autorizzazione attiva non conferma che il worker sia in esecuzione.</p>
                        </div>
                    </section>
                    <div v-if="unresolvedCommands.length" class="alert alert-warning" role="alert"><strong>{{ unresolvedCommands.length }} comandi con esito da verificare.</strong> Controlla ordini e posizioni in cTrader. Un comando incerto non viene reinviato automaticamente.</div>
                    <section class="surface">
                        <div class="section-heading"><div><h2>Conti demo importati</h2><p>Collega un master a un follower dalle impostazioni di copia. I conti paper restano separati.</p></div><button class="btn btn-outline-secondary btn-sm" @click="showPanel('rule')" :disabled="demoAccounts.length < 2">Configura copia demo</button></div>
                        <div v-if="!demoAccounts.length" class="compact-empty">Nessun conto demo importato. Completa l’autorizzazione e sincronizza i conti.</div>
                        <div v-else class="table-responsive"><table class="table"><thead><tr><th>Conto</th><th>ID broker</th><th>Valuta / tipo</th><th>Stato copia</th><th></th></tr></thead><tbody><tr v-for="a in demoAccounts" :key="a.id"><td><strong>{{ a.name }}</strong><small class="d-block text-secondary">{{ a.broker }}</small></td><td>{{ a.broker_account_id || a.login }}</td><td>{{ a.currency }}<small class="d-block text-secondary">{{ a.account_type || 'Demo' }}</small></td><td><small class="account-mode-label">{{ modeLabel(a.mode) }}</small><span :class="['status-tag', a.status === 'active' ? 'enabled' : 'disabled']">{{ a.status === 'active' ? 'Abilitato' : 'Sospeso' }}</span></td><td><button class="btn btn-sm btn-outline-secondary" @click="showPanel('account', a)">Limiti</button></td></tr></tbody></table></div>
                    </section>

                    <section class="surface">
                        <div class="section-heading"><div><h2>Posizioni copiate su cTrader</h2><p>Quantità in unità broker, diverse dai lotti: il volume del protocollo cTrader è espresso in centesimi di unità.</p></div></div>
                        <div v-if="!(ctrader.copies || []).length" class="compact-empty">Nessuna posizione demo osservata o copiata.</div>
                        <div v-else class="table-responsive"><table class="table"><thead><tr><th>Posizione master</th><th>Follower</th><th>Posizione follower</th><th>Simbolo</th><th>Unità broker</th><th>Stato</th></tr></thead><tbody><tr v-for="copy in ctrader.copies" :key="copy.id"><td>{{ copy.master_position_id }}</td><td>{{ copy.rule ? accountName(copy.rule.follower_account_id) : 'Regola #' + copy.copy_rule_id }}</td><td>{{ copy.follower_position_id || '—' }}</td><td>{{ copy.symbol }}</td><td>{{ brokerUnits(copy.follower_volume) }}</td><td><span :class="['status-tag', copy.status === 'open' ? 'enabled' : copy.status === 'rejected' ? 'rejected' : 'disabled']">{{ copyStatus[copy.status] || copy.status }}</span></td></tr></tbody></table></div>
                    </section>
                    <section class="surface">
                        <div class="section-heading"><div><h2>Comandi inviati a cTrader</h2><p>Accettazione ed esecuzione sono stati distinti. Gli esiti incerti richiedono riconciliazione.</p><p class="mt-1">Rivaluta abilita una nuova valutazione dello stato corrente al prossimo ciclo; non reinvia il vecchio comando.</p></div><button class="btn btn-outline-secondary btn-sm" :disabled="busy" @click="run(() => loadCtrader())">Aggiorna stato</button></div>
                        <div v-if="!(ctrader.commands || []).length" class="compact-empty">Nessun comando demo registrato. Dopo aver creato una regola, le nuove operazioni sul master saranno elaborate dal connettore.</div>
                        <div v-else class="table-responsive"><table class="table"><thead><tr><th>Data</th><th>Comando</th><th>ID</th><th>Stato</th><th>Azioni</th></tr></thead><tbody><tr v-for="command in ctrader.commands" :key="command.id"><td class="text-nowrap">{{ time(command.created_at) }}</td><td>{{ commandKind[command.kind] || command.kind }}</td><td><code>{{ command.command_id }}</code></td><td><span :class="['status-tag', command.status === 'filled' ? 'enabled' : command.status === 'rejected' ? 'rejected' : 'disabled']">{{ commandStatus[command.status] || command.status }}</span><small v-if="command.error_code" class="d-block text-secondary mt-1">{{ command.error_code }}</small></td><td><button v-if="command.status === 'rejected' && ['close', 'amend'].includes(command.kind)" class="btn btn-sm btn-outline-secondary" :disabled="busy" @click="retryCtraderCommand(command)">Rivaluta</button></td></tr></tbody></table></div>
                    </section>
                </template>

                <template v-if="page === 'terminals'">
                    <section class="surface terminal-overview">
                        <div class="section-heading"><div><h2>Collegamenti MetaTrader demo</h2><p>Un Expert Advisor per terminale. Le password del broker restano in MetaTrader.</p></div><button class="btn btn-primary" @click="showPanel('terminal')"><i aria-hidden="true" class="bi bi-plus-lg me-2"></i>Aggiungi terminale demo</button></div>
                        <div class="terminal-install">
                            <div><span class="eyebrow">INSTALLAZIONE DELL’AGENTE</span><h3>Collega MT4 e MT5 al tuo cockpit.</h3><ol><li>Crea il collegamento indicando login e server esatti del conto demo.</li><li>Salva il token mostrato una sola volta e scarica il sorgente per la piattaforma.</li><li>In MetaEditor copia l’include comune in MQL4/Include o MQL5/Include, il sorgente EA in Experts e compila.</li><li>Avvia l’EA su un grafico demo. Configura URL HTTPS di Duplikat e token, abilita WebRequest per quel dominio e il trading degli Expert Advisor.</li></ol><p>Il terminale deve restare aperto e connesso, sul PC o su un VPS Windows. MT5 richiede un conto hedged. I conti live sono esclusi.</p></div>
                            <div class="terminal-downloads"><strong>Sorgenti da compilare</strong><a class="btn btn-outline-secondary" href="/api/v1/terminals/download/mt4" download>Scarica EA MT4 (.mq4)</a><a class="btn btn-outline-secondary" href="/api/v1/terminals/download/mt5" download>Scarica EA MT5 (.mq5)</a><a class="btn btn-outline-secondary" href="/api/v1/terminals/download/common" download>Scarica include comune (.mqh)</a><small>Il download fornisce codice sorgente, non un eseguibile già compilato o un collegamento verificato con il broker.</small></div>
                        </div>
                    </section>
                    <div v-if="terminalUncertainCommands.length" class="alert alert-warning" role="status">{{ terminalUncertainCommands.length }} comandi richiedono conferma o riconciliazione. Un esito incerto non viene reinviato automaticamente.</div>
                    <div v-if="terminals.links.some(link => link.continuity_ok === false)" class="alert alert-warning" role="alert">Copia sospesa: verificare ticket/storico nel terminale; non cancellare journal per forzare retry.</div>
                    <div v-if="terminals.links.some(link => link.trade_allowed === false)" class="alert alert-warning" role="alert">Permessi di trading disabilitati su uno o più terminali. Verifica AutoTrading/AlgoTrading e i permessi dell’Expert Advisor.</div>
                    <section class="surface"><div class="section-heading"><div><h2>I tuoi terminali</h2><p>Una credenziale dell’agente non conferma che il terminale sia collegato: verifica l’ultimo snapshot.</p></div><button class="btn btn-outline-secondary btn-sm" :disabled="busy" @click="run(() => loadTerminals())">Aggiorna terminali</button></div>
                        <div v-if="!terminalsLoaded" class="compact-empty">Caricamento dei collegamenti…</div>
                        <div v-else-if="!terminals.links.length" class="empty-state"><i aria-hidden="true" class="bi bi-pc-display"></i><h3>Nessun terminale collegato.</h3><p>Prepara un collegamento per ciascun conto demo che vuoi usare come master o follower.</p></div>
                        <div v-else class="table-responsive"><table class="table"><thead><tr><th>Conto / piattaforma</th><th>Login / server</th><th>Stato</th><th>Ultimo snapshot</th><th>Azioni</th></tr></thead><tbody><tr v-for="link in terminals.links" :key="link.id"><td><strong>{{ link.account?.name || accountName(link.trading_account_id) }}</strong><small class="d-block text-secondary">{{ link.platform.toUpperCase() }} · Demo</small></td><td>{{ link.login }}<small class="d-block text-secondary">{{ link.server }}</small></td><td><span :class="['status-tag', terminalStatus(link) === 'Snapshot recente' ? 'enabled' : link.status === 'revoked' ? 'rejected' : 'disabled']">{{ terminalStatus(link) }}</span></td><td>{{ link.last_seen_at ? time(link.last_seen_at) : 'Nessuno snapshot ricevuto' }}</td><td><div class="d-flex gap-2 flex-wrap"><button class="btn btn-outline-secondary btn-sm" :disabled="busy" @click="rotateTerminal(link)">{{ link.status === 'revoked' ? 'Genera nuovo token' : 'Rigenera token' }}</button><button v-if="link.status !== 'revoked'" class="btn btn-outline-secondary btn-sm" :disabled="busy" @click="revokeTerminal(link)">Revoca</button></div></td></tr></tbody></table></div>
                        <div class="feature-note">I collegamenti in attesa diventano selezionabili nelle regole soltanto dopo uno snapshot demo valido. MT4 e MT5 possono essere collegati tra loro; cTrader e paper usano regole separate.</div>
                    </section>
                    <section class="surface"><div class="section-heading"><div><h2>Posizioni copiate dai terminali</h2><p>I volumi sono mostrati in lotti. Lo stato proviene dagli snapshot e dalle ricevute degli agenti.</p></div></div><div v-if="!terminals.copies.length" class="compact-empty">Nessuna posizione terminale copiata.</div><div v-else class="table-responsive"><table class="table"><thead><tr><th>Riferimento master</th><th>Ticket follower</th><th>Simbolo</th><th>Lotti follower</th><th>Stato</th></tr></thead><tbody><tr v-for="copy in terminals.copies" :key="copy.id"><td>{{ copy.source_position_ref }}</td><td>{{ copy.follower_ticket || '—' }}</td><td>{{ copy.symbol }}</td><td>{{ lots(copy.follower_volume_micros) }}</td><td><span :class="['status-tag', copy.status === 'open' ? 'enabled' : 'disabled']">{{ copyStatus[copy.status] || copy.status }}</span></td></tr></tbody></table></div></section>
                    <section class="surface"><div class="section-heading"><div><h2>Comandi MetaTrader</h2><p>Rivaluta è disponibile solo per chiusure e modifiche esplicitamente rifiutate. Gli esiti incerti richiedono riconciliazione.</p></div></div><div v-if="!terminals.commands.length" class="compact-empty">Nessun comando inviato ai terminali.</div><div v-else class="table-responsive"><table class="table"><thead><tr><th>Data</th><th>Azione</th><th>Lotti richiesti</th><th>Stato / dettaglio</th><th></th></tr></thead><tbody><tr v-for="command in terminals.commands" :key="command.id"><td>{{ time(command.created_at) }}</td><td>{{ commandKind[command.kind] || command.kind }}</td><td>{{ command.requested_volume_micros ? lots(command.requested_volume_micros) : '—' }}</td><td><span :class="['status-tag', command.status === 'filled' ? 'enabled' : command.status === 'rejected' || command.status === 'unknown' ? 'rejected' : 'disabled']">{{ commandStatus[command.status] || command.status }}</span><small v-if="command.error_code" class="d-block text-secondary mt-1">{{ command.error_code }}</small></td><td><button v-if="command.status === 'rejected' && ['close', 'amend'].includes(command.kind)" class="btn btn-outline-secondary btn-sm" :disabled="busy" @click="retryTerminalCommand(command)">Rivaluta</button></td></tr></tbody></table></div></section>
                </template>
                <section v-if="page === 'accounts'" class="surface"><div class="section-heading"><div><h2>I tuoi conti</h2><p>I conti paper usano specifiche simulate; i demo sono autorizzati tramite cTrader o gli Expert Advisor MT4/MT5.</p></div></div><div v-if="!data.accounts.length" class="empty-state"><i aria-hidden="true" class="bi bi-wallet2"></i><h3>Aggiungi il tuo primo conto.</h3><p>Non sono richieste credenziali broker per la simulazione.</p><button class="btn btn-primary" @click="showPanel('account')">Aggiungi conto paper</button></div><div v-else class="table-responsive"><table class="table"><thead><tr><th>Conto</th><th>Piattaforma / broker</th><th>Ambiente / stato</th><th>Limite ordine</th><th>Esposizione max.</th><th>Azioni</th></tr></thead><tbody><tr v-for="a in data.accounts" :key="a.id"><td><strong>{{ a.name }}</strong><small class="d-block text-secondary">#{{ a.login }}</small></td><td>{{ a.platform.toUpperCase() }}<small class="d-block text-secondary">{{ a.broker }}</small></td><td><small class="account-mode-label">{{ modeLabel(a.mode) }}</small><span :class="['status-tag', a.status === 'active' ? 'enabled' : 'disabled']">{{ a.status === 'active' ? 'Abilitato' : 'Sospeso' }}</span></td><td>{{ lots(a.max_order_micros) }} lotti</td><td>{{ lots(a.max_exposure_micros) }} lotti</td><td><div class="d-flex gap-2"><button class="btn btn-sm btn-outline-secondary" @click="showPanel('account', a)">Limiti</button><button class="icon-btn" :disabled="busy" :aria-label="a.status === 'active' ? 'Sospendi conto' : 'Abilita conto'" @click="toggleAccount(a)"><i aria-hidden="true" :class="`bi bi-${a.status === 'active' ? 'pause' : 'play'}-circle`"></i></button></div></td></tr></tbody></table></div></section>
                <section v-if="page === 'rules'" class="surface"><div class="section-heading"><div><h2>Impostazioni master / follower</h2><p>Un master per follower. La disattivazione blocca solo le nuove aperture.</p></div></div><div v-if="!data.rules.length" class="empty-state"><i aria-hidden="true" class="bi bi-sliders"></i><h3>Scegli come copiare.</h3><p>Collega i conti e imposta moltiplicatore e simboli consentiti.</p><button class="btn btn-primary" @click="showPanel('rule')">Nuova regola</button></div><div v-else class="table-responsive"><table class="table"><thead><tr><th>Master</th><th>Follower</th><th>Dimensionamento</th><th>Filtro simboli</th><th>Stato</th><th></th></tr></thead><tbody><tr v-for="r in data.rules" :key="r.id"><td class="fw-semibold">{{ accountName(r.master_account_id) }}</td><td>{{ accountName(r.follower_account_id) }}</td><td>× {{ (r.multiplier_bps / 10000).toFixed(4) }}</td><td>{{ r.symbols.join(', ') }}</td><td><button :class="['status-toggle', { on: r.enabled }]" :disabled="busy" :aria-pressed="r.enabled" @click="toggleRule(r)">{{ r.enabled ? 'ON' : 'OFF' }}</button></td><td><button class="btn btn-sm btn-outline-secondary" @click="showPanel('rule', r)">Configura</button></td></tr></tbody></table></div><div class="feature-note"><i aria-hidden="true" class="bi bi-info-circle"></i> Le capacità dipendono dal connettore: i demo gestiscono posizioni market e SL/TP. Reverse trading, mapping manuale e copia degli ordini pendenti non sono disponibili.</div></section>
                <section v-if="page === 'activity'" class="surface"><div class="section-heading"><div><h2>Registro delle esecuzioni</h2><p>Ordini simulati e rifiuti del motore di rischio.</p></div><button class="btn btn-outline-secondary btn-sm" :disabled="busy" @click="run(() => loadActivity())">Aggiorna</button></div><div v-if="!executions.length" class="compact-empty">Nessuna esecuzione. Crea una regola e simula un evento master.</div><div v-else class="table-responsive"><table class="table"><thead><tr><th>Data</th><th>Posizione / evento</th><th>Follower</th><th>Simbolo</th><th>Lotti</th><th>Esito</th></tr></thead><tbody><tr v-for="e in executions" :key="e.id"><td class="text-nowrap">{{ time(e.created_at) }}</td><td>{{ e.event.position_ref }}<small class="d-block text-secondary">{{ e.event.kind === 'open' ? 'Apertura' : 'Chiusura' }} · {{ e.event.side.toUpperCase() }}</small></td><td>{{ accountName(e.rule.follower_account_id) }}</td><td>{{ e.event.symbol }}</td><td>{{ e.volume_micros ? lots(e.volume_micros) : '—' }}</td><td><span :class="['status-tag', e.status === 'simulated' ? 'enabled' : e.status === 'rejected' ? 'rejected' : 'disabled']">{{ { simulated: 'Simulata', pending: 'In coda', rejected: 'Rifiutata' }[e.status] }}</span><small v-if="e.reason" class="d-block text-secondary mt-1">{{ reason[e.reason] || e.reason }}</small></td></tr></tbody></table></div><button v-if="nextExecutions" class="btn btn-outline-secondary m-3" :disabled="busy" @click="run(() => loadActivity(true))">Carica precedenti</button></section>
                <section v-if="page === 'audit'" class="surface"><div class="section-heading"><div><h2>Traccia delle configurazioni</h2><p>Modifiche ai conti, regole ed eventi accettati.</p></div></div><div v-if="!audits.length" class="compact-empty">Nessuna modifica registrata.</div><div v-else class="table-responsive"><table class="table"><thead><tr><th>Data</th><th>Azione</th><th>Dettagli</th></tr></thead><tbody><tr v-for="a in audits" :key="a.id"><td>{{ time(a.created_at) }}</td><td>{{ a.action }}</td><td><code>{{ JSON.stringify(a.context) }}</code></td></tr></tbody></table></div><button v-if="nextAudit" class="btn btn-outline-secondary m-3" :disabled="busy" @click="run(() => loadAudit(true))">Carica precedenti</button></section>
                <footer class="workspace-footer"><span>Duplikat · Trade Copier</span><span>Paper e conti demo · Trading live escluso</span></footer>
            </main>
        </div>
        <div v-if="panel" class="drawer-overlay" @click.self="!busy && (panel = null)"><section ref="drawer" tabindex="-1" class="config-drawer" role="dialog" aria-modal="true" aria-labelledby="drawer-title"><header><div><span class="eyebrow">CONFIGURAZIONE</span><h2 id="drawer-title">{{ panel === 'terminal' ? 'Collega un terminale demo' : panel === 'terminal-token' ? 'Salva il token dell’agente' : panel === 'account' ? editId ? account.mode !== 'paper' ? 'Limiti del conto demo' : 'Limiti del conto' : 'Aggiungi conto paper' : panel === 'rule' ? 'Impostazioni di copia' : 'Simula un trade' }}</h2></div><button class="icon-btn" aria-label="Chiudi pannello" :disabled="busy" @click="panel = null"><i aria-hidden="true" class="bi bi-x-lg"></i></button></header><div v-if="error" class="alert alert-danger" role="alert">{{ error }}</div>
            <form v-if="panel === 'terminal'" @submit.prevent="saveTerminal">
                <p class="help-text">Prepara il collegamento a un conto demo. Non inserire la password del broker: l’agente usa il conto già aperto nel terminale.</p>
                <label class="field">Nome del terminale<input v-model="terminal.name" class="form-control" required maxlength="80" placeholder="Es. MT5 follower demo"></label>
                <label class="field">Piattaforma del terminale<select v-model="terminal.platform" aria-label="Piattaforma del terminale" class="form-select"><option value="mt5">MetaTrader 5</option><option value="mt4">MetaTrader 4</option></select></label>
                <label class="field">Login del conto demo<input v-model="terminal.login" class="form-control" required maxlength="40" pattern="[0-9]+" inputmode="numeric" autocomplete="off" placeholder="Es. 12345678"></label>
                <label class="field">Server esatto del conto<input v-model="terminal.server" class="form-control" required maxlength="80" autocomplete="off" placeholder="Es. Broker-Demo"></label>
                <div class="settings-divider">LIMITI DI COPIA</div>
                <label class="field">Massimo per ordine del terminale (lotti)<input v-model.number="terminal.maxOrder" class="form-control" type="number" min="0.01" max="100" step="0.01" required></label>
                <label class="field">Esposizione massima del terminale (lotti)<input v-model.number="terminal.maxExposure" class="form-control" type="number" :min="terminal.maxOrder" max="1000" step="0.01" required></label>
                <p class="help-text">Il conto resterà in attesa finché l’Expert Advisor non avrà inviato uno snapshot demo valido. I limiti riguardano il volume, non la perdita monetaria.</p>
                <button class="btn btn-primary w-100" :disabled="busy">Crea collegamento e token</button>
            </form>
            <div v-if="panel === 'terminal-token'" class="terminal-token-panel">
                <div class="alert alert-warning" role="status">Questo token viene mostrato una sola volta. Salvalo prima di chiudere il pannello.</div>
                <p>È una credenziale dell’agente Duplikat per questo singolo conto. Inseriscila nel campo AgentToken dell’Expert Advisor e custodiscila come una password.</p>
                <label class="field">URL del server Duplikat<input :value="terminalServerUrl" type="text" class="form-control" readonly autocomplete="off" spellcheck="false" @focus="$event.target.select()"></label>
                <label class="field">Token dell’agente<input :value="terminalToken" type="text" class="form-control terminal-token-value" readonly autocomplete="off" spellcheck="false" @focus="$event.target.select()"></label>
                <button class="btn btn-outline-secondary w-100 mb-3" type="button" @click="copyTerminalToken"><i aria-hidden="true" class="bi bi-copy me-2"></i>Copia token</button>
                <p class="help-text">Duplikat non lo salverà nel browser e non potrà mostrarlo di nuovo. Se lo perdi, rigenera il token dalla pagina terminali e aggiorna l’Expert Advisor.</p>
                <button class="btn btn-primary w-100" type="button" @click="panel = null">Ho salvato il token</button>
            </div>
            <form v-if="panel === 'account'" @submit.prevent="saveAccount"><template v-if="!editId"><label class="field">Nome del conto<input v-model="account.name" class="form-control" placeholder="Es. Master principale" required maxlength="80"></label><label class="field">Piattaforma prevista<select v-model="account.platform" class="form-select"><option value="mt5">MetaTrader 5</option><option value="mt4">MetaTrader 4</option><option value="ctrader">cTrader (paper)</option><option value="paper">Paper generico</option></select></label><label class="field">Broker / server di riferimento<input v-model="account.broker" class="form-control" required maxlength="80" placeholder="Es. Demo Broker"></label><label class="field">Identificativo conto<input v-model="account.login" class="form-control" required maxlength="80" placeholder="Es. demo-001" autocomplete="off"></label></template><div class="settings-divider">{{ account.mode !== 'paper' ? 'LIMITI CONTO DEMO' : 'LIMITI PAPER' }}</div><label class="field">Massimo per ordine (lotti)<input v-model.number="account.maxOrder" class="form-control" type="number" min="0.01" max="100" step="0.01" required></label><label class="field">Esposizione massima aperta (lotti)<input v-model.number="account.maxExposure" class="form-control" type="number" :min="account.maxOrder" max="1000" step="0.01" required></label><p v-if="account.mode !== 'paper'" class="help-text">I limiti si applicano ai volumi copiati sul conto demo. I minimi e gli step sono verificati con le specifiche del broker.</p><p v-else class="help-text">Valuta EUR, step 0,01 lotti. I limiti sono sui volumi, non sulla perdita monetaria. Per collegare conti cTrader demo usa la sezione cTrader demo.</p><button class="btn btn-primary w-100" :disabled="busy">Salva conto</button></form>
            <form v-if="panel === 'rule'" @submit.prevent="saveRule"><template v-if="!editId"><label class="field">Conto master<select aria-label="Conto master" v-model="rule.master_account_id" class="form-select" required @change="rule.follower_account_id = ''"><option disabled value="">Seleziona il master</option><option v-for="a in masters" :key="a.id" :value="a.id">{{ ruleAccountLabel(a) }}</option></select></label><label class="field">Conto follower<select aria-label="Conto follower" v-model="rule.follower_account_id" class="form-select" required><option disabled value="">Seleziona il follower</option><option v-for="a in followers" :key="a.id" :value="a.id">{{ ruleAccountLabel(a) }}</option></select></label></template><div class="settings-divider">COPY SETTINGS</div><label class="field">Moltiplicatore volume<input v-model.number="rule.multiplier" class="form-control" type="number" min="0.0001" max="10" step="0.0001" required></label><p class="help-text">0,10 lotti sul master × 0,50 = 0,05 lotti sul follower. Arrotondamento per difetto allo step del conto.</p><div class="settings-divider">FILTRO SIMBOLI</div><label v-for="s in symbols" :key="s" class="symbol-option"><span>{{ s }}</span><input v-model="rule.symbols" type="checkbox" :value="s" class="form-check-input"></label><p class="help-text mt-3">{{ terminalRule ? 'Copia tra terminali demo MT4 e MT5 verificati. Entrambi gli Expert Advisor devono essere attivi; non è possibile mescolare terminali, cTrader e paper.' : demoRule ? 'Copia demo tra conti della stessa autorizzazione. Servono simboli supportati su entrambi i conti; le operazioni vengono inviate al broker demo dal worker.' : 'Almeno un simbolo. Le modifiche vengono controllate quando il worker elabora l’apertura paper.' }}</p><p v-if="rule.master_account_id && !editId && !followers.length" class="help-text text-warning">Nessun follower compatibile disponibile. Occorrono due conti dello stesso ambiente; paper e demo non possono essere collegati tra loro.</p><button class="btn btn-primary w-100" :disabled="busy || !rule.symbols.length">Salva impostazioni</button></form>
            <form v-if="panel === 'event'" @submit.prevent="sendEvent"><label class="field">Conto master<select v-model="event.master_account_id" class="form-select" required><option disabled value="">Seleziona</option><option v-for="a in paperMasters" :key="a.id" :value="a.id">{{ ruleAccountLabel(a) }}</option></select></label><label class="field">Riferimento posizione<input v-model="event.position_ref" class="form-control" required maxlength="64" pattern="[A-Za-z0-9_-]+"></label><label class="field">Simbolo<select v-model="event.symbol" class="form-select"><option v-for="s in symbols" :key="s">{{ s }}</option></select></label><label class="field">Direzione<select v-model="event.side" class="form-select"><option value="buy">BUY</option><option value="sell">SELL</option></select></label><label class="field">Volume master (lotti)<input v-model.number="event.lots" type="number" min="0.01" max="100" step="0.01" class="form-control" required></label><p class="help-text">L’evento viene persistito e accodato. Il worker controlla regole e rischio prima della simulazione.</p><button class="btn btn-primary w-100" :disabled="busy">Accoda apertura paper</button></form>
        </section></div>
    </div>
</template>
