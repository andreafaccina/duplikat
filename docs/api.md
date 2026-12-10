# API v1

## Manutenzione, ambienti e fatturazione

Le route seguenti usano sessione, CSRF e ownership del tenant; le scritture richiedono email verificata. I rimborsi richiedono anche un amministratore e motivo esplicito.

| Metodo | Percorso sotto `/api/v1` | Richiesta / risultato |
| --- | --- | --- |
| POST | `/ctrader/maintenance` | `environment=demo|live`; 202 richiesta di manutenzione coordinata |
| POST | `/ctrader/financial-sync` | `account_id`, opzionali `from`/`to` UTC; massimo 24 ore concluse da almeno un minuto; 202 import richiesto |
| POST | `/billing/plan-changes/quote` | `plan_id`; preventivo valido 15 minuti |
| POST | `/billing/plan-changes` | `quote_id`, `plan_id`, UUID `idempotency_key`, `consent_amount_cents`, `consent_currency` |
| POST | `/billing/plan-changes/{id}/refresh` | Rilegge le prove del provider senza creare un nuovo addebito |
| DELETE | `/billing/plan-changes/{id}` | Annulla un cambio nei soli stati consentiti |
| GET | `/billing/receipts/{id}` | Ricevuta HTML privata, consultabile e stampabile |
| GET | `/admin/billing-invoices` | `user_id`; ultimi pagamenti/rimborsi del cliente, limiti 50/50 |
| POST | `/admin/billing-invoices/{id}/refunds` | UUID `idempotency_key`, `amount_cents` intero, `reason` |
| POST | `/admin/billing-refunds/{id}/refresh` | Verifica un rimborso; pending/unknown non equivalgono a successo |

`GET /billing` comprende anche cambi piano e ricevute. Stripe applica il prorata verificato dal preventivo; PayPal/Axerve programmano il cambio alla scadenza con nuovo checkout e nuovo consenso. I diritti già pagati sono preservati fino alla scadenza. La ricevuta non è una fattura fiscale.

`/ctrader/status`, `/ctrader/connect`, `/ctrader/sync` e `/ctrader/connection` accettano `environment`, default demo. Nuove autorizzazioni e sincronizzazioni live sono rifiutate quando il gate server è disabilitato; consultazione dello stato e revoca rimangono disponibili. Un conto di un altro utente non è selezionabile anche se il client ne conosce l'ID.

L'exchange EA può includere `event_journal`: UUID `stream_id`, booleano `capture_complete` e fino a 32 osservazioni contigue con sequence/event_id/kind/position_ref e stato normalizzato. Solo in questo caso la risposta aggiunge `DUPLIKATSEQUENCE|streamUUID|ultimoProgressivo` dopo le due righe esistenti. L'ACK non autorizza ordini e non indica un fill broker. Il nuovo include è disponibile con `/terminals/download/events`.

## Report economico

`GET /api/v1/economic-reports/equity` richiede `account_id`, con `date_from` e `date_to` UTC opzionali (mese corrente per default, massimo 366 giorni). Restituisce una serie per il solo conto del proprietario: ultimo snapshot di ciascun giorno UTC con timestamp effettivo, balance/equity/unrealized_pnl come stringhe a otto decimali. I giorni assenti non sono interpolati. `sampling`, `calculation_period`, `coverage` e `notes` descrivono il perimetro effettivo.

`twr.state=calculated` richiede almeno due osservazioni valide, equity positiva, stessa fonte/valuta, copertura continua e nessun singolo movimento di capitale. `cashflow_check_period` estende il controllo ai giorni UTC interi dei campioni, con margine operativo di cinque secondi ai confini; la stessa finestra deve essere coperta dal ledger. Il margine non prova atomicità fra valutazione ed evento broker. Depositi e prelievi che si compensano non rendono il periodo privo di flussi. Se mancano queste prove, `percent=null` e `reason` indica il motivo, incluso `cashflow_boundary_unavailable`: il ledger non prova la valutazione immediatamente prima/dopo ogni flusso. Il drawdown riguarda i soli campioni osservati, senza stima intraday o conversione di valuta.

Percorsi autenticati same-origin con sessione corrente, separati dal report dei comandi. Non esiste un endpoint web per inserire profitti.

| Metodo | Endpoint | Risultato |
|---|---|---|
| GET | `/api/v1/economic-reports/summary` | Totali per valuta e conto, statistiche sui fill di chiusura lordi, curva realizzata giornaliera/drawdown EOD, copertura e snapshot conto |
| GET | `/api/v1/economic-reports/deals` | Movimenti economici con pagina da 50, cursor keyset, base contabile, completezza e conflitto |
| GET | `/api/v1/economic-reports/export` | CSV dei filtri applicati, fino a 10.000 righe; oltre il limite 422 senza CSV parziale |

Filtri: `date_from`, `date_to` UTC inclusivi, massimo 366 giorni fino al giorno UTC corrente; default mese corrente. `source=all|mt4|mt5|ctrader`, `scope=all|copied`, `account_id`, `rule_id`, `symbol` effettivo del conto e `currency` sono opzionali. Riferimenti di un altro proprietario restituiscono 404. Cursor ammesso solo su deals, sempre sotto gli stessi vincoli tenant e filtri. Summary rifiuta oltre 20.000 movimenti o 500 conti: ridurre il periodo o selezionare un conto. Letture sul primario, snapshot coerente all'interno di summary; risposte/pagine distinte hanno `generated_at` indipendenti e non costituiscono un rendiconto immutabile.

Gli importi sono stringhe decimali con costi negativi e rimborsi positivi. Per riga `net_profit=lordo+commissioni+swap+fee`, senza cashflow. Nei totali il lordo comprende solo trading; `adjustments` separa rettifiche/interessi e altre voci economiche, quindi il netto aggregato comprende anche adjustments. Costi incompleti o conflitti rendono il netto null. `observed_net_profit` è una somma parziale esplicita, non un sostituto del netto completo. Lordo non verificabile viene escluso dal connettore, senza una chiusura fittizia a zero. Win rate è percentuale a 2 decimali su fill di chiusura lordi; profit factor è guadagni lordi/perdite lorde assolute, null se non vi sono perdite. La curva parte da zero e il drawdown campiona il risultato a fine giornata: non è equity del conto, ROI o drawdown intraday. Nessuna conversione FX.

L'attribuzione `copied` richiede un solo binding follower persistito per posizione/strumento; dati manuali, master o netting condiviso non vengono assegnati arbitrariamente a una regola. Anche i riferimenti già salvati sono ricontrollati contro i proprietari dei record correlati. DTO e CSV non espongono payload, hash, credenziali o errori interni; CSV neutralizza formule e controlli iniziali. Tutte le risposte hanno no-store.

Gli EA storici usano invece `POST /api/terminal/v1/financial/plan` e `/financial/page`, con token account-scoped, identità demo, timestamp e valuta verificati. Il server assegna finestre, indici e page_id; massimo 200 righe per pagina, digest MT5 e replay controllati. Richieste browser con Origin sono rifiutate. I fusi orari storici provengono soltanto dalla configurazione server; ambiguità DST, cambi dello storico e precisione non rappresentabile impediscono la copertura completa.

