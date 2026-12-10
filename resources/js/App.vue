<script setup>
import { computed, nextTick, onMounted, onUnmounted, reactive, ref, watch } from 'vue';
import { api, download } from './api';
import EconomicReport from './EconomicReport.vue';
import BillingLifecycle from './BillingLifecycle.vue';
import AdminBillingRefunds from './AdminBillingRefunds.vue';
import CTraderOperations from './CTraderOperations.vue';
const user = ref(null), loading = ref(true), busy = ref(false), error = ref(''), success = ref('');
const page = ref('cockpit'), register = ref(false), panel = ref(null), editId = ref(null);
const data = ref({ accounts: [], rules: [], positions: [], stats: {} });
const economicSessionVersion = ref(0);
const ctrader = ref({ configured: false, connection: null, accounts: [], commands: [], copies: [] });
const ctraderLoaded = ref(false);
const ctraderEnvironment = ref('demo'), setupEnvironment = ref('demo');
let ctraderRequestVersion = 0;
const terminals = ref({ configured: true, links: [], copies: [], commands: [] });
const terminalsLoaded = ref(false), terminalToken = ref('');
const monitoring = ref(null), monitoringFailed = ref(false);
const setupSource = ref('paper'), setupGuide = ref(null), setupLoading = ref(false), setupError = ref('');
let setupRequestVersion = 0, setupSessionVersion = 0;
const setupStepLabels = {
    email_verified: { title: 'Conferma la tua email', description: 'La verifica dell’indirizzo è richiesta per collegare i conti demo.' },
    two_factor: { title: 'Proteggi l’accesso con la verifica a due fattori', description: 'Aggiungi un secondo fattore e conserva privatamente i codici di recupero.' },
    connection: { title: 'Verifica i collegamenti demo', description: 'Controlla gli aggiornamenti recenti dei collegamenti associati al percorso.' },
    account_pair: { title: 'Prepara master e follower', description: 'Servono due conti distinti e compatibili, entrambi appartenenti al tuo account.' },
    enabled_rule: { title: 'Configura una regola di copia', description: 'Collega master e follower e scegli dimensionamento, simboli e limiti.' },
    copying_enabled: { title: 'Controlla le sospensioni delle aperture', description: 'Verifica le pause personali, amministrative e dei conti della coppia.' },
    first_copy: { title: 'Verifica la prima copia registrata', description: 'Consulta il primo esito confermato nello storico del percorso selezionato.' },
};
const setupDetails = {
    trading_live_disabled: 'Il trading live è disattivato sul server. Conti e storico restano consultabili.',
    email_verification_required: 'Conferma il tuo indirizzo dalla pagina Sicurezza account.',
    two_factor_recommended: 'La verifica a due fattori è consigliata e non blocca il completamento del percorso.',
    connection_missing: 'Completa il collegamento dei conti del percorso selezionato.',
    connection_unavailable: 'Il collegamento richiede una verifica: consulta lo stato e gli aggiornamenti recenti.',
    account_pair_missing: 'Prepara due conti compatibili per usarne uno come master e l’altro come follower.',
    enabled_rule_missing: 'Crea o abilita una regola tra i conti del percorso selezionato.',
    setup_incomplete: 'Completa prima la coppia di conti e la regola di copia.',
    admin_copy_pause: 'Le nuove aperture sono sospese dall’amministrazione. La pausa personale non rimuove questo blocco.',
    global_pause: 'La pausa personale delle nuove aperture è attiva. Controllala nel Cockpit.',
    account_paused: 'Uno dei conti della coppia è sospeso. Controlla lo stato nei conti di trading.',
    first_copy_missing: 'Non risulta ancora una prima copia confermata per questo percorso. Consulta il registro dopo una tua operazione di prova.',
};
const setupActions = { security: 'Apri Sicurezza account', accounts: 'Apri Conti di trading', terminals: 'Apri MT4 / MT5 demo', ctrader: 'Apri cTrader demo', rules: 'Apri Impostazioni copia', activity: 'Apri Registro operazioni', monitoring: 'Apri Monitoraggio', cockpit: 'Apri Cockpit' };
const setupSteps = computed(() => {
    const seen = new Set();
    return (Array.isArray(setupGuide.value?.steps) ? setupGuide.value.steps : []).filter(step => {
        if (!step || typeof step.key !== 'string' || !Object.hasOwn(setupStepLabels, step.key) || seen.has(step.key)) return false;
        seen.add(step.key); return true;
    }).map(step => ({ ...setupStepLabels[step.key], key: step.key, status: ['complete', 'pending', 'attention'].includes(step.status) ? step.status : 'attention', required: step.required === true, detail: typeof step.detail_code === 'string' && Object.hasOwn(setupDetails, step.detail_code) ? setupDetails[step.detail_code] : '', action: typeof step.action === 'string' && Object.hasOwn(setupActions, step.action) ? step.action : null }));
});
const setupProgress = computed(() => {
    const required = setupSteps.value.filter(step => step.required), completed = required.filter(step => step.status === 'complete').length;
    return { completed, total: required.length, state: required.length && completed === required.length ? 'configured' : completed ? 'in_progress' : 'not_started' };
});
const operationalAlerts = ref([]), nextAlertCursor = ref(null), unreadAlertCount = ref(0), alertsLoaded = ref(false), alertsFailed = ref(false);
const alertNotice = ref(''), alertActionError = ref(''), alertPreferences = ref(null), alertPreferencesFailed = ref(false), alertPreferencesNotice = ref(''), alertPreferencesError = ref('');
const alertPreferenceDraft = reactive({ email_enabled: false, email_min_severity: 'critical' });
let alertSessionVersion = 0;
const billing = ref({ configured: false, stripe_mode: 'test', plans: [], entitlement: null, subscription: null, invoices: [] });
const billingLoaded = ref(false), billingPlans = ref([]), billingPlansLoaded = ref(false);
const billingProviders = ref([]), billingProvidersLoaded = ref(false), billingProvider = ref('stripe'), cancelSubscriptionConfirmation = ref(false);
const billingPlan = reactive({ code: '', name: '', currency: 'eur', monthlyPrice: '', maxPairs: 1, monthlyTrades: 60, unlimited: false, active: false, stripePrice: '', paypalPlan: '', bancasellaEnabled: false });
const checkoutRequests = new Map();
const billingSessionVersion = ref(0);
let billingRequestVersion = 0;
const recurringConsents = reactive(new Map());
const terminal = reactive({ name: '', platform: 'mt5', login: '', server: '', maxOrder: 1, maxExposure: 5 });
const terminalServerUrl = window.location.origin;
const executions = ref([]), nextExecutions = ref(null), audits = ref([]), nextAudit = ref(null);
const customers = ref([]), nextCustomerCursor = ref(null), customersLoaded = ref(false), customersFailed = ref(false);
const customerSearch = ref(''), customerAppliedSearch = ref(''), customerDetail = ref(null), customerDetailFailed = ref(false), customerPauseReason = ref('');
const customerDetailPanel = ref(null);
let customerRequestVersion = 0, customerDetailVersion = 0, customerSessionVersion = 0;
let overviewRequestVersion = 0;
const defaultReportFilters = () => { const today = new Date().toISOString().slice(0, 10); return { source: 'paper', date_from: `${today.slice(0, 7)}-01`, date_to: today, status: '', account_id: '', rule_id: '', source_symbol: '' }; };
const reportFilters = reactive(defaultReportFilters()), reportAppliedFilters = ref(null), reportRows = ref([]), nextReportCursor = ref(null);
const reportsLoaded = ref(false), reportsLoading = ref(false), reportsFailed = ref(false), reportExporting = ref(false), reportExportLimit = ref(10000);
const reportExports = ref([]), reportExportsLoaded = ref(false), reportExportsLoading = ref(false), reportExportsFailed = ref(false);
const reportExportActionBusy = ref(false), reportExportNotice = ref(''), reportExportError = ref('');
const reportExportLimits = reactive({ max_rows: 100000, active_per_user: 2, ttl_hours: 24 });
const reportExportRequests = new Map();
let reportExportsRequestVersion = 0, reportExportActionVersion = 0;
const reportStatusSets = reactive({ paper: ['pending', 'simulated', 'rejected', 'failed'], terminals: ['queued', 'dispatched', 'unknown', 'filled', 'rejected', 'retry_requested', 'superseded'], netting: ['queued', 'dispatched', 'unknown', 'filled', 'rejected', 'cancelled'], ctrader: ['prepared', 'submitting', 'submitted', 'accepted', 'partially_filled', 'unknown', 'filled', 'rejected', 'retry_requested', 'superseded'] });
let reportRequestVersion = 0, reportSessionVersion = 0;
const auth = reactive({ name: '', email: '', password: '', password_confirmation: '' });
const securityLinks = (() => {
    const url = new URL(window.location.href), params = url.searchParams;
    const rawToken = params.get('reset_token'), rawVerification = params.get('verify_email');
    const resetToken = rawToken && /^[a-f0-9]{64}$/i.test(rawToken) ? rawToken : '';
    const resetEmail = params.get('email') || '', verificationReturn = params.has('email_verified'), alertsReturn = params.get('alerts') === '1';
    let verification = '', invalidVerification = false;
    if (rawVerification) {
        try {
            const target = new URL(rawVerification, window.location.origin);
            if (!rawVerification.startsWith('/') || rawVerification.startsWith('//') || target.origin !== window.location.origin || target.username || target.password || target.hash || !/^\/email\/verify\/[1-9][0-9]*\/[a-f0-9]{40}$/.test(target.pathname) || !/^[0-9]+$/.test(target.searchParams.get('expires') || '') || !/^[a-f0-9]{64}$/.test(target.searchParams.get('signature') || '')) throw new Error('invalid verification link');
            verification = target.pathname + target.search;
        } catch { invalidVerification = true; }
    }
    if (params.has('reset_token') || params.has('verify_email') || params.has('email_verified') || params.has('alerts')) {
        ['reset_token', 'verify_email', 'email_verified', 'alerts'].forEach(key => params.delete(key));
        if (rawToken) params.delete('email');
        window.history.replaceState({}, '', url.pathname + (params.size ? `?${params}` : '') + url.hash);
    }
    return { resetToken, resetEmail, verification, verificationReturn, alertsReturn, invalidReset: !!rawToken && !resetToken, invalidVerification };
})();
const authMode = ref(securityLinks.resetToken ? 'reset' : securityLinks.invalidReset ? 'forgot' : 'login');
const verificationLink = ref(securityLinks.verification), authNotice = ref('');
const alertsLinkPending = ref(securityLinks.alertsReturn);
const recoveryLogin = ref(false), challenge = reactive({ code: '', recovery_code: '' });
const reset = reactive({ email: securityLinks.resetEmail, token: securityLinks.resetToken, password: '', password_confirmation: '' });
securityLinks.resetToken = ''; securityLinks.resetEmail = ''; securityLinks.verification = '';
const security = ref({ email_verified: false, two_factor_enabled: false, recovery_codes_remaining: 0 }), securityLoaded = ref(false);
const enrollment = ref(null), recoveryCodes = ref([]), enrollmentCode = ref('');
const securityPassword = reactive({ current_password: '', password: '', password_confirmation: '', code: '', recovery_code: '' });
const factorPassword = ref(''), factorCode = ref(''), factorRecovery = ref(''), useFactorRecovery = ref(false);
const passwordUsesRecovery = ref(false);
const authHeading = computed(() => authMode.value === 'challenge' ? 'Conferma il tuo accesso.' : authMode.value === 'forgot' ? 'Recupera la password.' : authMode.value === 'reset' ? 'Scegli una nuova password.' : register.value ? 'Crea il tuo spazio.' : 'Il tuo cockpit ti aspetta.');
if (securityLinks.invalidReset || securityLinks.invalidVerification) error.value = 'Il link non è valido. Richiedi una nuova email.';
const account = reactive({ name: '', platform: 'mt5', broker: '', login: '', mode: 'paper', currency: '', maxOrder: 1, maxExposure: 5, maxOpenPositions: '', maxSymbolExposure: '' });
const savedPositionLimit = ref(null), savedSymbolExposureLimit = ref(null);
const accountRisk = reactive({ minFreeMargin: '', minMarginLevel: '', maxFloatingLoss: '', maxTradeRisk: '' }), savedAccountRiskLimits = ref(null), invalidSavedAccountRisk = ref(false);
const riskDecimal = (value, positive = false) => {
    if (typeof value !== 'string' || !/^[0-9]{1,14}(?:[.,][0-9]{1,8})?$/.test(value.trim())) return undefined;
    const text = value.trim().replace(',', '.'), [whole, fraction = ''] = text.split('.'), significant = fraction.replace(/0+$/, '');
    const canonical = whole.replace(/^0+(?=\d)/, '') + (significant ? '.' + significant : '');
    return positive && !/[1-9]/.test(canonical) ? undefined : canonical;
};
const validAccountRiskLimits = limits => limits === null || (limits && typeof limits === 'object' && !Array.isArray(limits) && /^[A-Z]{3}$/.test(limits.currency || '')
    && Object.keys(limits).length >= 2 && Object.keys(limits).every(key => ['currency', 'min_free_margin', 'min_margin_level_bps', 'max_floating_loss', 'max_trade_risk'].includes(key))
    && ['min_free_margin', 'max_floating_loss', 'max_trade_risk'].every(key => !Object.hasOwn(limits, key) || riskDecimal(limits[key], key !== 'min_free_margin') !== undefined)
    && (!Object.hasOwn(limits, 'min_margin_level_bps') || (Number.isInteger(limits.min_margin_level_bps) && limits.min_margin_level_bps >= 1 && limits.min_margin_level_bps <= 100000000)));
function normalizedAccountRisk(limits) {
    if (limits === null || !validAccountRiskLimits(limits)) return limits;
    return { currency: limits.currency, ...Object.fromEntries(['min_free_margin', 'min_margin_level_bps', 'max_floating_loss', 'max_trade_risk'].filter(key => Object.hasOwn(limits, key)).map(key => [key, key === 'min_margin_level_bps' ? limits[key] : riskDecimal(limits[key], key !== 'min_free_margin')])) };
}
function loadAccountRisk(item) {
    const limits = item?.risk_limits ?? null; savedAccountRiskLimits.value = normalizedAccountRisk(limits);
    invalidSavedAccountRisk.value = !validAccountRiskLimits(limits) || (limits !== null && limits.currency !== item?.currency);
    Object.assign(accountRisk, { minFreeMargin: typeof limits?.min_free_margin === 'string' ? limits.min_free_margin : '', minMarginLevel: Number.isInteger(limits?.min_margin_level_bps) ? percentText(limits.min_margin_level_bps) : '', maxFloatingLoss: typeof limits?.max_floating_loss === 'string' ? limits.max_floating_loss : '', maxTradeRisk: typeof limits?.max_trade_risk === 'string' ? limits.max_trade_risk : '' });
}
function resetAccountRisk() { invalidSavedAccountRisk.value = false; Object.assign(accountRisk, { minFreeMargin: '', minMarginLevel: '', maxFloatingLoss: '', maxTradeRisk: '' }); }
const accountRiskLimitsValue = computed(() => {
    const limits = { currency: account.currency };
    for (const [draft, key] of [['minFreeMargin', 'min_free_margin'], ['maxFloatingLoss', 'max_floating_loss'], ['maxTradeRisk', 'max_trade_risk']]) {
        if (accountRisk[draft].trim()) { const value = riskDecimal(accountRisk[draft], key !== 'min_free_margin'); if (value === undefined) return undefined; limits[key] = value; }
    }
    if (accountRisk.minMarginLevel.trim()) { const bps = percentBps(accountRisk.minMarginLevel, 100000000); if (bps === null) return undefined; limits.min_margin_level_bps = bps; }
    return Object.keys(limits).length === 1 ? null : validAccountRiskLimits(limits) ? normalizedAccountRisk(limits) : undefined;
});
const accountRiskError = computed(() => invalidSavedAccountRisk.value ? 'I limiti monetari salvati richiedono una verifica. Rimuovili esplicitamente prima di sostituirli.' : accountRiskLimitsValue.value === undefined ? 'Verifica valuta e limiti: importi decimali senza esponenti, soglie di perdita maggiori di zero e livello margine da 0,01%.' : '');
const accountEconomicSnapshot = computed(() => {
    const snapshot = data.value.accounts.find(item => item.id === editId.value)?.economic_snapshot;
    const amount = value => typeof value === 'string' && /^-?[0-9]{1,30}(?:\.[0-9]{1,8})?$/.test(value);
    return snapshot && ['terminal_broker', 'ctrader_broker'].includes(snapshot.source) && /^[A-Z]{3}$/.test(snapshot.currency || '') && typeof snapshot.observed_at === 'string' && !Number.isNaN(Date.parse(snapshot.observed_at))
        && ['balance', 'equity', 'unrealized_pnl'].every(key => amount(snapshot[key])) && ['margin_used', 'free_margin'].every(key => snapshot[key] === null || amount(snapshot[key])) ? snapshot : null;
});
const economicAmount = value => value === null ? 'Non disponibile' : value.replace('.', ',');
const accountConfiguration = reactive({ version: undefined, invalid: false, conflict: false, exhausted: false, reloading: false, reloadError: '' });
const ruleConfiguration = reactive({ version: undefined, invalid: false, conflict: false, exhausted: false, reloading: false, reloadError: '' });
const configurationToggleConflicts = reactive(new Map());
let configurationSessionVersion = 0, configurationFormVersion = 0;
const configurationVersion = item => {
    if (!item) return { valid: true, value: undefined };
    if (!Object.hasOwn(item, 'config_version')) return { valid: false, value: undefined };
    return { valid: Number.isInteger(item.config_version) && item.config_version >= 0 && item.config_version <= 4294967295, value: item.config_version };
};
function captureConfiguration(state, item) {
    const version = configurationVersion(item);
    Object.assign(state, { version: version.value, invalid: !version.valid, conflict: false, exhausted: false, reloading: false, reloadError: '' });
}
const configurationState = computed(() => panel.value === 'account' ? accountConfiguration : panel.value === 'rule' ? ruleConfiguration : null);
const configurationBlocked = computed(() => !!configurationState.value && (configurationState.value.invalid || configurationState.value.conflict || configurationState.value.exhausted || configurationState.value.reloading));
const configurationNotice = computed(() => configurationState.value?.exhausted
    ? 'Queste impostazioni richiedono una verifica dell’amministrazione prima di altre modifiche.'
    : configurationState.value?.conflict ? 'Queste impostazioni sono state modificate. La bozza è conservata: ricarica le impostazioni aggiornate prima di salvare.'
        : configurationState.value?.invalid ? 'Le impostazioni non possono essere salvate. Ricaricale prima di continuare.' : '');
const configurationIsConflict = failure => failure.status === 409 && ['configuration_conflict', 'configuration_version_exhausted'].includes(failure.code);
const configurationExpected = version => version === undefined ? {} : { expected_version: version };
const configurationToggleBlocked = (type, item) => !configurationVersion(item).valid || configurationToggleConflicts.has(`${type}:${item.id}`);
function configurationContext(type, id) {
    const ownerId = user.value?.id, session = configurationSessionVersion, form = configurationFormVersion;
    const ownerCurrent = () => user.value?.id === ownerId && configurationSessionVersion === session;
    return { ownerCurrent, formCurrent: () => ownerCurrent() && configurationFormVersion === form && panel.value === type && editId.value === id,
        completed: () => ownerCurrent() && configurationFormVersion === form && panel.value === null };
}
function markConfigurationConflict(state, failure) {
    state.conflict = true; state.exhausted = failure.code === 'configuration_version_exhausted'; state.reloadError = '';
}
const positionLimitValue = computed(() => {
    const value = String(account.maxOpenPositions).trim();
    if (!value) return null;
    return /^[1-9][0-9]{0,2}$/.test(value) && Number(value) <= 200 ? Number(value) : undefined;
});
const positionLimitError = computed(() => positionLimitValue.value === undefined ? 'Inserisci un intero da 1 a 200, oppure lascia vuoto per non aggiungere questo limite.' : '');
const volumeLimitText = value => Number.isInteger(value) && value >= 10000 && value <= 1000000000 ? `${Math.floor(value / 1000000)}.${String(value % 1000000).padStart(6, '0')}`.replace(/\.?0+$/, '') : '';
const symbolExposureValue = computed(() => {
    const value = account.maxSymbolExposure.trim();
    if (!value) return null;
    if (!/^(?:0|[1-9][0-9]{0,3})(?:[.,][0-9]{1,6})?$/.test(value)) return undefined;
    const [whole, fraction = ''] = value.replace(',', '.').split('.'), micros = Number(whole) * 1000000 + Number(fraction.padEnd(6, '0'));
    return micros >= 10000 && micros <= 1000000000 ? micros : undefined;
});
const symbolExposureError = computed(() => symbolExposureValue.value === undefined ? 'Inserisci da 0,01 a 1.000 lotti, con al massimo 6 decimali, oppure lascia vuoto per non aggiungere questo limite.' : '');
const accountVolumeSummary = (item, key) => !item || !Object.hasOwn(item, key) ? 'Non disponibile' : volumeLimitText(item[key]) ? `${volumeLimitText(item[key]).replace('.', ',')} lotti` : 'Non disponibile';
const symbolExposureSummary = item => !item || !Object.hasOwn(item, 'max_symbol_exposure_micros') ? 'Non disponibile' : item.max_symbol_exposure_micros === null ? 'Nessun limite aggiuntivo' : accountVolumeSummary(item, 'max_symbol_exposure_micros');
const positionLimitSummary = item => !item || !Object.hasOwn(item, 'max_open_positions') ? 'Non disponibile' : item.max_open_positions === null ? 'Nessun limite aggiuntivo' : Number.isInteger(item.max_open_positions) && item.max_open_positions >= 1 && item.max_open_positions <= 200 ? String(item.max_open_positions) : 'Non disponibile';
const rule = reactive({ master_account_id: '', follower_account_id: '', multiplier: 1, symbols: ['EURUSD', 'GBPUSD'] });
const ruleSizing = reactive({ mode: 'multiplier', fixedLots: '0.10', riskPercent: '1.00' }), savedFixedVolume = ref(null), savedRuleRiskPolicy = ref(null), invalidSavedRuleRisk = ref(false);
const percentBps = (value, maximum = 10000) => {
    const text = String(value).trim();
    if (!/^(?:0|[1-9][0-9]{0,6})(?:[.,][0-9]{1,2})?$/.test(text)) return null;
    const [whole, fraction = ''] = text.replace(',', '.').split('.'), bps = Number(whole) * 100 + Number(fraction.padEnd(2, '0'));
    return bps >= 1 && bps <= maximum ? bps : null;
};
const percentText = bps => `${Math.floor(bps / 100)}.${String(bps % 100).padStart(2, '0')}`;
const validRuleRiskPolicy = value => value === null || (value && typeof value === 'object' && !Array.isArray(value)
    && (value.mode === 'equity_proportional' ? Object.keys(value).length === 1 : value.mode === 'risk_percent' && Object.keys(value).length === 2 && Number.isInteger(value.risk_bps) && value.risk_bps >= 1 && value.risk_bps <= 10000));