I percorsi infrastrutturali `GET /health/ready` e `GET /metrics` sono separati da `/api/v1`, stateless e protetti da bearer privato `OPERATIONS_TOKEN_FILE`. Nel proxy di produzione sono accessibili soltanto dalla rete interna. Readiness restituisce 200/503 con stato e nomi dei controlli; metriche in formato Prometheus con label limitate, 503 se non è possibile una raccolta affidabile. Configurazione assente: 404; token errato: 401. Una sessione utente o amministratore non conferisce accesso. Vedere [operazioni](operations.md) per controlli, limiti e allarmi.

Base URL `/api/v1`. JSON same-origin con cookie di sessione Laravel. Non è un'API pubblica per EA/agent: per quelli serve autenticazione service-to-service dedicata. Prima visita `GET /`, leggi il meta `csrf-token` e invialo nell'header `X-CSRF-TOKEN` con `Accept: application/json`. Login/registrazione rigenerano la sessione e restituiscono il nuovo `csrf_token`; aggiornare l'header. Nessun token broker richiesto o restituito.

| Metodo | Endpoint | Input / risultato |
|---|---|---|
| POST | `/register` | name, email, password, password_confirmation; 201, user + csrf_token |
| POST | `/login` | email, password; 200 user + csrf_token oppure 202 two_factor_required + csrf_token senza sessione autenticata |
| POST | `/two-factor/challenge` | code oppure recovery_code; completa il login pendente, 200 user + csrf_token |
| DELETE | `/two-factor/challenge` | Annulla il login pendente, 200 nuovo csrf_token |
| POST | `/forgot-password` | email; risposta 202 generica per indirizzo noto o sconosciuto |
| POST | `/reset-password` | email, token, password, password_confirmation; 200, non autentica e conserva MFA |
| GET | `/security` | Email verificata, MFA attiva e numero di codici di recupero rimasti |
| PATCH | `/security/password` | current_password, password/confirmation; richiede code o recovery_code se MFA attiva |
| POST | `/security/two-factor/setup` | Email verificata e current_password; restituisce chiave e URI manuali per enrollment temporaneo |
| POST | `/security/two-factor/confirm` | Email verificata e code; attiva MFA e restituisce dieci recovery_codes una sola volta |
| DELETE | `/security/two-factor` | current_password e code oppure recovery_code; disattiva MFA |
| POST | `/security/two-factor/recovery-codes` | current_password e code oppure recovery_code; sostituisce i codici precedenti |
| POST | `/email/verification-notification` | Accoda una nuova verifica per l'utente autenticato; 202 |
| POST | `/logout` | 204, sessione invalidata |
| GET | `/overview` | user, accounts, rules, open positions, stats; liste limitate a 100 |
| GET | `/monitoring` | Rilevazione operativa del solo proprietario: connessioni, segnalazioni aggregate, riepilogo e tempi MT4/MT5 e cTrader separati; nessuna mutazione |
| GET | `/alerts` | Avvisi già attivati del proprietario, cursore da 50, unread_count; ordinati per activated_at/id decrescenti |
| PATCH | `/alerts/{id}/read` | generation obbligatoria; lettura idempotente, 409 se l'occorrenza è cambiata, nessuna risoluzione o azione di trading |
| GET | `/alert-preferences` | email_enabled, email_min_severity e disponibilità del servizio email |
| PATCH | `/alert-preferences` | email_enabled boolean e email_min_severity critical/warning; abilitazione solo con email verificata e servizio disponibile |
| GET | `/accounts?cursor=...` | Paginazione cursor, 50 per pagina |
| GET | `/symbol-mappings?master_account_id=...&follower_account_id=...` | Solo conti propri: supported, candidati per famiglia e mapping_locked; specifiche pubbliche senza token o posizioni |
| POST | `/accounts` | name, platform (mt4/mt5/ctrader/paper), broker, login, max_order_micros, max_exposure_micros; 201 |
| PATCH | `/accounts/{id}` | status (active/paused), max_order_micros, max_exposure_micros, expected_version opzionale |
| POST | `/rules` | master_account_id, follower_account_id, multiplier_bps, symbols[], symbol_mappings opzionale per MT4/MT5 o cTrader demo; 201 |
| PATCH | `/rules/{id}` | enabled, multiplier_bps, symbols[], symbol_mappings, expected_version opzionali; modifiche mapping bloccate con copie/comandi attivi |
| POST | `/rule-volume-preview` | Coppia propria, symbol canonico, master_volume_micros, multiplier_bps, fixed_volume_micros nullable e symbol_mappings opzionale; calcolo senza modificare configurazioni o ledger, 30 richieste/minuto per utente |
| GET | `/rule-templates` | Modelli personali, al massimo 20; `{data: [...], limit: 20}` ordinati per nome/id |
| POST | `/rule-templates` | name, multiplier_bps, fixed_volume_micros, symbols, opening_policy; 201 nuovo / 200 stesso nome e impostazioni; 30 richieste/ora per utente |
| DELETE | `/rule-templates/{id}` | Elimina il solo modello personale; 204, 404 se assente/altrui; 30 richieste/minuto per utente |
| PUT | `/copy-pause` | paused boolean; sospende nuove aperture |
| POST | `/paper-events` | event_id UUID, master_account_id, position_ref, kind, symbol, side, volume_micros; 202 nuovo, 200 replay |
| GET | `/executions?cursor=...` | Esecuzioni con evento e regola, 50 per pagina |
| POST | `/paper-executions/{id}/retry` | generation obbligatoria; recupero controllato del solo paper fallito, 202 nuovo job / 200 replay |
| GET | `/execution-reports` | Fonte paper/terminals/ctrader, date_from/date_to UTC, status opzionale e cursor; DTO selettivi da 50 righe |
| GET | `/execution-reports/export` | Stessi filtri, senza cursor; CSV massimo 10.000 righe, cinque tentativi/minuto per utente |
| GET | `/audit?cursor=...` | Audit configurazioni ed eventi accettati, 50 per pagina |
| GET | `/ctrader/status` | Configurazione disponibile, connessione senza token, conti demo, copie e ultimi comandi |
| GET | `/ctrader/connect` | Redirect al consenso cTrader con state legato alla sessione |
| GET | `/ctrader/callback` | Validazione state monouso, scambio code/token e redirect al cockpit |
| POST | `/ctrader/sync` | Import conti demo hedged e simboli; richiede worker fermo; 2 richieste/min |
| DELETE | `/ctrader/connection` | Revoca locale e cancellazione token; non chiude posizioni broker |
| POST | `/ctrader/commands/{id}/retry` | Solo close/amend rejected: abilita rivalutazione al prossimo ciclo; 202 |
| GET | `/terminals` | Collegamenti MT4/MT5, copie e comandi senza token |
| POST | `/terminals` | Pairing nome/piattaforma/login/server/limiti; token agente mostrato una volta |
| POST | `/terminals/{id}/rotate` | Invalida il token precedente e mostra il nuovo una volta |
| DELETE | `/terminals/{id}` | Revoca; non liquida le posizioni broker |
| GET | `/terminals/download/{platform}` | Sorgenti `mt4`, `mt5` oppure include `common` |
| POST | `/terminal-commands/{id}/retry` | Rivalutazione di close/amend rejected; mai open/unknown |
| GET | `/billing` | Piano effettivo, consumi UTC, catalogo, abbonamento, fatture e checkout pendente del proprietario |
| POST | `/billing/checkout` | provider, plan_id e idempotency_key UUID; prezzo e cliente risolti sul server; restituisce URL ospitato controllato |
| POST | `/billing/portal` | Portale del solo cliente Stripe associato all'utente autenticato |
| POST | `/billing/subscription/cancel` | Disdetta del rinnovo PayPal/Axerve dell'utente; conserva copertura già pagata |
| GET | `/admin/billing-plans` | Catalogo amministrativo; richiede is_admin |
| POST | `/admin/billing-plans` | Nuovo piano mensile con prezzo/valuta/limiti/price Stripe e audit |
| PATCH | `/admin/billing-plans/{id}` | Modifica del catalogo per nuovi acquisti; snapshot paid esistenti invariati |
| GET | `/admin/billing-providers` | Stato attivo/configurato e capacità dei tre provider; richiede is_admin |
| GET | `/admin/customers?q=...&cursor=...` | Solo amministratori: ricerca per prefisso nome/email e cursore da 50 |
| GET | `/admin/customers/{id}` | Identità pubblica, conteggi, piano/quota e stato rinnovo selezionati |
| PATCH | `/admin/customers/{id}/copy-pause` | paused, expected_version, reason; pausa amministrativa con audit, email verificata e 10 richieste/minuto |
| PATCH | `/admin/billing-providers/{code}` | enabled boolean per stripe/paypal/bancasella; audit e nessuna credenziale nel payload |

Le risorse conto e regola espongono `config_version`, inizialmente `0`. Le PATCH `/accounts/{id}` e `/rules/{id}` accettano `expected_version`, intero da `0` a `4294967295`: il confronto avviene sulla risorsa del proprietario, sotto lock transazionale. Una versione superata restituisce `409` con `code: configuration_conflict`, senza modifiche o audit. Ogni PATCH accettata incrementa la versione, anche se non cambia valori; al massimo restituisce `409 configuration_version_exhausted`. `expected_version` è un controllo della richiesta e non viene persistito fra le impostazioni. `config_version` inviato dal client non può impostare il contatore. Le richieste legacy senza `expected_version` restano ammesse e incrementano il contatore, ma non ricevono la protezione dalle letture obsolete. Un conflitto richiede una nuova lettura e una decisione esplicita dell'utente; non reinviare automaticamente la bozza con una versione aggiornata.

`symbol_mappings` sostituisce l'intera configurazione esplicita, per esempio `{"EURUSD":{"master":"EURUSD.m","follower":"EURUSD.a"}}`. Le chiavi ammesse sono EURUSD/GBPUSD, indipendenti dal filtro `symbols`; mantenere le chiavi inattive che si vogliono conservare. Campo omesso in PATCH conserva il mapping; `{}` lo azzera; null non è un input valido. Le coppie identità vengono normalizzate a default/null. Supporta due `terminal_demo` oppure due `ctrader_demo` HEDGED della stessa autorizzazione OAuth; paper e coppie miste rifiutano mapping non vuoti. Valute dei metadata devono provare la stessa famiglia per gli alias, con contratto e digits coincidenti. In cTrader ciò richiede `base_currency`/`quote_currency` esatte su entrambi i conti, `digits` uguali tra 0 e 10 e `lot_size` positivo e uguale. I nomi sono esatti, case-sensitive, max40 caratteri ASCII `[A-Za-z0-9_.#-]` e iniziano con la famiglia selezionata. Non sono ammessi mapping incrociati EURUSD→GBPUSD né inferenze automatiche di suffissi.

La discovery restituisce per ogni famiglia `master_symbols` e `follower_symbols`, ciascuno con name, base_currency, quote_currency, contract_size e digits. Per cTrader `contract_size` è una stringa decimale esatta pari a `lot_size / 100`, perché il protocollo esprime il lotto in centesimi di unità broker; digits e valute possono essere null nei cataloghi legacy. I candidati cTrader devono essere abilitati, con data non futura e specifiche entro `CTRADER_SYMBOL_MAX_AGE_SECONDS` (default 86400). La coppia canonica identità conserva il comportamento legacy con metadata mancanti, anche quando i lotti broker differiscono; eventuali valute presenti devono essere coerenti con la famiglia. Gli alias richiedono invece tutti i metadata compatibili indicati sopra.

I candidati sono filtrati singolarmente: la compatibilità della coppia viene verificata nuovamente in scrittura sotto owner lock. Con risorse altrui risponde 404; con ambienti non supportati, autorizzazioni cTrader differenti o conti non HEDGED restituisce supported=false. La discovery legge il catalogo locale e non contatta il broker. Per aggiornarlo, fermare il worker ed eseguire `POST /ctrader/sync`; i metadata nuovi riusano il catalogo asset già richiesto e i batch dettagli da 50 simboli, senza richieste aggiuntive dedicate. Il resync azzera i metadata omessi o non validi invece di conservare valori obsoleti.

`mapping_locked` riguarda la regola esistente per la coppia. Il salvataggio blocca un cambiamento effettivo se esistono copie con stato diverso da closed/externally_closed/ignored/rejected. Controlla inoltre comandi queued/dispatched/unknown/retry_requested per MT4/MT5 e prepared/submitting/submitted/accepted/partially_filled/unknown/retry_requested per cTrader, anche associati a copie già terminate. La stessa configurazione, anche con diverso ordine delle chiavi JSON, non è un cambio effettivo. Gli altri controlli sulla regola continuano ad applicarsi.

Le copie cTrader espongono il `symbol` sorgente e `target_symbol` assegnato; le nuove copie conservano anche ID broker sorgente/target e lato. Chiusure, riduzioni e SL/TP verificano la posizione rispetto ai binding originali e non ricalcolano il target dal mapping attuale. Per copie legacy, target nullo significa `symbol`; ID target e lato sono recuperati dal primo payload `open` per ID, senza esporre quel payload al browser. Un'identità non verificabile impedisce l'adozione automatica della posizione.

`GET /monitoring` restituisce `generated_at`, `thresholds`, `summary`, `connections`, `issues`, `billing_quota`, `billing_renewal`, `latency` e `ctrader_latency`, senza token, login broker, payload di comando o eccezioni interne. Le connessioni sono al massimo 100 terminali e una cTrader; i conteggi dei comandi non sono limitati alle liste recenti delle pagine connettore. Stato `healthy` significa nessuna segnalazione nei controlli disponibili, `attention` indica almeno una segnalazione e `idle` nessuna connessione attiva senza segnalazioni. `issues_total` è la somma dei conteggi: la stessa connessione può richiedere più verifiche.