const ruleRiskPolicyValue = computed(() => ruleSizing.mode === 'equity_proportional' ? { mode: 'equity_proportional' } : ruleSizing.mode === 'risk_percent' ? { mode: 'risk_percent', risk_bps: percentBps(ruleSizing.riskPercent) } : null);
const ruleRiskPolicyError = computed(() => invalidSavedRuleRisk.value ? 'Il dimensionamento salvato richiede una verifica. Reimpostalo prima di salvare.' : ruleSizing.mode === 'risk_percent' && percentBps(ruleSizing.riskPercent) === null ? 'Inserisci una percentuale da 0,01 a 100, con al massimo 2 decimali.' : '');
function loadRuleSizing(item) {
    const policy = item?.risk_policy ?? null;
    savedRuleRiskPolicy.value = policy && validRuleRiskPolicy(policy) ? policy.mode === 'equity_proportional' ? { mode: policy.mode } : { mode: policy.mode, risk_bps: policy.risk_bps } : policy; savedFixedVolume.value = item?.fixed_volume_micros ?? null;
    invalidSavedRuleRisk.value = !validRuleRiskPolicy(policy) || (policy !== null && savedFixedVolume.value !== null);
    Object.assign(ruleSizing, { mode: validRuleRiskPolicy(policy) && policy ? policy.mode : savedFixedVolume.value === null ? 'multiplier' : 'fixed',
        fixedLots: savedFixedVolume.value === null ? '0.10' : fixedLotsText(savedFixedVolume.value), riskPercent: policy?.mode === 'risk_percent' && Number.isInteger(policy.risk_bps) ? percentText(policy.risk_bps) : '1.00' });
}
function resetRuleSizing() { invalidSavedRuleRisk.value = false; rule.multiplier = 1; Object.assign(ruleSizing, { mode: 'multiplier', fixedLots: '0.10', riskPercent: '1.00' }); }
const fixedVolumeMicros = value => {
    if (!/^(?:0|[1-9][0-9]{0,2})(?:[.,][0-9]{1,6})?$/.test(value)) return null;
    const [whole, fraction = ''] = value.replace(',', '.').split('.');
    const micros = Number(whole) * 1000000 + Number(fraction.padEnd(6, '0'));
    return micros >= 1 && micros <= 100000000 ? micros : null;
};
const fixedLotsText = micros => Number.isInteger(micros) && micros >= 1 && micros <= 100000000 ? `${Math.floor(micros / 1000000)}.${String(micros % 1000000).padStart(6, '0')}`.replace(/\.?0+$/, '') : '';
const fixedSizingError = computed(() => ruleSizing.mode === 'fixed' && fixedVolumeMicros(ruleSizing.fixedLots) === null ? 'Indica un lotto fisso maggiore di zero, fino a 100 lotti e con al massimo 6 decimali.' : '');
const sizingSummary = copyRule => copyRule.risk_policy?.mode === 'equity_proportional' ? `Rapporto equity × ${(copyRule.multiplier_bps / 10000).toFixed(4)}` : copyRule.risk_policy?.mode === 'risk_percent' && validRuleRiskPolicy(copyRule.risk_policy) ? `Rischio ${percentText(copyRule.risk_policy.risk_bps).replace('.', ',')}% con SL` : copyRule.fixed_volume_micros == null ? `× ${(copyRule.multiplier_bps / 10000).toFixed(4)}` : fixedLotsText(copyRule.fixed_volume_micros) ? `Lotto fisso ${fixedLotsText(copyRule.fixed_volume_micros).replace('.', ',')}` : 'Dimensionamento da verificare';
const openingDraft = reactive({ direction: 'both', limited: false, windows: [] });
const savedOpeningPolicy = ref(null), invalidSavedOpeningPolicy = ref(false), forcedOpeningPolicyReset = ref(false);
let openingWindowId = 0;
const utcWeekdays = [{ value: 1, label: 'Lunedì' }, { value: 2, label: 'Martedì' }, { value: 3, label: 'Mercoledì' }, { value: 4, label: 'Giovedì' }, { value: 5, label: 'Venerdì' }, { value: 6, label: 'Sabato' }, { value: 7, label: 'Domenica' }];
const openingTime = minute => Number.isInteger(minute) && minute >= 0 && minute <= 1440 ? `${String(Math.floor(minute / 60)).padStart(2, '0')}:${String(minute % 60).padStart(2, '0')}` : '';
const openingMinute = (value, end = false) => {
    if (end && value === '24:00') return 1440;
    if (!/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/.test(value)) return null;
    const [hour, minute] = value.split(':').map(Number);
    return hour * 60 + minute;
};
const orderedOpeningWindows = windows => [...windows].sort((a, b) => a.day - b.day || a.start_minute - b.start_minute || a.end_minute - b.end_minute);
const validOpeningWindows = windows => Array.isArray(windows) && windows.length >= 1 && windows.length <= 28 && windows.every(window => window && Object.keys(window).length === 3 && ['day', 'start_minute', 'end_minute'].every(key => Object.hasOwn(window, key)) && Number.isInteger(window.day) && window.day >= 1 && window.day <= 7 && Number.isInteger(window.start_minute) && Number.isInteger(window.end_minute) && window.start_minute >= 0 && window.start_minute < window.end_minute && window.end_minute <= 1440) && orderedOpeningWindows(windows).every((window, index, ordered) => !index || ordered[index - 1].day !== window.day || ordered[index - 1].end_minute <= window.start_minute);
const validOpeningPolicy = policy => policy === null || (policy && typeof policy === 'object' && !Array.isArray(policy) && Object.keys(policy).length === 2 && Object.hasOwn(policy, 'sides') && Object.hasOwn(policy, 'windows') && Array.isArray(policy.sides) && policy.sides.length >= 1 && policy.sides.length <= 2 && new Set(policy.sides).size === policy.sides.length && policy.sides.every(side => ['buy', 'sell'].includes(side)) && (policy.windows === null || validOpeningWindows(policy.windows)));
const openingPolicyError = computed(() => {
    if (invalidSavedOpeningPolicy.value) return 'I filtri salvati non sono validi. Reimpostali prima di salvare la regola.';
    if (!openingDraft.limited) return '';
    if (!openingDraft.windows.length) return 'Aggiungi almeno una fascia oppure disattiva il limite orario.';
    if (openingDraft.windows.some(window => !Number.isInteger(window.day) || window.day < 1 || window.day > 7 || openingMinute(window.start) === null || openingMinute(window.end, true) === null)) return 'Usa orari UTC nel formato HH:MM. Solo la fine può essere 24:00.';
    if (openingDraft.windows.some(window => openingMinute(window.start) >= openingMinute(window.end, true))) return 'L’inizio deve precedere la fine. Per attraversare mezzanotte usa due fasce su giorni diversi.';
    const windows = openingDraft.windows.map(window => ({ day: window.day, start_minute: openingMinute(window.start), end_minute: openingMinute(window.end, true) }));
    return validOpeningWindows(windows) ? '' : 'Le fasce dello stesso giorno non devono sovrapporsi. Sono consentite al massimo 28 fasce.';
});
const openingPolicyValue = computed(() => openingDraft.direction === 'both' && !openingDraft.limited ? null : {
    sides: openingDraft.direction === 'both' ? ['buy', 'sell'] : [openingDraft.direction],
    windows: openingDraft.limited ? orderedOpeningWindows(openingDraft.windows.map(window => ({ day: window.day, start_minute: openingMinute(window.start), end_minute: openingMinute(window.end, true) }))) : null,
});
function addOpeningWindow() { if (openingDraft.windows.length < 28) openingDraft.windows.push({ key: ++openingWindowId, day: 1, start: '08:00', end: '20:00' }); }
function resetOpeningDraft(force = false) { invalidSavedOpeningPolicy.value = false; forcedOpeningPolicyReset.value = force; Object.assign(openingDraft, { direction: 'both', limited: false, windows: [] }); }
function populateOpeningDraft(policy, force = false) {
    resetOpeningDraft(force);
    if (!validOpeningPolicy(policy)) { invalidSavedOpeningPolicy.value = true; return; }
    if (!policy) return;
    openingDraft.direction = policy.sides.length === 2 ? 'both' : policy.sides[0];
    openingDraft.limited = policy.windows !== null;
    openingDraft.windows = (policy.windows || []).map(window => ({ key: ++openingWindowId, day: window.day, start: openingTime(window.start_minute), end: openingTime(window.end_minute) }));
}
function loadOpeningDraft(policy) { savedOpeningPolicy.value = policy ?? null; populateOpeningDraft(savedOpeningPolicy.value); }
const openingPolicySummary = copyRule => {
    const policy = copyRule.opening_policy ?? null;
    if (!validOpeningPolicy(policy)) return ['Filtri aperture da verificare'];
    if (!policy) return ['BUY e SELL · tutti i giorni, senza limiti orari'];
    return [policy.sides.length === 2 ? 'BUY e SELL' : `Solo ${policy.sides[0].toUpperCase()}`, ...(policy.windows === null ? ['Tutti i giorni, senza limiti orari'] : orderedOpeningWindows(policy.windows).map(window => `${utcWeekdays[window.day - 1].label} ${openingTime(window.start_minute)}–${openingTime(window.end_minute)} UTC`))];
};
const ruleMappingOptions = ref(null), ruleMappingLoading = ref(false), ruleMappingError = ref(''), savedRuleMappings = ref({});
const ruleMappingDraft = reactive(Object.create(null));
let ruleMappingRequestVersion = 0;
const ruleMappingFormVersion = ref(0);
const event = reactive({ master_account_id: '', position_ref: '', symbol: 'EURUSD', side: 'buy', lots: 0.1 });
const symbols = ['EURUSD', 'GBPUSD'];
const validSymbolName = value => typeof value === 'string' && /^[A-Za-z0-9_.#-]{1,40}$/.test(value);
const ruleSymbolInput = ref(''), ruleSymbolError = ref(''), additionalRuleSymbols = ref([]);
const ruleSymbolChoices = computed(() => [...new Set([...symbols, ...additionalRuleSymbols.value, ...rule.symbols, ...(ruleMappingOptions.value?.symbols || []).map(item => item.canonical)])].filter(validSymbolName));
function ensureRuleMappingDraft(canonical) { if (validSymbolName(canonical) && !Object.hasOwn(ruleMappingDraft, canonical)) ruleMappingDraft[canonical] = { master: '', follower: '' }; }
function addRuleSymbol() {
    const canonical = ruleSymbolInput.value.trim();
    if (!validSymbolName(canonical)) { ruleSymbolError.value = 'Usa da 1 a 40 caratteri: lettere, numeri, punto, trattino, underscore o #.'; return; }
    if (!rule.symbols.includes(canonical) && rule.symbols.length >= 10) { ruleSymbolError.value = 'Una regola può includere al massimo 10 strumenti.'; return; }
    ensureRuleMappingDraft(canonical);
    if (!additionalRuleSymbols.value.includes(canonical)) additionalRuleSymbols.value.push(canonical);
    if (!rule.symbols.includes(canonical)) rule.symbols.push(canonical);
    ruleSymbolInput.value = ''; ruleSymbolError.value = '';
}
function clearRuleSymbolDraft() { ruleSymbolInput.value = ''; ruleSymbolError.value = ''; additionalRuleSymbols.value = []; for (const canonical of Object.keys(ruleMappingDraft)) delete ruleMappingDraft[canonical]; }
const ruleSymbolsError = computed(() => rule.symbols.length > 10 || new Set(rule.symbols).size !== rule.symbols.length || !rule.symbols.every(validSymbolName) ? 'Scegli fino a 10 strumenti con identificatori validi e distinti.' : '');
const ruleTemplates = ref([]), ruleTemplatesOpen = ref(false), ruleTemplatesLoaded = ref(false), ruleTemplatesLoading = ref(false);
const ruleTemplateBusy = ref(false), ruleTemplateSelected = ref(''), ruleTemplateName = ref(''), ruleTemplateError = ref(''), ruleTemplateNotice = ref('');
let ruleTemplatesRequestVersion = 0, ruleTemplateActionVersion = 0;
const validPortableRule = value => value && typeof value === 'object' && Number.isInteger(value.multiplier_bps) && value.multiplier_bps >= 1 && value.multiplier_bps <= 100000
    && (value.fixed_volume_micros === null || (Number.isInteger(value.fixed_volume_micros) && value.fixed_volume_micros >= 1 && value.fixed_volume_micros <= 100000000))
    && Array.isArray(value.symbols) && value.symbols.length >= 1 && value.symbols.length <= 10 && new Set(value.symbols).size === value.symbols.length && value.symbols.every(validSymbolName)
    && Object.hasOwn(value, 'opening_policy') && validOpeningPolicy(value.opening_policy) && validRuleRiskPolicy(value.risk_policy ?? null) && !(value.risk_policy && value.fixed_volume_micros !== null);
const validRuleTemplate = value => value && typeof value === 'object' && !Array.isArray(value) && Object.keys(value).every(key => ['id', 'name', 'multiplier_bps', 'fixed_volume_micros', 'symbols', 'opening_policy', 'created_at', 'risk_policy'].includes(key))
    && ['id', 'name', 'multiplier_bps', 'fixed_volume_micros', 'symbols', 'opening_policy', 'created_at'].every(key => Object.hasOwn(value, key))
    && Number.isSafeInteger(value.id) && value.id > 0 && typeof value.name === 'string' && value.name.trim().length > 0 && [...value.name].length <= 80
    && typeof value.created_at === 'string' && !Number.isNaN(Date.parse(value.created_at)) && validPortableRule(value);
const portableRuleDraft = computed(() => {
    const multiplier = Number(rule.multiplier), bps = Math.round(multiplier * 10000);
    const value = { multiplier_bps: bps, fixed_volume_micros: ruleSizing.mode === 'fixed' ? fixedVolumeMicros(ruleSizing.fixedLots) : null, symbols: [...rule.symbols], opening_policy: openingPolicyValue.value, ...(ruleRiskPolicyValue.value ? { risk_policy: ruleRiskPolicyValue.value } : {}) };
    return !openingPolicyError.value && !fixedSizingError.value && !ruleRiskPolicyError.value && Number.isFinite(multiplier) && Math.abs(multiplier * 10000 - bps) < 0.0000001 && validPortableRule(value) ? value : null;
});
const selectedRuleTemplate = computed(() => ruleTemplates.value.find(item => String(item.id) === ruleTemplateSelected.value) || null);
const ruleTemplateDraftError = computed(() => openingPolicyError.value || fixedSizingError.value || ruleRiskPolicyError.value || (!rule.symbols.length ? 'Scegli almeno un simbolo per salvare un modello.' : !portableRuleDraft.value ? 'Verifica il dimensionamento prima di salvare un modello.' : ''));
const validRuleTemplateName = computed(() => ruleTemplateName.value.trim().length > 0 && [...ruleTemplateName.value.trim()].length <= 80);
function clearRuleTemplates() {
    ruleTemplatesRequestVersion++; ruleTemplateActionVersion++;
    ruleTemplates.value = []; ruleTemplatesOpen.value = false; ruleTemplatesLoaded.value = false; ruleTemplatesLoading.value = false; ruleTemplateBusy.value = false;
    ruleTemplateSelected.value = ''; ruleTemplateName.value = ''; ruleTemplateError.value = ''; ruleTemplateNotice.value = '';
}
async function toggleRuleTemplates() {
    ruleTemplatesOpen.value = !ruleTemplatesOpen.value;
    if (ruleTemplatesOpen.value && !ruleTemplatesLoaded.value && !ruleTemplatesLoading.value) await loadRuleTemplates();
}
async function loadRuleTemplates() {
    if (panel.value !== 'rule' || !user.value || ruleTemplatesLoading.value || ruleTemplateBusy.value) return;
    const context = configurationContext('rule', editId.value), version = ++ruleTemplatesRequestVersion;
    const current = () => context.formCurrent() && version === ruleTemplatesRequestVersion;
    ruleTemplatesLoading.value = true; ruleTemplateError.value = ''; ruleTemplateNotice.value = '';
    try {
        const result = await api('/rule-templates');
        if (!current()) return;
        if (!Array.isArray(result?.data) || result.limit !== 20 || result.data.length > 20 || !result.data.every(validRuleTemplate) || new Set(result.data.map(item => item.id)).size !== result.data.length) throw new Error('invalid rule templates');
        ruleTemplates.value = JSON.parse(JSON.stringify(result.data)); ruleTemplatesLoaded.value = true;
        if (!selectedRuleTemplate.value) ruleTemplateSelected.value = '';
    } catch (failure) {
        if (!context.ownerCurrent()) return;
        if (failure.status === 401) user.value = null;
        else if (current()) ruleTemplateError.value = 'Impossibile caricare i modelli. La bozza è conservata; puoi riprovare o continuare con la regola.';
    } finally { if (current()) ruleTemplatesLoading.value = false; }
}
function applyRuleTemplate() {
    const item = selectedRuleTemplate.value;
    if (panel.value !== 'rule' || !validRuleTemplate(item) || busy.value || ruleTemplateBusy.value || ruleTemplatesLoading.value || configurationBlocked.value) return;
    invalidateRulePreview(true);
    rule.multiplier = item.multiplier_bps / 10000; rule.symbols = [...item.symbols];
    invalidSavedRuleRisk.value = false;
    Object.assign(ruleSizing, { mode: item.risk_policy?.mode || (item.fixed_volume_micros === null ? 'multiplier' : 'fixed'), fixedLots: item.fixed_volume_micros === null ? '0.10' : fixedLotsText(item.fixed_volume_micros), riskPercent: item.risk_policy?.mode === 'risk_percent' ? percentText(item.risk_policy.risk_bps) : '1.00' });
    populateOpeningDraft(item.opening_policy === null ? null : JSON.parse(JSON.stringify(item.opening_policy)), true);
    ruleTemplateError.value = ''; ruleTemplateNotice.value = 'Modello applicato alla bozza. Premi Salva impostazioni per applicare le modifiche alla regola.';
}
async function saveRuleTemplate() {
    if (panel.value !== 'rule' || !user.value || busy.value || ruleTemplateBusy.value || ruleTemplatesLoading.value || !validRuleTemplateName.value || !portableRuleDraft.value) return;
    const context = configurationContext('rule', editId.value), version = ++ruleTemplateActionVersion;
    const current = () => context.formCurrent() && version === ruleTemplateActionVersion;
    const payload = JSON.parse(JSON.stringify({ name: ruleTemplateName.value.trim(), ...portableRuleDraft.value }));
    ruleTemplatesRequestVersion++; ruleTemplateBusy.value = true; ruleTemplateError.value = ''; ruleTemplateNotice.value = '';
    try {
        const result = await api('/rule-templates', 'POST', payload);
        if (!current()) return;
        if (!validRuleTemplate(result?.template) || typeof result.replayed !== 'boolean') throw new Error('invalid saved rule template');
        ruleTemplates.value = [result.template, ...ruleTemplates.value.filter(item => item.id !== result.template.id)]; ruleTemplateSelected.value = String(result.template.id);
        ruleTemplateNotice.value = result.replayed ? 'Questo modello era già salvato. La regola e la bozza sono invariate.' : 'Modello salvato. La regola e la bozza sono invariate.';
    } catch (failure) {
        if (!context.ownerCurrent()) return;
        if (failure.status === 401) user.value = null;
        else if (current()) ruleTemplateError.value = failure.status === 422 ? 'Modello non salvato. Verifica nome e impostazioni: sono consentiti fino a 20 modelli e lo stesso nome deve avere le stesse impostazioni.' : 'Impossibile salvare il modello. La bozza è conservata; riprova quando vuoi.';
    } finally { if (current()) ruleTemplateBusy.value = false; }
}
async function deleteRuleTemplate() {
    const item = selectedRuleTemplate.value;
    if (panel.value !== 'rule' || !user.value || !validRuleTemplate(item) || busy.value || ruleTemplateBusy.value || ruleTemplatesLoading.value) return;
    const context = configurationContext('rule', editId.value), version = ++ruleTemplateActionVersion;
    const current = () => context.formCurrent() && version === ruleTemplateActionVersion;
    ruleTemplatesRequestVersion++; ruleTemplateBusy.value = true; ruleTemplateError.value = ''; ruleTemplateNotice.value = '';
    try {
        await api(`/rule-templates/${item.id}`, 'DELETE');
        if (!current()) return;
        ruleTemplates.value = ruleTemplates.value.filter(template => template.id !== item.id); ruleTemplateSelected.value = '';
        ruleTemplateNotice.value = 'Modello eliminato. La regola e la bozza sono invariate.';
    } catch (failure) {
        if (!context.ownerCurrent()) return;
        if (failure.status === 401) user.value = null;
        else if (current()) ruleTemplateError.value = 'Impossibile eliminare il modello. La bozza è conservata; aggiorna l’elenco o riprova quando vuoi.';
    } finally { if (current()) ruleTemplateBusy.value = false; }
}
const nav = [{ key: 'cockpit', label: 'Cockpit', icon: 'grid-1x2' }, { key: 'accounts', label: 'Conti di trading', icon: 'wallet2' }, { key: 'ctrader', label: 'cTrader demo', icon: 'plug' }, { key: 'terminals', label: 'MT4 / MT5 demo', icon: 'pc-display' }, { key: 'rules', label: 'Impostazioni copia', icon: 'sliders' }, { key: 'activity', label: 'Registro operazioni', icon: 'activity' }, { key: 'reports', label: 'Report attività', icon: 'file-earmark-spreadsheet' }, { key: 'monitoring', label: 'Monitoraggio', icon: 'broadcast' }, { key: 'billing', label: 'Abbonamento', icon: 'credit-card' }, { key: 'security', label: 'Sicurezza account', icon: 'shield-lock' }, { key: 'audit', label: 'Audit configurazione', icon: 'shield-check' }, { key: 'billing-plans', label: 'Amministrazione piani', icon: 'gear' }];
nav.push({ key: 'customers', label: 'Clienti', icon: 'people' });
nav.splice(1, 0, { key: 'setup-guide', label: 'Guida iniziale', icon: 'list-check' });
nav.splice(nav.findIndex(item => item.key === 'reports') + 1, 0, { key: 'economic-reports', label: 'Report economico', icon: 'graph-up' });
const visibleNav = computed(() => nav.filter(item => !['billing-plans', 'customers'].includes(item.key) || user.value?.is_admin).map(item => (tradingLiveEnabled.value || hasLiveAccounts.value) && ['ctrader', 'terminals'].includes(item.key) ? { ...item, label: item.key === 'ctrader' ? 'cTrader' : 'MT4 / MT5' } : item));
const title = computed(() => page.value === 'ctrader' && ctraderEnvironment.value === 'live' ? 'cTrader live' : visibleNav.value.find(n => n.key === page.value)?.label);
const accountName = id => data.value.accounts.find(a => a.id === id)?.name || `Conto #${id}`;
const lots = micros => (Number(micros || 0) / 1000000).toLocaleString('it-IT', { maximumFractionDigits: 4 });
const time = value => new Date(value).toLocaleString('it-IT');
const milliseconds = value => value == null ? '—' : `${Number(value).toLocaleString('it-IT')} ms`;
const money = (amount, currency) => Number.isSafeInteger(Number(amount)) && ['eur', 'usd', 'gbp'].includes(String(currency).toLowerCase()) ? new Intl.NumberFormat('it-IT', { style: 'currency', currency: currency.toUpperCase() }).format(Number(amount) / 100) : '—';
const utcDate = value => value ? new Date(value).toLocaleDateString('it-IT', { timeZone: 'UTC' }) : '—';
const reportSources = { paper: 'Paper', terminals: 'MT4 / MT5 demo', netting: 'MT5 netting demo', ctrader: 'cTrader demo' };
const reportStatusLabel = value => ({ pending: 'In coda', simulated: 'Simulata', failed: 'Errore elaborazione', ...commandStatus }[value] || value);
const reportFilterError = computed(() => {
    for (const key of ['account_id', 'rule_id']) {
        if (reportFilters[key] !== '' && reportFilters[key] != null && (!Number.isSafeInteger(Number(reportFilters[key])) || Number(reportFilters[key]) <= 0)) return 'Scegli un conto e una regola validi, oppure lascia il filtro vuoto.';
    }
    const symbol = String(reportFilters.source_symbol || '').trim();
    return symbol && !/^[A-Za-z0-9_.#-]{1,40}$/.test(symbol) ? 'Usa il nome esatto del simbolo master, fino a 40 caratteri senza spazi o wildcard.' : '';
});
function canonicalReportFilters(filters) {
    const normalized = { source: filters.source, date_from: filters.date_from, date_to: filters.date_to, status: filters.status || null };
    for (const key of ['account_id', 'rule_id']) if (filters[key] !== '' && filters[key] != null) normalized[key] = Number(filters[key]);
    const symbol = String(filters.source_symbol || '').trim();
    if (symbol) normalized.source_symbol = symbol;
    return normalized;
}
const reportFiltersDirty = computed(() => !!reportFilterError.value || !reportAppliedFilters.value || JSON.stringify(canonicalReportFilters(reportFilters)) !== JSON.stringify(canonicalReportFilters(reportAppliedFilters.value)));
const reportExtraFilterSummary = filters => [filters.account_id ? `Conto: ${accountName(Number(filters.account_id))}` : '', filters.rule_id ? `Regola #${filters.rule_id}` : '', filters.source_symbol ? `Simbolo master: ${filters.source_symbol}` : ''].filter(Boolean).join(' · ');
const reportVolume = row => {
    if (row.volume == null) return '—';
    const [whole, fraction = ''] = String(row.volume).split('.'), decimals = fraction.replace(/0+$/, '');
    return `${whole.replace(/\B(?=(\d{3})+(?!\d))/g, '.')}${decimals ? `,${decimals}` : ''} ${row.volume_unit === 'broker_units' ? 'unità broker' : 'lotti'}`;
};
const reportUtcTime = value => new Date(value).toLocaleString('it-IT', { timeZone: 'UTC' });
const quotaTotal = computed(() => Number(billing.value.entitlement?.used || 0) + Number(billing.value.entitlement?.reserved || 0));
const quotaLimit = computed(() => billing.value.entitlement?.monthly_trade_limit ?? null);
const quotaPercent = computed(() => quotaLimit.value == null ? 0 : Math.min(100, Math.round(quotaTotal.value / Math.max(1, quotaLimit.value) * 100)));
const quotaReached = computed(() => quotaLimit.value != null && quotaTotal.value >= quotaLimit.value);
const quotaNearLimit = computed(() => quotaLimit.value != null && quotaTotal.value * 100 >= quotaLimit.value * 80);
const enabledPairs = computed(() => Number(billing.value.entitlement?.enabled_pairs ?? billing.value.entitlement?.active_copy_pairs ?? 0));
const excessPairs = computed(() => Math.max(0, enabledPairs.value - Number(billing.value.entitlement?.max_copy_pairs || 0)));
const canSubscribe = computed(() => billing.value.renewal?.state !== 'uncertain' && (!billing.value.subscription || ['canceled', 'incomplete_expired'].includes(billing.value.subscription.status) || (['paypal', 'bancasella'].includes(billing.value.subscription.provider) && billing.value.subscription.cancel_at_period_end && Number.isFinite(Date.parse(billing.value.subscription.paid_until)) && Date.parse(billing.value.subscription.paid_until) <= Date.now())));
const publicProviders = computed(() => billing.value.providers ?? [{ code: 'stripe', name: 'Stripe', enabled: true, configured: billing.value.configured, available: billing.value.configured, mode: billing.value.stripe_mode || 'test', capabilities: { subscriptions: true, portal: true, cancel: false } }]);
const availableProviders = computed(() => publicProviders.value.filter(provider => provider.available));
const selectedProvider = computed(() => publicProviders.value.find(provider => provider.code === billingProvider.value));
const subscriptionProvider = computed(() => billing.value.subscription?.provider || 'stripe');
const subscriptionGateway = computed(() => publicProviders.value.find(provider => provider.code === subscriptionProvider.value));
const activePendingCheckout = computed(() => !!billing.value.pending_checkout && ['creating', 'open', 'completed'].includes(billing.value.pending_checkout.status));
const checkoutPlans = computed(() => {
    const plans = [...billing.value.plans];
    const pending = billing.value.pending_checkout;
    if (activePendingCheckout.value && pending.plan_snapshot && (pending.provider || 'stripe') === billingProvider.value) {
        const index = plans.findIndex(plan => plan.id === pending.plan_id);
        const plan = { ...(index >= 0 ? plans[index] : {}), ...pending.plan_snapshot, id: pending.plan_id, supported_providers: [pending.provider || 'stripe'], checkout_pending: true };
        if (index >= 0) plans[index] = plan; else plans.push(plan);
    }
    return plans;
});
const providerName = code => ({ stripe: 'Stripe', paypal: 'PayPal', bancasella: 'Banca Sella / Axerve' }[code] || code || '—');
const requestKey = (provider, planId) => `${provider}:${planId}`;
const billingStatus = status => ({ active: 'Attivo', past_due: 'Pagamento da aggiornare', unpaid: 'Pagamento non completato', incomplete: 'Attivazione in attesa', incomplete_expired: 'Attivazione scaduta', canceled: 'Annullato', trialing: 'In prova', paused: 'Sospeso', paid: 'Pagata', open: 'Da pagare', void: 'Annullata', uncollectible: 'Non riscossa', free: 'Piano gratuito' }[status] || status || 'Piano gratuito');
const brokerUnits = volume => (Number(volume || 0) / 100).toLocaleString('it-IT', { maximumFractionDigits: 2 });
const tradingLiveEnabled = computed(() => data.value.features?.trading_live === true);
const brokerEnvironment = item => ['terminal_demo', 'ctrader_demo'].includes(item?.mode) ? 'demo' : ['terminal_live', 'ctrader_live'].includes(item?.mode) ? 'live' : null;
const brokerAccountEnabled = item => brokerEnvironment(item) === 'demo' || (brokerEnvironment(item) === 'live' && tradingLiveEnabled.value);
const hasLiveAccounts = computed(() => data.value.accounts.some(item => brokerEnvironment(item) === 'live'));
const masters = computed(() => data.value.accounts.filter(a => (a.mode === 'paper' || brokerAccountEnabled(a)) && !data.value.rules.some(r => r.follower_account_id === a.id)));
const paperMasters = computed(() => masters.value.filter(a => a.mode === 'paper'));
const paperEventSymbols = computed(() => [...new Set([...symbols, ...data.value.rules.filter(item => item.master_account_id === Number(event.master_account_id)).flatMap(item => item.symbols)])].filter(validSymbolName));
const demoAccounts = computed(() => data.value.accounts.filter(a => a.mode === `ctrader_${ctraderEnvironment.value}`));
const terminalAccounts = computed(() => data.value.accounts.filter(a => ['terminal_demo', 'terminal_live'].includes(a.mode)));
const hasDemoAccounts = computed(() => demoAccounts.value.length > 0 || terminalAccounts.value.length > 0);
const ruleMaster = computed(() => data.value.accounts.find(a => a.id === Number(rule.master_account_id)));
const ruleFollower = computed(() => data.value.accounts.find(a => a.id === Number(rule.follower_account_id)));
const terminalNettingEnabled = computed(() => data.value.features?.terminal_netting === true);
const ctraderPendingEnabled = computed(() => data.value.features?.ctrader_pending_orders === true);
const terminalNettingAccount = item => item?.platform === 'mt5' && item.account_type === 'NETTED' && ['terminal_demo', 'terminal_live', 'terminal_pending'].includes(item.mode);
const permittedNettingFollower = item => terminalNettingEnabled.value && terminalNettingAccount(item) && brokerAccountEnabled(item);
const ruleNettingError = computed(() => ruleFollower.value?.account_type !== 'NETTED' || permittedNettingFollower(ruleFollower.value) ? '' : terminalNettingAccount(ruleFollower.value) ? 'Le nuove aperture netting sono disattivate sul server o il terminale deve essere collegato. Puoi sospendere la regola e consultare lo storico.' : 'Questo conto netting non è supportato come follower. Scegli un conto MT5 compatibile oppure un follower hedging.');
const accountReportSources = { paper: 'paper', terminal_demo: 'terminals', terminal_live: 'terminals', terminal_pending: 'terminals', ctrader_demo: 'ctrader', ctrader_live: 'ctrader' };
const reportSourceForTarget = item => terminalNettingAccount(item) ? 'netting' : typeof item?.mode === 'string' && Object.hasOwn(accountReportSources, item.mode) ? accountReportSources[item.mode] : null;
const reportSourceForRule = item => {
    const master = data.value.accounts.find(account => account.id === item.master_account_id), follower = data.value.accounts.find(account => account.id === item.follower_account_id);
    if (master?.mode === 'paper' && follower?.mode === 'paper') return 'paper';
    if (brokerEnvironment(master) && brokerEnvironment(follower) && brokerEnvironment(master) !== brokerEnvironment(follower)) return null;
    return ['terminal_demo', 'terminal_live', 'terminal_pending', 'ctrader_demo', 'ctrader_live'].includes(master?.mode) && ['terminal_demo', 'terminal_live', 'terminal_pending', 'ctrader_demo', 'ctrader_live'].includes(follower?.mode) ? reportSourceForTarget(follower) : null;
};
const reportSourceForAccount = item => {
    if (!terminalNettingAccount(item) || data.value.rules.some(copyRule => copyRule.follower_account_id === item.id)) return reportSourceForTarget(item);
    const sources = [...new Set(data.value.rules.filter(copyRule => copyRule.master_account_id === item.id).map(reportSourceForRule).filter(Boolean))];
    return sources.length === 1 ? sources[0] : sources.length ? 'terminals' : 'netting';
};
const rulePairSource = computed(() => reportSourceForRule(rule));
const rulePairPauses = computed(() => {
    const messages = [], currentRule = editId.value ? data.value.rules.find(item => item.id === editId.value) : null;
    if (user.value?.admin_copy_paused === true) messages.push('Le nuove aperture sono sospese dall’amministrazione.');
    if (user.value?.copy_paused === true) messages.push('La pausa personale delle nuove aperture è attiva.');
    if (typeof user.value?.admin_copy_paused !== 'boolean' || typeof user.value?.copy_paused !== 'boolean') messages.push('Lo stato completo delle pause personali e amministrative non è disponibile.');
    if (!editId.value) messages.push('La regola non è ancora salvata.');
    else if (currentRule?.enabled === false) messages.push('La regola è sospesa.');
    else if (currentRule?.enabled !== true) messages.push('Lo stato della regola non è disponibile.');
    for (const [label, item] of [['master', ruleMaster.value], ['follower', ruleFollower.value]]) {
        if (item?.status === 'paused') messages.push(`Il conto ${label} è sospeso.`);
        else if (item?.status !== 'active') messages.push(`Lo stato del conto ${label} non è disponibile.`);
    }
    return messages.length ? messages : ['Non risultano pause nelle impostazioni caricate.'];
});
const demoRule = computed(() => ['ctrader_demo', 'ctrader_live'].includes(ruleFollower.value?.mode));
const terminalRule = computed(() => ['terminal_demo', 'terminal_live'].includes(ruleFollower.value?.mode));
const ruleEnvironmentError = computed(() => ruleMaster.value?.mode === 'paper' && ruleFollower.value?.mode === 'paper' ? '' : !ruleMaster.value || !ruleFollower.value ? '' : !brokerAccountEnabled(ruleMaster.value) || !brokerAccountEnabled(ruleFollower.value) ? 'L’ambiente dei conti è disabilitato o non verificato. Puoi sospendere la regola e consultare lo storico.' : brokerEnvironment(ruleMaster.value) !== brokerEnvironment(ruleFollower.value) ? 'Master e follower devono appartenere allo stesso ambiente: demo con demo, live con live.' : '');
const terminalMappingPair = computed(() => !ruleEnvironmentError.value && ['terminal_demo', 'terminal_live'].includes(ruleMaster.value?.mode) && ruleMaster.value.mode === ruleFollower.value?.mode);
const ctraderMappingPair = computed(() => !ruleEnvironmentError.value && ['ctrader_demo', 'ctrader_live'].includes(ruleMaster.value?.mode) && ruleMaster.value.mode === ruleFollower.value?.mode && !!ruleMaster.value.ctrader_connection_id && ruleFollower.value.ctrader_connection_id === ruleMaster.value.ctrader_connection_id);
const pendingDraftRestricted = computed(() => openingDraft.limited || !!ruleRiskPolicyValue.value || !!ruleFollower.value?.risk_limits);
const brokerMappingRule = computed(() => !!brokerEnvironment(ruleMaster.value) || !!brokerEnvironment(ruleFollower.value));
const brokerMappingPair = computed(() => !ruleEnvironmentError.value && (terminalMappingPair.value || ctraderMappingPair.value || (brokerAccountEnabled(ruleMaster.value) && brokerAccountEnabled(ruleFollower.value) && brokerEnvironment(ruleMaster.value) === brokerEnvironment(ruleFollower.value) && ruleMaster.value.mode !== ruleFollower.value.mode)));
const ruleRiskEnvironmentError = computed(() => !ruleRiskPolicyValue.value ? '' : !brokerMappingPair.value ? 'Questo dimensionamento richiede due conti autorizzati dello stesso ambiente.' : ruleRiskPolicyValue.value.mode === 'risk_percent' && !terminalRule.value ? 'La percentuale con SL è disponibile con un follower MT4/MT5 dotato di dati verificati.' : ruleRiskPolicyValue.value.mode === 'equity_proportional' && (!ruleMaster.value.currency || ruleMaster.value.currency !== ruleFollower.value.currency) ? 'Il rapporto equity richiede due conti nella stessa valuta.' : '');
const ruleMappingLocked = computed(() => !!ruleMappingOptions.value?.mapping_locked);
const ruleMappingRows = computed(() => rule.symbols.map(canonical => ruleMappingOptions.value?.symbols.find(item => item.canonical === canonical) || { canonical, master_symbols: [], follower_symbols: [] }));
const comparableContract = value => { const [whole, fraction = ''] = String(value).split('.'); return `${whole.replace(/^0+(?=\d)/, '')}.${fraction.replace(/0+$/, '')}`; };
const ruleMappingPairCompatible = row => {
    if (!ruleMappingDraft[row.canonical]) return false;
    if (Array.isArray(row.compatible_pairs)) return row.compatible_pairs.some(pair => pair && pair.master === ruleMappingDraft[row.canonical].master && pair.follower === ruleMappingDraft[row.canonical].follower);
    if (!symbols.includes(row.canonical)) return false;
    const master = row.master_symbols.find(symbol => symbol.name === ruleMappingDraft[row.canonical].master), follower = row.follower_symbols.find(symbol => symbol.name === ruleMappingDraft[row.canonical].follower);
    if (!master || !follower) return false;
    if (ctraderMappingPair.value && master.name === row.canonical && follower.name === row.canonical) return true;
    const alias = master.name !== row.canonical || follower.name !== row.canonical;
    if (alias && ![master, follower].every(spec => spec.base_currency === row.canonical.slice(0, 3) && spec.quote_currency === row.canonical.slice(3) && Number.isInteger(spec.digits))) return false;
    return master.digits === follower.digits && [master, follower].every(spec => /^\d+(\.\d+)?$/.test(String(spec.contract_size)) && /[1-9]/.test(String(spec.contract_size))) && comparableContract(master.contract_size) === comparableContract(follower.contract_size);
};
const ruleMappingValid = computed(() => !brokerMappingRule.value || (brokerMappingPair.value && !!ruleMappingOptions.value?.supported && !ruleMappingLoading.value && !ruleMappingError.value && (ruleMappingLocked.value || ruleMappingRows.value.every(ruleMappingPairCompatible))));
function draftRuleMappings(includeLocked = false) {
    if (!brokerMappingPair.value) return undefined;
    if (ruleMappingLocked.value) return includeLocked && Object.keys(savedRuleMappings.value).length ? JSON.parse(JSON.stringify(savedRuleMappings.value)) : undefined;
    const mappings = Object.fromEntries(Object.entries(savedRuleMappings.value).filter(([canonical]) => !rule.symbols.includes(canonical)));
    for (const canonical of rule.symbols) {
        const mapping = ruleMappingDraft[canonical];
        if (mapping.master !== canonical || mapping.follower !== canonical) mappings[canonical] = { ...mapping };
    }
    return Object.keys(mappings).length || Object.keys(savedRuleMappings.value).length ? mappings : undefined;
}
const rulePreviewSymbol = ref(''), rulePreviewMasterLots = ref('0.10'), rulePreviewResult = ref(null), rulePreviewLoading = ref(false), rulePreviewError = ref(''), rulePreviewNotice = ref('');
let rulePreviewRequestVersion = 0;
const rulePreviewDetails = {
    below_minimum_volume: 'Il volume arrotondato è inferiore al minimo dello strumento.',
    above_maximum_volume: 'Il volume arrotondato supera il massimo dello strumento.',
    max_order_exceeded: 'Il volume arrotondato supera il limite per ordine del follower.',
    unsupported_pair: 'La coppia di conti non è supportata per questo calcolo.',
    connection_unavailable: 'Il collegamento non dispone dei dati locali necessari al calcolo.',
    specifications_unavailable: 'Le specifiche locali del simbolo non sono disponibili.',
    specifications_stale: 'Le specifiche locali del simbolo richiedono un aggiornamento.',
    mapping_mismatch: 'Le corrispondenze del simbolo richiedono una verifica.',
    master_volume_not_representable: 'Il volume campione non è rappresentabile esattamente sul conto master.',
    invalid_symbol_specifications: 'Le specifiche locali del simbolo non consentono il calcolo.',
    sizing_unavailable: 'Il dimensionamento non può essere calcolato con i dati disponibili.',
};
const rulePreviewMasterMicros = computed(() => fixedVolumeMicros(rulePreviewMasterLots.value.trim()));
const rulePreviewInputError = computed(() => {
    if (ruleEnvironmentError.value) return ruleEnvironmentError.value;
    if (ruleRiskPolicyValue.value || ruleRiskPolicyError.value) return 'L’anteprima del volume è disponibile per moltiplicatore e lotto fisso. I dimensionamenti economici richiedono dati verificati al momento dell’apertura.';
    if (!ruleMaster.value || !ruleFollower.value || Number(rule.master_account_id) === Number(rule.follower_account_id)) return 'Seleziona due conti distinti prima di calcolare.';
    if (!validSymbolName(rulePreviewSymbol.value) || !rule.symbols.includes(rulePreviewSymbol.value) || ruleSymbolsError.value) return 'Scegli un simbolo valido presente nel filtro della regola.';
    if (rulePreviewMasterMicros.value === null) return 'Inserisci un volume campione maggiore di zero, fino a 100 lotti e con al massimo 6 decimali.';
    const multiplier = Number(rule.multiplier), bps = Math.round(multiplier * 10000);
    if (!Number.isFinite(multiplier) || bps < 1 || bps > 100000 || Math.abs(multiplier * 10000 - bps) >= 0.0000001 || fixedSizingError.value) return 'Verifica il dimensionamento della bozza prima di calcolare.';
    if (brokerMappingPair.value && !ruleMappingLocked.value && rule.symbols.some(canonical => !ruleMappingDraft[canonical]?.master || !ruleMappingDraft[canonical]?.follower)) return 'Scegli le corrispondenze dei simboli prima di calcolare.';
    return '';
});
const previewAccountFingerprint = item => item ? Object.fromEntries(['mode', 'ctrader_connection_id', 'account_type', 'config_version', 'max_order_micros', 'min_lot_micros', 'lot_step_micros'].filter(key => Object.hasOwn(item, key)).map(key => [key, item[key]])) : null;
const rulePreviewFingerprint = computed(() => JSON.stringify({ rule, sizing: ruleSizing, symbol: rulePreviewSymbol.value, sample: rulePreviewMasterLots.value, mappings: ruleMappingDraft, savedMappings: savedRuleMappings.value, locked: ruleMappingLocked.value,
    master: previewAccountFingerprint(ruleMaster.value), follower: previewAccountFingerprint(ruleFollower.value), live_enabled: tradingLiveEnabled.value }));
function invalidateRulePreview(changed = false) {
    const hadPreview = !!rulePreviewResult.value || rulePreviewLoading.value || !!rulePreviewError.value || !!rulePreviewNotice.value;
    rulePreviewRequestVersion++; rulePreviewResult.value = null; rulePreviewLoading.value = false; rulePreviewError.value = '';
    rulePreviewNotice.value = changed && hadPreview ? 'La bozza è cambiata. Calcola di nuovo l’anteprima.' : '';
}
function clearRulePreview() { invalidateRulePreview(); rulePreviewSymbol.value = ''; rulePreviewMasterLots.value = '0.10'; }
const previewDecimal = value => typeof value === 'string' && /^(?:0|[1-9][0-9]{0,30})(?:\.[0-9]{1,6})?$/.test(value);
const previewInteger = value => typeof value === 'string' && /^(?:0|[1-9][0-9]{0,30})$/.test(value);
const previewDate = value => typeof value === 'string' && value.length <= 64 && !Number.isNaN(Date.parse(value));
const previewAmount = value => { const [whole, fraction = ''] = value.split('.'), significant = fraction.replace(/0+$/, ''); return `${whole}${significant ? ',' + significant : ''}`; };
function validRulePreview(value, expectedSymbol) {
    if (!value || typeof value !== 'object' || !previewDate(value.generated_at) || !['paper', 'terminals', 'ctrader', null].includes(value.source)
        || !['calculated', 'unavailable'].includes(value.state) || (value.specifications_as_of !== null && !previewDate(value.specifications_as_of))
        || value.symbol?.canonical !== expectedSymbol || !['master', 'follower'].every(side => validSymbolName(value.symbol[side]))) return false;
    if (value.state === 'unavailable') return value.volume === null && ['unsupported_pair', 'connection_unavailable', 'specifications_unavailable', 'specifications_stale', 'mapping_mismatch', 'master_volume_not_representable', 'invalid_symbol_specifications', 'sizing_unavailable'].includes(value.detail_code);
    const volume = value.volume, native = volume?.native;
    const positiveLot = key => /[1-9]/.test(volume[key]) || (value.source === 'ctrader' && native?.unit === 'ctrader_cents' && volume.lots_truncated === true && previewInteger(native[key]) && /[1-9]/.test(native[key]));
    return value.source !== null && [null, 'below_minimum_volume', 'above_maximum_volume', 'max_order_exceeded'].includes(value.detail_code)
        && volume?.unit === 'lots' && typeof volume.lots_truncated === 'boolean' && ['requested', 'rounded', 'minimum', 'step', 'account_order_limit'].every(key => previewDecimal(volume[key]))
        && ['minimum', 'step'].every(positiveLot) && /[1-9]/.test(volume.account_order_limit) && (volume.maximum === null || (previewDecimal(volume.maximum) && positiveLot('maximum')))
        && native?.unit === (value.source === 'ctrader' ? 'ctrader_cents' : 'micro_lots') && ['source', 'requested', 'rounded', 'minimum', 'step'].every(key => previewInteger(native[key]))
        && ['source', 'minimum', 'step'].every(key => /[1-9]/.test(native[key])) && (native.maximum === null || (previewInteger(native.maximum) && /[1-9]/.test(native.maximum)));
}
async function calculateRulePreview() {
    if (panel.value !== 'rule' || !user.value || busy.value || ruleConfiguration.reloading || rulePreviewLoading.value || rulePreviewInputError.value) return;
    const context = configurationContext('rule', editId.value), version = ++rulePreviewRequestVersion, fingerprint = rulePreviewFingerprint.value;
    const current = () => context.formCurrent() && version === rulePreviewRequestVersion && fingerprint === rulePreviewFingerprint.value;
    const mappings = draftRuleMappings(true), payload = { master_account_id: Number(rule.master_account_id), follower_account_id: Number(rule.follower_account_id), symbol: rulePreviewSymbol.value, master_volume_micros: rulePreviewMasterMicros.value,
        multiplier_bps: Math.round(rule.multiplier * 10000), fixed_volume_micros: ruleSizing.mode === 'fixed' ? fixedVolumeMicros(ruleSizing.fixedLots) : null, ...(mappings === undefined ? {} : { symbol_mappings: mappings }) };
    rulePreviewLoading.value = true; rulePreviewResult.value = null; rulePreviewError.value = ''; rulePreviewNotice.value = '';
    try {
        const result = await api('/rule-volume-preview', 'POST', payload);
        if (!current()) return;
        if (!validRulePreview(result, payload.symbol)) throw new Error('invalid volume preview');
        rulePreviewResult.value = result;
    } catch (failure) {
        if (!context.ownerCurrent()) return;
        if (failure.status === 401) user.value = null;
        else if (current()) rulePreviewError.value = failure.status === 422 ? 'Anteprima non disponibile. Controlla il volume, la coppia e le corrispondenze dei simboli.' : 'Impossibile calcolare l’anteprima. La bozza è conservata; puoi riprovare o continuare con la regola.';
    } finally { if (current()) rulePreviewLoading.value = false; }
}
const ruleMappingSummary = copyRule => Object.entries(copyRule.symbol_mappings || {}).filter(([canonical, mapping]) => copyRule.symbols.includes(canonical) && (mapping.master !== canonical || mapping.follower !== canonical)).map(([canonical, mapping]) => `${canonical}: ${mapping.master} → ${mapping.follower}`);
const followers = computed(() => data.value.accounts.filter(a => {
    if (!ruleMaster.value || (a.account_type === 'NETTED' && !permittedNettingFollower(a)) || a.id === Number(rule.master_account_id) || data.value.rules.some(r => r.follower_account_id === a.id || r.master_account_id === a.id)) return false;
    return ruleMaster.value.mode === 'paper' ? a.mode === 'paper' : brokerAccountEnabled(a) && brokerAccountEnabled(ruleMaster.value) && brokerEnvironment(a) === brokerEnvironment(ruleMaster.value) && (!['ctrader_demo', 'ctrader_live'].includes(ruleMaster.value.mode) || !['ctrader_demo', 'ctrader_live'].includes(a.mode) || a.ctrader_connection_id === ruleMaster.value.ctrader_connection_id);
}));
const heartbeatFresh = computed(() => {
    const heartbeat = ctrader.value.connection?.last_heartbeat_at;
    return heartbeat && Date.now() - new Date(heartbeat).getTime() < 30000;
});
const unresolvedCommands = computed(() => (ctrader.value.commands || []).filter(command => ['unknown', 'submitting'].includes(command.status)));
const modeLabel = mode => ({ ctrader_demo: 'CTRADER DEMO', ctrader_live: 'CTRADER LIVE', terminal_demo: 'TERMINALE DEMO', terminal_live: 'TERMINALE LIVE', terminal_pending: 'IN ATTESA DEL TERMINALE', paper: 'PAPER' }[mode] || 'DA VERIFICARE');
const ruleAccountLabel = a => a.name + (brokerEnvironment(a) ? ` · ${a.platform === 'ctrader' ? 'cTrader' : a.platform.toUpperCase()} ${brokerEnvironment(a)}` : '');
const terminalTradingWarning = link => link.trade_allowed === false && !(link.account?.account_type === 'NETTED' && data.value.rules.some(item => item.master_account_id === link.trading_account_id) && !data.value.rules.some(item => item.follower_account_id === link.trading_account_id));
const commandStatus = { queued: 'In coda', prepared: 'Preparato', submitting: 'Invio in corso', dispatched: 'Consegnato al terminale', submitted: 'Inviato', accepted: 'Accettato', partially_filled: 'Eseguito in parte', filled: 'Eseguito', unknown: 'Esito da verificare', rejected: 'Rifiutato', cancelled: 'Annullato', superseded: 'Sostituito', retry_requested: 'Rivalutazione richiesta' };
const copyStatus = { observing: 'In osservazione', open: 'Aperta', pending_order: 'Ordine pendente', closed: 'Chiusa', externally_closed: 'Chiusa sul broker', ignored: 'Esclusa', rejected: 'Rifiutata', blocked: 'Bloccata', unknown: 'Da verificare', needs_review: 'Verifica richiesta', source_increased: 'Incremento master non copiato' };
const commandKind = { open: 'Apertura', close: 'Chiusura', amend: 'Modifica SL/TP', pending_amend: 'Modifica ordine pendente', pending_cancel: 'Annullamento ordine pendente' };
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
const reason = { global_pause: 'Copia sospesa', rule_disabled: 'Regola disattivata', account_paused: 'Conto sospeso', symbol_filtered: 'Simbolo escluso', below_minimum_volume: 'Volume inferiore al minimo', max_order_exceeded: 'Limite per ordine superato', max_exposure_exceeded: 'Esposizione massima superata', no_open_position: 'Nessuna posizione copiata', billing_trade_limit: 'Quota mensile di aperture raggiunta', billing_pair_limit: 'Coppia di copia non inclusa nel piano' };
Object.assign(reason, { max_symbol_exposure_exceeded: 'Esposizione massima per simbolo superata', symbol_exposure_limit_invalid: 'Limite di esposizione per simbolo da verificare' });
Object.assign(reason, { risk_configuration_invalid: 'Configurazione dei limiti economici da verificare', risk_snapshot_unavailable: 'Dati economici aggiornati del follower non disponibili', risk_master_snapshot_unavailable: 'Dati economici aggiornati del master non disponibili', risk_currency_conversion_unavailable: 'Conversione tra le valute dei conti non disponibile', risk_equity_non_positive: 'Equity non positiva: dimensionamento sospeso', risk_symbol_economics_unavailable: 'Valutazione economica verificata dello strumento non disponibile', risk_stop_loss_required: 'Stop loss richiesto sull’operazione master', risk_stop_loss_invalid: 'Stop loss dell’operazione master non valido', min_free_margin_breached: 'Margine libero inferiore al minimo configurato', min_margin_level_breached: 'Livello di margine inferiore al minimo configurato', max_floating_loss_exceeded: 'Perdita flottante oltre il limite configurato', max_trade_risk_exceeded: 'Rischio stimato per operazione oltre il limite configurato', source_snapshot_unavailable: 'Dati aggiornati del conto master non disponibili' });
Object.assign(reason, { direction_filtered: 'Direzione esclusa dalla regola', outside_trading_schedule: 'Apertura fuori dalle fasce UTC', opening_policy_invalid: 'Filtri delle aperture non validi: verifica la regola' });
Object.assign(reason, { max_open_positions_exceeded: 'Limite di posizioni contemporanee raggiunto', invalid_position_limit_configuration: 'Limite posizioni non valido: verifica il conto' });
Object.assign(reason, { invalid_sizing_configuration: 'Dimensionamento non valido: verifica la regola', configuration_changed: 'Configurazione cambiata prima dell’invio' });
reason.queue_attempts_exhausted = 'Elaborazione interrotta dopo l’esaurimento dei tentativi. Richiesta verifica tecnica.';
reason.admin_copy_pause = 'Nuove aperture sospese dall’amministrazione';
reason.source_already_closed = 'La posizione master è già stata chiusa';
const recoverablePaperExecution = execution => execution.status === 'failed' && execution.reason === 'queue_attempts_exhausted';
const customerSearchDirty = computed(() => customerSearch.value.trim() !== customerAppliedSearch.value);
const monitoringStatus = { healthy: 'Nessuna anomalia rilevata', attention: 'Richiede attenzione', idle: 'Nessuna connessione attiva' };
const monitoringConnectionStatus = { online: 'Online', waiting: 'In attesa', offline: 'Offline', error: 'Errore', revoked: 'Revocata' };
const monitoringIssues = {
    connection_waiting: 'Collegamento in attesa di attivazione',
    connection_offline: 'Heartbeat assente o collegamento non attivo',
    connection_error: 'Il connettore richiede una verifica',
    terminal_snapshot_missing: 'Dati del terminale non ancora disponibili',
    terminal_continuity_lost: 'Continuità dello storico da verificare',
    terminal_trading_disabled: 'Trading disabilitato nel terminale',
    terminal_broker_disconnected: 'Broker non connesso: controlla la connessione nel terminale',
    terminal_uncertain_commands: 'Comandi MetaTrader con esito da riconciliare',
    terminal_netting_quarantined: 'Posizione netting da verificare prima di nuove aperture',
    ctrader_uncertain_commands: 'Comandi cTrader con esito da riconciliare',
    terminal_pending_stale: 'Comandi MetaTrader in attesa prolungata',
    ctrader_pending_stale: 'Comandi cTrader in attesa prolungata',
    paper_pending_stale: 'Operazioni paper in attesa prolungata',
    paper_failed: 'Operazioni paper con elaborazione interrotta',
    billing_quota_near_limit: 'Quota mensile vicina al limite',
    billing_quota_exhausted: 'Quota mensile esaurita o prenotata',
    billing_renewal_attention: 'Rinnovo dell’abbonamento da verificare',
    billing_renewal_uncertain: 'Esito del rinnovo da verificare',
    billing_renewal_authorization_required: 'Autorizzazione al rinnovo da aggiornare',
};
const monitoringSources = { terminals: 'MT4 / MT5 demo', ctrader: 'cTrader demo', activity: 'Registro operazioni', billing: 'Abbonamento' };
const monitoringQuota = computed(() => monitoring.value?.billing_quota);
const monitoringQuotaLabels = { available: 'Quota disponibile', near_limit: monitoringIssues.billing_quota_near_limit, exhausted: monitoringIssues.billing_quota_exhausted, unlimited: 'Aperture illimitate' };
const renewalNotices = {
    attention: { title: monitoringIssues.billing_renewal_attention, description: 'Lo stato registrato dell’abbonamento richiede una verifica del rinnovo e delle condizioni di pagamento.' },
    uncertain: { title: monitoringIssues.billing_renewal_uncertain, description: 'Un rinnovo ha un esito ancora da verificare. Attendi la riconciliazione o la verifica del pagamento originale prima di avviare un nuovo acquisto.' },
    authorization_required: { title: monitoringIssues.billing_renewal_authorization_required, description: 'L’autorizzazione registrata per il rinnovo automatico è scaduta. Verifica le condizioni dell’abbonamento prima di procedere.' },
};
const billingRenewalNotice = computed(() => renewalNotices[billing.value.renewal?.state] || null);
const monitoringRenewalNotice = computed(() => renewalNotices[monitoring.value?.billing_renewal?.state] || null);
const monitoringLatencyPanels = computed(() => [
    {
        key: 'terminals', title: 'Tempi misurati MT4 / MT5', tableLabel: 'Tempi di consegna MetaTrader', sample: monitoring.value?.latency,
        rows: [
            { key: 'queue_wait', name: 'Attesa in coda', description: 'Dalla creazione del comando alla preparazione dell’invio dal server.' },
            { key: 'confirmation', name: 'Conferma dal terminale', description: 'Dalla preparazione dell’invio dal server alla conferma ricevuta.' },
            { key: 'total', name: 'Tempo complessivo', description: 'Dalla creazione del comando alla conferma ricevuta.' },
        ],
        note: 'Sono misure registrate dal server: non rappresentano il solo tempo di esecuzione del broker.',
    },
    {
        key: 'ctrader', title: 'Tempi misurati cTrader', tableLabel: 'Tempi di copia cTrader', sample: monitoring.value?.ctrader_latency,
        rows: [
            { key: 'queue_wait', name: 'Preparazione', description: 'Dalla presa in carico del comando alla predisposizione dell’invio.' },
            { key: 'confirmation', name: 'Conferma', description: 'Dalla predisposizione dell’invio alla conferma o riconciliazione verificata.' },
            { key: 'total', name: 'Tempo complessivo', description: 'Dalla presa in carico del comando alla conferma verificata.' },
        ],
        note: 'Tempi del server: comprendono le attese interne, i limiti API e la riconciliazione. La predisposizione non prova l’invio al broker. Non includono il ritardo precedente all’osservazione della variazione sul master e non misurano la sola esecuzione del broker.',
    },
].map(panel => ({ ...panel, rows: panel.rows.map(row => ({ ...row, values: panel.sample?.[row.key] })) })));
const monitoringTone = status => ['online', 'healthy'].includes(status) ? 'enabled' : ['error', 'offline', 'attention', 'critical'].includes(status) ? 'rejected' : 'disabled';
const monitoringIssueLabel = code => monitoringIssues[code] || 'Verifica richiesta sul collegamento';
const monitoringDestination = source => ['terminals', 'ctrader', 'billing'].includes(source) ? source : 'activity';
const monitoringIssueConnection = issue => issue.entity_id ? monitoring.value?.connections.find(connection => connection.key === `${issue.source === 'terminals' ? 'terminal' : 'ctrader'}:${issue.entity_id}`)?.name : null;
const canEnableAlertEmail = computed(() => !!alertPreferences.value?.email_available && !!user.value?.email_verified_at);
let timer, pendingEvent, lastFocus;
const drawer = ref(null);
watch(panel, async (value, previous) => {
    if (previous === 'terminal-token' && value !== 'terminal-token') terminalToken.value = '';
    if (previous === 'rule' && value !== 'rule') clearRuleTemplates();
    if (previous === 'rule' && value !== 'rule') clearRulePreview();
    document.body.style.overflow = value ? 'hidden' : '';
    if (value) {
        lastFocus = document.activeElement;
        await nextTick();
        (drawer.value?.querySelector('input, select, button') || drawer.value)?.focus();
    } else { await nextTick(); lastFocus?.focus(); }
});
watch(page, () => { terminalToken.value = ''; cancelSubscriptionConfirmation.value = false; if (panel.value === 'terminal-token') panel.value = null; });
watch(billingProvider, () => { recurringConsents.clear(); });
watch(user, value => { if (!value) { terminalToken.value = ''; panel.value = null; checkoutRequests.clear(); recurringConsents.clear(); billing.value = { configured: false, stripe_mode: 'test', plans: [], entitlement: null, subscription: null, invoices: [] }; billingLoaded.value = false; billingPlans.value = []; billingPlansLoaded.value = false; billingProviders.value = []; billingProvidersLoaded.value = false; cancelSubscriptionConfirmation.value = false; } });
watch(page, (value, previous) => { if (previous === 'security' && value !== 'security') clearAccountSecrets(); });
watch(page, (value, previous) => { if (previous === 'reports' && value !== 'reports') { reportRequestVersion++; reportsLoading.value = false; } });
watch(page, (value, previous) => { if (previous === 'setup-guide' && value !== 'setup-guide') { setupRequestVersion++; setupLoading.value = false; } });
watch(page, (value, previous) => { if (previous === 'customers' && value !== 'customers') { customerRequestVersion++; customerDetailVersion++; customerDetail.value = null; customerPauseReason.value = ''; } });
watch(() => reportFilters.source, () => { reportFilters.status = ''; });
watch(user, value => { if (!value) { clearAccountSecrets(); securityLoaded.value = false; auth.password = ''; auth.password_confirmation = ''; } });
watch(user, value => { if (!value) { monitoring.value = null; monitoringFailed.value = false; } });
watch(() => user.value?.admin_copy_paused, value => { if (value && panel.value === 'event') panel.value = null; });
watch(() => `${user.value?.id || ''}:${user.value?.is_admin ? 1 : 0}`, () => {
    clearCustomers();
    if (!user.value?.is_admin && page.value === 'customers') page.value = 'cockpit';
});
watch(() => user.value?.id, (value, previous) => {
    if (value !== previous) {
        billingSessionVersion.value++; billingRequestVersion++;
        billing.value = { configured: false, stripe_mode: 'test', plans: [], entitlement: null, subscription: null, invoices: [] };
        billingLoaded.value = false; checkoutRequests.clear(); recurringConsents.clear();
        billingPlans.value = []; billingPlansLoaded.value = false; billingProviders.value = []; billingProvidersLoaded.value = false;
        configurationSessionVersion++; configurationFormVersion++; configurationToggleConflicts.clear();
        clearRuleTemplates();
        clearRulePreview();
        clearRuleSymbolDraft();
        resetAccountRisk(); savedAccountRiskLimits.value = null;
        captureConfiguration(accountConfiguration, null); captureConfiguration(ruleConfiguration, null);
        setupSessionVersion++; setupRequestVersion++; setupGuide.value = null; setupLoading.value = false; setupError.value = ''; setupSource.value = 'paper';
        setupEnvironment.value = 'demo'; ctraderEnvironment.value = 'demo'; ctraderRequestVersion++;
        ctrader.value = { configured: false, environment: 'demo', connection: null, accounts: [], commands: [], copies: [] }; ctraderLoaded.value = false;
        executions.value = []; nextExecutions.value = null;
        alertSessionVersion++;
        operationalAlerts.value = []; nextAlertCursor.value = null; unreadAlertCount.value = 0; alertsLoaded.value = false; alertsFailed.value = false;
        alertNotice.value = ''; alertActionError.value = ''; alertPreferences.value = null; alertPreferencesFailed.value = false; alertPreferencesNotice.value = ''; alertPreferencesError.value = '';
        Object.assign(alertPreferenceDraft, { email_enabled: false, email_min_severity: 'critical' });
        reportSessionVersion++; reportRequestVersion++; reportRows.value = []; nextReportCursor.value = null; reportAppliedFilters.value = null;
        reportsLoaded.value = false; reportsLoading.value = false; reportsFailed.value = false; reportExporting.value = false;
        reportExportsRequestVersion++; reportExportActionVersion++; reportExportRequests.clear(); reportExports.value = [];
        reportExportsLoaded.value = false; reportExportsLoading.value = false; reportExportsFailed.value = false;
        reportExportActionBusy.value = false; reportExportNotice.value = ''; reportExportError.value = '';
        Object.assign(reportExportLimits, { max_rows: 100000, active_per_user: 2, ttl_hours: 24 });
        Object.assign(reportFilters, defaultReportFilters());
    }
});
watch(() => user.value?.id, (value, previous) => { if (value !== previous) economicSessionVersion.value++; }, { flush: 'sync' });
watch(recoveryLogin, () => { challenge.code = ''; challenge.recovery_code = ''; });
watch(useFactorRecovery, () => { factorCode.value = ''; factorRecovery.value = ''; });
watch(passwordUsesRecovery, () => { securityPassword.code = ''; securityPassword.recovery_code = ''; });
watch(() => [panel.value, rule.master_account_id, rule.follower_account_id, user.value?.id, editId.value, ruleMappingFormVersion.value], () => { void loadRuleMappingOptions(); });
watch(rulePreviewFingerprint, () => { invalidateRulePreview(true); }, { flush: 'sync' });
watch(() => [...rule.symbols], () => { for (const canonical of rule.symbols) ensureRuleMappingDraft(canonical); if (!rule.symbols.includes(rulePreviewSymbol.value)) rulePreviewSymbol.value = rule.symbols.find(validSymbolName) || ''; }, { flush: 'sync' });
async function loadRuleMappingOptions() {
    const version = ++ruleMappingRequestVersion;
    ruleMappingOptions.value = null; ruleMappingLoading.value = false; ruleMappingError.value = '';
    for (const canonical of [...new Set([...symbols, ...rule.symbols, ...Object.keys(savedRuleMappings.value)])]) ensureRuleMappingDraft(canonical);
    for (const canonical of Object.keys(ruleMappingDraft)) Object.assign(ruleMappingDraft[canonical], { master: '', follower: '' });
    if (panel.value !== 'rule' || !brokerMappingPair.value || !user.value) return;
    const ownerId = user.value.id, masterId = Number(rule.master_account_id), followerId = Number(rule.follower_account_id), context = configurationContext('rule', editId.value);
    const current = () => version === ruleMappingRequestVersion && context.formCurrent() && user.value?.id === ownerId && Number(rule.master_account_id) === masterId && Number(rule.follower_account_id) === followerId;
    ruleMappingLoading.value = true;
    try {
        const result = await api(`/symbol-mappings?master_account_id=${masterId}&follower_account_id=${followerId}`);
        if (!current()) return;
        if (!result || typeof result.supported !== 'boolean' || !Array.isArray(result.symbols) || result.symbols.some(row => !row || !validSymbolName(row.canonical) || !Array.isArray(row.master_symbols) || !Array.isArray(row.follower_symbols)
            || [...row.master_symbols, ...row.follower_symbols].some(item => !item || !validSymbolName(item.name))
            || (Object.hasOwn(row, 'compatible_pairs') && (!Array.isArray(row.compatible_pairs) || row.compatible_pairs.some(pair => !pair || !validSymbolName(pair.master) || !validSymbolName(pair.follower) || !row.master_symbols.some(item => item.name === pair.master) || !row.follower_symbols.some(item => item.name === pair.follower)))))) throw new Error('Dati dei simboli non disponibili.');
        ruleMappingOptions.value = result;
        if (!result.supported) { ruleMappingError.value = 'Il mapping non è disponibile per questa coppia di conti.'; return; }
        for (const canonical of [...new Set([...rule.symbols, ...Object.keys(savedRuleMappings.value), ...result.symbols.map(item => item.canonical)])].filter(validSymbolName)) {
            ensureRuleMappingDraft(canonical);
            const row = result.symbols.find(item => item.canonical === canonical);
            for (const side of ['master', 'follower']) ruleMappingDraft[canonical][side] = savedRuleMappings.value[canonical]?.[side] || (row?.[`${side}_symbols`].some(symbol => symbol.name === canonical) ? canonical : '');
        }
    } catch (failure) {
        if (!current()) return;
        if (failure.status === 401) user.value = null;
        else ruleMappingError.value = failure.message;
    } finally { if (current()) ruleMappingLoading.value = false; }
}
async function refresh(clearConfigurationConflicts = false) {
    const version = ++overviewRequestVersion, ownerId = user.value?.id, session = configurationSessionVersion;
    const current = () => version === overviewRequestVersion && user.value?.id === ownerId && configurationSessionVersion === session;
    try {
        const snapshot = await api('/overview');
        if (!current()) return false;
        data.value = snapshot; user.value = snapshot.user;
        if (clearConfigurationConflicts) {
            for (const [key, conflict] of configurationToggleConflicts) {
                if (version <= conflict.afterRequest) continue;
                const [type, id] = key.split(':'), item = snapshot[type === 'account' ? 'accounts' : 'rules'].find(item => item.id === Number(id));
                if (conflict.exhausted && item?.config_version === 4294967295) continue;
                configurationToggleConflicts.delete(key);
            }
        }
        return true;
    } catch (failure) { if (current()) throw failure; return false; }
}
async function loadSecurity() { security.value = await api('/security'); securityLoaded.value = true; }
async function loadSetupGuide() {
    if (!user.value || page.value !== 'setup-guide') return;
    if (setupSource.value === 'paper') setupEnvironment.value = 'demo';
    const version = ++setupRequestVersion, session = setupSessionVersion, ownerId = user.value.id, source = setupSource.value, environment = setupEnvironment.value;
    const current = () => version === setupRequestVersion && session === setupSessionVersion && user.value?.id === ownerId && page.value === 'setup-guide' && setupSource.value === source && setupEnvironment.value === environment;
    if (setupGuide.value?.source !== source || (setupGuide.value?.environment || 'demo') !== environment) setupGuide.value = null;
    setupLoading.value = true; setupError.value = '';
    try {
        const snapshot = await api(`/setup-guide?source=${encodeURIComponent(source)}${environment === 'live' ? '&environment=live' : ''}`, 'GET', undefined, current);
        if (!current()) return;
        if (!snapshot || snapshot.source !== source || (snapshot.environment || 'demo') !== environment || !Array.isArray(snapshot.steps)) throw new Error('La guida non è disponibile. Aggiorna per riprovare.');
        setupGuide.value = snapshot;
    } catch (failure) {
        if (!current()) return;
        if (failure.status === 401) user.value = null;
        else setupError.value = 'Aggiornamento della guida non riuscito. Riprova tra poco.';
    } finally { if (current()) setupLoading.value = false; }
}
async function openSetupAction(step) {
    if (!Object.hasOwn(setupStepLabels, step.key) || !Object.hasOwn(setupActions, step.action)) return;
    if (step.action === 'ctrader') ctraderEnvironment.value = setupEnvironment.value;
    await navigate(step.action);
}
async function loadMonitoring() {
    const ownerId = user.value?.id;
    try {
        const snapshot = await api('/monitoring');
        if (user.value?.id === ownerId) { monitoring.value = snapshot; monitoringFailed.value = false; }
    } catch (failure) { monitoringFailed.value = true; throw failure; }
}
async function loadOperationalAlerts(append = false) {
    const version = alertSessionVersion;
    try {
        const result = await api(`/alerts${append && nextAlertCursor.value ? `?cursor=${encodeURIComponent(nextAlertCursor.value)}` : ''}`);
        if (version !== alertSessionVersion || !user.value) return;
        operationalAlerts.value = append ? [...new Map([...operationalAlerts.value, ...result.data].map(item => [item.id, item])).values()] : result.data;
        nextAlertCursor.value = result.next_cursor; unreadAlertCount.value = result.unread_count; alertsLoaded.value = true; alertsFailed.value = false;
    } catch (failure) { if (version === alertSessionVersion) alertsFailed.value = true; throw failure; }
}
async function loadAlertPreferences() {
    const version = alertSessionVersion;
    try {
        const result = await api('/alert-preferences');
        if (version !== alertSessionVersion || !user.value) return;
        alertPreferences.value = result; Object.assign(alertPreferenceDraft, { email_enabled: result.email_enabled, email_min_severity: result.email_min_severity }); alertPreferencesFailed.value = false;
    } catch (failure) { if (version === alertSessionVersion) alertPreferencesFailed.value = true; throw failure; }
}
async function refreshAlertPanels() {
    const results = await Promise.allSettled([loadOperationalAlerts(), loadAlertPreferences()]);
    const unauthorized = results.find(result => result.status === 'rejected' && result.reason.status === 401);
    if (unauthorized) throw unauthorized.reason;
}
async function refreshMonitoringPage() {
    const results = await Promise.allSettled([loadMonitoring(), refreshAlertPanels()]);
    const failure = results.find(result => result.status === 'rejected' && result.reason.status === 401) || (results[0].status === 'rejected' ? results[0] : null);
    if (failure) throw failure.reason;
}
async function followAlertsLink() {
    if (!alertsLinkPending.value || !user.value) return;
    alertsLinkPending.value = false; page.value = 'monitoring'; await refreshMonitoringPage();
}
async function markOperationalAlertRead(alert) {
    await run(async () => {
        const version = alertSessionVersion;
        alertNotice.value = ''; alertActionError.value = '';
        try {
            const result = await api(`/alerts/${alert.id}/read`, 'PATCH', { generation: alert.generation });
            if (version !== alertSessionVersion || !user.value) return;
            operationalAlerts.value = operationalAlerts.value.map(item => item.id === result.alert.id ? result.alert : item); unreadAlertCount.value = result.unread_count;
            alertNotice.value = 'Notifica segnata come letta. Lo stato della segnalazione non cambia.';
        } catch (failure) {
            if (version !== alertSessionVersion) return;
            if (failure.status === 401) throw failure;
            if (failure.status === 409) {
                alertNotice.value = 'La segnalazione è cambiata. Controlla la nuova notifica prima di segnarla come letta.';
                try { await loadOperationalAlerts(); } catch (refreshFailure) { if (refreshFailure.status === 401) throw refreshFailure; }
            } else alertActionError.value = failure.message;
        }
    });
}
async function saveAlertPreferences() {
    await run(async () => {
        const version = alertSessionVersion;
        alertPreferencesNotice.value = ''; alertPreferencesError.value = '';
        try {
            const result = await api('/alert-preferences', 'PATCH', { email_enabled: alertPreferenceDraft.email_enabled, email_min_severity: alertPreferenceDraft.email_min_severity });
            if (version !== alertSessionVersion || !user.value) return;
            alertPreferences.value = result; Object.assign(alertPreferenceDraft, { email_enabled: result.email_enabled, email_min_severity: result.email_min_severity });
            alertPreferencesNotice.value = result.email_enabled ? 'Preferenza email salvata per le nuove segnalazioni.' : 'Invio delle email operative disattivato.';
        } catch (failure) { if (version === alertSessionVersion) { if (failure.status === 401) throw failure; alertPreferencesError.value = failure.message; } }
    });
}
function clearAccountSecrets() {
    enrollment.value = null; recoveryCodes.value = []; enrollmentCode.value = '';
    factorPassword.value = ''; factorCode.value = ''; factorRecovery.value = '';
    Object.assign(securityPassword, { current_password: '', password: '', password_confirmation: '', code: '', recovery_code: '' });
}
function showLogin() {
    authMode.value = 'login'; register.value = false; auth.password = ''; auth.password_confirmation = '';
    reset.token = ''; reset.password = ''; reset.password_confirmation = ''; challenge.code = ''; challenge.recovery_code = '';
    error.value = ''; authNotice.value = '';
}
async function verifyPendingEmail() {
    if (!verificationLink.value || !user.value) return;
    const path = verificationLink.value; verificationLink.value = '';
    const response = await fetch(path, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
    const result = await response.json();
    if (!response.ok) { const failure = new Error(result.message || 'Link di verifica non valido o scaduto. Richiedi una nuova email.'); failure.status = response.status; throw failure; }
    await refresh(); await loadSecurity(); page.value = 'security'; authNotice.value = '';
    success.value = 'Indirizzo email confermato.';
}
async function completeSignIn() {
    authMode.value = 'login'; recoveryLogin.value = false; challenge.code = ''; challenge.recovery_code = '';
    await refresh(); await loadActivity(); await verifyPendingEmail(); await followAlertsLink();
}
async function submitChallenge() {
    await run(async () => {
        try { await api('/two-factor/challenge', 'POST', recoveryLogin.value ? { recovery_code: challenge.recovery_code } : { code: challenge.code }); }
        catch (failure) { if (failure.status === 401) authMode.value = 'login'; throw failure; }
        finally { challenge.code = ''; challenge.recovery_code = ''; }
        await completeSignIn();
    });
}
async function cancelChallenge() { await run(async () => { await api('/two-factor/challenge', 'DELETE'); showLogin(); }); }
async function forgotPassword() {
    await run(async () => { const result = await api('/forgot-password', 'POST', { email: auth.email }); authNotice.value = result.message || 'Se l’indirizzo è registrato, riceverai un link per impostare una nuova password.'; });
}
async function resetPassword() {
    await run(async () => {
        try { await api('/reset-password', 'POST', reset); }
        finally { reset.password = ''; reset.password_confirmation = ''; }
        showLogin(); auth.email = reset.email; authNotice.value = 'Password aggiornata. Accedi con la nuova password; il secondo fattore resta necessario se era attivo.';
    });
}
async function resendVerification() {
    await run(async () => { await api('/email/verification-notification', 'POST'); }, 'Richiesta di verifica ricevuta. Controlla la tua casella email.');
}
async function beginEnrollment() {
    await run(async () => {
        recoveryCodes.value = [];
        try { enrollment.value = await api('/security/two-factor/setup', 'POST', { current_password: factorPassword.value }); }
        finally { factorPassword.value = ''; }
    });
}
async function confirmEnrollment() {
    await run(async () => {
        let result;
        try { result = await api('/security/two-factor/confirm', 'POST', { code: enrollmentCode.value }); }
        finally { enrollmentCode.value = ''; }
        enrollment.value = null; recoveryCodes.value = result.recovery_codes || []; await loadSecurity();
    }, 'Autenticazione a due fattori attivata. Conserva ora i codici di recupero.');
}
async function manageTwoFactor(action) {
    await run(async () => {
        let result;
        const proof = useFactorRecovery.value ? { recovery_code: factorRecovery.value } : { code: factorCode.value };
        try { result = await api(action === 'disable' ? '/security/two-factor' : '/security/two-factor/recovery-codes', action === 'disable' ? 'DELETE' : 'POST', { current_password: factorPassword.value, ...proof }); }
        finally { factorPassword.value = ''; factorCode.value = ''; factorRecovery.value = ''; }
        recoveryCodes.value = action === 'disable' ? [] : result.recovery_codes || []; await loadSecurity();
    }, action === 'disable' ? 'Autenticazione a due fattori disattivata.' : 'Nuovi codici creati. I precedenti non sono più utilizzabili.');
}
async function changePassword() {
    await run(async () => {
        const { current_password, password, password_confirmation } = securityPassword;
        const proof = security.value.two_factor_enabled ? passwordUsesRecovery.value ? { recovery_code: securityPassword.recovery_code } : { code: securityPassword.code } : {};
        try { await api('/security/password', 'PATCH', { current_password, password, password_confirmation, ...proof }); }
        finally { Object.assign(securityPassword, { current_password: '', password: '', password_confirmation: '', code: '', recovery_code: '' }); }
        await refresh();
    }, 'Password aggiornata. Le altre sessioni richiederanno un nuovo accesso.');
}
async function copyEnrollmentKey() {
    if (!enrollment.value?.secret) return;
    try { await navigator.clipboard.writeText(enrollment.value.secret); success.value = 'Chiave copiata. Incollala soltanto nella tua app di autenticazione.'; }
    catch { error.value = 'Copia la chiave selezionandola nel campo.'; }
}
async function loadCtrader() {
    const version = ++ctraderRequestVersion, ownerId = user.value?.id, session = configurationSessionVersion, environment = ctraderEnvironment.value;
    const current = () => version === ctraderRequestVersion && ownerId === user.value?.id && session === configurationSessionVersion && environment === ctraderEnvironment.value && page.value === 'ctrader';
    try {
        const snapshot = await api(`/ctrader/status${environment === 'live' ? '?environment=live' : ''}`, 'GET', undefined, current);
        if (!current()) return false;
        if ((snapshot.environment || 'demo') !== environment) throw new Error('Lo stato del collegamento non corrisponde all’ambiente selezionato.');
        ctrader.value = snapshot; ctraderLoaded.value = true;
    } catch (failure) { if (!current()) return false; throw failure; }
}
async function changeCtraderEnvironment() {
    ctraderRequestVersion++; ctraderLoaded.value = false;
    ctrader.value = { configured: false, environment: ctraderEnvironment.value, connection: null, accounts: [], commands: [], copies: [] };
    await run(() => loadCtrader());
}
async function loadTerminals() { terminals.value = await api('/terminals'); terminalsLoaded.value = true; }
async function loadBilling() {
    const ownerId = user.value?.id, session = billingSessionVersion.value, version = ++billingRequestVersion;
    const current = () => user.value?.id === ownerId && billingSessionVersion.value === session && version === billingRequestVersion;
    const previousPending = billing.value.pending_checkout;
    let snapshot;
    try { snapshot = await api('/billing', 'GET', undefined, current); }
    catch (failure) { if (!current()) return false; throw failure; }
    if (!current()) return false;
    billing.value = snapshot; billingLoaded.value = true;
    const pending = billing.value.pending_checkout;
    if (pending && ['creating', 'open', 'completed'].includes(pending.status) && pending.idempotency_key) {
        billingProvider.value = pending.provider || 'stripe';
        checkoutRequests.set(requestKey(pending.provider || 'stripe', pending.plan_id), pending.idempotency_key);
    } else if (!availableProviders.value.some(provider => provider.code === billingProvider.value)) billingProvider.value = availableProviders.value[0]?.code || '';
    if (pending && ['expired', 'failed'].includes(pending.status)) checkoutRequests.delete(requestKey(pending.provider || 'stripe', pending.plan_id));
    if (previousPending && !pending && canSubscribe.value) checkoutRequests.delete(requestKey(previousPending.provider || 'stripe', previousPending.plan_id));
}
function billingContextCurrent(context) { return page.value === 'billing' && context.ownerId === user.value?.id && context.sessionVersion === billingSessionVersion.value; }
function expireBillingSession(context) { if (billingContextCurrent(context)) user.value = null; }
function customerBillingContextCurrent(context) { return page.value === 'customers' && user.value?.is_admin && user.value?.id === context.ownerId && customerSessionVersion === context.sessionVersion && customerDetail.value?.customer.id === context.customerId; }
function expireCustomerBillingSession(context) { if (customerBillingContextCurrent(context)) user.value = null; }
function revokeCustomerBillingRights(context) { if (customerBillingContextCurrent(context)) { user.value = { ...user.value, is_admin: false }; clearCustomers(); } }
async function loadBillingProviders() { if (!user.value?.is_admin) return; billingProviders.value = (await api('/admin/billing-providers')).providers; billingProvidersLoaded.value = true; }
async function loadBillingPlans() { if (!user.value?.is_admin) return; billingPlans.value = (await api('/admin/billing-plans')).plans; billingPlansLoaded.value = true; await loadBillingProviders(); }
async function toggleBillingProvider(provider) {
    if (!user.value?.is_admin) return;
    await run(async () => { await api(`/admin/billing-providers/${provider.code}`, 'PATCH', { enabled: !provider.enabled }); await loadBillingProviders(); billingLoaded.value = false; }, 'Disponibilità del provider aggiornata. I nuovi checkout seguiranno questa impostazione.');
}
function safeHostedUrl(value, host) {
    try { const url = new URL(value); return url.protocol === 'https:' && url.hostname === host && !url.username && !url.password && !url.port ? url.href : null; }
    catch { return null; }
}
function invoiceUrl(value, provider = 'stripe') { return provider === 'stripe' ? safeHostedUrl(value, 'invoice.stripe.com') || safeHostedUrl(value, 'pay.stripe.com') : null; }
function checkoutUrl(value, provider) {
    if (provider.code === 'stripe') return safeHostedUrl(value, 'checkout.stripe.com');
    if (provider.code === 'paypal') return safeHostedUrl(value, provider.mode === 'live' ? 'www.paypal.com' : 'www.sandbox.paypal.com');
    if (provider.code === 'bancasella') {
        const url = safeHostedUrl(value, provider.mode === 'live' ? 'web.axerve.com' : 'sandbox-web.axerve.com');
        return url && new URL(url).pathname.startsWith('/orchestra/checkout/') ? url : null;
    }
    return null;
}
function planSupportsProvider(plan, code) { return Array.isArray(plan.supported_providers) ? plan.supported_providers.includes(code) : code === 'stripe'; }
function pendingBlocksPlan(plan) {
    const change = billing.value.plan_changes?.find(item => ['submitting', 'awaiting_payment', 'scheduled', 'awaiting_checkout', 'unknown'].includes(item.status));
    if (change && !(change.replacement && ['scheduled', 'awaiting_checkout'].includes(change.status) && Date.parse(change.effective_at) <= Date.now() && change.target_plan?.id === plan.id && change.provider === billingProvider.value)) return true;
    const pending = billing.value.pending_checkout;
    return !!pending && ['creating', 'open', 'completed'].includes(pending.status) && (pending.status === 'completed' || pending.plan_id !== plan.id || (pending.provider || 'stripe') !== billingProvider.value);
}
function consentSignature(plan) { return `${billingProvider.value}:${plan.id}:${plan.monthly_price_cents}:${plan.currency}`; }
function hasRecurringConsent(plan) { return recurringConsents.get(plan.id) === consentSignature(plan); }
function setRecurringConsent(plan, checked) { if (checked) recurringConsents.set(plan.id, consentSignature(plan)); else recurringConsents.delete(plan.id); }
async function checkout(plan) {
    if (!selectedProvider.value?.available || !planSupportsProvider(plan, billingProvider.value) || plan.code === 'free' || !canSubscribe.value || pendingBlocksPlan(plan) || busy.value || (billingProvider.value === 'bancasella' && !hasRecurringConsent(plan))) return;
    await run(async () => {
        const provider = selectedProvider.value;
        const key = requestKey(provider.code, plan.id);
        if (!checkoutRequests.has(key)) checkoutRequests.set(key, crypto.randomUUID());
        const body = { plan_id: plan.id, provider: provider.code, idempotency_key: checkoutRequests.get(key), ...(provider.code === 'bancasella' ? { consent_recurring: true, consent_amount_cents: Number(plan.monthly_price_cents), consent_currency: plan.currency } : {}) };
        let result;
        try { result = await api('/billing/checkout', 'POST', body); }
        catch (exception) {
            if (provider.code === 'bancasella' && exception.status === 409) {
                recurringConsents.delete(plan.id);
                try { await loadBilling(); } catch { /* The original checkout failure stays visible. */ }
            }
            throw exception;
        }
        const url = checkoutUrl(result?.url, provider);
        if (!url) throw new Error('Il collegamento al pagamento non è valido. Riprova o contatta l’assistenza.');
        window.location.assign(url);
    });
}
async function openBillingPortal() {
    if (!billing.value.subscription || subscriptionProvider.value !== 'stripe' || !subscriptionGateway.value?.configured || busy.value) return;
    await run(async () => {
        const result = await api('/billing/portal', 'POST');
        const url = safeHostedUrl(result?.url, 'billing.stripe.com');
        if (!url) throw new Error('Il collegamento alla gestione dell’abbonamento non è valido.');
        window.location.assign(url);
    });
}
async function cancelBillingSubscription() {
    if (!cancelSubscriptionConfirmation.value || !billing.value.subscription || !subscriptionGateway.value?.capabilities?.cancel || busy.value) return;
    await run(async () => { await api('/billing/subscription/cancel', 'POST'); cancelSubscriptionConfirmation.value = false; await loadBilling(); }, 'Disdetta richiesta. La copertura già pagata resta valida fino alla scadenza indicata.');
}
function priceInCents(value) {
    const match = String(value).trim().match(/^(\d{1,7})(?:[.,](\d{1,2}))?$/);
    if (!match) throw new Error('Inserisci un prezzo con al massimo due decimali.');
    return Number(match[1]) * 100 + Number((match[2] || '').padEnd(2, '0'));
}
async function saveBillingPlan() {
    if (!user.value?.is_admin) return;
    await run(async () => {
        const free = billingPlan.code === 'free';
        const body = { code: billingPlan.code, name: billingPlan.name, currency: billingPlan.currency, monthly_price_cents: free ? 0 : priceInCents(billingPlan.monthlyPrice), max_copy_pairs: Number(billingPlan.maxPairs), monthly_trade_limit: billingPlan.unlimited ? null : Number(billingPlan.monthlyTrades), active: billingPlan.active, stripe_price_id: free ? null : billingPlan.stripePrice || null, paypal_plan_id: free ? null : billingPlan.paypalPlan || null, bancasella_enabled: !free && billingPlan.bancasellaEnabled };
        await api(editId.value ? `/admin/billing-plans/${editId.value}` : '/admin/billing-plans', editId.value ? 'PATCH' : 'POST', body);
        panel.value = null; await loadBillingPlans();
        billingLoaded.value = false;
    }, 'Piano salvato. Gli abbonamenti già attivati conservano i limiti concordati.');
}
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
function connectCtrader() { if (ctrader.value.configured && !busy.value && (ctraderEnvironment.value === 'demo' || tradingLiveEnabled.value)) window.location.assign(`/api/v1/ctrader/connect${ctraderEnvironment.value === 'live' ? '?environment=live' : ''}`); }
function ctraderActionContext() {
    const ownerId = user.value?.id, session = configurationSessionVersion, environment = ctraderEnvironment.value;
    return { environment, current: () => ownerId === user.value?.id && session === configurationSessionVersion && environment === ctraderEnvironment.value && page.value === 'ctrader' };
}
async function mutateCtrader(path, method, body, message, overview = true) {
    const context = ctraderActionContext();
    await run(async () => {
        try {
            await api(path, method, body, context.current);
            if (!context.current()) return false;
            if (overview) await refresh();
            if (!context.current()) return false;
            await loadCtrader();
            return context.current();
        } catch (failure) { if (!context.current()) return false; throw failure; }
    }, message);
}
async function syncCtrader() {
    if (ctraderEnvironment.value === 'live' && !tradingLiveEnabled.value) return;
    await mutateCtrader('/ctrader/sync', 'POST', ctraderEnvironment.value === 'live' ? { environment: 'live' } : undefined, 'Conti e specifiche sincronizzati. Configura una regola per avviare la copia.');
}
async function disconnectCtrader() {
    if (!window.confirm(`Disconnettere cTrader ${ctraderEnvironment.value}? Le posizioni già aperte non verranno chiuse e non potranno più essere gestite da Duplikat fino a una nuova autorizzazione.`)) return;
    await mutateCtrader('/ctrader/connection', 'DELETE', ctraderEnvironment.value === 'live' ? { environment: 'live' } : undefined, 'Collegamento cTrader rimosso. Le posizioni presenti sul broker non sono state chiuse.');
}
async function retryCtraderCommand(command) {
    await mutateCtrader(`/ctrader/commands/${command.id}/retry`, 'POST', undefined, 'Rivalutazione abilitata. Il prossimo ciclo userà lo stato corrente della posizione, senza reinviare il vecchio comando.', false);
}
function reportQuery(filters, cursor = null) {
    const query = new URLSearchParams({ source: filters.source, date_from: filters.date_from, date_to: filters.date_to });
    if (filters.status) query.set('status', filters.status);
    const normalized = canonicalReportFilters(filters);
    for (const key of ['account_id', 'rule_id', 'source_symbol']) if (normalized[key] != null) query.set(key, normalized[key]);
    if (cursor) query.set('cursor', cursor);
    return query.toString();
}
async function loadReports(append = false) {
    if (reportFilterError.value) return;
    if (append && (!nextReportCursor.value || reportFiltersDirty.value)) return;
    const filters = append ? { ...reportAppliedFilters.value } : { ...reportFilters };
    const cursor = append ? nextReportCursor.value : null, version = ++reportRequestVersion, session = reportSessionVersion, ownerId = user.value?.id;
    const current = () => version === reportRequestVersion && session === reportSessionVersion && user.value?.id === ownerId && page.value === 'reports';
    reportsLoading.value = true; reportsFailed.value = false;
    if (!append) nextReportCursor.value = null;
    try {
        const result = await api(`/execution-reports?${reportQuery(filters, cursor)}`);
        if (!current()) return;
        reportRows.value = append ? [...new Map([...reportRows.value, ...result.data].map(row => [row.id, row])).values()] : result.data;
        reportAppliedFilters.value = { ...result.filters }; nextReportCursor.value = result.next_cursor;
        reportStatusSets[result.filters.source] = result.statuses; reportExportLimit.value = result.export_limit; reportsLoaded.value = true;
    } catch (failure) {
        if (session === reportSessionVersion && user.value?.id === ownerId && failure.status === 401) { user.value = null; throw failure; }
        if (current()) { reportsFailed.value = true; throw failure; }
    } finally { if (current()) reportsLoading.value = false; }
}
async function exportReports() {
    if (!reportsLoaded.value || reportsFailed.value || reportFiltersDirty.value || !reportAppliedFilters.value) return;
    const filters = { ...reportAppliedFilters.value }, session = reportSessionVersion, ownerId = user.value?.id, version = reportRequestVersion;
    reportExporting.value = true;
    try {
        const file = await download(`/execution-reports/export?${reportQuery(filters)}`, `duplikat-${filters.source}-${filters.date_from}-${filters.date_to}.csv`);
        if (session !== reportSessionVersion || user.value?.id !== ownerId || version !== reportRequestVersion || page.value !== 'reports') return;
        saveCsvDownload(file);
    } finally { if (session === reportSessionVersion) reportExporting.value = false; }
}
function saveCsvDownload(file) {
    const url = URL.createObjectURL(file.blob), anchor = document.createElement('a');
    try { anchor.href = url; anchor.download = file.filename; document.body.appendChild(anchor); anchor.click(); }
    finally { anchor.remove(); URL.revokeObjectURL(url); }
}
const reportExportStatus = item => Date.parse(item.expires_at) <= Date.now() ? 'expired' : item.status;
const reportExportStatusLabel = item => ({ pending: 'In coda', processing: 'Preparazione', ready: 'Pronto', failed: 'Non riuscito', cancelled: 'Annullato', expired: 'Scaduto' }[reportExportStatus(item)] || 'Da verificare');
const reportExportFailure = item => ({ row_limit_exceeded: 'Sono state superate le righe consentite. Restringi i filtri e prepara un nuovo file.', byte_limit_exceeded: 'Il file supera la dimensione consentita. Restringi i filtri e riprova.', storage_unavailable: 'Il file non è disponibile. Puoi richiedere una nuova preparazione.', generation_timeout: 'La preparazione ha superato il tempo disponibile. Restringi i filtri e riprova.' }[item.error_code] || 'La preparazione non è riuscita. Puoi richiedere un nuovo file.');
const reportExportReady = item => reportExportStatus(item) === 'ready' && Number.isFinite(Date.parse(item.expires_at)) && Date.parse(item.expires_at) > Date.now();
const reportExportCancellable = item => ['pending', 'processing'].includes(reportExportStatus(item));
function mergeReportExport(item) {
    reportExports.value = [item, ...reportExports.value.filter(row => row.id !== item.id)].sort((a, b) => b.id - a.id).slice(0, 20);
    reportExportsLoaded.value = true;
}
async function loadReportExports() {
    if (!user.value) return;
    const version = ++reportExportsRequestVersion, session = reportSessionVersion, ownerId = user.value.id;
    const current = () => version === reportExportsRequestVersion && session === reportSessionVersion && user.value?.id === ownerId && page.value === 'reports';
    reportExportsLoading.value = true;
    try {
        const result = await api('/report-exports');
        if (!current()) return;
        reportExports.value = result.data.slice(0, 20); reportExportsLoaded.value = true; reportExportsFailed.value = false;
        for (const [key, maximum] of Object.entries({ max_rows: 100000, active_per_user: 2, ttl_hours: 24 })) {
            if (Number.isInteger(result.limits?.[key]) && result.limits[key] > 0) reportExportLimits[key] = Math.min(maximum, result.limits[key]);
        }
    } catch (failure) {
        if (!current()) return;
        if (failure.status === 401) user.value = null;
        else reportExportsFailed.value = true;
    } finally { if (version === reportExportsRequestVersion && session === reportSessionVersion && user.value?.id === ownerId) reportExportsLoading.value = false; }
}
async function createReportExport() {
    if (busy.value || reportExportActionBusy.value || !reportsLoaded.value || reportsFailed.value || reportFiltersDirty.value || !reportAppliedFilters.value || !user.value) return;
    const filters = canonicalReportFilters(reportAppliedFilters.value);
    const key = JSON.stringify(filters), session = reportSessionVersion, ownerId = user.value.id, version = ++reportExportActionVersion;
    const current = () => version === reportExportActionVersion && session === reportSessionVersion && user.value?.id === ownerId && page.value === 'reports';
    if (!reportExportRequests.has(key)) reportExportRequests.set(key, crypto.randomUUID());
    reportExportsRequestVersion++; reportExportsLoading.value = false; reportExportActionBusy.value = true; reportExportNotice.value = ''; reportExportError.value = '';
    try {
        const result = await api('/report-exports', 'POST', { ...filters, idempotency_key: reportExportRequests.get(key) });
        if (!current()) return;
        if (!Number.isInteger(result?.export?.id)) throw new Error('Il server non ha confermato la richiesta. Riprova con gli stessi filtri.');
        reportExportRequests.delete(key); mergeReportExport(result.export);
        reportExportNotice.value = result.replayed ? 'Esportazione già registrata. Controlla lo stato prima di scaricarla.' : 'Preparazione richiesta. Aggiorna lo stato per verificare quando il file è pronto.';
    } catch (failure) {
        if (!current()) return;
        if (failure.status === 401) { user.value = null; return; }
        if (failure.status >= 400 && failure.status < 500) reportExportRequests.delete(key);
        reportExportError.value = failure.message;
    } finally { if (version === reportExportActionVersion && session === reportSessionVersion && user.value?.id === ownerId) reportExportActionBusy.value = false; }
}
async function downloadReportExport(item) {
    if (busy.value || reportExportActionBusy.value || !reportExportReady(item) || !user.value) return;
    const session = reportSessionVersion, ownerId = user.value.id, version = ++reportExportActionVersion;
    const current = () => version === reportExportActionVersion && session === reportSessionVersion && user.value?.id === ownerId && page.value === 'reports';
    reportExportActionBusy.value = true; reportExportNotice.value = ''; reportExportError.value = '';
    try {
        const filters = item.filters;
        const file = await download(`/report-exports/${item.id}/download`, `duplikat-${filters.source}-${filters.date_from}-${filters.date_to}.csv`);
        if (!current()) return;
        saveCsvDownload(file); reportExportNotice.value = 'File CSV pronto per il download.';
    } catch (failure) {
        if (!current()) return;
        if (failure.status === 401) { user.value = null; return; }
        reportExportError.value = failure.message;
        if ([404, 409, 410].includes(failure.status)) await loadReportExports();
    } finally { if (version === reportExportActionVersion && session === reportSessionVersion && user.value?.id === ownerId) reportExportActionBusy.value = false; }
}
async function cancelReportExport(item) {
    if (busy.value || reportExportActionBusy.value || !reportExportCancellable(item) || !user.value) return;
    if (!window.confirm('Annullare la preparazione di questo CSV? Potrai richiedere un nuovo file con i filtri desiderati.')) return;
    const session = reportSessionVersion, ownerId = user.value.id, version = ++reportExportActionVersion;
    const current = () => version === reportExportActionVersion && session === reportSessionVersion && user.value?.id === ownerId && page.value === 'reports';
    reportExportsRequestVersion++; reportExportsLoading.value = false; reportExportActionBusy.value = true; reportExportNotice.value = ''; reportExportError.value = '';
    try {
        const result = await api(`/report-exports/${item.id}/cancel`, 'POST');
        if (!current()) return;
        if (!Number.isInteger(result?.export?.id)) throw new Error('Il server non ha confermato lo stato. Aggiorna le esportazioni.');
        mergeReportExport(result.export); reportExportNotice.value = result.export.status === 'cancelled' ? 'Preparazione annullata.' : 'La richiesta ha già un esito. Lo stato è stato aggiornato.';
    } catch (failure) {
        if (!current()) return;
        if (failure.status === 401) { user.value = null; return; }
        reportExportError.value = failure.message;
        if (failure.status === 409) await loadReportExports();
    } finally { if (version === reportExportActionVersion && session === reportSessionVersion && user.value?.id === ownerId) reportExportActionBusy.value = false; }
}
async function loadActivity(append = false) {
    const result = await api(`/executions${append && nextExecutions.value ? `?cursor=${encodeURIComponent(nextExecutions.value)}` : ''}`);
    executions.value = append ? [...executions.value, ...result.data] : result.data; nextExecutions.value = result.next_cursor;
}
function clearCustomers() {
    customerSessionVersion++; customerRequestVersion++; customerDetailVersion++;
    customers.value = []; nextCustomerCursor.value = null; customersLoaded.value = false; customersFailed.value = false;
    customerSearch.value = ''; customerAppliedSearch.value = ''; customerDetail.value = null; customerDetailFailed.value = false; customerPauseReason.value = '';
}
async function customerFailure(failure) {
    if (failure.status === 401) user.value = null;
    if (failure.status === 403) {
        clearCustomers(); page.value = 'cockpit';
        await refresh();
        if (user.value?.is_admin && user.value?.email_verified_at) user.value = { ...user.value, is_admin: false };
    }
    throw failure;
}
async function loadCustomers(append = false) {
    if (!user.value?.is_admin || (append && (!nextCustomerCursor.value || customerSearchDirty.value))) return;
    const q = append ? customerAppliedSearch.value : customerSearch.value.trim();
    const version = ++customerRequestVersion, session = customerSessionVersion, ownerId = user.value.id;
    const current = () => version === customerRequestVersion && session === customerSessionVersion && user.value?.id === ownerId && user.value?.is_admin && page.value === 'customers';
    const parameters = new URLSearchParams();
    if (q) parameters.set('q', q);
    if (append) parameters.set('cursor', nextCustomerCursor.value);
    try {
        const result = await api(`/admin/customers${parameters.size ? `?${parameters}` : ''}`);
        if (!current()) return;
        customers.value = append ? [...new Map([...customers.value, ...result.data].map(item => [item.id, item])).values()] : result.data;
        nextCustomerCursor.value = result.next_cursor; customerAppliedSearch.value = result.q || ''; customersLoaded.value = true; customersFailed.value = false;
        if (!append) { customerDetailVersion++; customerDetail.value = null; customerPauseReason.value = ''; }
    } catch (failure) { if (current()) { customersFailed.value = true; await customerFailure(failure); } }
}
async function loadCustomer(id) {
    if (!user.value?.is_admin) return;
    const version = ++customerDetailVersion, session = customerSessionVersion, ownerId = user.value.id;
    const current = () => version === customerDetailVersion && session === customerSessionVersion && user.value?.id === ownerId && user.value?.is_admin && page.value === 'customers';
    customerDetail.value = null; customerDetailFailed.value = false; customerPauseReason.value = '';
    try {
        const result = await api(`/admin/customers/${id}`);
        if (current()) {
            customerDetail.value = result;
            await nextTick();
            if (current()) { customerDetailPanel.value?.scrollIntoView({ block: 'start' }); customerDetailPanel.value?.focus({ preventScroll: true }); }
        }
    } catch (failure) { if (current()) { customerDetailFailed.value = true; await customerFailure(failure); } }
}
async function toggleCustomerPause() {
    if (busy.value || !user.value?.is_admin || !customerDetail.value) return;
    const customer = customerDetail.value.customer, paused = !customer.admin_copy_paused, session = customerSessionVersion;
    const reason = customerPauseReason.value.trim();
    if (paused && reason.length < 3) return;
    if (!window.confirm(paused ? `Sospendere le nuove aperture di ${customer.name}? Chiusure e protezioni restano consentite. Le richieste già inviate possono ancora essere eseguite.` : `Rimuovere la pausa amministrativa di ${customer.name}? La pausa personale del cliente rimane invariata.`)) return;
    await run(async () => {
        try {
            const result = await api(`/admin/customers/${customer.id}/copy-pause`, 'PATCH', { paused, expected_version: customer.admin_copy_pause_version, ...(reason ? { reason } : {}) });
            if (session !== customerSessionVersion || !user.value?.is_admin) return;
            customerDetail.value = { ...customerDetail.value, customer: result.customer }; customerPauseReason.value = '';
            customers.value = customers.value.map(item => item.id === customer.id ? { ...item, ...result.customer } : item);
            if (user.value.id === customer.id) await refresh();
        } catch (failure) {
            if (session !== customerSessionVersion) return;
            if (failure.status === 409) { await loadCustomer(customer.id); throw new Error('Lo stato del cliente è cambiato. Controlla il dettaglio aggiornato prima di riprovare.'); }
            await customerFailure(failure);
        }
    }, 'Stato della pausa amministrativa aggiornato. La pausa personale del cliente rimane invariata.');
}
async function retryPaperExecution(execution) {
    if (busy.value || !recoverablePaperExecution(execution) || (user.value?.admin_copy_paused && execution.event.kind === 'open')) return;
    if (!window.confirm('Riprovare questa esecuzione paper? Il worker userà configurazione, rischio e quota del mese UTC correnti. Una posizione master già chiusa non verrà riaperta. Non verrà inviato alcun ordine a un broker.')) return;
    const ownerId = user.value?.id;
    await run(async () => {
        try {
            await api(`/paper-executions/${execution.id}/retry`, 'POST', { generation: execution.dispatch_generation ?? 1 });
            if (user.value?.id !== ownerId) return;
            await refresh(); await loadActivity();
        } catch (failure) {
            if (user.value?.id !== ownerId) return;
            if (failure.status === 409) await loadActivity();
            throw failure;
        }
    }, 'Richiesta di recupero paper registrata. Controlla il nuovo esito nel registro.');
}
async function loadAudit(append = false) {
    const result = await api(`/audit${append && nextAudit.value ? `?cursor=${encodeURIComponent(nextAudit.value)}` : ''}`);
    audits.value = append ? [...audits.value, ...result.data] : result.data; nextAudit.value = result.next_cursor;
}
async function run(fn, message = '') {
    if (busy.value) return;
    busy.value = true; error.value = ''; success.value = '';
    try { if (await fn() !== false) success.value = message; }
    catch (e) { error.value = e.message; if (e.status === 401) user.value = null; }
    finally { busy.value = false; }
}
async function navigate(key) { if (key === 'monitoring' && busy.value) return; if (['billing-plans', 'customers'].includes(key) && !user.value?.is_admin) return; page.value = key; if (key === 'setup-guide') { await loadSetupGuide(); return; } await run(async () => { if (['accounts', 'rules'].includes(key) && [...configurationToggleConflicts.keys()].some(item => item.startsWith(key === 'accounts' ? 'account:' : 'rule:'))) await refresh(true); if (key === 'activity') await loadActivity(); if (key === 'reports') await Promise.all([loadReports(), loadReportExports()]); if (key === 'customers') await loadCustomers(); if (key === 'audit') await loadAudit(); if (key === 'ctrader') await loadCtrader(); if (key === 'terminals') await loadTerminals(); if (key === 'billing') await loadBilling(); if (key === 'billing-plans') await loadBillingPlans(); if (key === 'security') await loadSecurity(); if (key === 'monitoring') await refreshMonitoringPage(); }); }
function expireEconomicSession(context) {
    if (economicContextCurrent(context)) user.value = null;
}
function economicContextCurrent(context) { return page.value === 'economic-reports' && context.ownerId === user.value?.id && context.sessionVersion === economicSessionVersion.value; }
function ctraderContextCurrent(context) { return page.value === 'ctrader' && context.ownerId === user.value?.id && context.sessionVersion === economicSessionVersion.value; }
function expireCtraderSession(context) { if (ctraderContextCurrent(context)) user.value = null; }
async function viewActivity(type, item) {
    if (!user.value || busy.value || reportExportActionBusy.value || panel.value || !['account', 'rule'].includes(type)) return;
    const currentItem = data.value[type === 'account' ? 'accounts' : 'rules'].find(row => row.id === item.id);
    if (!currentItem || !Number.isSafeInteger(currentItem.id) || currentItem.id <= 0) return;
    const source = type === 'account' ? reportSourceForAccount(currentItem) : reportSourceForRule(currentItem);
    if (!source) return;
    reportRequestVersion++; reportExportsRequestVersion++; reportExportActionVersion++;
    reportRows.value = []; nextReportCursor.value = null; reportAppliedFilters.value = null; reportsLoaded.value = false; reportsLoading.value = false; reportsFailed.value = false;
    reportExportNotice.value = ''; reportExportError.value = ''; reportExporting.value = false; reportExportsLoading.value = false;
    Object.assign(reportFilters, defaultReportFilters(), { source, [type === 'account' ? 'account_id' : 'rule_id']: currentItem.id });
    await navigate('reports');
}
async function signIn() {
    await run(async () => {
        let result;
        try { result = await api(register.value ? '/register' : '/login', 'POST', auth); }
        finally { auth.password = ''; auth.password_confirmation = ''; }
        if (result.two_factor_required) { authMode.value = 'challenge'; register.value = false; recoveryLogin.value = false; authNotice.value = ''; return; }
        await completeSignIn();
    });
}
async function logout() { await run(async () => { clearAccountSecrets(); alertsLinkPending.value = false; verificationLink.value = ''; reset.token = ''; await api('/logout', 'POST'); window.location.reload(); }); }
function showPanel(type, item = null) {
    if (type === 'event' && user.value?.admin_copy_paused) return;
    configurationFormVersion++;
    ruleMappingFormVersion.value++;
    clearRuleTemplates();
    clearRulePreview();
    clearRuleSymbolDraft();
    if (type === 'account') captureConfiguration(accountConfiguration, item);
    if (type === 'rule') captureConfiguration(ruleConfiguration, item);
    panel.value = type; editId.value = item?.id || null; error.value = ''; success.value = '';
    if (type === 'account') { savedPositionLimit.value = item?.max_open_positions ?? null; savedSymbolExposureLimit.value = item?.max_symbol_exposure_micros ?? null; Object.assign(account, { name: item?.name || '', platform: item?.platform || 'mt5', broker: item?.broker || '', login: item?.login || '', mode: item?.mode || 'paper', currency: item?.currency || (!item ? 'EUR' : ''), maxOrder: (item?.max_order_micros ?? 1000000) / 1000000, maxExposure: (item?.max_exposure_micros ?? 5000000) / 1000000, maxOpenPositions: savedPositionLimit.value == null ? '' : String(savedPositionLimit.value), maxSymbolExposure: savedSymbolExposureLimit.value === null ? '' : volumeLimitText(savedSymbolExposureLimit.value) || String(savedSymbolExposureLimit.value) }); loadAccountRisk(item); }
    if (type === 'rule') { savedRuleMappings.value = JSON.parse(JSON.stringify(item?.symbol_mappings || {})); loadOpeningDraft(item?.opening_policy); loadRuleSizing(item); Object.assign(rule, { master_account_id: item?.master_account_id || '', follower_account_id: item?.follower_account_id || '', multiplier: (item?.multiplier_bps ?? 10000) / 10000, symbols: [...(item?.symbols || symbols)] }); rulePreviewSymbol.value = rule.symbols.find(validSymbolName) || ''; }
    if (type === 'event') Object.assign(event, { master_account_id: paperMasters.value[0]?.id || '', position_ref: `paper-${Date.now()}`, symbol: 'EURUSD', side: 'buy', lots: 0.1 });
    if (type === 'terminal') Object.assign(terminal, { name: '', platform: 'mt5', login: '', server: '', maxOrder: 1, maxExposure: 5 });
    if (type === 'billing-plan') Object.assign(billingPlan, { code: item?.code || '', name: item?.name || '', currency: item?.currency || 'eur', monthlyPrice: item ? (item.monthly_price_cents / 100).toFixed(2) : '', maxPairs: item?.max_copy_pairs || 1, monthlyTrades: item?.monthly_trade_limit ?? 60, unlimited: !!item && item.monthly_trade_limit == null, active: item?.active ?? false, stripePrice: item?.stripe_price_id || '', paypalPlan: item?.paypal_plan_id || '', bancasellaEnabled: item?.bancasella_enabled ?? false });
}
async function saveAccount() {
    if (positionLimitError.value || symbolExposureError.value || accountRiskError.value || configurationBlocked.value) return;
    const id = editId.value, version = accountConfiguration.version, context = configurationContext('account', id);
    let persisted = false;
    await run(async () => {
        const limits = { max_order_micros: Math.round(account.maxOrder * 1000000), max_exposure_micros: Math.round(account.maxExposure * 1000000) };
        if (positionLimitValue.value !== savedPositionLimit.value) limits.max_open_positions = positionLimitValue.value;
        if (symbolExposureValue.value !== savedSymbolExposureLimit.value) limits.max_symbol_exposure_micros = symbolExposureValue.value;
        if (JSON.stringify(accountRiskLimitsValue.value) !== JSON.stringify(savedAccountRiskLimits.value)) limits.risk_limits = accountRiskLimitsValue.value;
        try {
            await api(id ? `/accounts/${id}` : '/accounts', id ? 'PATCH' : 'POST', id ? { ...limits, ...configurationExpected(version) } : { name: account.name, platform: account.platform, broker: account.broker, login: account.login, ...limits });
            if (!context.formCurrent()) return false;
            persisted = true;
            panel.value = null; await refresh();
            return context.completed();
        } catch (failure) {
            if (!context.ownerCurrent()) return false;
            if (failure.status === 401) { user.value = null; return false; }
            if (!context.formCurrent()) { if (persisted && context.completed()) throw failure; return false; }
            if (configurationIsConflict(failure)) { markConfigurationConflict(accountConfiguration, failure); return false; }
            throw failure;
        }
    }, id ? 'Limiti del conto salvati.' : 'Conto paper salvato.');
}
async function saveRule() {
    if (!ruleMappingValid.value || openingPolicyError.value || fixedSizingError.value || ruleRiskPolicyError.value || ruleRiskEnvironmentError.value || ruleEnvironmentError.value || ruleNettingError.value || ruleSymbolsError.value || configurationBlocked.value) return;
    const id = editId.value, version = ruleConfiguration.version, context = configurationContext('rule', id);
    let persisted = false;
    await run(async () => {
        const config = { multiplier_bps: Math.round(rule.multiplier * 10000), symbols: rule.symbols };
        const fixed = ruleSizing.mode === 'fixed' ? fixedVolumeMicros(ruleSizing.fixedLots) : null;
        if ((!editId.value && fixed !== null) || (editId.value && fixed !== savedFixedVolume.value)) config.fixed_volume_micros = fixed;
        if (JSON.stringify(ruleRiskPolicyValue.value) !== JSON.stringify(savedRuleRiskPolicy.value)) config.risk_policy = ruleRiskPolicyValue.value;
        if (!editId.value || forcedOpeningPolicyReset.value || JSON.stringify(openingPolicyValue.value) !== JSON.stringify(savedOpeningPolicy.value)) config.opening_policy = openingPolicyValue.value;
        const mappings = draftRuleMappings();
        if (mappings !== undefined) config.symbol_mappings = mappings;
        try {
            await api(id ? `/rules/${id}` : '/rules', id ? 'PATCH' : 'POST', id ? { ...config, ...configurationExpected(version) } : { ...config, master_account_id: Number(rule.master_account_id), follower_account_id: Number(rule.follower_account_id) });
            if (!context.formCurrent()) return false;
            persisted = true;
            panel.value = null; await refresh();
            return context.completed();
        } catch (failure) {
            if (!context.ownerCurrent()) return false;
            if (failure.status === 401) { user.value = null; return false; }
            if (!context.formCurrent()) { if (persisted && context.completed()) throw failure; return false; }
            if (configurationIsConflict(failure)) { markConfigurationConflict(ruleConfiguration, failure); return false; }
            throw failure;
        }
    }, 'Impostazioni salvate.');
}
async function reloadConfiguration() {
    const type = panel.value, id = editId.value, state = configurationState.value;
    if (!state || !id || busy.value || state.reloading || state.exhausted) return;
    const context = configurationContext(type, id);
    state.reloading = true; state.reloadError = '';
    try {
        const refreshed = await refresh();
        if (!context.formCurrent()) return;
        if (!refreshed) throw new Error('stale configuration snapshot');
        const item = data.value[type === 'account' ? 'accounts' : 'rules'].find(item => item.id === id);
        if (!item) throw new Error('configuration unavailable');
        showPanel(type, item);
    } catch (failure) {
        if (!context.formCurrent()) return;
        if (failure.status === 401) user.value = null;
        else state.reloadError = 'Ricaricamento non riuscito. La bozza è conservata; riprova tra poco.';
    } finally { if (context.formCurrent()) state.reloading = false; }
}
async function toggleConfiguration(type, item, changes) {
    if (configurationToggleBlocked(type, item)) return;
    const ownerId = user.value?.id, session = configurationSessionVersion, version = configurationVersion(item).value;
    const current = () => user.value?.id === ownerId && configurationSessionVersion === session;
    await run(async () => {
        try {
            await api(`/${type === 'account' ? 'accounts' : 'rules'}/${item.id}`, 'PATCH', { ...changes, ...configurationExpected(version) });
            if (!current()) return false;
            await refresh();
            return current();
        } catch (failure) {
            if (!current()) return false;
            if (configurationIsConflict(failure)) {
                const exhausted = failure.code === 'configuration_version_exhausted';
                configurationToggleConflicts.set(`${type}:${item.id}`, { afterRequest: overviewRequestVersion, exhausted });
                throw Object.assign(new Error(exhausted ? 'Queste impostazioni richiedono una verifica dell’amministrazione prima di altre modifiche.' : 'Queste impostazioni sono state modificate. Aggiorna l’elenco prima di riprovare.'), { status: failure.status, code: failure.code });
            }
            throw failure;
        }
    });
}
async function toggleRule(r) { await toggleConfiguration('rule', r, { enabled: !r.enabled }); }
async function toggleAccount(a) { await toggleConfiguration('account', a, { status: a.status === 'active' ? 'paused' : 'active' }); }
async function togglePause() { if (user.value?.admin_copy_paused) return; await run(async () => { await api('/copy-pause', 'PUT', { paused: !user.value.copy_paused }); await refresh(); }); }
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
    try { if (authMode.value !== 'reset') { await refresh(); await loadActivity(); await verifyPendingEmail(); } } catch (e) { if (e.status !== 401) error.value = e.message; } finally { loading.value = false; }
    if (securityLinks.verificationReturn && user.value) {
        page.value = 'security';
        await run(() => loadSecurity());
        if (security.value.email_verified) success.value = 'Indirizzo email confermato.';
    }
    const callbackResult = new URLSearchParams(window.location.search).get('ctrader');
    if (callbackResult && user.value) {
        ctraderEnvironment.value = new URLSearchParams(window.location.search).get('ctrader_environment') === 'live' ? 'live' : 'demo';
        page.value = 'ctrader';
        await run(() => loadCtrader());
        if (['authorized', 'connected'].includes(callbackResult)) success.value = 'Autorizzazione cTrader salvata. Aggiorna i conti autorizzati e verifica lo stato del connettore.';
        else error.value = 'Autorizzazione cTrader non completata. Riprova il collegamento.';
        window.history.replaceState({}, '', window.location.pathname);
    }
    const billingReturn = new URLSearchParams(window.location.search).get('billing');
    if (billingReturn && user.value) {
        page.value = 'billing';
        await run(() => loadBilling());
        if (billingReturn === 'success') success.value = 'Verifica dell’attivazione. Il piano si attiva soltanto dopo la conferma del pagamento sul server; verifica lo stato qui sotto.';
        if (billingReturn === 'cancelled') success.value = 'Checkout interrotto. Verifica qui il tuo piano attuale.';
        window.history.replaceState({}, '', window.location.pathname);
    }
    if (alertsLinkPending.value && user.value) await run(() => followAlertsLink());
    window.addEventListener('keydown', onKey);
    timer = setInterval(async () => { if (!user.value || busy.value || document.hidden || panel.value) return; try { if (!await refresh()) return; if (page.value === 'ctrader') await loadCtrader(); if (page.value === 'terminals') await loadTerminals(); if (page.value === 'billing') await loadBilling(); } catch (e) { if (e.status === 401) user.value = null; } }, 7000);
});
onUnmounted(() => { clearAccountSecrets(); reset.token = ''; verificationLink.value = ''; clearInterval(timer); window.removeEventListener('keydown', onKey); });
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
        <main class="auth-main"><div class="auth-form"><span class="eyebrow">BENVENUTO IN DUPLIKAT</span><h2>{{ authHeading }}</h2>
            <p v-if="authMode === 'login'" class="text-secondary mb-4">{{ register ? 'Configura la tua prima copia in modalità paper.' : 'Accedi per gestire conti e impostazioni di copia.' }}</p>
            <p v-else-if="authMode === 'challenge'" class="text-secondary mb-4">La password &egrave; corretta. Completa l'accesso con il secondo fattore.</p>
            <p v-else-if="authMode === 'forgot'" class="text-secondary mb-4">Richiedi un link per impostare una nuova password.</p>
            <p v-else class="text-secondary mb-4">Il link pu&ograve; essere usato una sola volta e ha una scadenza.</p>
            <div v-if="error" class="alert alert-danger" role="alert">{{ error }}</div>
            <div v-if="authNotice" class="alert alert-info" role="status">{{ authNotice }}</div>
            <div v-if="verificationLink" class="alert alert-info" role="status">Accedi con l'account destinatario per confermare il tuo indirizzo email.</div>
            <form v-if="authMode === 'login'" @submit.prevent="signIn"><label v-if="register" class="field">Nome<input v-model="auth.name" class="form-control" required maxlength="80" autocomplete="name"></label><label class="field">Email<input v-model="auth.email" type="email" class="form-control" required autocomplete="username" placeholder="nome@azienda.it"></label><label class="field">Password<input v-model="auth.password" type="password" class="form-control" required :minlength="register ? 12 : 1" :autocomplete="register ? 'new-password' : 'current-password'"></label><template v-if="register"><small class="text-secondary d-block mb-3">Almeno 12 caratteri, con lettere e numeri.</small><label class="field">Conferma password<input v-model="auth.password_confirmation" type="password" class="form-control" required autocomplete="new-password"></label></template><button class="btn btn-primary w-100 py-3" :disabled="busy">{{ busy ? 'Attendi…' : register ? 'Crea account' : 'Accedi al cockpit' }}</button><button v-if="!register" class="btn-link-inline mt-3" type="button" :disabled="busy" @click="authMode = 'forgot'; auth.password = ''; error = ''; authNotice = ''">Password dimenticata?</button></form>
            <form v-else-if="authMode === 'challenge'" @submit.prevent="submitChallenge"><label v-if="!recoveryLogin" class="field">Codice di autenticazione<input v-model="challenge.code" class="form-control security-code" required type="text" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code"></label><label v-else class="field">Codice di recupero per l'accesso<input v-model="challenge.recovery_code" class="form-control security-code" required autocomplete="off" spellcheck="false" maxlength="100"></label><button class="btn btn-primary w-100" :disabled="busy">Verifica e accedi</button><div class="security-auth-actions"><button class="btn-link-inline" type="button" :disabled="busy" @click="recoveryLogin = !recoveryLogin; error = ''">{{ recoveryLogin ? 'Usa il codice dell’app' : 'Usa un codice di recupero' }}</button><button class="btn-link-inline" type="button" :disabled="busy" @click="cancelChallenge">Annulla accesso</button></div></form>
            <form v-else-if="authMode === 'forgot'" @submit.prevent="forgotPassword"><label class="field">Email<input v-model="auth.email" class="form-control" type="email" required autocomplete="email"></label><button class="btn btn-primary w-100" :disabled="busy">Invia link di recupero</button><button class="btn-link-inline mt-3" type="button" :disabled="busy" @click="showLogin">Torna all'accesso</button></form>
            <form v-else-if="authMode === 'reset'" @submit.prevent="resetPassword"><label class="field">Email del recupero<input :value="reset.email" class="form-control" type="email" readonly autocomplete="username"></label><label class="field">Nuova password<input v-model="reset.password" class="form-control" type="password" required minlength="12" autocomplete="new-password"></label><label class="field">Conferma nuova password<input v-model="reset.password_confirmation" class="form-control" type="password" required minlength="12" autocomplete="new-password"></label><p class="help-text">Almeno 12 caratteri, con lettere e numeri.</p><button class="btn btn-primary w-100" :disabled="busy">Salva nuova password</button><button class="btn-link-inline mt-3" type="button" :disabled="busy" @click="showLogin">Torna all'accesso</button></form>
            <p v-if="authMode === 'login'" class="mt-4 text-secondary">{{ register ? 'Hai già un account?' : 'Prima volta qui?' }} <button class="btn-link-inline" :disabled="busy" @click="register = !register; auth.password = ''; auth.password_confirmation = ''; error = ''; authNotice = ''">{{ register ? 'Accedi' : 'Crea un account' }}</button></p><div class="auth-note"><i aria-hidden="true" class="bi bi-shield-check"></i><span>Le credenziali e i codici di sicurezza restano riservati.</span></div>
        </div></main>
    </div>
    <div v-else class="app-layout">
        <aside class="sidebar" :inert="panel ? true : undefined"><a class="brand" href="/"><span class="brand-mark">d</span>duplikat<span class="brand-dot">.</span></a><div class="workspace-label">IL TUO WORKSPACE</div><nav aria-label="Navigazione principale"><button v-for="n in visibleNav" :key="n.key" :disabled="busy" :class="['nav-item', { active: page === n.key }]" @click="navigate(n.key)"><i aria-hidden="true" :class="`bi bi-${n.icon}`"></i>{{ n.label }}</button></nav><div class="sidebar-note"><i aria-hidden="true" class="bi bi-bezier2"></i><strong>Prova la tua configurazione</strong><p>Apri una posizione paper e verifica la copia sui follower.</p><button class="btn btn-outline-light btn-sm" :disabled="busy || user.admin_copy_paused" @click="showPanel('event')">Simula un trade</button></div><div class="sidebar-bottom"><span class="avatar">{{ user.name.slice(0, 1).toUpperCase() }}</span><div><strong>{{ user.name }}</strong><small>Workspace personale</small></div><button class="icon-btn" aria-label="Esci" :disabled="busy" @click="logout"><i aria-hidden="true" class="bi bi-box-arrow-right"></i></button></div></aside>
        <div class="main-shell" :inert="panel ? true : undefined"><header class="topbar"><div class="breadcrumb-custom">Workspace <span>/</span> <strong>{{ title }}</strong></div><div class="d-flex align-items-center gap-3"><span class="paper-badge"><i aria-hidden="true" class="bi bi-circle-fill"></i> {{ hasLiveAccounts ? 'PAPER / DEMO / LIVE' : hasDemoAccounts ? 'PAPER + DEMO' : 'PAPER MODE' }}</span><span class="topbar-email">{{ user.email }}</span></div></header>
            <main class="workspace"><div class="page-heading"><div><span class="eyebrow">TRADE COPIER</span><h1>{{ title }}</h1><p>{{ page === 'cockpit' ? 'Una visione chiara della tua rete di copia.' : page === 'setup-guide' ? 'Segui la configurazione fino alla prima copia registrata.' : page === 'economic-reports' ? 'Risultati realizzati, costi e copertura dello storico del broker.' : page === 'accounts' ? 'Gestisci i conti e i limiti di esposizione.' : page === 'rules' ? 'Definisci cosa copiare, dove e con quale dimensione.' : page === 'ctrader' ? 'Autorizzazione, ambienti separati e stato delle esecuzioni.' : page === 'terminals' ? 'Collega gli Expert Advisor ai tuoi conti MetaTrader autorizzati.' : page === 'billing' ? 'Il tuo piano, le copie incluse e il consumo del mese.' : page === 'monitoring' ? 'Stato dei collegamenti, anomalie e tempi misurati delle copie.' : page === 'security' ? 'Proteggi accesso, email e credenziali del tuo account.' : page === 'customers' ? 'Consulta gli account e gestisci la pausa amministrativa delle nuove aperture.' : page === 'billing-plans' ? 'Configura i piani disponibili e i limiti delle nuove attivazioni.' : 'Ogni evento, con una traccia verificabile.' }}</p></div><button v-if="!['setup-guide', 'ctrader', 'terminals', 'billing', 'billing-plans', 'customers', 'security', 'monitoring', 'economic-reports'].includes(page)" class="btn btn-primary" @click="showPanel(page === 'rules' ? 'rule' : 'account')"><i aria-hidden="true" class="bi bi-plus-lg me-2"></i>{{ page === 'rules' ? 'Nuova regola' : 'Aggiungi conto' }}</button></div>
                <div v-if="error" class="alert alert-danger" role="alert">{{ error }}</div><div v-if="success" class="alert alert-success" role="status">{{ success }}</div><div class="simulation-banner"><i aria-hidden="true" class="bi bi-info-circle"></i><span v-if="hasLiveAccounts || hasDemoAccounts || ['ctrader', 'terminals'].includes(page)"><strong>{{ hasLiveAccounts ? "Paper, demo e live." : "Paper e conti demo." }}</strong> I connettori operano nell’ambiente autorizzato. <span v-if="hasLiveAccounts">{{ tradingLiveEnabled ? "Il live usa fondi reali ed è attivo sul server." : "Per il live restano disponibili soltanto consultazione e revoca: le attività operative sono disattivate sul server." }}</span></span><span v-else><strong>Ambiente di simulazione.</strong> I conti paper non sono collegati ai broker. Per autorizzare conti demo usa la sezione del connettore.</span></div>
                <div v-if="user.admin_copy_paused" class="alert alert-warning" role="status" aria-label="Pausa amministrativa"><strong>Aperture sospese dall’amministrazione.</strong> Puoi continuare a gestire chiusure e protezioni. La ripresa richiede la rimozione della pausa amministrativa; le richieste già inviate possono ancora essere eseguite.</div>
                <div v-if="user.email_verified_at === null && page !== 'security'" class="alert alert-info security-email-notice" role="status"><span>Il tuo indirizzo email deve ancora essere confermato.</span><button class="btn-link-inline" :disabled="busy" @click="navigate('security')">Verifica email</button></div>
                <div v-if="['accounts', 'rules'].includes(page)" class="d-flex justify-content-end mb-3"><button class="btn btn-outline-secondary btn-sm" :disabled="busy" @click="run(() => refresh(true))">Aggiorna elenco</button></div>

                <section v-if="page === 'setup-guide'" class="surface" aria-label="Percorso di configurazione">
                    <div class="section-heading"><div><h2>Un percorso per la tua prima copia</h2><p>Ogni passaggio apre la sezione in cui puoi completare la configurazione.</p></div><button class="btn btn-outline-secondary btn-sm" :disabled="busy || setupLoading" @click="loadSetupGuide">{{ setupLoading ? 'Verifica in corso…' : 'Aggiorna guida' }}</button></div>
                    <div class="px-4 pb-4">
                        <label class="field mb-3">Percorso della guida<select v-model="setupSource" class="form-select" aria-label="Percorso della guida" :disabled="busy" @change="loadSetupGuide"><option value="paper">Paper — copia simulata</option><option value="terminals">{{ setupEnvironment === 'live' ? 'Follower MT4 / MT5 live' : 'Follower MT4 / MT5 demo' }}</option><option value="ctrader">{{ setupEnvironment === 'live' ? 'Follower cTrader live' : 'Follower cTrader demo' }}</option></select></label>
                        <label v-if="setupSource !== 'paper' && (tradingLiveEnabled || hasLiveAccounts)" class="field mb-3">Ambiente della guida<select v-model="setupEnvironment" class="form-select" aria-label="Ambiente della guida" :disabled="busy" @change="loadSetupGuide"><option value="demo">Demo</option><option value="live">Live</option></select></label>
                        <p class="help-text">Il percorso segue il motore del follower e tiene demo e live separati. Il master può usare l’altro connettore o essere netting; i permessi di invio ordini sono richiesti sui follower.</p>
                        <p class="help-text mb-0">La guida usa la configurazione e lo storico salvati. Il completamento riguarda i passaggi elencati; verifica gli esiti e lo stato dei collegamenti nel Monitoraggio.</p>
                    </div>
                    <div v-if="setupError" class="alert alert-warning mx-4" role="alert">{{ setupError }}<span v-if="setupGuide" class="d-block mt-1">Resta visibile l’ultima verifica riuscita.</span></div>
                    <div v-if="setupLoading && !setupGuide" class="compact-empty" role="status">Caricamento del percorso…</div>
                    <template v-if="setupGuide">
                        <div class="d-flex flex-column flex-sm-row justify-content-between gap-2 px-4 pb-4" aria-label="Avanzamento della guida">
                            <div><strong>{{ { not_started: 'Da iniziare', in_progress: 'Configurazione in corso', configured: 'Percorso completato' }[setupProgress.state] }}</strong><p class="help-text mb-0">{{ setupProgress.completed }} di {{ setupProgress.total }} passaggi richiesti completati. I consigli facoltativi non bloccano il percorso.</p></div>
                            <small v-if="setupGuide.generated_at" class="text-secondary">Verifica del <time :datetime="setupGuide.generated_at">{{ time(setupGuide.generated_at) }}</time></small>
                        </div>
                        <ol class="list-unstyled mb-0" aria-label="Passaggi della guida iniziale">
                            <li v-for="step in setupSteps" :key="step.key" class="d-flex flex-column flex-md-row align-items-md-start gap-3 p-4 border-top">
                                <i :class="['bi fs-5', step.status === 'complete' ? 'bi-check-circle-fill text-success' : step.status === 'attention' ? 'bi-exclamation-triangle text-warning' : 'bi-circle text-secondary']" aria-hidden="true"></i>
                                <div class="flex-grow-1"><div class="d-flex flex-wrap align-items-center gap-2"><h3 class="h6 mb-0">{{ step.title }}</h3><span :class="['status-tag', step.status === 'complete' ? 'enabled' : step.status === 'attention' ? 'rejected' : 'disabled']">{{ { complete: 'Completato', pending: 'Da fare', attention: 'Da verificare' }[step.status] }}</span><small class="text-secondary">{{ step.required ? 'Richiesto' : 'Consigliato' }}</small></div><p class="help-text mt-2 mb-0">{{ step.detail || step.description }}</p></div>
                                <button v-if="step.action" class="btn btn-outline-secondary btn-sm" :disabled="busy" @click="openSetupAction(step)">{{ setupEnvironment === 'live' ? setupActions[step.action].replace(' demo', ' live') : setupActions[step.action] }}</button>
                            </li>
                        </ol>
                    </template>
                    <div v-else-if="!setupLoading && !setupError" class="compact-empty">Scegli un percorso e aggiorna la guida per visualizzare i passaggi.</div>
                </section>

                <template v-if="page === 'cockpit'">
                    <div class="stats-grid"><div class="stat-card"><span>Conti configurati<i aria-hidden="true" class="bi bi-wallet2"></i></span><strong>{{ data.stats.accounts }}</strong><small>MT4, MT5, cTrader e paper</small></div><div class="stat-card"><span>Regole attive<i aria-hidden="true" class="bi bi-diagram-3"></i></span><strong>{{ data.stats.active_rules }}</strong><small>Collegamenti master / follower</small></div><div class="stat-card"><span>Posizioni aperte<i aria-hidden="true" class="bi bi-bar-chart-line"></i></span><strong>{{ data.stats.open_positions }}</strong><small>Posizioni simulate sui follower</small></div><div class="stat-card"><span>In elaborazione<i aria-hidden="true" class="bi bi-hourglass-split"></i></span><strong>{{ data.stats.pending }}</strong><small>{{ data.stats.simulated }} simulate · {{ data.stats.rejected }} rifiutate</small></div></div>
                    <div class="control-strip"><div class="control-icon" :class="{ paused: user.copy_paused || user.admin_copy_paused }"><i aria-hidden="true" :class="`bi bi-${user.copy_paused || user.admin_copy_paused ? 'pause' : 'play'}-fill`"></i></div><div><strong>{{ user.admin_copy_paused ? 'Nuove aperture sospese dall’amministrazione' : user.copy_paused ? 'Nuove aperture sospese' : hasDemoAccounts ? 'Copia paper e demo abilitata' : 'Copia paper abilitata' }}</strong><p>Le chiusure restano consentite anche durante la sospensione.</p></div><button class="btn btn-outline-secondary ms-auto" :disabled="busy || user.admin_copy_paused" @click="togglePause">{{ user.copy_paused ? 'Riprendi copia' : 'Sospendi aperture' }}</button></div>
                    <section class="surface"><div class="section-heading"><div><h2>La tua rete di copia</h2><p>Dal conto master ai tuoi follower.</p></div><button class="btn btn-outline-secondary btn-sm" @click="showPanel('rule')">Aggiungi regola</button></div><div v-if="!data.rules.length" class="empty-state"><i aria-hidden="true" class="bi bi-diagram-3"></i><h3>La tua prima connessione parte da qui.</h3><p>Aggiungi almeno due conti paper e collega un master a un follower.</p><button class="btn btn-primary" @click="showPanel(data.accounts.length < 2 ? 'account' : 'rule')">{{ data.accounts.length < 2 ? 'Aggiungi un conto' : 'Configura la copia' }}</button></div><div v-for="r in data.rules" :key="r.id" class="network-row"><div class="account-node"><span class="platform-icon">M</span><div><small>MASTER</small><strong>{{ accountName(r.master_account_id) }}</strong></div></div><div class="network-link"><span :class="['status-tag', r.enabled ? 'enabled' : 'disabled']">{{ r.enabled ? 'Abilitata' : 'Sospesa' }} · {{ r.risk_policy ? sizingSummary(r) : r.fixed_volume_micros == null ? '×' + (r.multiplier_bps / 10000).toFixed(2) : sizingSummary(r) }}</span><div class="connection-line"></div></div><div class="account-node"><span class="platform-icon follower-icon">F</span><div><small>FOLLOWER</small><strong>{{ accountName(r.follower_account_id) }}</strong></div></div><button class="icon-btn" aria-label="Modifica regola" @click="showPanel('rule', r)"><i aria-hidden="true" class="bi bi-sliders"></i></button></div></section>
                    <section class="surface"><div class="section-heading"><div><h2>Posizioni paper aperte</h2><p>La chiusura master si propaga a tutti i follower coinvolti.</p></div><button class="btn btn-primary btn-sm" :disabled="busy || user.admin_copy_paused" @click="showPanel('event')">Simula apertura</button></div><div v-if="!data.positions.length" class="compact-empty">Nessuna posizione aperta. Simula un trade dopo aver configurato una regola.</div><div v-else class="table-responsive"><table class="table"><thead><tr><th>Riferimento</th><th>Follower</th><th>Simbolo</th><th>Lato</th><th>Lotti</th><th></th></tr></thead><tbody><tr v-for="p in data.positions" :key="p.id"><td>{{ p.position_ref }}</td><td>{{ accountName(p.follower_account_id) }}</td><td class="fw-semibold">{{ p.symbol }}</td><td>{{ p.side.toUpperCase() }}</td><td>{{ lots(p.volume_micros) }}</td><td><button class="btn btn-sm btn-outline-secondary" :disabled="busy" @click="closePosition(p)">Chiudi master</button></td></tr></tbody></table></div></section>
                </template>
                
                <template v-if="page === 'ctrader'">
                    <section class="surface ctrader-overview">
                        <div class="section-heading"><div><h2>{{ ctraderEnvironment === 'live' ? 'Collegamento cTrader live' : 'Collegamento cTrader demo' }}</h2><p>Autorizza il tuo cTrader ID e importa i conti dell’ambiente selezionato. Le password dei conti non vengono richieste.</p></div><span class="status-tag demo-tag">{{ ctraderEnvironment === 'live' ? 'LIVE' : 'SOLO DEMO' }}</span></div>
                        <div v-if="tradingLiveEnabled || hasLiveAccounts || ctraderEnvironment === 'live'" class="px-4 pb-3"><label class="field mb-0">Ambiente cTrader<select v-model="ctraderEnvironment" class="form-select" aria-label="Ambiente cTrader" :disabled="busy" @change="changeCtraderEnvironment"><option value="demo">Demo</option><option value="live">Live{{ tradingLiveEnabled ? '' : ' · consultazione' }}</option></select></label><p v-if="ctraderEnvironment === 'live' && !tradingLiveEnabled" class="help-text text-warning mt-2 mb-0">Il live è disattivato sul server. Conti, stato e storico restano consultabili; nuove autorizzazioni e attività operative sono bloccate.</p></div>
                        <div v-if="!ctraderLoaded" class="compact-empty">Caricamento dello stato cTrader…</div>
                        <div v-else-if="!ctrader.configured" class="ctrader-setup">
                            <span class="ctrader-setup-icon"><i aria-hidden="true" class="bi bi-plug"></i></span>
                            <div><h3>Configura l’app cTrader sul server</h3><p>Per attivare il collegamento servono un’app Open API cTrader e il relativo URL di callback. Le credenziali dell’app vengono configurate sul server e non devono essere inserite nel browser.</p><span class="status-tag disabled">Configurazione richiesta</span></div>
                        </div>
                        <div v-else class="ctrader-connection-body">
                            <div class="ctrader-connection-status">
                                <div><span class="eyebrow">AUTORIZZAZIONE</span><strong>{{ ctrader.connection ? connectionStatus[ctrader.connection.status] || ctrader.connection.status : 'Nessun cTrader ID collegato' }}</strong><p v-if="ctrader.connection?.expires_at">Scadenza token: {{ time(ctrader.connection.expires_at) }}</p><p v-else>Autorizza l’accesso ai conti dell’ambiente selezionato da utilizzare come master e follower.</p></div>
                                <div class="ctrader-actions"><button class="btn btn-primary" :disabled="busy || (ctraderEnvironment === 'live' && !tradingLiveEnabled)" @click="connectCtrader">{{ ctrader.connection && ctrader.connection.status !== 'revoked' ? 'Riautorizza cTrader' : `Collega cTrader ${ctraderEnvironment}` }}</button><button v-if="ctrader.connection && ctrader.connection.status !== 'revoked'" class="btn btn-outline-secondary" :disabled="busy || (ctraderEnvironment === 'live' && !tradingLiveEnabled)" @click="syncCtrader">{{ ctraderEnvironment === 'live' ? 'Sincronizza conti live' : 'Sincronizza conti demo' }}</button></div>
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
                        <div class="section-heading"><div><h2>{{ ctraderEnvironment === 'live' ? 'Conti live importati' : 'Conti demo importati' }}</h2><p>Collega un master a un follower dalle impostazioni di copia. I conti paper restano separati.</p></div><button class="btn btn-outline-secondary btn-sm" @click="showPanel('rule')" :disabled="demoAccounts.length < 2">{{ ctraderEnvironment === "live" ? "Configura copia live" : "Configura copia demo" }}</button></div>
                        <div v-if="!demoAccounts.length" class="compact-empty">Nessun conto importato in questo ambiente. Completa l’autorizzazione e aggiorna i conti.</div>
                        <div v-else class="table-responsive"><table class="table"><thead><tr><th>Conto</th><th>ID broker</th><th>Valuta / tipo</th><th>Stato copia</th><th></th></tr></thead><tbody><tr v-for="a in demoAccounts" :key="a.id"><td><strong>{{ a.name }}</strong><small class="d-block text-secondary">{{ a.broker }}</small></td><td>{{ a.broker_account_id || a.login }}</td><td>{{ a.currency }}<small class="d-block text-secondary">{{ a.account_type || 'Demo' }}</small></td><td><small class="account-mode-label">{{ modeLabel(a.mode) }}</small><span :class="['status-tag', a.status === 'active' ? 'enabled' : 'disabled']">{{ a.status === 'active' ? 'Abilitato' : 'Sospeso' }}</span></td><td><button class="btn btn-sm btn-outline-secondary" @click="showPanel('account', a)">Limiti</button></td></tr></tbody></table></div>
                    </section>

                    <section class="surface">
                        <div class="section-heading"><div><h2>Posizioni copiate su cTrader</h2><p>Quantità in unità broker, diverse dai lotti: il volume del protocollo cTrader è espresso in centesimi di unità.</p></div></div>
                        <div v-if="!(ctrader.copies || []).length" class="compact-empty">Nessuna posizione demo osservata o copiata.</div>
                        <div v-else class="table-responsive"><table class="table"><thead><tr><th>Posizione master</th><th>Follower</th><th>Posizione follower</th><th>Simbolo master / follower</th><th>Unità broker</th><th>Stato</th></tr></thead><tbody><tr v-for="copy in ctrader.copies" :key="copy.id"><td>{{ copy.master_position_id }}</td><td>{{ copy.rule ? accountName(copy.rule.follower_account_id) : 'Regola #' + copy.copy_rule_id }}</td><td>{{ copy.follower_position_id || '—' }}</td><td>{{ copy.symbol }} → {{ copy.target_symbol || copy.symbol }}</td><td>{{ brokerUnits(copy.follower_volume) }}</td><td><span :class="['status-tag', copy.status === 'open' ? 'enabled' : copy.status === 'rejected' ? 'rejected' : 'disabled']">{{ copyStatus[copy.status] || copy.status }}</span></td></tr></tbody></table></div>
                    </section>
                    <section class="surface">
                        <div class="section-heading"><div><h2>Comandi inviati a cTrader</h2><p>Accettazione ed esecuzione sono stati distinti. Gli esiti incerti richiedono riconciliazione.</p><p class="mt-1">Rivaluta abilita una nuova valutazione dello stato corrente al prossimo ciclo; non reinvia il vecchio comando.</p></div><button class="btn btn-outline-secondary btn-sm" :disabled="busy" @click="run(() => loadCtrader())">Aggiorna stato</button></div>
                        <div v-if="!(ctrader.commands || []).length" class="compact-empty">Nessun comando registrato in questo ambiente. Dopo aver creato una regola, le nuove operazioni sul master saranno elaborate dal connettore.</div>
                        <div v-else class="table-responsive"><table class="table"><thead><tr><th>Data</th><th>Comando</th><th>ID</th><th>Stato</th><th>Azioni</th></tr></thead><tbody><tr v-for="command in ctrader.commands" :key="command.id"><td class="text-nowrap">{{ time(command.created_at) }}</td><td>{{ commandKind[command.kind] || command.kind }}</td><td><code>{{ command.command_id }}</code></td><td><span :class="['status-tag', command.status === 'filled' ? 'enabled' : command.status === 'rejected' ? 'rejected' : 'disabled']">{{ commandStatus[command.status] || command.status }}</span><small v-if="command.error_code" class="d-block text-secondary mt-1">{{ reason[command.error_code] || command.error_code }}</small></td><td><button v-if="command.status === 'rejected' && ['close', 'amend'].includes(command.kind)" class="btn btn-sm btn-outline-secondary" :disabled="busy" @click="retryCtraderCommand(command)">Rivaluta</button></td></tr></tbody></table></div>
                    </section>
                </template>

                <CTraderOperations v-if="page === 'ctrader' && ctraderLoaded" :key="economicSessionVersion" :owner-id="user.id" :session-version="economicSessionVersion" :context-current="ctraderContextCurrent" :environment="ctrader.environment || 'demo'" :connection="ctrader.connection" :accounts="ctrader.accounts" :actions-enabled="ctrader.environment !== 'live' || ctrader.live_enabled === true" @refresh="run(() => loadCtrader())" @session-expired="expireCtraderSession" />
                <template v-if="page === 'terminals'">
                    <section class="surface terminal-overview">
                        <div class="section-heading"><div><h2>{{ tradingLiveEnabled || hasLiveAccounts ? "Collegamenti MetaTrader" : "Collegamenti MetaTrader demo" }}</h2><p>Un Expert Advisor per terminale. Le password del broker restano in MetaTrader.</p></div><button class="btn btn-primary" @click="showPanel('terminal')"><i aria-hidden="true" class="bi bi-plus-lg me-2"></i>{{ tradingLiveEnabled ? "Aggiungi terminale" : "Aggiungi terminale demo" }}</button></div>
                        <div class="terminal-install">
                            <div><span class="eyebrow">INSTALLAZIONE DELL’AGENTE</span><h3>Collega MT4 e MT5 al tuo cockpit.</h3><ol><li>Crea il collegamento indicando login e server esatti del conto. L’ambiente viene verificato dal terminale.</li><li>Salva il token mostrato una sola volta e scarica il sorgente per la piattaforma.</li><li>Conserva in Experts/Duplikat le cartelle common e mt4 o mt5. Inserisci DuplikatBridge.mqh, DuplikatRisk.mqh, DuplikatNetting.mqh e DuplikatEvents.mqh nella cartella common, poi compila il sorgente in MetaEditor.</li><li>Avvia l’EA su un grafico del conto autorizzato. Configura URL HTTPS di Duplikat e token, abilita WebRequest per quel dominio e il trading degli Expert Advisor.</li></ol><p>Il terminale deve restare aperto e connesso, sul PC o su un VPS Windows. MT5 supporta master hedging e netting. I follower usano hedging oppure il modulo netting MT5, se disponibile sul server e con EnableNettingFollower abilitato nell’EA. Il live richiede l’attivazione sul server e AllowLiveTrading nell’EA; con il sidecar Go serve anche --allow-live.</p></div>
                            <div class="terminal-downloads"><strong>Sorgenti da compilare</strong><a class="btn btn-outline-secondary" href="/api/v1/terminals/download/mt4" download>Scarica EA MT4 (.mq4)</a><a class="btn btn-outline-secondary" href="/api/v1/terminals/download/mt5" download>Scarica EA MT5 (.mq5)</a><a class="btn btn-outline-secondary" href="/api/v1/terminals/download/common" download>Scarica include comune (.mqh)</a><a class="btn btn-outline-secondary" href="/api/v1/terminals/download/risk" download>Scarica DuplikatRisk.mqh</a><a class="btn btn-outline-secondary" href="/api/v1/terminals/download/netting" download>Scarica DuplikatNetting.mqh</a><a class="btn btn-outline-secondary" href="/api/v1/terminals/download/events" download>Scarica DuplikatEvents.mqh</a><small>Il download fornisce codice sorgente, non un eseguibile già compilato o un collegamento verificato con il broker.</small></div>
                        </div>
                    </section>
                    <div v-if="terminalUncertainCommands.length" class="alert alert-warning" role="status">{{ terminalUncertainCommands.length }} comandi richiedono conferma o riconciliazione. Un esito incerto non viene reinviato automaticamente.</div>
                    <div v-if="terminals.links.some(link => link.continuity_ok === false)" class="alert alert-warning" role="alert">Copia sospesa: verificare ticket/storico nel terminale; non cancellare journal per forzare retry.</div>
                    <div v-if="terminals.links.some(terminalTradingWarning)" class="alert alert-warning" role="alert">Permessi di trading disabilitati su uno o più terminali. Verifica AutoTrading/AlgoTrading e i permessi dell’Expert Advisor.</div>
                    <section class="surface"><div class="section-heading"><div><h2>I tuoi terminali</h2><p>Una credenziale dell’agente non conferma che il terminale sia collegato: verifica l’ultimo snapshot.</p></div><button class="btn btn-outline-secondary btn-sm" :disabled="busy" @click="run(() => loadTerminals())">Aggiorna terminali</button></div>
                        <div v-if="!terminalsLoaded" class="compact-empty">Caricamento dei collegamenti…</div>
                        <div v-else-if="!terminals.links.length" class="empty-state"><i aria-hidden="true" class="bi bi-pc-display"></i><h3>Nessun terminale collegato.</h3><p>Prepara un collegamento per ciascun conto demo che vuoi usare come master o follower.</p></div>
                        <div v-else class="table-responsive"><table class="table"><thead><tr><th>Conto / piattaforma</th><th>Login / server</th><th>Stato</th><th>Ultimo snapshot</th><th>Azioni</th></tr></thead><tbody><tr v-for="link in terminals.links" :key="link.id"><td><strong>{{ link.account?.name || accountName(link.trading_account_id) }}</strong><small class="d-block text-secondary">{{ link.platform.toUpperCase() }} · {{ link.account?.mode === "terminal_live" ? "Live" : link.account?.mode === "terminal_pending" ? "In attesa" : "Demo" }}</small></td><td>{{ link.login }}<small class="d-block text-secondary">{{ link.server }}</small></td><td><span :class="['status-tag', terminalStatus(link) === 'Snapshot recente' ? 'enabled' : link.status === 'revoked' ? 'rejected' : 'disabled']">{{ terminalStatus(link) }}</span></td><td>{{ link.last_seen_at ? time(link.last_seen_at) : 'Nessuno snapshot ricevuto' }}</td><td><div class="d-flex gap-2 flex-wrap"><button class="btn btn-outline-secondary btn-sm" :disabled="busy" @click="rotateTerminal(link)">{{ link.status === 'revoked' ? 'Genera nuovo token' : 'Rigenera token' }}</button><button v-if="link.status !== 'revoked'" class="btn btn-outline-secondary btn-sm" :disabled="busy" @click="revokeTerminal(link)">Revoca</button></div></td></tr></tbody></table></div>
                        <div class="feature-note">I collegamenti in attesa diventano selezionabili nelle regole soltanto dopo uno snapshot valido dell’ambiente autorizzato. MT4, MT5 e cTrader possono essere collegati nello stesso ambiente: demo con demo, live con live. I conti paper usano regole separate.</div>
                    </section>
                    <section class="surface mb-4" aria-label="Storico economico MetaTrader"><div class="section-heading"><div><h2>Reporter dello storico economico</h2><p>Installa il reporter MT4 o MT5 su un grafico separato nello stesso conto autorizzato. Legge lo storico; l’EA di copia continua a gestire gli ordini.</p></div></div><div class="px-4 pb-4"><p class="help-text">Metti DuplikatFinancial.mqh nella cartella common accanto agli altri include. La conversione degli orari del terminale richiede una configurazione sul server. MT4 può leggere soltanto lo storico caricato nel terminale; intervalli e costi non verificati restano segnalati nel report.</p><div class="d-flex flex-wrap gap-2"><a class="btn btn-outline-secondary" href="/api/v1/terminals/download/history-mt4" download>Scarica storico MT4 (.mq4)</a><a class="btn btn-outline-secondary" href="/api/v1/terminals/download/history-mt5" download>Scarica storico MT5 (.mq5)</a><a class="btn btn-outline-secondary" href="/api/v1/terminals/download/financial-common" download>Scarica DuplikatFinancial.mqh</a></div></div></section>
                    <section class="surface"><div class="section-heading"><div><h2>Posizioni copiate dai terminali</h2><p>I volumi sono mostrati in lotti. I simboli restano quelli assegnati all'apertura della copia; lo stato proviene dagli snapshot e dalle ricevute degli agenti.</p></div></div><div v-if="!terminals.copies.length" class="compact-empty">Nessuna posizione terminale copiata.</div><div v-else class="table-responsive"><table class="table"><thead><tr><th>Riferimento master</th><th>Ticket follower</th><th>Simbolo master / follower</th><th>Lotti follower</th><th>Stato</th></tr></thead><tbody><tr v-for="copy in terminals.copies" :key="copy.id"><td>{{ copy.source_position_ref }}</td><td>{{ copy.follower_ticket || '—' }}</td><td>{{ copy.symbol }} → {{ copy.target_symbol || copy.symbol }}</td><td>{{ lots(copy.follower_volume_micros) }}</td><td><span :class="['status-tag', copy.status === 'open' ? 'enabled' : 'disabled']">{{ copyStatus[copy.status] || copy.status }}</span></td></tr></tbody></table></div></section>
                    <section class="surface"><div class="section-heading"><div><h2>Comandi MetaTrader</h2><p>Rivaluta è disponibile solo per chiusure e modifiche esplicitamente rifiutate. Gli esiti incerti richiedono riconciliazione. Coda e conferma sono tempi misurati dal server; non rappresentano la sola esecuzione del broker.</p></div></div><div v-if="!terminals.commands.length" class="compact-empty">Nessun comando inviato ai terminali.</div><div v-else class="table-responsive"><table class="table"><thead><tr><th>Data</th><th>Azione</th><th>Lotti richiesti</th><th>Coda / conferma</th><th>Stato / dettaglio</th><th></th></tr></thead><tbody><tr v-for="command in terminals.commands" :key="command.id"><td>{{ time(command.created_at) }}</td><td>{{ commandKind[command.kind] || command.kind }}</td><td>{{ command.requested_volume_micros ? lots(command.requested_volume_micros) : '—' }}</td><td><span>Coda: {{ milliseconds(command.queue_wait_ms) }}</span><small class="d-block text-secondary">Conferma: {{ milliseconds(command.confirmation_ms) }}</small></td><td><span :class="['status-tag', command.status === 'filled' ? 'enabled' : command.status === 'rejected' || command.status === 'unknown' ? 'rejected' : 'disabled']">{{ commandStatus[command.status] || command.status }}</span><small v-if="command.error_code" class="d-block text-secondary mt-1">{{ reason[command.error_code] || command.error_code }}</small></td><td><button v-if="command.status === 'rejected' && ['close', 'amend'].includes(command.kind)" class="btn btn-outline-secondary btn-sm" :disabled="busy" @click="retryTerminalCommand(command)">Rivaluta</button></td></tr></tbody></table></div></section>
                </template>
                <section v-if="page === 'accounts'" class="surface"><div class="section-heading"><div><h2>I tuoi conti</h2><p>I conti paper usano specifiche simulate; i conti broker sono autorizzati tramite cTrader o gli Expert Advisor MT4/MT5.</p></div></div><div v-if="!data.accounts.length" class="empty-state"><i aria-hidden="true" class="bi bi-wallet2"></i><h3>Aggiungi il tuo primo conto.</h3><p>Non sono richieste credenziali broker per la simulazione.</p><button class="btn btn-primary" @click="showPanel('account')">Aggiungi conto paper</button></div><div v-else class="table-responsive"><table class="table"><thead><tr><th>Conto</th><th>Piattaforma / broker</th><th>Ambiente / stato</th><th>Limite ordine</th><th>Esposizione max.</th><th>Esposizione per simbolo</th><th>Posizioni max.</th><th>Azioni</th></tr></thead><tbody><tr v-for="a in data.accounts" :key="a.id"><td><strong>{{ a.name }}</strong><small class="d-block text-secondary">#{{ a.login }}</small></td><td>{{ a.platform.toUpperCase() }}<small class="d-block text-secondary">{{ a.broker }}</small></td><td><small class="account-mode-label">{{ modeLabel(a.mode) }}</small><span :class="['status-tag', a.status === 'active' ? 'enabled' : 'disabled']">{{ a.status === 'active' ? 'Abilitato' : 'Sospeso' }}</span></td><td>{{ lots(a.max_order_micros) }} lotti</td><td>{{ lots(a.max_exposure_micros) }} lotti</td><td>{{ symbolExposureSummary(a) }}</td><td>{{ a.max_open_positions == null ? '—' : a.max_open_positions }}</td><td><div class="d-flex flex-wrap gap-2"><button class="btn btn-sm btn-outline-secondary" @click="showPanel('account', a)">Limiti</button><button class="btn btn-sm btn-outline-secondary" :disabled="busy || reportExportActionBusy || !reportSourceForAccount(a)" @click="viewActivity('account', a)">Vedi attività</button><button class="icon-btn" :disabled="busy || configurationToggleBlocked('account', a)" :aria-label="a.status === 'active' ? 'Sospendi conto' : 'Abilita conto'" @click="toggleAccount(a)"><i aria-hidden="true" :class="`bi bi-${a.status === 'active' ? 'pause' : 'play'}-circle`"></i></button></div></td></tr></tbody></table></div></section>
                <section v-if="page === 'rules'" class="surface"><div class="section-heading"><div><h2>Impostazioni master / follower</h2><p>Un master per follower. La disattivazione blocca solo le nuove aperture.</p></div></div><div v-if="!data.rules.length" class="empty-state"><i aria-hidden="true" class="bi bi-sliders"></i><h3>Scegli come copiare.</h3><p>Collega i conti e imposta moltiplicatore e simboli consentiti.</p><button class="btn btn-primary" @click="showPanel('rule')">Nuova regola</button></div><div v-else class="table-responsive"><table class="table"><thead><tr><th>Master</th><th>Follower</th><th>Dimensionamento</th><th>Filtro simboli</th><th>Filtri aperture</th><th>Stato</th><th></th></tr></thead><tbody><tr v-for="r in data.rules" :key="r.id"><td class="fw-semibold">{{ accountName(r.master_account_id) }}</td><td>{{ accountName(r.follower_account_id) }}</td><td>{{ sizingSummary(r) }}</td><td>{{ r.symbols.join(', ') }}<small v-for="mapping in ruleMappingSummary(r)" :key="mapping" class="d-block text-secondary">{{ mapping }}</small></td><td><small v-for="(line, index) in openingPolicySummary(r)" :key="index" class="d-block text-secondary">{{ line }}</small></td><td><button :class="['status-toggle', { on: r.enabled }]" :disabled="busy || configurationToggleBlocked('rule', r)" :aria-pressed="r.enabled" @click="toggleRule(r)">{{ r.enabled ? 'ON' : 'OFF' }}</button></td><td><div class="d-flex flex-wrap gap-2"><button class="btn btn-sm btn-outline-secondary" @click="showPanel('rule', r)">Configura</button><button class="btn btn-sm btn-outline-secondary" :disabled="busy || reportExportActionBusy || !reportSourceForRule(r)" @click="viewActivity('rule', r)">Vedi attività</button></div></td></tr></tbody></table></div><div class="feature-note"><i aria-hidden="true" class="bi bi-info-circle"></i> Le capacità dipendono dal connettore: i connettori broker gestiscono posizioni market e SL/TP. Il mapping esplicito degli alias è disponibile per MT4/MT5 e cTrader demo. Il reverse trading non è disponibile. {{ ctraderPendingEnabled ? "La copia di ordini LIMIT e STOP è abilitata per coppie cTrader compatibili, con un comando alla volta." : "La copia degli ordini pendenti cTrader è disattivata sul server." }}</div></section>
                <EconomicReport v-if="page === 'economic-reports'" :key="economicSessionVersion" :owner-id="user.id" :session-version="economicSessionVersion" :context-current="economicContextCurrent" :accounts="data.accounts" :rules="data.rules" @session-expired="expireEconomicSession" />
                <section v-if="page === 'reports'" class="surface">
                    <div class="section-heading"><div><h2>Storico per motore</h2><p>Consulta ed esporta le attività registrate per le tue coppie di copia.</p></div><div class="d-flex flex-wrap gap-2"><button class="btn btn-outline-secondary btn-sm" :disabled="busy || reportExportActionBusy || !reportsLoaded || reportsFailed || reportFiltersDirty" @click="run(exportReports, 'File CSV pronto per il download.')"><i class="bi bi-download" aria-hidden="true"></i> {{ reportExporting ? 'Preparazione CSV…' : 'Esporta CSV' }}</button><button class="btn btn-outline-secondary btn-sm" :disabled="busy || reportExportActionBusy || !reportsLoaded || reportsFailed || reportFiltersDirty" @click="createReportExport">Prepara CSV in background</button></div></div>
                    <form class="px-4 pb-4" aria-label="Filtri report attività" @submit.prevent="run(() => loadReports())">
                        <fieldset class="row g-3" :disabled="busy"><div class="col-12 col-md-3"><label class="field mb-0">Motore<select v-model="reportFilters.source" class="form-select"><option v-for="(label, source) in reportSources" :key="source" :value="source">{{ label }}</option></select></label></div><div class="col-6 col-md-3"><label class="field mb-0">Dal giorno (UTC)<input v-model="reportFilters.date_from" type="date" class="form-control" required></label></div><div class="col-6 col-md-3"><label class="field mb-0">Al giorno (UTC)<input v-model="reportFilters.date_to" type="date" class="form-control" required></label></div><div class="col-12 col-md-3"><label class="field mb-0">Stato<select v-model="reportFilters.status" class="form-select"><option value="">Tutti gli stati</option><option v-for="status in reportStatusSets[reportFilters.source]" :key="status" :value="status">{{ reportStatusLabel(status) }}</option></select></label></div><div class="col-12 col-md-4"><label class="field mb-0">Conto nel report<select v-model="reportFilters.account_id" class="form-select" aria-label="Conto nel report"><option value="">Qualsiasi conto</option><option v-for="item in data.accounts" :key="item.id" :value="item.id">{{ item.name }} (#{{ item.id }})</option></select></label></div><div class="col-12 col-md-4"><label class="field mb-0">Regola nel report<select v-model="reportFilters.rule_id" class="form-select" aria-label="Regola nel report"><option value="">Qualsiasi regola</option><option v-for="item in data.rules" :key="item.id" :value="item.id">#{{ item.id }} · {{ accountName(item.master_account_id) }} → {{ accountName(item.follower_account_id) }}</option></select></label></div><div class="col-12 col-md-4"><label class="field mb-0">Simbolo master esatto<input v-model="reportFilters.source_symbol" class="form-control" maxlength="40" placeholder="Es. EURUSD.m" autocomplete="off" spellcheck="false"></label></div><div class="col-12"><button class="btn btn-primary" type="submit" :disabled="!!reportFilterError">Applica filtri</button></div></fieldset>
                        <p v-if="reportFilterError" class="help-text text-warning mt-2 mb-0" role="status">{{ reportFilterError }}</p>
                        <p class="help-text mb-0 mt-3">Seleziona al massimo 31 giorni, estremi inclusi. Il CSV immediato comprende fino a {{ reportExportLimit.toLocaleString('it-IT') }} righe dei filtri applicati; per storici più grandi puoi preparare il file in background.</p>
                        <p v-if="reportsLoaded && reportFiltersDirty" class="help-text mb-0 mt-2" role="status">Filtri modificati: premi Applica filtri per aggiornare l'elenco e l'esportazione.</p>
                    </form>
                    <p v-if="reportsLoading" class="px-4 text-secondary" role="status">Caricamento del report…</p>
                    <p v-if="reportsFailed" class="px-4 text-secondary" role="status">{{ reportsLoaded ? 'Aggiornamento non riuscito. Restano visibili i dati dei filtri applicati in precedenza.' : 'Report non disponibile. Controlla i filtri e riprova.' }}</p>
                    <p v-if="reportsLoaded && reportAppliedFilters" class="px-4 text-secondary small">Filtri applicati: {{ reportSources[reportAppliedFilters.source] }} · dal {{ utcDate(reportAppliedFilters.date_from) }} al {{ utcDate(reportAppliedFilters.date_to) }} · UTC · {{ reportAppliedFilters.status ? reportStatusLabel(reportAppliedFilters.status) : 'Tutti gli stati' }}<span v-if="reportExtraFilterSummary(reportAppliedFilters)"> ? {{ reportExtraFilterSummary(reportAppliedFilters) }}</span>.</p>
                    <div v-if="reportsLoaded && !reportRows.length" class="compact-empty">Nessuna attività nei filtri applicati.</div>
                    <div v-if="reportRows.length" class="table-responsive"><table class="table" aria-label="Report attività di copia"><thead><tr><th>Data UTC / riferimento</th><th>Master / follower</th><th>Azione / lato</th><th>Simbolo master / follower</th><th>Volume nel registro</th><th>Stato</th></tr></thead><tbody><tr v-for="row in reportRows" :key="`${row.source}:${row.id}`"><td class="text-nowrap"><time :datetime="row.occurred_at">{{ reportUtcTime(row.occurred_at) }}</time><small class="d-block text-secondary">#{{ row.id }} · Regola #{{ row.rule_id }}</small></td><td><strong>{{ row.master_name }}</strong><small class="d-block text-secondary">{{ row.follower_name }}</small></td><td>{{ commandKind[row.action] || row.action }}<small class="d-block text-secondary">{{ row.side === 'buy' ? 'BUY' : row.side === 'sell' ? 'SELL' : '—' }}</small></td><td>{{ row.source_symbol || '—' }} → {{ row.target_symbol || '—' }}</td><td class="text-nowrap">{{ reportVolume(row) }}</td><td><span :class="['status-tag', ['simulated', 'filled'].includes(row.status) ? 'enabled' : ['rejected', 'failed', 'unknown'].includes(row.status) ? 'rejected' : 'disabled']">{{ reportStatusLabel(row.status) }}</span></td></tr></tbody></table></div>
                    <button v-if="nextReportCursor" class="btn btn-outline-secondary m-3" :disabled="busy || reportFiltersDirty || reportsFailed" @click="run(() => loadReports(true))">Carica attività precedenti</button>
                    <div class="feature-note">Il volume proviene dal registro: lotti per paper e MT4/MT5, unità broker per cTrader. I comandi riportano il volume richiesto; una modifica SL/TP non ha volume. Il report non calcola utili o perdite e non attesta i singoli fill del broker.</div>
                    <section class="border-top" aria-label="Esportazioni CSV in background">
                        <div class="section-heading"><div><h3>Esportazioni in background</h3><p>Ultime 20 richieste del tuo account.</p></div><button class="btn btn-outline-secondary btn-sm" :disabled="busy || reportExportActionBusy || reportExportsLoading" @click="loadReportExports">Aggiorna esportazioni</button></div>
                        <p class="px-4 help-text">Fino a {{ reportExportLimits.max_rows.toLocaleString('it-IT') }} righe per file e {{ reportExportLimits.active_per_user }} preparazioni contemporanee. I file sono privati e scadono {{ reportExportLimits.ttl_hours }} ore dopo la richiesta. Stati e nomi sono letti durante la preparazione: il CSV non rappresenta una fotografia transazionale dello storico.</p>
                        <p v-if="reportExportNotice" class="px-4 text-secondary" role="status">{{ reportExportNotice }}</p>
                        <div v-if="reportExportError" class="alert alert-danger mx-4" role="alert" aria-label="Errore esportazioni">{{ reportExportError }}</div>
                        <p v-if="reportExportsLoading" class="px-4 text-secondary" role="status">Caricamento delle esportazioni…</p>
                        <p v-if="reportExportsFailed" class="px-4 text-secondary" role="status">Esportazioni non disponibili. {{ reportExportsLoaded ? 'Restano visibili le richieste già caricate.' : 'Puoi continuare a consultare il report.' }} Premi Aggiorna esportazioni per riprovare.</p>
                        <div v-if="reportExportsLoaded && !reportExports.length" class="compact-empty">Nessuna esportazione richiesta.</div>
                        <div v-if="reportExports.length" class="table-responsive"><table class="table" aria-label="Esportazioni CSV private"><thead><tr><th>Richiesta UTC</th><th>Filtri</th><th>Stato</th><th>File</th><th>Scadenza UTC</th><th>Azioni</th></tr></thead><tbody><tr v-for="item in reportExports" :key="item.id"><td class="text-nowrap">#{{ item.id }}<small class="d-block text-secondary">{{ reportUtcTime(item.created_at) }}</small></td><td>{{ reportSources[item.filters.source] || 'Motore non disponibile' }}<small class="d-block text-secondary">{{ utcDate(item.filters.date_from) }} – {{ utcDate(item.filters.date_to) }}</small><small class="d-block text-secondary">{{ item.filters.status ? reportStatusLabel(item.filters.status) : 'Tutti gli stati' }}</small><small v-if="reportExtraFilterSummary(item.filters)" class="d-block text-secondary">{{ reportExtraFilterSummary(item.filters) }}</small></td><td><span :class="['status-tag', reportExportStatus(item) === 'ready' ? 'enabled' : ['failed', 'expired'].includes(reportExportStatus(item)) ? 'rejected' : 'disabled']">{{ reportExportStatusLabel(item) }}</span><small v-if="reportExportStatus(item) === 'failed'" class="d-block text-secondary mt-1">{{ reportExportFailure(item) }}</small></td><td>{{ Number.isInteger(item.rows) ? item.rows.toLocaleString('it-IT') + ' righe' : '—' }}<small v-if="Number.isInteger(item.bytes)" class="d-block text-secondary">{{ item.bytes.toLocaleString('it-IT') }} byte</small></td><td class="text-nowrap">{{ reportUtcTime(item.expires_at) }}</td><td><button v-if="reportExportReady(item)" class="btn btn-outline-secondary btn-sm" :aria-label="`Scarica CSV ${item.id}`" :disabled="busy || reportExportActionBusy || reportExportsFailed" @click="downloadReportExport(item)">Scarica CSV</button><button v-if="reportExportCancellable(item)" class="btn btn-outline-secondary btn-sm" :aria-label="`Annulla esportazione ${item.id}`" :disabled="busy || reportExportActionBusy || reportExportsFailed" @click="cancelReportExport(item)">Annulla</button><span v-if="!reportExportReady(item) && !reportExportCancellable(item)" class="text-secondary">—</span></td></tr></tbody></table></div>
                    </section>
                </section>
                <section v-if="page === 'customers' && user.is_admin" class="surface">
                    <div class="section-heading"><div><h2>Amministrazione clienti</h2><p>Cerca un account e verifica configurazione, quota e stato della copia.</p></div></div>
                    <form class="px-4 pb-4" aria-label="Ricerca clienti" @submit.prevent="run(() => loadCustomers())"><label class="field">Nome o email del cliente<input v-model="customerSearch" class="form-control" maxlength="120" :minlength="customerSearch.trim() ? 2 : undefined" placeholder="Almeno due caratteri, ricerca per prefisso" autocomplete="off"></label><button class="btn btn-primary" :disabled="busy" type="submit">Cerca clienti</button></form>
                    <p v-if="customersFailed" class="px-4 text-secondary" role="status">Ricerca non riuscita. Riprova: gli eventuali dati precedenti rimangono visibili.</p>
                    <p v-if="customersLoaded && customerSearchDirty" class="px-4 text-secondary" role="status">Ricerca modificata: premi Cerca clienti per aggiornare l’elenco.</p>
                    <p v-if="customersLoaded" class="px-4 text-secondary small">{{ customerAppliedSearch ? 'Prefisso applicato: ' + customerAppliedSearch : 'Tutti i clienti' }} · massimo 50 per pagina.</p>
                    <div v-if="customersLoaded && !customers.length" class="compact-empty">Nessun cliente corrisponde alla ricerca.</div>
                    <div v-if="customers.length" class="table-responsive"><table class="table" aria-label="Elenco clienti"><thead><tr><th>Cliente</th><th>Sicurezza</th><th>Conti / regole attive</th><th>Aperture</th><th></th></tr></thead><tbody><tr v-for="customer in customers" :key="customer.id"><td><strong class="text-break">{{ customer.name }}</strong><small class="d-block text-secondary text-break">{{ customer.email }}</small><small v-if="customer.is_admin" class="d-block text-secondary">Amministratore</small></td><td><small class="d-block">Email {{ customer.email_verified ? 'verificata' : 'da verificare' }}</small><small>MFA {{ customer.mfa_enabled ? 'attiva' : 'non attiva' }}</small></td><td>{{ customer.counts?.accounts ?? 0 }} conti · {{ customer.counts?.rules_enabled ?? 0 }} regole</td><td><span :class="['status-tag', customer.admin_copy_paused || customer.copy_paused ? 'disabled' : 'enabled']">{{ customer.admin_copy_paused ? 'Pausa amministrativa' : customer.copy_paused ? 'Pausa personale' : 'Abilitate' }}</span></td><td><button class="btn btn-outline-secondary btn-sm" :disabled="busy" @click="run(() => loadCustomer(customer.id))">Dettaglio cliente</button></td></tr></tbody></table></div>
                    <button v-if="nextCustomerCursor" class="btn btn-outline-secondary m-3" :disabled="busy || customerSearchDirty || customersFailed" @click="run(() => loadCustomers(true))">Carica altri clienti</button>
                </section>
                <p v-if="page === 'customers' && customerDetailFailed" class="alert alert-warning" role="status">Dettaglio non disponibile. Seleziona nuovamente il cliente per riprovare.</p>
                <section v-if="page === 'customers' && user.is_admin && customerDetail" ref="customerDetailPanel" class="surface" aria-label="Dettaglio cliente" tabindex="-1">
                    <div class="section-heading"><div><h2 class="text-break">{{ customerDetail.customer.name }}</h2><p class="text-break">{{ customerDetail.customer.email }}</p></div><button class="btn btn-outline-secondary btn-sm" :disabled="busy" @click="customerDetailVersion++; customerDetail = null; customerPauseReason = ''">Chiudi dettaglio</button></div>
                    <div class="px-4 pb-4"><div class="row g-3 mb-4"><div class="col-12 col-md-6"><strong>Piano {{ customerDetail.plan.name }}</strong><p class="text-secondary mb-0">{{ customerDetail.plan.max_copy_pairs }} coppie incluse · {{ customerDetail.counts.accounts }} conti · {{ customerDetail.counts.rules_enabled }} regole attive</p><p class="text-secondary">{{ customerDetail.counts.terminal_links }} collegamenti MetaTrader · {{ customerDetail.counts.ctrader_connections }} collegamenti cTrader</p></div><div class="col-12 col-md-6"><strong>Quota del mese UTC</strong><p class="text-secondary mb-0">{{ customerDetail.quota.used }} confermate · {{ customerDetail.quota.reserved }} prenotate</p><p class="text-secondary">{{ customerDetail.quota.monthly_trade_limit == null ? 'Aperture illimitate' : customerDetail.quota.remaining + ' aperture disponibili su ' + customerDetail.quota.monthly_trade_limit }} · dal {{ utcDate(customerDetail.quota.period_start) }} al {{ utcDate(customerDetail.quota.period_end) }} (fine esclusa)</p></div></div>
                    <div v-if="customerDetail.renewal" class="mb-4"><strong>{{ renewalNotices[customerDetail.renewal.state]?.title || 'Nessuna segnalazione sul rinnovo registrato' }}</strong><p v-if="customerDetail.renewal.provider" class="text-secondary mb-0">Provider: {{ providerName(customerDetail.renewal.provider) }}</p><p v-if="customerDetail.renewal.paid_until" class="text-secondary">Copertura registrata fino al {{ utcDate(customerDetail.renewal.paid_until) }} · UTC.</p></div>
                    <p><span :class="['status-tag', customerDetail.customer.admin_copy_paused ? 'disabled' : 'enabled']">{{ customerDetail.customer.admin_copy_paused ? 'Pausa amministrativa attiva' : 'Nessuna pausa amministrativa' }}</span><span class="ms-2 text-secondary">Pausa personale {{ customerDetail.customer.copy_paused ? 'attiva' : 'non attiva' }}</span></p>
                    <p class="help-text">Questa pausa blocca soltanto le nuove aperture. Chiusure e protezioni restano consentite; le richieste già inviate possono ancora essere eseguite. La pausa personale rimane indipendente.</p>
                    <p v-if="!user.email_verified_at" class="alert alert-info" role="status">Verifica la tua email prima di modificare la pausa di un cliente.</p>
                    <AdminBillingRefunds :key="`${customerSessionVersion}:${customerDetail.customer.id}`" :customer-id="customerDetail.customer.id" :owner-id="user.id" :session-version="customerSessionVersion" :context-current="customerBillingContextCurrent" :verified="!!user.email_verified_at" @session-expired="expireCustomerBillingSession" @forbidden="revokeCustomerBillingRights" />
                    <form @submit.prevent="toggleCustomerPause"><label class="field">{{ customerDetail.customer.admin_copy_paused ? 'Nota per l’audit del cliente' : 'Motivo della pausa (visibile nell’audit cliente)' }}<textarea v-model="customerPauseReason" class="form-control" :required="!customerDetail.customer.admin_copy_paused" :minlength="customerPauseReason ? 3 : undefined" maxlength="300" rows="3"></textarea></label><button class="btn btn-outline-secondary" :disabled="busy || !user.email_verified_at || (!customerDetail.customer.admin_copy_paused && customerPauseReason.trim().length < 3)" type="submit">{{ customerDetail.customer.admin_copy_paused ? 'Rimuovi pausa amministrativa' : 'Sospendi nuove aperture' }}</button></form></div>
                </section>
                <section v-if="page === 'activity'" class="surface"><div class="section-heading"><div><h2>Registro delle esecuzioni</h2><p>Ordini simulati, rifiuti del motore di rischio ed errori di elaborazione.</p></div><button class="btn btn-outline-secondary btn-sm" :disabled="busy" @click="run(() => loadActivity())">Aggiorna</button></div><div class="feature-note">Puoi richiedere il recupero delle sole esecuzioni paper interrotte dopo l’esaurimento dei tentativi. Il worker rivaluta impostazioni, rischio e quota UTC; gli esiti broker incerti non vengono reinviati.</div><div v-if="!executions.length" class="compact-empty">Nessuna esecuzione. Crea una regola e simula un evento master.</div><div v-else class="table-responsive"><table class="table" aria-label="Registro esecuzioni paper"><thead><tr><th>Data</th><th>Posizione / evento</th><th>Follower</th><th>Simbolo</th><th>Lotti</th><th>Esito</th><th>Recupero</th></tr></thead><tbody><tr v-for="e in executions" :key="e.id"><td class="text-nowrap">{{ time(e.created_at) }}</td><td>{{ e.event.position_ref }}<small class="d-block text-secondary">{{ e.event.kind === 'open' ? 'Apertura' : 'Chiusura' }} · {{ e.event.side.toUpperCase() }}</small></td><td>{{ accountName(e.rule.follower_account_id) }}</td><td>{{ e.event.symbol }}</td><td>{{ e.volume_micros ? lots(e.volume_micros) : '—' }}</td><td><span :class="['status-tag', e.status === 'simulated' ? 'enabled' : ['rejected', 'failed'].includes(e.status) ? 'rejected' : 'disabled']">{{ { simulated: 'Simulata', pending: 'In coda', rejected: 'Rifiutata', failed: 'Errore elaborazione' }[e.status] }}</span><small v-if="e.reason" class="d-block text-secondary mt-1">{{ reason[e.reason] || e.reason }}</small></td><td><button v-if="recoverablePaperExecution(e)" class="btn btn-outline-secondary btn-sm" :disabled="busy || (user.admin_copy_paused && e.event.kind === 'open')" @click="retryPaperExecution(e)">Riprova paper</button><small v-if="recoverablePaperExecution(e) && user.admin_copy_paused && e.event.kind === 'open'" class="d-block text-secondary mt-1">Ripresa delle aperture sospesa dall’amministrazione.</small></td></tr></tbody></table></div><button v-if="nextExecutions" class="btn btn-outline-secondary m-3" :disabled="busy" @click="run(() => loadActivity(true))">Carica precedenti</button></section>
                <section v-if="page === 'audit'" class="surface"><div class="section-heading"><div><h2>Traccia delle configurazioni</h2><p>Modifiche ai conti, regole ed eventi accettati.</p></div></div><div v-if="!audits.length" class="compact-empty">Nessuna modifica registrata.</div><div v-else class="table-responsive"><table class="table"><thead><tr><th>Data</th><th>Azione</th><th>Dettagli</th></tr></thead><tbody><tr v-for="a in audits" :key="a.id"><td>{{ time(a.created_at) }}</td><td>{{ a.action }}</td><td><code>{{ JSON.stringify(a.context) }}</code></td></tr></tbody></table></div><button v-if="nextAudit" class="btn btn-outline-secondary m-3" :disabled="busy" @click="run(() => loadAudit(true))">Carica precedenti</button></section>
                <template v-if="page === 'billing'">
                    <div v-if="!billingLoaded" class="surface compact-empty">Caricamento del piano e dei consumi…</div>
                    <template v-else-if="billing.entitlement">
                        <section v-if="billingRenewalNotice" class="surface" aria-label="Verifica rinnovo abbonamento">
                            <div class="section-heading"><div><h2>{{ billingRenewalNotice.title }}</h2><p>{{ billingRenewalNotice.description }}</p></div><span class="status-tag rejected">Verifica necessaria</span></div>
                            <p v-if="billing.renewal.provider" class="help-text">Provider: {{ providerName(billing.renewal.provider) }}.</p><p v-if="billing.renewal.paid_until" class="help-text">Copertura registrata per questo rinnovo fino al {{ utcDate(billing.renewal.paid_until) }} · UTC.</p>
                            <p class="help-text">Indicazione basata sui dati salvati: questa pagina non verifica l’esito presso il provider e non avvia addebiti. Consulta le notifiche e lo stato aggiornato prima di intervenire.</p>
                            <button class="btn btn-outline-secondary btn-sm" :disabled="busy" @click="navigate('monitoring')">Apri Centro notifiche</button>
                        </section>
                        <section class="surface">
                            <div class="section-heading"><div><h2>Il tuo piano</h2><p>I diritti mostrati sono quelli confermati dal server.</p></div><div class="d-flex gap-2 flex-wrap"><span v-if="(selectedProvider || subscriptionGateway) && (selectedProvider || subscriptionGateway).mode !== 'live'" class="status-tag demo-tag">PAGAMENTI DI TEST</span><button class="btn btn-outline-secondary btn-sm" :disabled="busy" @click="run(() => loadBilling())">Aggiorna piano</button></div></div>
                            <div class="billing-summary">
                                <div><span class="eyebrow">PIANO ATTUALE</span><h3>{{ billing.entitlement.plan?.name || 'Piano gratuito' }}</h3><span :class="['status-tag', billing.subscription?.status === 'past_due' || billing.subscription?.status === 'unpaid' ? 'rejected' : 'enabled']">{{ billing.entitlement.plan?.code === 'free' ? 'Piano gratuito' : billingStatus(billing.subscription?.status || billing.entitlement.subscription_status) }}</span><p v-if="billing.subscription">Stato abbonamento: {{ billingStatus(billing.subscription.status) }}.</p><p v-if="billing.subscription?.cancel_at_period_end">Rinnovo annullato. Copertura pagata fino al {{ utcDate(billing.subscription.paid_until) }}.</p><p v-else-if="billing.subscription?.paid_until">Copertura pagata fino al {{ utcDate(billing.subscription.paid_until) }}.</p></div>
                                <div v-if="billing.subscription" class="billing-subscription-actions"><span class="text-secondary small">{{ providerName(subscriptionProvider) }}</span><button v-if="subscriptionGateway?.capabilities?.portal" class="btn btn-outline-secondary" :disabled="busy || !subscriptionGateway?.configured" @click="openBillingPortal">Gestisci abbonamento</button><button v-else-if="subscriptionGateway?.capabilities?.cancel && !billing.subscription.cancel_at_period_end && !['canceled', 'incomplete_expired'].includes(billing.subscription.status)" class="btn btn-outline-secondary" :disabled="busy || !subscriptionGateway?.configured" @click="cancelSubscriptionConfirmation = true">Disdici rinnovo</button></div>
                            </div>
                            <div class="feature-note">Ogni nuova apertura copiata su un follower vale un trade. Chiusure e modifiche delle protezioni non consumano quota e restano consentite sulle posizioni già aperte.</div>
                        </section>
                        <div v-if="!availableProviders.length" class="alert alert-info" role="status">Nessun metodo di pagamento disponibile. Puoi usare il piano gratuito; i pagamenti saranno disponibili dopo l’attivazione di un provider configurato.</div>
                        <div v-if="cancelSubscriptionConfirmation" class="alert alert-warning billing-cancel-confirmation" role="alert"><div><strong>Confermi la disdetta del rinnovo?</strong><p>Non saranno richiesti nuovi addebiti mensili. La copertura già pagata resta valida fino alla scadenza indicata e le posizioni aperte continuano a essere gestite.</p></div><div class="d-flex gap-2 flex-wrap"><button class="btn btn-outline-secondary" :disabled="busy" @click="cancelSubscriptionConfirmation = false">Mantieni rinnovo</button><button class="btn btn-danger" :disabled="busy || !subscriptionGateway?.configured" @click="cancelBillingSubscription">Conferma disdetta</button></div></div>
                        <div v-if="billing.subscription && ['past_due', 'unpaid', 'incomplete', 'incomplete_expired'].includes(billing.subscription.status)" class="alert alert-warning" role="alert">Il pagamento dell’abbonamento richiede attenzione. Per le nuove aperture valgono soltanto i diritti indicati nel piano attuale.</div>
                        <div v-if="excessPairs" class="alert alert-warning" role="alert">{{ excessPairs }} coppie attive superano il piano. Soltanto le prime {{ billing.entitlement.max_copy_pairs }} regole abilitate, in ordine di creazione, possono ricevere nuove aperture. La gestione delle posizioni già aperte continua.</div>
                        <section class="surface">
                            <div class="section-heading"><div><h2>Consumo mensile</h2><p>Quote del mese dal {{ utcDate(billing.entitlement.period_start) }}. Rinnovo del contatore il {{ utcDate(billing.entitlement.period_end) }} · UTC.</p></div></div>
                            <div class="billing-usage">
                                <div class="billing-usage-values"><div><span>Coppie abilitate / incluse</span><strong>{{ enabledPairs }} / {{ billing.entitlement.max_copy_pairs }}</strong></div><div><span>Aperture confermate</span><strong>{{ billing.entitlement.used ?? 0 }}</strong></div><div><span>Aperture in attesa di esito</span><strong>{{ billing.entitlement.reserved ?? 0 }}</strong></div><div><span>Aperture ancora disponibili</span><strong>{{ billing.entitlement.remaining == null ? 'Illimitate' : billing.entitlement.remaining }}</strong></div></div>
                                <template v-if="quotaLimit != null"><div class="billing-quota-label"><span>{{ quotaTotal }} / {{ quotaLimit }} aperture utilizzate o prenotate</span><strong>{{ quotaPercent }}%</strong></div><div class="progress" role="progressbar" aria-label="Quota mensile occupata" :aria-valuenow="Math.min(quotaTotal, quotaLimit)" aria-valuemin="0" :aria-valuemax="quotaLimit"><div :class="['progress-bar', quotaReached ? 'bg-danger' : 'bg-success']" :style="{ width: `${quotaPercent}%` }"></div></div></template><p v-else class="mb-0 text-secondary">Il piano non applica un limite mensile di aperture.</p>
                                <p class="help-text mt-3 mb-0">Un esito incerto mantiene una prenotazione fino alla riconciliazione. Un ordine rifiutato con certezza non consuma il limite.</p>
                            </div>
                        </section>
                        <div v-if="quotaReached" class="alert alert-warning" role="alert">Quota mensile raggiunta o interamente prenotata. Le nuove aperture richiedono quota disponibile; chiusure e protezioni delle posizioni esistenti restano consentite.</div><div v-else-if="quotaNearLimit" class="alert alert-warning" role="status">Stai per raggiungere la quota mensile. Hai utilizzato o prenotato {{ quotaTotal }} delle {{ quotaLimit }} aperture incluse.</div>
                        <section class="surface">
                            <div class="section-heading"><div><h2>Piani disponibili</h2><p>Abbonamenti mensili per aggiungere coppie in copia o aumentare le aperture incluse.</p></div></div><div v-if="availableProviders.length" class="billing-provider-choice"><label class="field mb-0">Metodo di pagamento<select v-model="billingProvider" aria-label="Metodo di pagamento" class="form-select" :disabled="busy || activePendingCheckout"><option v-for="provider in availableProviders" :key="provider.code" :value="provider.code">{{ provider.name }}{{ provider.mode !== 'live' ? ' · Test' : '' }}</option></select></label><p class="help-text mb-0">Il prezzo e i limiti sono quelli del piano scelto. La conferma del pagamento viene verificata sul server.</p></div>
                            <div v-if="!checkoutPlans.some(plan => plan.code !== 'free')" class="compact-empty">I piani a pagamento non sono ancora disponibili.</div>
                            <div class="billing-plan-grid"><article v-for="plan in checkoutPlans" :key="plan.id" class="billing-plan-card"><span :class="['status-tag', plan.code === billing.entitlement.plan?.code ? 'enabled' : 'demo-tag']">{{ plan.code === billing.entitlement.plan?.code ? 'Piano attuale' : plan.code === 'free' ? 'Gratuito' : 'Mensile' }}</span><h3>{{ plan.name }}</h3><small v-if="plan.checkout_pending" class="text-secondary mb-2">Condizioni del checkout avviato</small><p class="billing-price">{{ plan.code === 'free' ? 'Gratuito' : money(plan.monthly_price_cents, plan.currency) }}<small v-if="plan.code !== 'free'"> / mese</small></p><p>{{ plan.max_copy_pairs }} {{ plan.max_copy_pairs === 1 ? 'coppia master / follower' : 'coppie master / follower' }}<br>{{ plan.monthly_trade_limit == null ? 'Aperture mensili illimitate' : `${plan.monthly_trade_limit} aperture al mese` }}</p><label v-if="plan.code !== 'free' && billingProvider === 'bancasella' && planSupportsProvider(plan, billingProvider) && canSubscribe" class="billing-recurring-consent"><input type="checkbox" class="form-check-input" :checked="hasRecurringConsent(plan)" :disabled="busy" @change="setRecurringConsent(plan, $event.target.checked)"><span>Autorizzo gli addebiti mensili di {{ money(plan.monthly_price_cents, plan.currency) }} con Banca Sella / Axerve fino alla disdetta.</span></label><p v-if="plan.code !== 'free' && selectedProvider && !planSupportsProvider(plan, billingProvider)" class="help-text">Piano non disponibile con {{ selectedProvider.name }}.</p><button v-if="plan.code !== 'free'" class="btn btn-primary w-100" :disabled="busy || !selectedProvider?.available || !planSupportsProvider(plan, billingProvider) || !canSubscribe || pendingBlocksPlan(plan) || (billingProvider === 'bancasella' && !hasRecurringConsent(plan))" @click="checkout(plan)">{{ billing.pending_checkout?.plan_id === plan.id && ['creating', 'open'].includes(billing.pending_checkout.status) ? 'Riprendi checkout' : 'Scegli piano' }}</button><small v-if="plan.code !== 'free' && !canSubscribe" class="d-block text-secondary mt-2">{{ billing.renewal?.state === 'uncertain' ? 'Verifica il rinnovo originale prima di avviare un nuovo acquisto.' : 'Gestisci l’abbonamento esistente dal portale clienti.' }}</small></article></div>
                            <div v-if="billing.pending_checkout?.status === 'completed' && canSubscribe" class="feature-note">Conferma del pagamento in attesa. Aggiorna il piano per verificare l’attivazione; non occorre effettuare un secondo pagamento.</div>
                        </section>
                        <BillingLifecycle :key="billingSessionVersion" :billing="billing" :owner-id="user.id" :session-version="billingSessionVersion" :context-current="billingContextCurrent" @refresh="run(() => loadBilling())" @session-expired="expireBillingSession" />
                        <section class="surface"><div class="section-heading"><div><h2>Storico pagamenti</h2><p>Pagamenti confermati e documenti disponibili per il tuo account.</p></div></div><div v-if="!billing.invoices.length" class="compact-empty">Nessun pagamento registrato.</div><div v-else class="table-responsive"><table class="table"><thead><tr><th>Provider</th><th>Data pagamento</th><th>Importo pagato</th><th>Stato</th><th>Documento</th></tr></thead><tbody><tr v-for="invoice in billing.invoices" :key="invoice.id"><td>{{ providerName(invoice.provider || 'stripe') }}</td><td>{{ invoice.paid_at ? time(invoice.paid_at) : '—' }}</td><td>{{ money(invoice.amount_paid, invoice.currency) }}</td><td>{{ billingStatus(invoice.status) }}</td><td><a v-if="invoiceUrl(invoice.hosted_invoice_url, invoice.provider || 'stripe')" :href="invoiceUrl(invoice.hosted_invoice_url, invoice.provider || 'stripe')" target="_blank" rel="noopener noreferrer">Apri fattura</a><span v-else>—</span></td></tr></tbody></table></div></section>
                    </template>
                </template>
                <template v-if="page === 'monitoring'">
                    <section class="surface monitoring-overview" aria-label="Stato del monitoraggio">
                        <div class="section-heading"><div><h2>Stato operativo</h2><p v-if="monitoring">Dati aggiornati al <time :datetime="monitoring.generated_at">{{ time(monitoring.generated_at) }}</time>. Aggiornamento manuale.</p><p v-else>Controlla i collegamenti e le operazioni del tuo workspace.</p></div><button class="btn btn-outline-secondary btn-sm" :disabled="busy" @click="run(() => refreshMonitoringPage())">Aggiorna monitoraggio</button></div>
                        <div v-if="monitoringFailed && monitoring" class="alert alert-warning monitoring-stale" role="status">Aggiornamento non riuscito. Stai visualizzando i dati precedenti: lo stato attuale dei collegamenti non è confermato.</div>
                        <div v-if="!monitoring" class="compact-empty">{{ monitoringFailed ? 'Monitoraggio non disponibile. Riprova con il pulsante Aggiorna monitoraggio.' : 'Caricamento dello stato operativo...' }}</div>
                        <template v-else>
                            <div class="monitoring-state"><span :class="['status-tag', monitoringTone(monitoring.summary.status)]" role="status">{{ monitoringStatus[monitoring.summary.status] || 'Stato da verificare' }}</span><span>{{ monitoring.summary.issues_total }} segnalazioni rilevate</span></div>
                            <p class="monitoring-scope">Riepilogo dei controlli disponibili. Consulta le pagine dei connettori anche per i rifiuti del broker.</p>
                            <div class="monitoring-summary">
                                <div><span>Connessioni online</span><strong>{{ monitoring.summary.connections_online }} / {{ monitoring.summary.connections_total }}</strong><small>{{ monitoring.summary.connections_attention }} da verificare</small></div>
                                <div><span>Comandi con esito incerto</span><strong>{{ monitoring.summary.uncertain_commands }}</strong><small>Richiedono riconciliazione</small></div>
                                <div><span>Attese prolungate</span><strong>{{ monitoring.summary.pending_stale }}</strong><small>Oltre {{ monitoring.thresholds.pending_stale_seconds }} secondi</small></div>
                                <div><span>Errori elaborazione paper</span><strong>{{ monitoring.summary.paper_failed }}</strong><small>Tentativi esauriti, da verificare</small></div>
                            </div>
                        </template>
                    </section>
                    <template v-if="monitoring">
                        <section v-if="monitoringRenewalNotice" class="surface" aria-label="Verifica rinnovo abbonamento">
                            <div class="section-heading"><div><h2>{{ monitoringRenewalNotice.title }}</h2><p>{{ monitoringRenewalNotice.description }}</p></div><span class="status-tag rejected">Verifica necessaria</span></div>
                            <p v-if="monitoring.billing_renewal.provider" class="help-text">Provider: {{ providerName(monitoring.billing_renewal.provider) }}.</p><p v-if="monitoring.billing_renewal.paid_until" class="help-text">Copertura registrata per questo rinnovo fino al {{ utcDate(monitoring.billing_renewal.paid_until) }} · UTC.</p>
                            <p class="help-text">Indicazione basata sui dati salvati: questa pagina non verifica l’esito presso il provider e non avvia addebiti. Consulta lo stato aggiornato prima di intervenire.</p>
                            <button class="btn btn-outline-secondary btn-sm" :disabled="busy" @click="navigate('billing')">Apri Abbonamento</button>
                        </section>
                        <section v-if="monitoringQuota" class="surface" aria-label="Quota mensile di copia">
                            <div class="section-heading"><div><h2>Quota mensile di copia</h2><p>Mese dal {{ utcDate(monitoringQuota.period_start) }}. Rinnovo del contatore il {{ utcDate(monitoringQuota.period_end) }} · UTC.</p></div><span :class="['status-tag', monitoringQuota.state === 'exhausted' ? 'rejected' : monitoringQuota.state === 'near_limit' ? 'disabled' : 'enabled']">{{ monitoringQuotaLabels[monitoringQuota.state] || 'Quota da verificare' }}</span></div>
                            <div class="billing-usage">
                                <div class="billing-usage-values"><div><span>Aperture confermate</span><strong>{{ monitoringQuota.used }}</strong></div><div><span>Aperture prenotate</span><strong>{{ monitoringQuota.reserved }}</strong></div><div><span>Limite mensile</span><strong>{{ monitoringQuota.monthly_trade_limit == null ? 'Illimitato' : monitoringQuota.monthly_trade_limit }}</strong></div><div><span>Aperture ancora disponibili</span><strong>{{ monitoringQuota.remaining == null ? 'Illimitate' : monitoringQuota.remaining }}</strong></div></div>
                                <p class="help-text mt-3">La quota comprende aperture confermate e prenotate, condivise fra paper, MT4 / MT5 e cTrader. Un esito incerto mantiene la prenotazione fino alla riconciliazione.</p>
                                <p v-if="monitoringQuota.state === 'near_limit'" class="help-text">Hai occupato almeno l’{{ monitoringQuota.warning_percent }}% della quota mensile.</p>
                                <p v-if="monitoringQuota.state === 'exhausted'" class="help-text">Le nuove aperture richiedono quota disponibile. Chiusure e protezioni delle posizioni esistenti restano consentite; il limite non chiude le posizioni.</p>
                                <button class="btn btn-outline-secondary btn-sm" :disabled="busy" @click="navigate('billing')">Apri Abbonamento</button>
                            </div>
                        </section>
                        <section class="surface"><div class="section-heading"><div><h2>Segnalazioni operative</h2><p>Apri la sezione interessata per verificare lo stato. Nessuna operazione viene reinviata da questa pagina.</p></div></div><div v-if="!monitoring.issues.length" class="compact-empty">Nessuna segnalazione nei dati rilevati.</div><ul v-else class="monitoring-issues" aria-label="Segnalazioni operative"><li v-for="issue in monitoring.issues" :key="issue.key"><div class="monitoring-issue-copy"><span :class="['status-tag', monitoringTone(issue.severity)]">{{ issue.severity === 'critical' ? 'Verifica necessaria' : issue.severity === 'info' ? 'Informazione' : 'Attenzione' }}</span><strong>{{ monitoringIssueLabel(issue.code) }}</strong><small v-if="issue.code === 'paper_failed'">Apri il Registro operazioni per valutare il recupero delle esecuzioni paper fallite.</small><small v-if="monitoringIssueConnection(issue)">{{ monitoringIssueConnection(issue) }}</small><small>{{ issue.count }} {{ issue.count === 1 ? 'segnalazione' : 'segnalazioni' }}</small></div><button class="btn btn-outline-secondary btn-sm" :disabled="busy" @click="navigate(monitoringDestination(issue.source))">Apri {{ monitoringSources[issue.source] || 'Registro operazioni' }}</button></li></ul></section>
                        <section class="surface"><div class="section-heading"><div><h2>Connessioni</h2><p>Online richiede un heartbeat recente e una sessione attiva. I collegamenti revocati restano visibili.</p></div></div><div v-if="!monitoring.connections.length" class="compact-empty">Nessun collegamento demo configurato. Puoi collegare cTrader oppure un terminale MT4 / MT5 dalle rispettive sezioni.</div><div v-else class="table-responsive"><table class="table" aria-label="Stato connessioni"><thead><tr><th>Collegamento</th><th>Piattaforma</th><th>Stato rilevato</th><th>Ultimo heartbeat</th><th>Verifiche richieste</th></tr></thead><tbody><tr v-for="connection in monitoring.connections" :key="connection.key"><td class="monitoring-connection-name">{{ connection.name }}</td><td>{{ connection.kind === 'ctrader' ? 'cTrader' : connection.kind.toUpperCase() }}</td><td><span :class="['status-tag', monitoringTone(connection.status)]">{{ monitoringConnectionStatus[connection.status] || 'Da verificare' }}</span></td><td>{{ connection.last_seen_at ? time(connection.last_seen_at) : 'Non ancora ricevuto' }}</td><td><span v-if="!connection.issues.length" class="text-secondary">Nessuna</span><ul v-else class="monitoring-connection-issues"><li v-for="code in connection.issues" :key="code">{{ monitoringIssueLabel(code) }}</li></ul></td></tr></tbody></table></div></section>
                        <section v-for="latencyPanel in monitoringLatencyPanels" :key="latencyPanel.key" class="surface"><div class="section-heading"><div><h2>{{ latencyPanel.title }}</h2><p>Fino a {{ latencyPanel.sample?.sample_limit ?? monitoring.thresholds.latency_sample_limit }} comandi confermati nelle ultime {{ latencyPanel.sample?.window_hours ?? monitoring.thresholds.latency_window_hours }} ore. Campione disponibile: {{ latencyPanel.sample?.samples ?? 0 }} comandi.</p></div></div><div class="table-responsive"><table class="table" :aria-label="latencyPanel.tableLabel"><thead><tr><th>Misura</th><th>Campioni validi</th><th>Mediana (p50)</th><th>p95</th><th>Massimo</th></tr></thead><tbody><tr v-for="row in latencyPanel.rows" :key="row.key"><td><strong>{{ row.name }}</strong><small class="d-block text-secondary">{{ row.description }}</small></td><td>{{ row.values?.samples ?? 0 }}</td><td>{{ row.values?.p50_ms == null ? 'Dati insufficienti' : milliseconds(row.values.p50_ms) }}</td><td>{{ row.values?.p95_ms == null ? 'Dati insufficienti' : milliseconds(row.values.p95_ms) }}</td><td>{{ row.values?.max_ms == null ? 'Dati insufficienti' : milliseconds(row.values.max_ms) }}</td></tr></tbody></table></div><div class="feature-note">Il p95 indica il tempo entro cui rientra almeno il 95% dei campioni validi di questa misura. {{ latencyPanel.note }}</div></section>
                    </template>
                    <section class="surface alert-center" aria-label="Centro notifiche">
                        <div class="section-heading"><div><h2>Centro notifiche</h2><p v-if="alertsLoaded">{{ unreadAlertCount }} {{ unreadAlertCount === 1 ? 'notifica da leggere' : 'notifiche da leggere' }}. Gli avvisi vengono creati per condizioni persistenti.</p><p v-else>Gli avvisi restano disponibili anche dopo il rientro della segnalazione.</p></div><button class="btn btn-outline-secondary btn-sm" :disabled="busy" @click="run(() => refreshAlertPanels())">Aggiorna notifiche</button></div>
                        <div v-if="alertsFailed" class="alert alert-warning alert-center-notice" role="status">{{ alertsLoaded ? 'Aggiornamento delle notifiche non riuscito. Stai visualizzando l’elenco precedente.' : 'Notifiche non disponibili. Usa Aggiorna notifiche per riprovare.' }}</div>
                        <div v-if="alertActionError" class="alert alert-danger alert-center-notice" role="status">{{ alertActionError }}</div><div v-if="alertNotice" class="alert alert-info alert-center-notice" role="status">{{ alertNotice }}</div>
                        <div v-if="!alertsLoaded && !alertsFailed" class="compact-empty">Caricamento delle notifiche...</div><div v-else-if="alertsLoaded && !operationalAlerts.length" class="compact-empty">Nessuna notifica registrata. Le segnalazioni correnti sono visibili nel riepilogo operativo.</div>
                        <ul v-if="operationalAlerts.length" class="operational-alert-list" aria-label="Notifiche operative">
                            <li v-for="alert in operationalAlerts" :key="alert.id" :class="{ 'operational-alert-unread': !alert.read_at }">
                                <div class="operational-alert-copy"><div class="operational-alert-tags"><span :class="['status-tag', alert.status === 'resolved' ? 'enabled' : monitoringTone(alert.severity)]">{{ alert.status === 'resolved' ? 'Rientrata' : 'Attiva' }}</span><span class="status-tag disabled">{{ alert.read_at ? 'Letta' : 'Da leggere' }}</span></div><h3>{{ monitoringIssueLabel(alert.code) }}</h3><p v-if="alert.code === 'paper_failed'">Il recupero paper può essere richiesto dal Registro operazioni dopo la verifica.</p><p>{{ monitoringSources[alert.source] || 'Registro operazioni' }}<span v-if="monitoringIssueConnection(alert)"> · {{ monitoringIssueConnection(alert) }}</span></p><p>Attivata il <time :datetime="alert.activated_at">{{ time(alert.activated_at) }}</time><span v-if="alert.resolved_at"> · Rientrata il <time :datetime="alert.resolved_at">{{ time(alert.resolved_at) }}</time></span></p><small>{{ alert.issue_count }} {{ alert.issue_count === 1 ? 'segnalazione nell’ultima rilevazione' : 'segnalazioni nell’ultima rilevazione' }}</small></div>
                                <div class="operational-alert-actions"><button v-if="!alert.read_at" class="btn btn-outline-secondary btn-sm" :disabled="busy" @click="markOperationalAlertRead(alert)">Segna come letta</button><button class="btn btn-outline-secondary btn-sm" :disabled="busy" @click="navigate(monitoringDestination(alert.source))">Verifica segnalazione</button></div>
                            </li>
                        </ul>
                        <button v-if="nextAlertCursor" class="btn btn-outline-secondary m-3" :disabled="busy" @click="run(() => loadOperationalAlerts(true))">Carica notifiche precedenti</button>
                        <div class="feature-note">Segnare una notifica come letta non risolve l’anomalia e non reinvia operazioni. Il rientro viene rilevato dai controlli successivi.</div>
                    </section>
                    <section class="surface" aria-label="Preferenze email operative"><div class="section-heading"><div><h2>Preferenze email operative</h2><p>Scegli se ricevere anche un’email per le nuove segnalazioni.</p></div></div>
                        <div v-if="alertPreferencesFailed" class="alert alert-warning alert-center-notice" role="status">{{ alertPreferences ? 'Preferenze non aggiornate. Sono mostrate le ultime impostazioni caricate.' : 'Preferenze email non disponibili. Usa Aggiorna notifiche per riprovare.' }}</div>
                        <div v-if="alertPreferencesError" class="alert alert-danger alert-center-notice" role="status">{{ alertPreferencesError }}</div><div v-if="alertPreferencesNotice" class="alert alert-info alert-center-notice" role="status">{{ alertPreferencesNotice }}</div>
                        <div v-if="!alertPreferences && !alertPreferencesFailed" class="compact-empty">Caricamento delle preferenze...</div>
                        <form v-if="alertPreferences" class="operational-email-form" aria-label="Preferenze email operative" @submit.prevent="saveAlertPreferences">
                            <p v-if="!alertPreferences.email_available" class="help-text">Il servizio email per gli avvisi operativi non è ancora disponibile. Le notifiche restano consultabili in questa pagina.</p>
                            <p v-if="!user.email_verified_at" class="help-text">Conferma l’indirizzo email in Sicurezza account per attivare gli avvisi email. <button class="btn-link-inline" type="button" :disabled="busy" @click="navigate('security')">Apri Sicurezza account</button></p>
                            <label class="operational-email-toggle"><input v-model="alertPreferenceDraft.email_enabled" class="form-check-input" type="checkbox" :disabled="busy || (!canEnableAlertEmail && !alertPreferenceDraft.email_enabled)"><span>Ricevi email per le nuove segnalazioni operative</span></label>
                            <label class="field">Quali notifiche inviare<select v-model="alertPreferenceDraft.email_min_severity" class="form-select" aria-label="Quali notifiche inviare" :disabled="busy || !canEnableAlertEmail || !alertPreferenceDraft.email_enabled"><option value="critical">Solo segnalazioni critiche</option><option value="warning">Segnalazioni critiche e avvisi</option></select></label>
                            <p class="help-text">L’email riguarda le nuove attivazioni delle condizioni persistenti, incluse quota mensile e verifiche dei rinnovi. Per ricevere l’avviso all’80% scegli «Segnalazioni critiche e avvisi». Il salvataggio della preferenza non conferma la consegna di un messaggio.</p><button class="btn btn-primary" :disabled="busy || (alertPreferenceDraft.email_enabled && !canEnableAlertEmail)">Salva preferenze email</button>
                        </form>
                    </section>
                </template>
                <template v-if="page === 'security'">
                    <div v-if="!securityLoaded" class="surface compact-empty">Caricamento delle impostazioni di sicurezza...</div>
                    <template v-else>
                        <section class="surface"><div class="section-heading"><div><h2>Indirizzo email</h2><p>{{ user.email }}</p></div><span :class="['status-tag', security.email_verified ? 'enabled' : 'disabled']">{{ security.email_verified ? 'Email verificata' : 'Email da verificare' }}</span></div><div v-if="!security.email_verified" class="security-body"><p>Conferma l'indirizzo per abilitare le nuove connessioni e le funzioni che richiedono un'email verificata.</p><button class="btn btn-outline-secondary" :disabled="busy" @click="resendVerification">Invia email di verifica</button><small class="d-block mt-3 text-secondary">La richiesta non conferma la consegna. L'email viene inviata dal servizio di notifiche configurato sul server.</small></div></section>
                        <section class="surface"><div class="section-heading"><div><h2>Autenticazione a due fattori</h2><p>Un codice temporaneo dell'app di autenticazione protegge l'accesso dopo la password.</p></div><span :class="['status-tag', security.two_factor_enabled ? 'enabled' : 'disabled']">{{ security.two_factor_enabled ? 'Secondo fattore attivo' : 'Secondo fattore non attivo' }}</span></div>
                            <div class="security-body">
                                <template v-if="!security.two_factor_enabled && !enrollment"><p>Usa un'app di autenticazione compatibile con i codici temporanei. La chiave viene mostrata soltanto durante la configurazione.</p><p v-if="!security.email_verified" class="help-text">Conferma prima l'indirizzo email per attivare il secondo fattore.</p><form aria-label="Attivazione secondo fattore" @submit.prevent="beginEnrollment"><label class="field">Password attuale per attivare il secondo fattore<input v-model="factorPassword" class="form-control" type="password" required autocomplete="current-password"></label><button class="btn btn-primary" :disabled="busy || !security.email_verified">Configura secondo fattore</button></form></template>
                                <form v-else-if="enrollment" aria-label="Conferma secondo fattore" @submit.prevent="confirmEnrollment"><p>Aggiungi nell'app un account con chiave manuale e codice temporaneo di 6 cifre. Mantieni questa chiave privata.</p><label class="field">Chiave manuale autenticatore<input :value="enrollment.secret" class="form-control security-code" readonly autocomplete="off" spellcheck="false" @focus="$event.target.select()"></label><button type="button" class="btn btn-outline-secondary mb-3" :disabled="busy" @click="copyEnrollmentKey">Copia chiave</button><p class="help-text">Configurazione valida fino al {{ time(enrollment.expires_at) }}. La chiave non viene inviata a servizi esterni per generare immagini.</p><label class="field">Codice app per confermare l'attivazione<input v-model="enrollmentCode" class="form-control security-code" type="text" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required></label><div class="d-flex gap-2 flex-wrap"><button class="btn btn-primary" :disabled="busy">Conferma attivazione</button><button type="button" class="btn btn-outline-secondary" :disabled="busy" @click="enrollment = null; enrollmentCode = ''">Annulla configurazione</button></div></form>
                                <template v-else><p>Codici di recupero ancora disponibili: <strong>{{ security.recovery_codes_remaining }}</strong>. Ogni codice pu&ograve; essere usato una sola volta.</p><form aria-label="Gestione secondo fattore" @submit.prevent="manageTwoFactor($event.submitter?.value || 'regenerate')"><label class="field">Password attuale per gestire il secondo fattore<input v-model="factorPassword" class="form-control" type="password" required autocomplete="current-password"></label><label v-if="!useFactorRecovery" class="field">Codice app per gestire il secondo fattore<input v-model="factorCode" class="form-control security-code" required inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code"></label><label v-else class="field">Codice di recupero per gestire il secondo fattore<input v-model="factorRecovery" class="form-control security-code" required autocomplete="off" spellcheck="false" maxlength="100"></label><button class="btn-link-inline mb-3" type="button" :disabled="busy" @click="useFactorRecovery = !useFactorRecovery">{{ useFactorRecovery ? 'Usa il codice dell’app' : 'Usa un codice di recupero' }}</button><p class="help-text">Usa un codice appena generato: un codice gi&agrave; utilizzato non viene accettato. Rigenerare i codici di recupero invalida quelli precedenti.</p><div class="d-flex gap-2 flex-wrap"><button class="btn btn-outline-secondary" type="submit" value="regenerate" :disabled="busy">Rigenera codici di recupero</button><button class="btn btn-outline-danger" type="submit" value="disable" :disabled="busy">Disattiva secondo fattore</button></div></form></template>
                                <div v-if="recoveryCodes.length" class="security-recovery" role="status"><h3>Salva i codici di recupero</h3><p>Questi codici sono mostrati una sola volta. Conservali in un luogo privato prima di lasciare questa pagina.</p><ul aria-label="Codici di recupero appena creati"><li v-for="code in recoveryCodes" :key="code"><code>{{ code }}</code></li></ul><button class="btn btn-outline-secondary btn-sm" type="button" @click="recoveryCodes = []">Ho salvato i codici</button></div>
                            </div>
                        </section>
                        <section class="surface"><div class="section-heading"><div><h2>Cambia password</h2><p>La modifica mantiene questa sessione e richiede un nuovo accesso sugli altri dispositivi.</p></div></div><form class="security-body" aria-label="Cambio password" @submit.prevent="changePassword"><label class="field">Password attuale<input v-model="securityPassword.current_password" class="form-control" type="password" required autocomplete="current-password"></label><label class="field">Nuova password<input v-model="securityPassword.password" class="form-control" type="password" required minlength="12" autocomplete="new-password"></label><label class="field">Conferma nuova password<input v-model="securityPassword.password_confirmation" class="form-control" type="password" required minlength="12" autocomplete="new-password"></label><p class="help-text">Almeno 12 caratteri, con lettere e numeri. Il secondo fattore, se attivo, resta abilitato.</p><template v-if="security.two_factor_enabled"><label v-if="!passwordUsesRecovery" class="field">Codice app per cambio password<input v-model="securityPassword.code" class="form-control security-code" required inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code"></label><label v-else class="field">Codice di recupero per cambio password<input v-model="securityPassword.recovery_code" class="form-control security-code" required autocomplete="off" spellcheck="false" maxlength="100"></label><button type="button" class="btn-link-inline mb-3" :disabled="busy" @click="passwordUsesRecovery = !passwordUsesRecovery">{{ passwordUsesRecovery ? 'Usa il codice dell’app' : 'Usa un codice di recupero' }}</button></template><button class="btn btn-primary" :disabled="busy">Aggiorna password</button></form></section>
                    </template>
                </template>
                <template v-if="page === 'billing-plans' && user.is_admin">
                    <section class="surface"><div class="section-heading"><div><h2>Provider di pagamento</h2><p>Scegli i metodi disponibili per i nuovi acquisti. Disattivare un provider non annulla gli abbonamenti esistenti.</p></div></div><div v-if="!billingProvidersLoaded" class="compact-empty">Caricamento dei provider…</div><div v-else-if="!billingProviders.length" class="compact-empty">Nessun provider disponibile.</div><div v-else class="table-responsive"><table class="table"><thead><tr><th>Provider</th><th>Ambiente</th><th>Configurazione server</th><th>Nuovi acquisti</th><th></th></tr></thead><tbody><tr v-for="provider in billingProviders" :key="provider.code"><td><strong>{{ provider.name }}</strong></td><td><span :class="['status-tag', provider.mode === 'live' ? 'enabled' : 'demo-tag']">{{ provider.mode === 'live' ? 'Produzione' : 'Test / sandbox' }}</span></td><td>{{ provider.configured ? 'Configurato' : 'Configurazione richiesta' }}</td><td><span :class="['status-tag', provider.available ? 'enabled' : 'disabled']">{{ provider.enabled ? provider.configured ? 'Disponibile' : 'In attesa di configurazione' : 'Disattivato' }}</span></td><td><button class="btn btn-outline-secondary btn-sm" :disabled="busy" @click="toggleBillingProvider(provider)" :aria-label="`${provider.enabled ? 'Disattiva' : 'Attiva'} ${provider.name}`">{{ provider.enabled ? 'Disattiva' : 'Attiva' }}</button></td></tr></tbody></table></div><div class="feature-note">Le credenziali restano sul server. L’attivazione rende visibile il provider soltanto quando la configurazione è completa e il piano lo supporta.</div></section>
                    <section class="surface"><div class="section-heading"><div><h2>Catalogo piani</h2><p>Le modifiche valgono per le nuove attivazioni. Gli abbonamenti esistenti conservano i limiti concordati.</p></div><button class="btn btn-primary" :disabled="busy" @click="showPanel('billing-plan')">Nuovo piano</button></div><div v-if="!billingPlansLoaded" class="compact-empty">Caricamento dei piani…</div><div v-else-if="!billingPlans.length" class="compact-empty">Nessun piano configurato.</div><div v-else class="table-responsive"><table class="table"><thead><tr><th>Piano</th><th>Prezzo mensile</th><th>Coppie incluse</th><th>Aperture / mese</th><th>Stato</th><th></th></tr></thead><tbody><tr v-for="plan in billingPlans" :key="plan.id"><td><strong>{{ plan.name }}</strong><small class="d-block text-secondary">{{ plan.code }}</small></td><td>{{ plan.code === 'free' ? 'Gratuito' : money(plan.monthly_price_cents, plan.currency) }}</td><td>{{ plan.max_copy_pairs }}</td><td>{{ plan.monthly_trade_limit == null ? 'Illimitate' : plan.monthly_trade_limit }}</td><td><span :class="['status-tag', plan.active ? 'enabled' : 'disabled']">{{ plan.active ? 'Disponibile' : 'Non pubblicato' }}</span></td><td><button class="btn btn-outline-secondary btn-sm" :disabled="busy" @click="showPanel('billing-plan', plan)" :aria-label="`Modifica piano ${plan.name}`">Modifica</button></td></tr></tbody></table></div></section>
                </template>
                <footer class="workspace-footer"><span>Duplikat · Trade Copier</span><span>{{ tradingLiveEnabled || hasLiveAccounts ? 'Paper, demo e live separati' : 'Paper e conti demo · Live disattivato sul server' }}</span></footer>
            </main>
        </div>
        <div v-if="panel" class="drawer-overlay" @click.self="!busy && (panel = null)"><section ref="drawer" tabindex="-1" class="config-drawer" role="dialog" aria-modal="true" aria-labelledby="drawer-title"><header><div><span class="eyebrow">CONFIGURAZIONE</span><h2 id="drawer-title">{{ panel === 'billing-plan' ? editId ? 'Modifica piano' : 'Nuovo piano' : panel === 'terminal' ? tradingLiveEnabled ? 'Collega un terminale' : 'Collega un terminale demo' : panel === 'terminal-token' ? 'Salva il token dell’agente' : panel === 'account' ? editId ? account.mode !== 'paper' ? brokerEnvironment(account) === 'live' ? 'Limiti del conto live' : 'Limiti del conto demo' : 'Limiti del conto' : 'Aggiungi conto paper' : panel === 'rule' ? 'Impostazioni di copia' : 'Simula un trade' }}</h2></div><button class="icon-btn" aria-label="Chiudi pannello" :disabled="busy" @click="panel = null"><i aria-hidden="true" class="bi bi-x-lg"></i></button></header><div v-if="error" class="alert alert-danger" role="alert">{{ error }}</div>
            <section v-if="configurationNotice" class="alert alert-warning" role="status" aria-label="Impostazioni da verificare">
                <p class="mb-0">{{ configurationNotice }}</p>
                <template v-if="!configurationState.exhausted"><p class="help-text mt-2 mb-2">Ricaricare sostituisce le modifiche della bozza con le impostazioni aggiornate.</p><button type="button" class="btn btn-outline-secondary btn-sm" :disabled="busy || configurationState.reloading" @click="reloadConfiguration">{{ configurationState.reloading ? 'Ricaricamento…' : 'Ricarica impostazioni' }}</button></template>
                <p v-if="configurationState.reloadError" class="help-text mt-2 mb-0">{{ configurationState.reloadError }}</p>
            </section>
            <form v-if="panel === 'billing-plan' && user.is_admin" @submit.prevent="saveBillingPlan">
                <p class="help-text">Configura prezzo mensile, coppie e aperture incluse. Per i piani a pagamento configura i riferimenti dei provider desiderati, con la stessa valuta e lo stesso importo mensile.</p>
                <label class="field">Codice piano<input v-model="billingPlan.code" class="form-control" required maxlength="60" pattern="[a-z][a-z0-9_-]*" :disabled="!!editId" autocomplete="off" placeholder="Es. professional"></label>
                <label class="field">Nome del piano<input v-model="billingPlan.name" class="form-control" required maxlength="100"></label>
                <label class="field">Valuta<select v-model="billingPlan.currency" class="form-select"><option value="eur">EUR</option><option value="usd">USD</option><option value="gbp">GBP</option></select></label>
                <template v-if="billingPlan.code !== 'free'"><label class="field">Prezzo mensile<input v-model="billingPlan.monthlyPrice" class="form-control" type="number" min="0.01" max="1000000" step="0.01" required inputmode="decimal"></label><label class="field">ID prezzo mensile Stripe<input v-model="billingPlan.stripePrice" class="form-control" maxlength="255" pattern="price_[A-Za-z0-9_]+" placeholder="price_…" autocomplete="off" spellcheck="false"></label><label class="field">ID piano mensile PayPal<input v-model="billingPlan.paypalPlan" class="form-control" maxlength="255" pattern="P-[A-Za-z0-9]+" placeholder="P-…" autocomplete="off" spellcheck="false"></label><label class="symbol-option"><span>Disponibile con Banca Sella / Axerve</span><input v-model="billingPlan.bancasellaEnabled" type="checkbox" class="form-check-input"></label></template>
                <label class="field">Coppie master / follower incluse<input v-model.number="billingPlan.maxPairs" class="form-control" type="number" min="1" max="100" step="1" required></label>
                <label class="symbol-option"><span>Aperture mensili illimitate</span><input v-model="billingPlan.unlimited" class="form-check-input" type="checkbox"></label>
                <label v-if="!billingPlan.unlimited" class="field">Aperture incluse al mese<input v-model.number="billingPlan.monthlyTrades" class="form-control" type="number" min="1" max="100000000" step="1" required></label>
                <label class="symbol-option"><span>Piano disponibile agli utenti</span><input v-model="billingPlan.active" class="form-check-input" type="checkbox" :disabled="billingPlan.code === 'free'"></label>
                <p class="help-text mt-3">Il piano gratuito mantiene prezzo zero. Salvare un piano non modifica i prezzi dei provider e non addebita alcun cliente.</p>
                <button class="btn btn-primary w-100" :disabled="busy">Salva piano</button>
            </form>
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
            <form v-if="panel === 'account'" :inert="accountConfiguration.reloading ? true : undefined" @submit.prevent="saveAccount">
                <div v-if="error" class="alert alert-danger" role="alert">{{ error }}</div>
                <template v-if="!editId"><label class="field">Nome del conto<input v-model="account.name" class="form-control" placeholder="Es. Master principale" required maxlength="80"></label><label class="field">Piattaforma prevista<select v-model="account.platform" class="form-select"><option value="mt5">MetaTrader 5</option><option value="mt4">MetaTrader 4</option><option value="ctrader">cTrader (paper)</option><option value="paper">Paper generico</option></select></label><label class="field">Broker / server di riferimento<input v-model="account.broker" class="form-control" required maxlength="80" placeholder="Es. Demo Broker"></label><label class="field">Identificativo conto<input v-model="account.login" class="form-control" required maxlength="80" placeholder="Es. demo-001" autocomplete="off"></label></template>
                <div class="settings-divider">{{ account.mode !== 'paper' ? 'LIMITI CONTO DEMO' : 'LIMITI PAPER' }}</div>
                <label class="field">Massimo per ordine (lotti)<input v-model.number="account.maxOrder" class="form-control" type="number" min="0.01" max="100" step="0.01" required></label>
                <label class="field">Esposizione massima aperta (lotti)<input v-model.number="account.maxExposure" class="form-control" type="number" :min="account.maxOrder" max="1000" step="0.01" required></label>
                <label class="field">Esposizione massima per simbolo (lotti)<input v-model="account.maxSymbolExposure" class="form-control" type="text" inputmode="decimal" placeholder="Nessun limite aggiuntivo" autocomplete="off"></label>
                <p v-if="symbolExposureError" class="help-text text-warning" role="status">{{ symbolExposureError }}</p>
                <p class="help-text">Lascia vuoto per non aggiungere questo limite. Si sommano i lotti lordi BUY e SELL dello stesso strumento sul follower, senza compensarli, comprese le posizioni manuali rilevate e le aperture incerte. Il limite totale resta valido. Questo limite lascia disponibili chiusure, riduzioni e aggiornamenti SL/TP e non misura la perdita monetaria.</p>
                <label class="field">Massimo posizioni contemporanee<input v-model="account.maxOpenPositions" class="form-control" type="text" inputmode="numeric" maxlength="3" placeholder="Nessun limite aggiuntivo" autocomplete="off"></label>
                <p v-if="positionLimitError" class="help-text text-warning" role="status">{{ positionLimitError }}</p>
                <p class="help-text">Lascia vuoto per non aggiungere questo limite. Sul follower si contano posizioni rilevate, anche manuali, e aperture incerte in modo conservativo. Chiusure, riduzioni e SL/TP restano consentiti; abbassare il limite non chiude posizioni. Operazioni esterne successive allo snapshot possono superarlo.</p>
                <section aria-label="Limiti monetari e margine" class="my-4">
                    <div class="settings-divider">LIMITI MONETARI E MARGINE</div>
                    <p class="help-text">Valuta del conto: {{ account.currency || 'non disponibile' }}. Le soglie usano dati economici verificati e recenti. Il margine viene controllato sullo snapshot corrente, senza stimare il margine del nuovo ordine. Chiusure e protezioni restano disponibili.</p>
                    <p v-if="account.mode === 'paper'" class="help-text">Il conto paper non dispone di dati economici verificati per questi limiti.</p>
                    <div v-if="accountEconomicSnapshot" class="border rounded p-3 mb-3" aria-label="Dati economici del broker"><strong>Dati rilevati dal broker</strong><dl class="row small mb-2"><dt class="col-6">Equity</dt><dd class="col-6 text-break">{{ economicAmount(accountEconomicSnapshot.equity) }} {{ accountEconomicSnapshot.currency }}</dd><dt class="col-6">Margine libero</dt><dd class="col-6 text-break">{{ economicAmount(accountEconomicSnapshot.free_margin) }} {{ accountEconomicSnapshot.free_margin === null ? '' : accountEconomicSnapshot.currency }}</dd><dt class="col-6">Margine usato</dt><dd class="col-6 text-break">{{ economicAmount(accountEconomicSnapshot.margin_used) }} {{ accountEconomicSnapshot.margin_used === null ? '' : accountEconomicSnapshot.currency }}</dd><dt class="col-6">Risultato flottante</dt><dd class="col-6 text-break">{{ economicAmount(accountEconomicSnapshot.unrealized_pnl) }} {{ accountEconomicSnapshot.currency }}</dd></dl><small>Rilevati il {{ time(accountEconomicSnapshot.observed_at) }}. I dati richiesti vengono verificati di nuovo prima delle nuove aperture.</small></div>
                    <p v-else-if="account.mode !== 'paper'" class="help-text">Dati economici del broker non disponibili. Le soglie configurate bloccano le nuove aperture finché mancano dati verificati e recenti.</p>
                    <fieldset :disabled="busy || account.mode === 'paper' || !account.currency">
                        <label class="field">Margine libero minimo<input v-model="accountRisk.minFreeMargin" class="form-control" inputmode="decimal" autocomplete="off" placeholder="Nessun limite aggiuntivo"></label>
                        <label class="field">Livello di margine minimo (%)<input v-model="accountRisk.minMarginLevel" class="form-control" inputmode="decimal" autocomplete="off" placeholder="Nessun limite aggiuntivo"></label>
                        <label class="field">Perdita flottante massima<input v-model="accountRisk.maxFloatingLoss" class="form-control" inputmode="decimal" autocomplete="off" placeholder="Nessun limite aggiuntivo"></label>
                        <label class="field">Rischio stimato massimo per operazione<input v-model="accountRisk.maxTradeRisk" class="form-control" inputmode="decimal" autocomplete="off" placeholder="Nessun limite aggiuntivo" :disabled="!['terminal_demo', 'terminal_live'].includes(account.mode)"></label>
                    </fieldset>
                    <p class="help-text">Il rischio per operazione richiede SL e valore del tick verificato nella valuta del conto. Senza dati necessari le nuove aperture restano bloccate; nessuna soglia garantisce la perdita monetaria effettiva.</p>
                    <p v-if="accountRiskError" class="help-text text-warning" role="status">{{ accountRiskError }}</p><button type="button" class="btn btn-outline-secondary btn-sm" :disabled="busy" @click="resetAccountRisk">Rimuovi limiti monetari</button>
                </section>
                <p v-if="account.mode !== 'paper'" class="help-text">I limiti si applicano ai volumi copiati sul conto autorizzato. I minimi e gli step sono verificati con le specifiche del broker.</p><p v-else class="help-text">Valuta EUR, step 0,01 lotti. I limiti sono sui volumi, non sulla perdita monetaria. Per collegare conti cTrader usa la sezione del connettore.</p>
                <button class="btn btn-primary w-100" :disabled="busy || !!positionLimitError || !!symbolExposureError || !!accountRiskError || configurationBlocked">Salva conto</button>
            </form>
            <form v-if="panel === 'rule'" :inert="ruleConfiguration.reloading ? true : undefined" @submit.prevent="saveRule">
                <div v-if="error" class="alert alert-danger" role="alert">{{ error }}</div>
                <template v-if="!editId"><label class="field">Conto master<select aria-label="Conto master" v-model="rule.master_account_id" class="form-select" required @change="rule.follower_account_id = ''"><option disabled value="">Seleziona il master</option><option v-for="a in masters" :key="a.id" :value="a.id">{{ ruleAccountLabel(a) }}</option></select></label><label class="field">Conto follower<select aria-label="Conto follower" v-model="rule.follower_account_id" class="form-select" required><option disabled value="">Seleziona il follower</option><option v-for="a in followers" :key="a.id" :value="a.id">{{ ruleAccountLabel(a) }}</option></select></label></template>
                <section class="border rounded p-3 mb-4" aria-label="Riepilogo della coppia">
                    <h3 class="fs-6">Coppia e limiti del follower</h3>
                    <p class="help-text mb-1">Master <strong class="text-break">{{ ruleMaster?.name || (rule.master_account_id ? 'Conto non disponibile' : 'Non selezionato') }}</strong> → Follower <strong class="text-break">{{ ruleFollower?.name || (rule.follower_account_id ? 'Conto non disponibile' : 'Non selezionato') }}</strong></p>
                    <p class="help-text">Ambiente: {{ ruleMaster?.mode === "paper" && ruleFollower?.mode === "paper" ? "Paper" : ruleMaster && ruleFollower ? modeLabel(ruleMaster.mode) + " / " + modeLabel(ruleFollower.mode) : "Non disponibile" }}</p>
                    <dl class="row small mb-2"><dt class="col-7">Massimo per ordine</dt><dd class="col-5">{{ accountVolumeSummary(ruleFollower, 'max_order_micros') }}</dd><dt class="col-7">Esposizione totale</dt><dd class="col-5">{{ accountVolumeSummary(ruleFollower, 'max_exposure_micros') }}</dd><dt class="col-7">Esposizione per simbolo</dt><dd class="col-5">{{ symbolExposureSummary(ruleFollower) }}</dd><dt class="col-7">Posizioni contemporanee</dt><dd class="col-5">{{ positionLimitSummary(ruleFollower) }}</dd></dl>
                    <ul class="small ps-3 mb-2"><li v-for="message in rulePairPauses" :key="message">{{ message }}</li></ul>
                    <p class="help-text mb-0">Riepilogo delle impostazioni caricate. Stato dei collegamenti e controlli sulle nuove aperture restano da verificare. {{ terminalNettingAccount(ruleFollower) ? 'Chiusure e riduzioni delle copie esistenti restano soggette ai controlli del connettore.' : 'Chiusure e protezioni delle copie esistenti restano gestibili.' }}</p>
                    <p v-if="terminalNettingAccount(ruleFollower)" class="help-text mt-2 mb-0">Follower MT5 netting: ogni strumento deve essere usato esclusivamente da Duplikat. Le copie aggregate richiedono direzione e SL/TP identici; le modifiche successive degli SL/TP non sono copiate. Sono richiesti un Expert Advisor aggiornato e l’abilitazione sul terminale.</p>
                    <p v-if="ruleNettingError" class="help-text text-warning mt-2 mb-0" role="status">{{ ruleNettingError }}</p>
                    <p v-if="ruleEnvironmentError" class="help-text text-warning mt-2 mb-0" role="status">{{ ruleEnvironmentError }}</p>
                </section>
                <section v-if="ctraderMappingPair && ctraderPendingEnabled" class="border rounded p-3 mb-4" aria-label="Ordini pendenti cTrader">
                    <h3 class="fs-6">Ordini pendenti cTrader</h3>
                    <p class="help-text mb-0">La copia degli ordini LIMIT e STOP è abilitata sul server per le coppie cTrader. Viene gestito un comando alla volta. Le nuove copie di ordini pendenti non sono compatibili con fasce UTC, dimensionamenti economici o limiti monetari del follower.</p>
                    <p v-if="pendingDraftRestricted" class="help-text text-warning mt-2 mb-0" role="status">Questa bozza include fasce UTC o impostazioni economiche: le nuove copie di ordini pendenti resteranno bloccate. Le impostazioni delle operazioni market restano separate.</p>
                </section>
                <section aria-label="Modelli personali" class="mb-4">
                    <div class="settings-divider">MODELLI PERSONALI</div>
                    <p class="help-text">Riutilizza dimensionamento, simboli e filtri delle nuove aperture. I modelli non includono conti o corrispondenze dei broker.</p>
                    <button type="button" class="btn btn-outline-secondary btn-sm" :aria-expanded="ruleTemplatesOpen" aria-controls="rule-templates-panel" @click="toggleRuleTemplates">{{ ruleTemplatesOpen ? 'Nascondi modelli' : 'Mostra modelli' }}</button>
                    <div v-if="ruleTemplatesOpen" id="rule-templates-panel" class="mt-3">
                        <div class="d-flex align-items-center justify-content-between gap-2 mb-3"><small class="text-secondary">{{ ruleTemplatesLoaded ? `${ruleTemplates.length} / 20 modelli` : 'Fino a 20 modelli personali' }}</small><button type="button" class="btn-link-inline" :disabled="busy || ruleTemplatesLoading || ruleTemplateBusy" @click="loadRuleTemplates">Aggiorna modelli</button></div>
                        <p v-if="ruleTemplatesLoading" class="help-text" role="status">Caricamento dei modelli…</p>
                        <p v-else-if="ruleTemplatesLoaded && !ruleTemplates.length" class="help-text">Non hai ancora modelli. Salva le impostazioni della bozza per riutilizzarle.</p>
                        <div v-if="ruleTemplateError" class="alert alert-warning" role="alert">{{ ruleTemplateError }}</div>
                        <p v-if="ruleTemplateNotice" class="help-text" role="status">{{ ruleTemplateNotice }}</p>
                        <label class="field">Modello da usare<select v-model="ruleTemplateSelected" class="form-select" aria-label="Modello da usare" :disabled="busy || ruleTemplatesLoading || ruleTemplateBusy || !ruleTemplates.length"><option value="">Seleziona un modello</option><option v-for="item in ruleTemplates" :key="item.id" :value="String(item.id)">{{ item.name }}</option></select></label>
                        <div v-if="selectedRuleTemplate" class="border rounded p-3 mb-3" aria-label="Riepilogo modello">
                            <strong class="text-break">{{ selectedRuleTemplate.name }}</strong><p class="help-text mb-1">{{ sizingSummary(selectedRuleTemplate) }} · {{ selectedRuleTemplate.symbols.join(', ') }}</p><small v-for="(line, index) in openingPolicySummary(selectedRuleTemplate)" :key="index" class="d-block text-secondary">{{ line }}</small>
                        </div>
                        <p class="help-text">Applica alla bozza sostituisce dimensionamento, simboli e filtri. Premi Salva impostazioni per applicarli alla regola.</p>
                        <button type="button" class="btn btn-outline-primary btn-sm mb-3" :disabled="busy || ruleTemplatesLoading || ruleTemplateBusy || !selectedRuleTemplate || configurationBlocked" @click="applyRuleTemplate">Applica alla bozza</button>
                        <label class="field">Nome del modello<input v-model="ruleTemplateName" class="form-control" maxlength="80" autocomplete="off" placeholder="Es. EURUSD solo BUY" :disabled="busy || ruleTemplateBusy" @keydown.enter.prevent="saveRuleTemplate"></label>
                        <p v-if="ruleTemplateDraftError" class="help-text text-warning" role="status">{{ ruleTemplateDraftError }}</p>
                        <button type="button" class="btn btn-outline-secondary btn-sm" :disabled="busy || ruleTemplatesLoading || ruleTemplateBusy || !validRuleTemplateName || !portableRuleDraft" @click="saveRuleTemplate">Salva come modello</button>
                        <div class="mt-3"><button type="button" class="btn btn-outline-secondary btn-sm" :disabled="busy || ruleTemplatesLoading || ruleTemplateBusy || !selectedRuleTemplate" @click="deleteRuleTemplate">Elimina modello</button><p class="help-text mt-2 mb-0">Eliminare un modello non modifica le regole o la bozza.</p></div>
                    </div>
                </section>
                <div class="settings-divider">COPY SETTINGS</div>
                <label class="field">Dimensionamento volume<select v-model="ruleSizing.mode" class="form-select" aria-label="Dimensionamento volume" @change="invalidSavedRuleRisk = false"><option value="multiplier">Moltiplicatore</option><option value="fixed">Lotto fisso</option><option value="equity_proportional" :disabled="!(brokerMappingPair && ruleMaster?.currency && ruleMaster.currency === ruleFollower?.currency) && ruleSizing.mode !== 'equity_proportional'">Proporzionale all’equity</option><option value="risk_percent" :disabled="!(brokerMappingPair && terminalRule) && ruleSizing.mode !== 'risk_percent'">Percentuale di rischio con SL</option></select></label>
                <template v-if="ruleSizing.mode === 'multiplier'"><label class="field">Moltiplicatore volume<input v-model.number="rule.multiplier" class="form-control" type="number" min="0.0001" max="10" step="0.0001" required></label><p class="help-text">0,10 lotti sul master × 0,50 = 0,05 lotti sul follower. Arrotondamento per difetto allo step del conto.</p></template>
                <template v-else-if="ruleSizing.mode === 'fixed'"><label class="field">Lotto fisso follower<input v-model="ruleSizing.fixedLots" class="form-control" inputmode="decimal" maxlength="11" placeholder="0.10" aria-label="Lotto fisso follower" required></label><p class="help-text">Ogni nuova apertura richiede questo volume sul follower, indipendentemente dal volume master. Sono ammessi fino a 100 lotti e 6 decimali; il volume viene arrotondato per difetto allo step e resta soggetto ai limiti del conto.</p><p v-if="fixedSizingError" class="help-text text-warning" role="status">{{ fixedSizingError }}</p></template>
                <p class="help-text">Il cambio di dimensionamento vale per le nuove aperture. Chiusure e riduzioni delle posizioni esistenti usano i volumi originali della copia.</p>
                <template v-if="ruleSizing.mode === 'equity_proportional'"><label class="field">Moltiplicatore del rapporto equity<input v-model.number="rule.multiplier" class="form-control" type="number" min="0.0001" max="10" step="0.0001" required></label><p class="help-text">Il volume master viene proporzionato all’equity dei due conti e al moltiplicatore. Servono dati economici verificati e recenti nella stessa valuta; se mancano, le nuove aperture restano bloccate.</p></template>
                <template v-if="ruleSizing.mode === 'risk_percent'"><label class="field">Rischio sull’equity (%)<input v-model="ruleSizing.riskPercent" class="form-control" inputmode="decimal" autocomplete="off" placeholder="1.00"></label><p class="help-text">Richiede uno stop loss valido sull’operazione master e dati di valutazione nella valuta del follower. La percentuale definisce un budget stimato: commissioni, swap, slippage e gap possono cambiare la perdita effettiva. I dati mancanti bloccano le nuove aperture.</p></template>
                <p v-if="ruleRiskPolicyError || ruleRiskEnvironmentError" class="help-text text-warning" role="status">{{ ruleRiskPolicyError || ruleRiskEnvironmentError }}</p><button v-if="invalidSavedRuleRisk" type="button" class="btn btn-outline-secondary btn-sm" @click="resetRuleSizing">Reimposta dimensionamento</button>
                <div class="settings-divider">FILTRO SIMBOLI</div><label v-for="s in ruleSymbolChoices" :key="s" class="symbol-option"><span>{{ s }}</span><input v-model="rule.symbols" type="checkbox" :value="s" class="form-check-input" :disabled="!rule.symbols.includes(s) && rule.symbols.length >= 10"></label>
                <label class="field">Aggiungi strumento<input v-model="ruleSymbolInput" class="form-control" autocomplete="off" spellcheck="false" placeholder="Identificatore dello strumento" @keydown.enter.prevent="addRuleSymbol"></label><button type="button" class="btn btn-outline-secondary btn-sm mb-2" :disabled="busy" @click="addRuleSymbol">Aggiungi strumento</button>
                <p class="help-text">Fino a 10 strumenti. I master netting sono supportati; i follower usano hedging oppure MT5 netting se abilitato sul server. Per i conti demo scegli le corrispondenze esatte dei broker; un nome simile non dimostra che si tratti dello stesso contratto.</p><p v-if="ruleSymbolError || ruleSymbolsError" class="help-text text-warning" role="status">{{ ruleSymbolError || ruleSymbolsError }}</p>
                <section aria-label="Filtri delle nuove aperture">
                    <div class="settings-divider">NUOVE APERTURE</div>
                    <p class="help-text">Questi filtri valgono solo per le nuove aperture, secondo l’ora UTC corrente del server. Chiusure e aggiornamenti SL/TP restano consentiti. Le aperture escluse non vengono recuperate quando la fascia riapre.</p>
                    <label class="field">Direzioni consentite<select v-model="openingDraft.direction" class="form-select" aria-label="Direzioni consentite"><option value="both">BUY e SELL</option><option value="buy">Solo BUY</option><option value="sell">Solo SELL</option></select></label>
                    <label class="symbol-option"><span>Limita alle fasce settimanali UTC</span><input v-model="openingDraft.limited" type="checkbox" class="form-check-input" @change="openingDraft.limited && !openingDraft.windows.length && addOpeningWindow()"></label>
                    <template v-if="openingDraft.limited">
                        <p class="help-text">Orari UTC fissi, senza cambio dell’ora legale. Inizio incluso, fine esclusa; 00:00–24:00 copre il giorno intero. Per attraversare mezzanotte crea due fasce su giorni diversi.</p>
                        <fieldset v-for="(window, index) in openingDraft.windows" :key="window.key" class="border rounded p-3 mb-3">
                            <legend class="float-none w-auto fs-6 px-1">Fascia {{ index + 1 }}</legend>
                            <label class="field">Giorno UTC<select v-model.number="window.day" class="form-select" :aria-label="`Giorno UTC fascia ${index + 1}`"><option v-for="day in utcWeekdays" :key="day.value" :value="day.value">{{ day.label }}</option></select></label>
                            <div class="row g-2"><label class="field col-6">Inizio UTC<input v-model="window.start" class="form-control" :aria-label="`Inizio UTC fascia ${index + 1}`" placeholder="08:00" maxlength="5" required></label><label class="field col-6">Fine UTC<input v-model="window.end" class="form-control" :aria-label="`Fine UTC fascia ${index + 1}`" placeholder="24:00" maxlength="5" required></label></div>
                            <button type="button" class="btn btn-outline-secondary btn-sm" :aria-label="`Rimuovi fascia ${index + 1}`" :disabled="busy" @click="openingDraft.windows.splice(index, 1)">Rimuovi fascia</button>
                        </fieldset>
                        <button type="button" class="btn btn-outline-secondary btn-sm mb-2" :disabled="busy || openingDraft.windows.length >= 28" @click="addOpeningWindow">Aggiungi fascia UTC</button>
                        <p class="help-text">{{ openingDraft.windows.length }} / 28 fasce. Le fasce dello stesso giorno possono essere adiacenti, senza sovrapporsi.</p>
                    </template>
                    <p v-if="openingPolicyError" class="help-text text-warning" role="status">{{ openingPolicyError }}</p>
                    <button type="button" class="btn btn-outline-secondary btn-sm" :disabled="busy" @click="resetOpeningDraft(true)">Reimposta filtri aperture</button>
                </section>
                <section v-if="brokerMappingRule" class="rule-symbol-mapping" aria-label="Corrispondenza simboli broker">
                    <div class="settings-divider">SIMBOLI DEI BROKER</div>
                    <p class="help-text">Scegli i nomi esatti sui due conti. Il catalogo propone solo corrispondenze con identità verificata. Scegli i due nomi esatti: somiglianza del nome o del suffisso non basta.</p>
                    <p v-if="!brokerMappingPair" class="help-text">{{ terminalRule ? 'Seleziona entrambi i terminali per leggere i simboli disponibili.' : 'Seleziona due conti cTrader dello stesso ambiente e della stessa autorizzazione per leggere i simboli disponibili.' }}</p>
                    <p v-else-if="ruleMappingLoading" class="help-text" role="status">{{ terminalRule ? 'Caricamento dei simboli dei due terminali...' : 'Caricamento dei simboli dei conti cTrader...' }}</p>
                    <div v-else-if="ruleMappingError" class="alert alert-warning" role="status">{{ ruleMappingError }}<button type="button" class="btn-link-inline d-block mt-2" :disabled="busy" @click="loadRuleMappingOptions">Riprova caricamento simboli</button></div>
                    <template v-else-if="ruleMappingOptions?.supported">
                        <p v-if="ruleMappingLocked" class="help-text" role="status">Corrispondenze bloccate: ci sono copie attive o comandi da verificare. Puoi modificare filtro e dimensionamento; i simboli rimangono quelli assegnati.</p>
                        <fieldset v-for="row in ruleMappingRows" :key="row.canonical" class="rule-symbol-pair" :disabled="busy || ruleMappingLocked">
                            <legend>{{ row.canonical }}</legend>
                            <label v-for="side in ['master', 'follower']" :key="side" class="field">{{ side === 'master' ? 'Simbolo master' : 'Simbolo follower' }} {{ row.canonical }}
                                <select v-model="ruleMappingDraft[row.canonical][side]" class="form-select" :aria-label="`Simbolo ${side} ${row.canonical}`" required>
                                    <option disabled value="">Seleziona il nome esatto</option>
                                    <option v-if="ruleMappingDraft[row.canonical][side] && !row[`${side}_symbols`].some(symbol => symbol.name === ruleMappingDraft[row.canonical][side])" :value="ruleMappingDraft[row.canonical][side]" disabled>{{ ruleMappingDraft[row.canonical][side] }} (non disponibile)</option>
                                    <option v-for="symbol in row[`${side}_symbols`]" :key="symbol.name" :value="symbol.name">{{ symbol.name }}</option>
                                </select>
                            </label>
                            <p v-if="!row.master_symbols.length || !row.follower_symbols.length" class="help-text text-warning">{{ terminalRule ? 'Simboli mancanti: aggiorna gli Expert Advisor e configura DuplikatSymbols su entrambi i terminali, poi attendi il prossimo aggiornamento.' : 'Simboli mancanti: ferma il worker cTrader e sincronizza nuovamente i conti dalla pagina cTrader demo.' }}</p>
                            <p v-else-if="!ruleMappingLocked && ruleMappingDraft[row.canonical].master && ruleMappingDraft[row.canonical].follower && !ruleMappingPairCompatible(row)" class="help-text text-warning" role="status">Il contratto o la precisione dei due simboli non coincidono, oppure mancano i dati di identità verificata. Scegli una corrispondenza compatibile.</p>
                        </fieldset>
                        <p class="help-text">{{ terminalRule ? 'Gli alias richiedono Expert Advisor aggiornati e nomi configurati in DuplikatSymbols.' : 'Per aggiornare nomi e specifiche, ferma il worker e sincronizza i conti dalla pagina cTrader demo.' }} Le chiusure e gli SL/TP continuano a usare il simbolo assegnato alla copia aperta.</p>
                    </template>
                </section>
                <section class="my-4" aria-label="Anteprima dimensionamento">
                    <div class="settings-divider">ANTEPRIMA DIMENSIONAMENTO</div>
                    <p class="help-text">Esempio calcolato con le specifiche locali disponibili. Non considera margine, esposizione, quota o possibilità di esecuzione. Non invia ordini e non salva la regola.</p>
                    <label class="field">Simbolo dell’anteprima<select v-model="rulePreviewSymbol" class="form-select" aria-label="Simbolo dell’anteprima"><option v-if="!rule.symbols.length" value="">Nessun simbolo selezionato</option><option v-for="symbol in rule.symbols.filter(validSymbolName)" :key="symbol" :value="symbol">{{ symbol }}</option></select></label>
                    <label class="field">Volume campione master (lotti)<input v-model="rulePreviewMasterLots" class="form-control" inputmode="decimal" autocomplete="off" placeholder="0.10" @keydown.enter.prevent="calculateRulePreview"></label>
                    <p v-if="rulePreviewInputError" class="help-text" role="status">{{ rulePreviewInputError }}</p>
                    <button type="button" class="btn btn-outline-secondary" :disabled="busy || ruleConfiguration.reloading || rulePreviewLoading || !!rulePreviewInputError" @click="calculateRulePreview">{{ rulePreviewLoading ? 'Calcolo in corso…' : 'Calcola anteprima' }}</button>
                    <p v-if="rulePreviewNotice" class="help-text mt-2" role="status">{{ rulePreviewNotice }}</p>
                    <div v-if="rulePreviewError" class="alert alert-warning mt-3" role="alert">{{ rulePreviewError }}</div>
                    <section v-if="rulePreviewResult" class="border rounded p-3 mt-3" aria-label="Risultato anteprima">
                        <h3 class="fs-6">{{ rulePreviewResult.state === 'calculated' ? 'Volume calcolato' : 'Anteprima non disponibile' }}</h3>
                        <p class="help-text text-break">{{ rulePreviewResult.symbol.master }} → {{ rulePreviewResult.symbol.follower }}</p>
                        <p v-if="rulePreviewResult.detail_code" class="help-text" role="status">{{ rulePreviewDetails[rulePreviewResult.detail_code] }}</p>
                        <template v-if="rulePreviewResult.volume">
                            <dl class="row small mb-2"><dt class="col-7">Volume prima dello step</dt><dd class="col-5 text-break">{{ previewAmount(rulePreviewResult.volume.requested) }} lotti</dd><dt class="col-7">Volume dopo lo step</dt><dd class="col-5 text-break">{{ previewAmount(rulePreviewResult.volume.rounded) }} lotti</dd><dt class="col-7">Minimo strumento</dt><dd class="col-5 text-break">{{ previewAmount(rulePreviewResult.volume.minimum) }} lotti</dd><dt class="col-7">Step strumento</dt><dd class="col-5 text-break">{{ previewAmount(rulePreviewResult.volume.step) }} lotti</dd><dt class="col-7">Massimo strumento</dt><dd class="col-5 text-break">{{ rulePreviewResult.volume.maximum === null ? 'Non disponibile' : previewAmount(rulePreviewResult.volume.maximum) + ' lotti' }}</dd><dt class="col-7">Limite per ordine del follower</dt><dd class="col-5 text-break">{{ previewAmount(rulePreviewResult.volume.account_order_limit) }} lotti</dd></dl>
                            <p v-if="rulePreviewResult.volume.lots_truncated" class="help-text">I lotti sono mostrati per difetto a 6 decimali. Le quantità native conservano il valore completo del calcolo.</p>
                            <div v-if="rulePreviewResult.volume.native.unit === 'ctrader_cents'" aria-label="Quantità native cTrader">
                                <h4 class="fs-6">Quantità cTrader, in centesimi di unità</h4>
                                <dl class="row small mb-2"><dt class="col-7">Campione master</dt><dd class="col-5 text-break">{{ rulePreviewResult.volume.native.source }}</dd><dt class="col-7">Prima dello step</dt><dd class="col-5 text-break">{{ rulePreviewResult.volume.native.requested }}</dd><dt class="col-7">Dopo lo step</dt><dd class="col-5 text-break">{{ rulePreviewResult.volume.native.rounded }}</dd><dt class="col-7">Minimo</dt><dd class="col-5 text-break">{{ rulePreviewResult.volume.native.minimum }}</dd><dt class="col-7">Step</dt><dd class="col-5 text-break">{{ rulePreviewResult.volume.native.step }}</dd><dt class="col-7">Massimo</dt><dd class="col-5 text-break">{{ rulePreviewResult.volume.native.maximum === null ? 'Non disponibile' : rulePreviewResult.volume.native.maximum }}</dd></dl>
                            </div>
                        </template>
                        <small class="d-block text-secondary">Calcolata il {{ time(rulePreviewResult.generated_at) }}.</small><small class="d-block text-secondary">{{ rulePreviewResult.specifications_as_of === null ? 'Data delle specifiche non disponibile.' : 'Specifiche del ' + time(rulePreviewResult.specifications_as_of) + '.' }}</small>
                    </section>
                </section>
                <p class="help-text mt-3">{{ terminalRule ? 'Copia con follower MT4 o MT5 autorizzato. Gli Expert Advisor dei conti MetaTrader e il worker dell’eventuale master cTrader devono essere attivi; i conti paper restano separati dai conti broker.' : demoRule ? 'Copia tra conti dello stesso ambiente con corrispondenze verificate. Due conti cTrader richiedono la stessa autorizzazione; le operazioni vengono inviate al broker dal worker.' : 'Almeno un simbolo. Le modifiche vengono controllate quando il worker elabora l’apertura paper.' }}</p><p v-if="rule.master_account_id && !editId && !followers.length" class="help-text text-warning">Nessun follower compatibile disponibile. Occorrono due conti broker dello stesso ambiente oppure due conti paper. Demo e live non possono essere collegati tra loro.</p><button class="btn btn-primary w-100" :disabled="busy || !rule.symbols.length || !ruleMappingValid || !!openingPolicyError || !!fixedSizingError || !!ruleRiskPolicyError || !!ruleRiskEnvironmentError || !!ruleNettingError || !!ruleEnvironmentError || !!ruleSymbolsError || configurationBlocked">Salva impostazioni</button>
            </form>
            <form v-if="panel === 'event'" @submit.prevent="sendEvent"><label class="field">Conto master<select v-model="event.master_account_id" class="form-select" required><option disabled value="">Seleziona</option><option v-for="a in paperMasters" :key="a.id" :value="a.id">{{ ruleAccountLabel(a) }}</option></select></label><label class="field">Riferimento posizione<input v-model="event.position_ref" class="form-control" required maxlength="64" pattern="[A-Za-z0-9_-]+"></label><label class="field">Simbolo<select v-model="event.symbol" class="form-select"><option v-for="s in paperEventSymbols" :key="s">{{ s }}</option></select></label><label class="field">Direzione<select v-model="event.side" class="form-select"><option value="buy">BUY</option><option value="sell">SELL</option></select></label><label class="field">Volume master (lotti)<input v-model.number="event.lots" type="number" min="0.01" max="100" step="0.01" class="form-control" required></label><p class="help-text">L’evento viene persistito e accodato. Il worker controlla regole e rischio prima della simulazione.</p><button class="btn btn-primary w-100" :disabled="busy || user.admin_copy_paused">Accoda apertura paper</button></form>
        </section></div>
    </div>
</template>