`billing_quota` contiene `period_start`, `period_end` (estremo escluso), `timezone=UTC`, `monthly_trade_limit`, `used`, `reserved`, `remaining`, `warning_percent=80`, `warning_at` e `state` (available/near_limit/exhausted/unlimited). Il limite deriva dal piano effettivo e il consumo dal solo mese UTC corrente del proprietario; la lettura non crea periodi, prenotazioni o notifiche. `warning_at=ceil(limit×80/100)`; da questa soglia viene emesso un solo issue `billing_quota_near_limit`, warning, oppure `billing_quota_exhausted`, critical, quando used+reserved raggiunge il limite. Entrambi hanno source=billing, entity_id=null e count=1: il conteggio rappresenta una condizione, non il numero di trade. Key e fingerprint persistita includono il periodo (`billing:YYYY-MM-01:codice`). Un piano illimitato ha limite/remaining/warning_at null e nessun issue quota. I dati non contengono prezzi, identificativi merchant o dettagli delle transazioni.

Gli avvisi quota persistiti riusano `/alerts` e `/alerts/{id}/read`, grace, lettura e generazioni. Il nuovo mese genera una condizione distinta; il precedente può essere risolto dallo scanner. La consegna email rilegge condizione, periodo e severità correnti oltre ai gate di consenso esistenti: un job divenuto obsoleto viene scartato senza modificare trading o abbonamento.

Heartbeat valido: compreso tra now−30s e now, con lease futura e stato attivo. Attese prolungate: `created_at < now−60s` per paper pending, terminal queued/dispatched/retry_requested e cTrader prepared/submitting/submitted/accepted/partially_filled/retry_requested. I comandi `unknown` sono contati separatamente come esiti incerti. I job paper in stato `failed` sono segnalati senza esporre lo stack trace; `/overview` include `stats.failed`. L'endpoint non esegue riconciliazioni, retry o chiamate broker e rimane accessibile agli utenti con email non verificata.

`latency` usa fino a 500 comandi terminale con conferma nelle ultime 24 ore, ordinati per conferma e ID decrescenti. I timestamp server devono rispettare `0 <= queued_at_ms <= dispatched_at_ms <= confirmed_at_ms <= now`. Ogni misura riporta `samples`, `p50_ms`, `p95_ms`, `max_ms`; i percentili sono nearest-rank (`ceil(N × p)`), null senza campioni. `queue_wait` misura creazione→preparazione invio server, `confirmation` invio predisposto→conferma/riconciliazione, `total` creazione→conferma. `dispatched_at_ms` viene registrato prima di scrivere la risposta HTTP/SSE: non dimostra l'istante di ricezione sul terminale.

`ctrader_latency` ha lo stesso formato (`source=ctrader_commands`, `window_hours=24`, `sample_limit=500`, `samples`, `queue_wait`, `confirmation`, `total`) con una distribuzione indipendente. Filtra soltanto `filled` e applica gli stessi vincoli temporali, estremi inclusi, prima del limite e dell'aggregazione. `queue_wait` indica preparazione server dall'ingresso in `execute` alla registrazione del comando prima della richiesta API; `confirmation` comprende eventuali attese API/rete e riconciliazioni fino alla conferma persistita; `total` copre i due intervalli. Non include ritardi prima dell'osservazione master e non è il solo tempo broker. I nuovi timestamp sono nullable e non derivano dai datetime legacy. Una risposta persa mantiene gli istanti iniziali e viene campionata soltanto dopo recupero verificato con lease valido. La prima conferma viene conservata sui replay. Nessuna richiesta broker è aggiunta per la misura; l'endpoint legge solo il database e non attiva retry.

Gli avvisi operativi sono separati dalla rilevazione immediata `/monitoring`: lo scanner crea pending, attiva dopo osservazioni distinte a distanza minima configurata (default 120s) e registra il rientro. `/alerts` espone soltanto activated_at non null: id, code, source, entity_id, severity, issue_count, status, generation, first_seen_at, last_seen_at, activated_at, resolved_at e read_at. Nessun fingerprint, marcatore email, token o payload. La ricomparsa riusa l'ID, incrementa generation e azzera activated_at/read_at durante la nuova attesa: viene conservata l'ultima occorrenza, non l'intera storia. I client che accodano pagine devono deduplicare per ID; aggiornare l'elenco dopo un conflitto di generazione.

Lettura e disattivazione email restano disponibili con email non verificata o servizio email spento. Abilitare l'email richiede entrambi i campi di preferenza validi, indirizzo verificato e servizio configurato; il corpo non può scegliere destinatario o proprietario. La modifica è auditata. Il consenso non attiva invii retroattivi per avvisi già attivi. Il link email `/?alerts=1` seleziona il centro dopo login/MFA, senza concedere diritti.

La verifica email usa `GET /email/verify/{id}/{hash}?expires=...&signature=...`, fuori dal prefisso API, con firma relativa Laravel e scadenza di un'ora. Il destinatario deve accedere con lo stesso account; il browser anonimo viene rinviato alla SPA conservando il link soltanto in memoria. I link email usano APP_URL configurato, non l'Host ricevuto. Un parametro `email_verified=1` non concede diritti nel frontend.

Le sessioni web memorizzano una versione di autenticazione verificata a ogni richiesta protetta. Password reset e modifiche MFA invalidano le altre sessioni; una risposta 401 per sessione revocata include un nuovo csrf_token. Il client deve aggiornarlo anche sulle risposte di errore. L'accesso a terminali/worker e i webhook restano separati dalle sessioni browser. L'email non verificata blocca attivazione MFA, nuovi collegamenti, rotazioni dei token, autorizzazione/import cTrader, checkout e modifiche amministrative, senza bloccare lettura, pausa, revoca o disdetta.

Limiti sicurezza: login 10/min IP e 5/min email normalizzata, recupero password 10/min IP e 5/min email; challenge MFA 15/min IP e 5/min utente pendente con massimo cinque fallimenti per challenge. Modifiche sicurezza 10/min IP e 5/min utente, reinvio verifica 30/ora IP e 6/ora utente. Challenge e mutazioni sicurezza serializzano le richieste della stessa sessione. Consumo dei codici e mutazioni delle credenziali avvengono sotto lock del proprietario; il login verifica la password prima del lock e ricontrolla hash e versione sessioni al suo interno.

Il webhook `POST /api/billing/stripe/webhook` è nel gruppo API separato dalla CSRF browser e richiede firma Stripe valida sul corpo originale. Non usa la sessione dell'utente. Dedupe tramite event ID/hash e sincronizzazione protetta da versione impediscono riattivazioni da notifiche vecchie. Le rotte checkout e portal restano protette da sessione, CSRF e limite 10 richieste/minuto per utente. Nessun campo client determina prezzo, customer provider o privilegi amministrativi. Il successo del browser non è una conferma di pagamento.

`POST /api/billing/paypal/webhook` verifica i transmission header mediante l'API PayPal configurata e riconcilia abbonamento/transazioni del merchant. `GET|POST /api/billing/axerve/callback` usa il paymentID soltanto per individuare una richiesta locale e leggere il risultato canonico Axerve; status e token inviati dal browser non concedono diritti. Entrambi continuano a elaborare esiti di abbonamenti esistenti quando il provider viene disattivato per nuovi acquisti.

Per Banca Sella il checkout richiede inoltre `consent_recurring=true`, `consent_amount_cents` e `consent_currency`. Importo e valuta client sono confronti con il prezzo mostrato, mai la fonte dell'importo addebitato; un cambiamento del prezzo richiede un nuovo consenso. Il checkout pendente espone uno snapshot pubblico del prezzo originale. Il lock proprietario e la guardia condivisa bloccano acquisti presso altri provider mentre un checkout o un rinnovo precedente ha esito incerto, anche dopo disdetta o scadenza locale.

### Ingress degli EA

`POST /api/terminal/v1/exchange` è separato dalle sessioni browser e dalla CSRF web: richiede un bearer token `dt_...` limitato al singolo terminale. Nessuna password broker o user_id proveniente dall'EA viene usata per l'autorizzazione. L'identità piattaforma/login/server deve coincidere con il pairing e il profilo deve essere demo/hedged.

Lo snapshot JSON contiene session_id, sequence, observed_at UTC in millisecondi, account, symbols, positions, receipts e continuity_ok. Le specifiche simbolo possono includere base_currency/quote_currency nullable: negli EA1.10 derivano dalle valute base/profitto; gli alias richiedono valori coerenti su entrambi i lati. Snapshot legacy senza questi campi supportano soltanto identità dei nomi standard. Le posizioni espongono position_ref stabile, ticket corrente, simbolo/lato, volume_micros, opened_at UTC, stop_loss/take_profit come stringhe decimali, magic e comment. Le ricevute contengono UUID del comando, status filled/rejected/unknown, ticket e volume effettivamente eseguito. Valori numerici vengono normalizzati prima dei confronti di replay e identità.

Risposta text/plain: `OK|sequence|ack_command_uuid` seguito da newline e `NONE` oppure `COMMAND|uuid|kind|symbol|side|volume_micros|ticket|stop_loss|take_profit|magic|issued_at_ms|expires_at_ms`. Massimo un comando per scambio. Un replay identico restituisce la risposta precedente; lo stesso sequence con corpo differente produce 409. Ricevute di comandi già consegnati vengono confermate anche se superseduti/rivalutati, senza riaprire i loro stati terminali. Stato di consegna committato prima della risposta HTTP.

Il percorso streaming usa inoltre `POST /api/terminal/v1/session` e `POST /api/terminal/v1/claim`, con lo stesso bearer e body `{ "session_id": "..." }`. La sessione deve coincidere con quella stabilita dallo snapshot e il lease deve essere valido. L'autorizzazione della stream non rinnova il lease. Session restituisce 200; claim riconcilia la configurazione corrente sotto lock e restituisce 204 oppure la sola riga `COMMAND|...`. Non consegna un secondo comando finché un precedente dispatched/unknown non è risolto. Le chiusure hanno precedenza sulle aperture.

Exchange/session/claim espongono al gateway `X-Duplikat-Scope` (HMAC opaco del proprietario), `X-Duplikat-Link` e `X-Duplikat-Pending` (link con comandi in coda dello stesso proprietario). Il gateway ricava l'identità soltanto da queste risposte Laravel e nasconde tali header al client esterno. Gli snapshot passano da `POST /exchange` del gateway; `GET /stream`, con Authorization e `X-Duplikat-Session`, mantiene una SSE autenticata con eventi `command`. Nessuna credenziale in URL o query. Limiti applicativi: 600 exchange/minuto per token e 600 richieste control/minuto per token; un gateway condiviso non esaurisce un limite globale per IP.

L'IPC locale dell'EA usa `POST http://127.0.0.1:8091/exchange`. Lo stesso snapshot viene conservato finché arriva `REPLY\nOK|...`; `WAIT` indica attesa asincrona, `PUSH\nCOMMAND|...` non avanza la sequenza. `X-Duplikat-Poll: 1` consente di ricevere push senza upload, con session_id/sequence; `X-Duplikat-Receipt-Pending: 1` impedisce push mentre una ricevuta attende ACK. Replay identici vengono deduplicati nel relay e nel ledger, oltre al journal nativo prima del broker.

`GET /api/v1/terminals` include nei comandi `queue_wait_ms` (creazione coda → preparazione dell'invio dal server) e `confirmation_ms` (invio predisposto → conferma/riconciliazione server). Null significa misura non disponibile. I quattro timestamp epoch-ms usano l'orologio server; non provano l'istante di ricezione sul terminale, non misurano il tempo trascorso prima dell'arrivo dello snapshot master né la sola latenza del broker.

Le rotte del workspace nel gruppo protetto richiedono sessione autenticata e versione corrente. Login, registrazione, recupero/reset password e challenge MFA hanno confini distinti; la challenge richiede il tentativo di accesso pendente. Gli ingress terminali usano bearer e i callback di pagamento verificano il provider; non usano la sessione browser. Endpoint JSON: 401 non autenticato, 404 risorsa inesistente o altrui, 409 UUID già usato con payload differente, 419 CSRF/sessione scaduta, 422 validazione, 429 throttling. Limiti: login 10/min per IP e 5/min per email, registrazione 10/ora per IP, API autenticata 180/min per utente. In produzione usare cache condivisa e configurare trusted proxy esplicitamente.

## Esempio: apertura e chiusura
```json
{
  "event_id": "98782e90-01d3-444a-b04f-3e588e700d1d",
  "master_account_id": 1,
  "position_ref": "master-position-123",
  "kind": "open",
  "symbol": "EURUSD",
  "side": "buy",
  "volume_micros": 100000
}
```
Per il replay riusare lo stesso UUID e payload. Per chiudere: nuovo UUID, `kind=close`, stesso master/position_ref/symbol/side/volume dell'apertura master. Solo chiusure complete. Invarianti: una apertura e una chiusura per posizione master; una esecuzione per evento/regola; un follower ha al massimo un master; niente catene e cicli.

Il worker usa la configurazione corrente al momento dell'elaborazione. I destinatari sono fissati all'ingestione dell'apertura; una chiusura usa i destinatari originali e il volume follower aperto. Cambiare moltiplicatore dopo l'apertura non cambia il volume da chiudere. La UI espone il volume originale master per chiudere senza inversioni del rapporto o arrotondamenti.

## Modelli personali delle impostazioni

I tre endpoint `/rule-templates` usano la sessione corrente e il proprietario autenticato. Un modello è immutabile e il DTO contiene soltanto `id`, `name`, `multiplier_bps`, `fixed_volume_micros`, `symbols`, `opening_policy` e `created_at`. Nessun conto, mapping broker, flag di attivazione, versione della regola o segreto viene memorizzato nel modello. Campi aggiuntivi nel POST vengono rifiutati con 422.

Il POST riceve un nome di massimo 80 caratteri e le impostazioni portabili complete; `fixed_volume_micros` e `opening_policy` possono essere null. I simboli vengono ordinati e le fasce UTC normalizzate. Il nome è confrontato dopo trim e conversione in minuscolo Unicode, indipendentemente dalla collation del database. Con un modello ancora esistente, stesso nome normalizzato e stesse impostazioni restituiscono 200 `{template: DTO, replayed: true}`; un nuovo modello restituisce 201 con `replayed: false`. Lo stesso nome con contenuto diverso restituisce 422 su `name`. Le chiavi e le impronte interne non sono esposte.

Sono ammessi 20 modelli per proprietario; il superamento risponde 422 su `templates`. Replay e limite vengono valutati sotto lock del proprietario, con audit atomico per creazione ed eliminazione. Eliminare un modello permette un nuovo utilizzo del nome e non modifica regole, conti o bozza. Non esiste un endpoint di applicazione operativa: il browser precompila la bozza, poi invia una normale richiesta `/rules`, soggetta ai limiti del piano e alla versione della regola. Gli endpoint non inviano ordini e non consumano quota trade.

## Guida iniziale

GET /setup-guide accetta source=paper|terminals|ctrader, default paper; un valore non valido produce 422. Richiede sessione autenticata corrente e restituisce risposte private/no-store: `{generated_at,source,progress:{completed,total,state},steps}`. Gli stati del percorso sono not_started, in_progress e configured. Il conteggio considera soltanto i passaggi required: quattro nel paper, sei nei demo. Gli step hanno key, status=complete|pending|attention, required, action interna e detail_code opzionale. Chiavi: email_verified, two_factor, connection (solo demo), account_pair, enabled_rule, copying_enabled, first_copy. L'email è obbligatoria solo nei demo e MFA è sempre consigliata.

Il servizio usa soltanto dati del proprietario, conti distinti compatibili, binding dei collegamenti e regole con entrambi i genitori coerenti. I terminali richiedono heartbeat/lease e snapshot locale recente, non futuro, continuo e connesso; cTrader usa autorizzazione non revocata, token non nulli, lease/heartbeat e scadenza accesso validi. Una prima conferma storica richiede open simulated/filled con genitori coerenti del motore; revoche o pause correnti non cancellano quel fatto storico. Il DTO non contiene identità utente, login broker, token, segreti MFA, payload di snapshot o URL esterni. Le azioni sono codici di pagine interne, senza mutazioni automatiche. configured riguarda soltanto la checklist locale, non una garanzia di operatività del broker.

## Anteprima del volume

POST `/rule-volume-preview` richiede `master_account_id`, `follower_account_id` distinti e propri, `symbol` EURUSD/GBPUSD, `master_volume_micros` da 1 a 100000000, `multiplier_bps` da 1 a 100000 e `fixed_volume_micros` null oppure da 1 a 100000000. `symbol_mappings` facoltativo usa il formato delle regole. Booleani, numeri in virgola mobile e campi estranei sono rifiutati; risorse assenti o altrui rispondono 404. La richiesta richiede sessione corrente e CSRF.

La risposta espone `generated_at`, `source`, `state` calculated/unavailable, `detail_code`, `symbol` con canonical/master/follower, `specifications_as_of` e `volume`. Un risultato unavailable ha volume null. Le coppie supportate sono paper, MT4/MT5 demo con snapshot recenti e cTrader demo HEDGED della stessa autorizzazione non revocata con catalogo fresco. Nomi e alias sono verificati esattamente dopo il lookup.

`volume` contiene `unit: lots`, requested, rounded, minimum, step, maximum nullable, account_order_limit e lots_truncated, oltre al gruppo native. Le quantità sono stringhe. requested è già troncato alla quantità intera del protocollo prima dello step; rounded applica poi lo step per difetto. I lotti hanno al massimo sei decimali troncati e lots_truncated segnala soltanto la perdita di precisione della rappresentazione in lotti, anche per minimo, step e massimo. Per paper maximum e native.maximum sono null perché il modello non fornisce un massimo broker: questo non rende indisponibile il calcolo. `native` espone unit micro_lots/ctrader_cents, source, requested, rounded, minimum, step e maximum nullable, tutti come stringhe. Per cTrader il campione deve essere rappresentabile esattamente nel protocollo: non vengono arrotondati silenziosamente i volumi master.

Un calcolo disponibile può comunque avere `detail_code` below_minimum_volume, above_maximum_volume o max_order_exceeded. I motivi unavailable sono unsupported_pair, connection_unavailable, specifications_unavailable, specifications_stale, mapping_mismatch, master_volume_not_representable, invalid_symbol_specifications e sizing_unavailable. Questi esiti descrivono esclusivamente dimensionamento e limiti statici. Non vengono lette posizioni, quote o margine, né creati eventi, comandi, audit o job. Il normale invio verifica nuovamente configurazione e stato operativo.

## Esposizione per singolo simbolo follower

POST `/accounts` e PATCH `/accounts/{id}` accettano `max_symbol_exposure_micros`, intero da `10000` a `1000000000` oppure null. Il valore è in micro-lotti (un lotto = 1000000); omissione in PATCH conserva il limite e null lo rimuove. Il campo viene restituito come intero/null nei DTO del conto. Sono rifiutati booleani, numeri in virgola mobile, zero e valori fuori intervallo. Restano applicabili il controllo di proprietà, `expected_version`, l'audit e il confronto tra massimo per ordine ed esposizione totale.

Il limite riguarda l'esposizione lorda per lo strumento esatto del follower: simbolo paper, nome target MT4/MT5 oppure identificativo broker cTrader. BUY e SELL si sommano; altri simboli hanno budget separati. Posizioni rilevate e aperture in lavorazione vengono conteggiate secondo gli invarianti del motore, conservando i blocchi sugli esiti incerti. I motivi sono `max_symbol_exposure_exceeded` e `symbol_exposure_limit_invalid`. Un limite non valido blocca le nuove aperture. Chiusure, riduzioni e protezioni restano disponibili anche se il valore è stato abbassato sotto l'esposizione già presente.

## Limite di posizioni del conto follower

POST /accounts e PATCH /accounts/{id} accettano max_open_positions nullable, intero da 1 a 200; null rimuove il limite aggiuntivo e campo omesso in PATCH conserva il valore. Stringhe intere sono normalizzate; booleani, float JSON e valori fuori limite producono 422 sul campo. Il valore viene restituito nei conti e nell'overview; creazione/modifiche sono registrate nell'audit. Lo stesso endpoint modifica i conti paper e demo di proprietà dell'utente.

Il limite è valutato durante l'ammissione delle nuove aperture e prima della quota/consegna: posizioni rilevate sul follower, incluse manuali e simboli diversi, più intenti in volo e copie attive non dimostrate nello snapshot. Le identità non verificabili vengono contate conservativamente. Le aperture già pianificate nel ciclo terminale riservano uno slot; vecchie code sono rivalutate, senza prenotare due volte il candidato. Null conserva il percorso precedente. Configurazioni persistite invalide producono invalid_position_limit_configuration; superamento produce max_open_positions_exceeded. Chiusure/riduzioni/SLTP non sono limitati e abbassare il valore non liquida nulla. Operazioni esterne successive allo snapshot possono aumentare le posizioni broker indipendentemente dal copier.

## Dimensionamento delle nuove aperture

POST /rules e PATCH /rules/{id} accettano `fixed_volume_micros`: null usa multiplier_bps; un intero da 1 a 100000000 indica il lotto fisso follower in micro-lotti (1 lotto = 1000000). Sono accettate stringhe intere; booleani, numeri frazionari, float JSON e valori fuori limite vengono rifiutati con 422 sul campo. Campo omesso in PATCH conserva il dimensionamento, anche quando si aggiorna multiplier_bps; per tornare al moltiplicatore inviare esplicitamente null. La creazione richiede ancora multiplier_bps valido, conservato per un eventuale cambio di modalità. API e overview restituiscono il valore salvato e l'audit registra creazione/modifiche.

Step, minimo, massimo ordine, esposizione, quota e policy aperture restano applicati. La configurazione non valida persistita produce invalid_sizing_configuration prima della quota. Un cambiamento tra pianificazione e consegna può produrre configuration_changed. Le chiusure parziali usano i volumi iniziali congelati, non il nuovo lotto fisso o moltiplicatore. cTrader converte il lotto richiesto usando targetSymbol.lot_size e aritmetica intera; i report storici continuano a esporre unità broker senza ricostruire lotti da metadata correnti.

## Filtri delle nuove aperture

`POST /rules` e `PATCH /rules/{id}` accettano `opening_policy`. Campo omesso in PATCH conserva il valore; null rimuove i filtri. La struttura non nulla ha esattamente due chiavi: `sides`, lista di 1..2 valori distinti buy/sell, e `windows`, null oppure lista di 1..28 oggetti con le sole chiavi `day`, `start_minute`, `end_minute`. Tutti i numeri devono essere interi JSON: day ISO 1..7 (lunedì=1), start 0..1439, end 1..1440. Ogni finestra richiede start<end; nello stesso giorno non può sovrapporsi a un'altra, ma finestre adiacenti sono valide. Per attraversare mezzanotte inviare due finestre. Lista vuota, duplicati, chiavi extra e struttura non valida producono 422 sul campo opening_policy.

Esempio: `{"sides":["buy"],"windows":[{"day":1,"start_minute":480,"end_minute":1200}]}` consente nuove aperture BUY il lunedì dalle 08:00 incluse alle 20:00 escluse UTC. Il server ordina lati e finestre e normalizza entrambe le direzioni senza orari a null. Creazione e modifiche sono registrate nell'audit esistente; overview e regole restituiscono la policy salvata.

La valutazione usa UTC corrente di elaborazione, non il timestamp broker di apertura. Terminali e cTrader ricontrollano la regola corrente prima della prenotazione quota/consegna; paper applica il controllo nel worker, incluso il recupero esplicito. Le aperture escluse restano escluse, senza catchup alla fascia successiva. Close, riduzioni e SL/TP non sono limitati. Motivi pubblici: `direction_filtered`, `outside_trading_schedule`, `opening_policy_invalid`; quest'ultimo blocca le aperture anche con configurazione persistita malformata. Richieste broker già inviate possono completarsi.

## Clienti e recupero paper

Le rotte /admin/customers richiedono is_admin; la mutazione richiede inoltre email verificata e sessione corrente. q è un prefisso letterale di nome/email, da 2 a 120 caratteri se presente: %, _ e ! vengono trattati come testo. La lista contiene data, next_cursor e q; ogni riga ha id/name/email, email_verified, is_admin, mfa_enabled, copy_paused, admin_copy_paused, admin_copy_pause_version, created_at UTC e counts(accounts/rules_enabled). Il dettaglio restituisce customer, counts(accounts/rules_enabled/terminal_links/ctrader_connections), plan(code/name/max_copy_pairs), quota e renewal nei formati pubblici esistenti. Non seleziona credenziali o payload sessione.

PATCH copy-pause accetta paused boolean, expected_version intero 0..4294967294 e reason da 3 a 300 caratteri, obbligatorio per la sospensione. Risposta customer/changed/replayed. Amministratore e destinatario vengono bloccati per ID crescente; ruolo, email e versione della sessione sono ricontrollati sotto lock. Cambia soltanto admin_copy_paused e incrementa la sua versione, con audit sul cliente. Una richiesta già applicata viene riconosciuta dalla versione immediatamente successiva e non duplica l'audit; altri conflitti rispondono 409. La pausa personale resta indipendente. Le letture sono private/no-store; non è disponibile un endpoint per cambiare ruoli o impersonare utenti.

POST /paper-executions/{id}/retry richiede generation intera 1..4294967294 e consente cinque richieste/minuto. Sotto owner lock accetta solo failed con reason=queue_attempts_exhausted e contesto paper coerente. Incrementa dispatch_generation, ripristina pending e accoda il job database/copy con audit nello stesso commit. Risposta {execution:{id,status,reason,dispatch_generation},replayed}; 202 per nuova accodatura, 200 per richiesta precedente riconosciuta, 409 per stato/generazione non più recuperabile e 404 per risorsa altrui. Il worker rivaluta impostazioni, rischio e quota del mese corrente. ID e created_at restano originali: i report filtrano la data di creazione, mentre la quota usa il mese UTC della nuova elaborazione.

Non si recuperano aperture già chiuse sul master, posizioni duplicate o utilizzi quota incoerenti. La chiusura richiede l'apertura originale simulata e la posizione ancora aperta con binding coerente. Vecchi job e callback ignorano generazioni diverse; payload legacy senza generation valgono 1. Il worker ricontrolla una chiusura master arrivata dopo l'accodamento delle sole aperture recuperate. Le azioni non inviano richieste broker e non costituiscono un retry delle esecuzioni demo.

## Stato dei rinnovi

`GET /monitoring` aggiunge billing_renewal e `GET /billing` aggiunge renewal, con lo stesso DTO: state (none/ok/attention/uncertain/authorization_required), provider (stripe/paypal/bancasella oppure null) e paid_until (ISO8601 UTC oppure null). Non espone identificativi merchant, token, errori interni o dettagli delle transazioni. none/ok indicano assenza delle condizioni rilevate, non una conferma remota della copertura.

Le condizioni producono un solo issue rinnovo corrente, source=billing, entity_id=null, count=1 e severity=critical: billing_renewal_uncertain ha precedenza e richiede un ledger Axerve unknown, oppure submitting da oltre 60 secondi, con scadenza già raggiunta e proprietari/coerenza verificati su rinnovo, mandato e abbonamento già pagato. Può riguardare un vecchio abbonamento o uno disdetto. Altrimenti si legge soltanto l'ultimo abbonamento già pagato: provider_status=EXPIRED per Axerve produce billing_renewal_authorization_required; past_due/unpaid/paused senza disdetta volontaria produce billing_renewal_attention. La sola copertura scaduta, i checkout iniziali e le fatture storiche non dimostrano queste condizioni.

Fingerprint per incerto: billing:renewal:ID:codice; per gli altri casi: billing:subscription:ID:paid_until_epoch:codice. Gli ID sono riferimenti locali, non identificativi esterni di pagamento. Le notifiche persistite riusano gli endpoint /alerts e la grace esistente. Prima della consegna email viene ricontrollata la condizione; un messaggio superato da recupero, nuovo periodo, disdetta o nuova priorità viene scartato. La lettura non contatta provider e non modifica diritti o ordini.

## Report delle attività

Filtri opzionali aggiuntivi: account_id (master oppure follower), rule_id e source_symbol esatto, inclusi alias storici. Sono combinati con AND prima di paginazione/esportazione e condivisi da GET elenco, CSV immediato e POST export asincrono. Conti/regole mancanti o altrui producono lo stesso 404; riferimenti malformati e simboli non validi producono 422. Due riferimenti propri ma incompatibili restituiscono zero risultati. Non viene verificata la modalità attuale del conto per restringere dati storici. source_symbol usa uguaglianza con binding, senza LIKE o conversione maiuscola: 1..40 caratteri ASCII [A-Za-z0-9_.#-]. I nuovi campi null/vuoti sono omessi dai filtri normalizzati; gli ID diventano interi e l'ordine canonico account_id/rule_id/source_symbol conserva gli hash delle richieste legacy prive di questi campi. Un cambiamento effettivo dei filtri con la stessa chiave export produce 409.

`GET /execution-reports` accetta source=paper|terminals|ctrader (default paper), date_from/date_to nel formato YYYY-MM-DD (default inizio mese UTC/oggi UTC), status opzionale e cursor. Le date sono inclusive, ordinate e coprono al massimo 31 giorni; date_to non supera 9999-12-30 per costruire l'estremo superiore esclusivo. La risposta contiene data, next_cursor codificato oppure null, filters, statuses validi per la fonte ed export_limit=10000. Pagine da 50, ordine created_at/id decrescente. Il cursore contiene timestamp SQL e ID positivi; un cursore malformato riceve 422. I filtri restano vincolati all'utente autenticato.

Ogni DTO contiene soltanto id, source, occurred_at UTC, rule_id, action, status, master_name, follower_name, source_symbol, target_symbol, side, volume e volume_unit. I nomi dei conti sono correnti; i simboli demo usano la copia salvata, con target legacy uguale al sorgente. Il lato cTrader legacy non dimostrato resta null. volume è una stringa decimale: lotti per paper/terminali, unità broker per cTrader, null per amend o volume paper non ancora calcolato. I comandi conservano volumi richiesti: il report non rappresenta una rendicontazione dei fill né calcola P&L.

`GET /execution-reports/export` usa gli stessi filtri e vieta cursor. Legge al massimo 10.001 righe selezionate: se supera 10.000 restituisce 422 con errors.export prima degli header di download; altrimenti restituisce CSV UTF-8 con BOM, colonne uguali al DTO e nome duplikat-source-date_from-date_to.csv. Cinque tentativi/minuto per utente, sessione corrente richiesta, header private/no-store, nosniff e no-referrer. I prefissi testuali pericolosi, comprese varianti fullwidth e controlli iniziali, ricevono TAB e quoting CSV; il TAB resta parte del dato. Il client richiede JSON per gli errori e accetta soltanto text/csv al successo. Nessun token, payload, login broker o errore interno viene incluso. Le letture sono prive di effetti sul trading e non contattano broker/provider.

## Esportazioni CSV asincrone

- GET /report-exports restituisce gli ultimi 20 record del proprietario, in ordine ID decrescente: `{data,limits:{max_rows,active_per_user,ttl_hours}}`.
- POST /report-exports accetta campi piatti source/date_from/date_to/status e idempotency_key UUID; riusa i vincoli del report, vieta cursor e consente cinque tentativi/ora. Risponde `{export,replayed}`, 202 per nuova richiesta e 200 per replay. Stessa chiave con filtri diversi produce 409. Due richieste pending/processing non scadute impediscono un'altra creazione con 409; un replay resta leggibile.
- POST /report-exports/{id}/cancel restituisce `{export}`. Pending/processing diventano cancelled con una nuova generazione; ripetere l'annullamento non duplica l'audit. Ready produce 409; stati terminali o scaduti sono idempotenti.
- GET /report-exports/{id}/download richiede ready e scadenza futura: 409 se non pronto, 410 se scaduto, 503 se il file privato non è disponibile. Il contenuto usa gli stessi header e protezioni CSV dell'export immediato. Risorse altrui producono 404, senza rivelarne lo stato.

DTO esplicito: id, source, filters, status, rows, bytes, created_at, completed_at, expires_at, error_code. Non contiene percorsi, disco, URL, chiave richiesta, hash, watermark o token del worker. La sessione corrente protegge letture e download; CSRF protegge creazione e annullamento. Download e annullamento hanno un limite comune di dieci richieste/minuto per utente. Le risposte sono private/no-store.

Il job database della coda exports e il ledger vengono inseriti nello stesso commit. La generazione legge blocchi di massimo 500 righe, fino a 100000 righe/64 MiB, senza tenere il lock del proprietario durante letture o filesystem. Usa un limite superiore ID registrato alla richiesta; non offre un'istantanea transazionale: stati, nomi e visibilità dei record possono cambiare durante la lettura. Il file completo diventa ready soltanto con generazione, token e lease ancora validi. Un vecchio worker non può pubblicare dopo annullamento o scadenza.

Stati pubblici: pending, processing, ready, failed, cancelled, expired. Scadenza a 24 ore dalla richiesta, anche se il lavoro è rimasto in coda; GET mostra expired senza modificare il ledger. Errori pubblici: row_limit_exceeded, byte_limit_exceeded, storage_unavailable, generation_timeout, generation_failed. Non vengono inviati stack trace o errori dello storage. Per riprovare un export fallito creare una nuova chiave: il replay della precedente conserva l'esito originale. La pulizia fisica è asincrona e conserva ledger, riferimenti ai file e storia delle chiavi per gli interventi successivi.

## Contratto dei futuri connettori
Non implementato come endpoint pubblico. Introdurre ingress autenticato per account e capability, snapshot e sequence; ingress non deve fidarsi di user_id inviato dall'agent. Il gateway riceve comandi normalizzati con execution_id stabile, follower account, simbolo risolto, volume in unità broker, tipo azione e position mapping. Restituisce accepted/filled/rejected/unknown e identificativi broker. Un timeout è unknown, non rejected; riconciliare prima di riprovare. La transazione DB non deve rimanere aperta durante chiamate broker.
