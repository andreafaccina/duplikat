# Schema database

Il journal master aggiunge `terminal_event_streams` (utente/conto/link, UUID stream, ambiente fissato, ultimo progressivo e capture_complete) e `terminal_master_events` (sequenza, hash del contenuto e osservazione normalizzata). Vincoli unique su stream/link e stream/sequence rendono idempotenti batch e replay; sequenze mancanti o contenuti diversi vengono rifiutati. Non sono una seconda sorgente di ordini.

`ctrader_connections` distingue demo/live con unique(user_id,environment) e registra stato/richiesta/esito della manutenzione. `ctrader_financial_cursors` ha identità separata, conto univoco, connessione, finestra, fase, contesto e prossima rilettura. Il completamento asincrono controlla l'identità del cursore: una richiesta sostituita non può avanzare il nuovo import.

`billing_plan_changes` conserva preventivo, snapshot precedente/nuovo, versione abbonamento, consenso, idempotency key e stato del cambio. `billing_refunds` conserva fattura, amministratore, importo/valuta/motivo, identità provider, prova verificabile e stato; unique(administrator_id,request_key) e unique(provider,provider_refund_id) proteggono il replay. Le prenotazioni pending/unknown consumano il residuo rimborsabile. `billing_receipts` ha una riga per fattura pagata, riferimento/importo e stato di consegna; non modifica gli importi originari dopo un rimborso. La migrazione inversa non cancella ledger popolati.

Il reporting economico usa quattro tabelle separate dal percorso degli ordini:

- `financial_deals`: proprietario, conto, fonte, external_id broker, istante epoch-ms, identità posizione/ordine, strumento, lato/volume/prezzo, valuta, lordo/commissioni/swap/spese/cashflow, basis, completezza costi, hash e conflitto. Unique(conto,source,external_id) impedisce doppie contabilizzazioni; gli indici proprietario/data/ID, conto/data/ID e proprietario/valuta/data/ID supportano report e keyset. Il riferimento facoltativo alla regola deriva solo dall'identità follower persistita dal copier, mai da un ID inviato dal terminale.
- `financial_deal_revisions`: conserva la versione precedente e il suo hash prima di applicare una revisione broker strettamente crescente con identità invariata. Replay più vecchi non sovrascrivono il corrente; modifiche non ordinate o non versionate generano conflitto ed escludono il valore dal netto calcolabile.
- `financial_sync_windows`: proiezione degli intervalli di copertura correnti con completezza, motivo e versione progressiva per conto/fonte. Le osservazioni nuove sostituiscono soltanto la propria porzione temporale; gli intervalli contigui compatibili vengono compattati. Questa proiezione evita crescita illimitata durante gli overlap ripetuti e non è il ledger immutabile dei deal.
- `financial_equity_snapshots`: osservazioni economiche del broker raccolte durante la sincronizzazione finanziaria, con saldo/equity/flottante e timestamp originale. Nessuna ricostruzione retroattiva dell'equity da P&L o movimenti di capitale. Unique(conto,observed_at_ms).

Importi e volumi sono stringhe decimali canoniche, con 8 cifre frazionarie (prezzi 10), per evitare conversioni in FLOAT anche su SQLite; i calcoli usano Brick Math. Nessun SUM su VARCHAR o calcolo monetario JavaScript. Le fonti monetarie accettano massimo 18 cifre intere; le somme restano a precisione arbitraria. Le FK restrict e il guard di rollback preservano storia economica e riferimenti dopo il primo utilizzo. Il registro applicativo rimane modificabile da chi amministra il database: non costituisce un archivio WORM o una certificazione del broker.

`runtime_heartbeats` conserva soltanto componente/istanza, stato, last_seen_at, expires_at e contatori limitati. Unique(component,instance) rende l'impulso un upsert; indice(expires_at,id) supporta la pulizia in lotti. Nessun identificatore tenant, payload, token o errore è ammesso nei dettagli. Non è un ledger di trading né un'autorizzazione: stopped/error scadono subito, TTL scaduto rende il processo unhealthy.

`jobs_ready_lookup_index` su (queue,reserved_at,available_at,id) supporta lookup e metriche della coda senza leggere payload. Il tool isolato di carico crea anche `load_test_runs` soltanto nel proprio database temporaneo `duplikat_load_*`: questa tabella non è una migrazione né una dipendenza di produzione.

`trading_accounts.max_open_positions` è un intero nullable: NULL disattiva il limite aggiuntivo; 1..200 limita l'ammissione delle nuove copie sul follower. Il controllo usa il valore grezzo per rifiutare configurazioni non valide prima di calcolare conteggi. Il rollback non elimina limiti ancora configurati. Non vengono aggiunte tabelle di prenotazione: si riusano posizioni, snapshot e comandi in volo dei tre motori.

`report_exports` conserva proprietario, chiave richiesta/hash filtri, fonte/filtri immutabili, limite superiore ID, stato e generazione, token/lease del worker, disco/chiave file privati, righe/byte, errore pubblico e istanti di creazione/completamento/scadenza/pulizia. La chiave è unica per utente; indici separati supportano lista, ammissione delle richieste attive, scadenze, lease e pulizia rotante. La FK utente impedisce cancellazioni che perderebbero riferimenti ai file. Token, percorsi e metadati interni sono nascosti dal modello e assenti dal DTO. Il rollback non elimina un ledger popolato. I record e i riferimenti file restano dopo la pulizia per idempotenza e per ritentare la rimozione di un file scritto tardivamente.

`copy_rules.fixed_volume_micros` è un intero nullable in micro-lotti follower (1 lotto = 1.000.000). NULL mantiene il moltiplicatore; 1..100.000.000 configura il lotto fisso. Non rappresenta denaro o rischio percentuale. Il rollback rifiuta la perdita di una configurazione fissa non nulla. Le posizioni mantengono i loro volumi iniziali per calcolare le chiusure successive.

`copy_rules.opening_policy` è JSON nullable: SQL NULL significa nessun filtro aggiuntivo; altrimenti contiene `sides` e `windows`. Le direzioni sono un sottoinsieme non vuoto di buy/sell. `windows=null` non limita gli orari, altrimenti memorizza da 1 a 28 finestre UTC con giorno ISO 1..7 e minuti di inizio/fine. La validazione rifiuta sovrapposizioni e chiavi non previste; la scrittura ordina direzioni e finestre. Nessun backfill o indice JSON è necessario: la policy viene letta con la regola già caricata. Il rollback impedisce la perdita di una policy non nulla.

users aggiunge admin_copy_paused boolean default false e admin_copy_pause_version unsigned integer default 0, non mass-assignable e visibili al proprio utente. Il blocco è indipendente da copy_paused e viene applicato alle nuove aperture nei tre motori. La migrazione inversa rifiuta la rimozione se esiste un blocco attivo o una versione già incrementata. L'audit sul destinatario registra l'amministratore, il motivo e la versione della modifica.

copy_executions aggiunge dispatch_generation unsigned integer default 1, con cast e default corrispondenti nel modello. Ogni recupero paper incrementa il valore e lo salva nel nuovo job; payload preesistenti senza proprietà usano 1. Il rollback rifiuta di eliminare la colonna se un record ha generazione superiore a 1. Il ledger mantiene la stessa identità di esecuzione e i vecchi job falliti non vengono cancellati.

Gli avvisi sui rinnovi riusano billing_subscriptions, billing_renewals, billing_mandates e operational_alerts, senza nuove colonne. Le letture scelgono campi pubblici e verificano proprietario e coerenza dei collegamenti; il token del mandato non viene selezionato. Il fingerprint distingue il rinnovo incerto oppure l'abbonamento/periodo pagato delle altre condizioni, con severità fissa per codice. Gli stati commerciali continuano a essere aggiornati soltanto dai servizi di pagamento esistenti.

Il report attività riusa i tre ledger e aggiunge a copy_executions, terminal_commands e ctrader_commands un indice (user_id,created_at,id) per intervallo temporale e cursore. Non crea una tabella report o una copia persistente dei dati. La migrazione inversa elimina soltanto questi indici, senza toccare gli eventi o i comandi.

Le migration in `database/migrations/` sono la fonte eseguibile dello schema.

```mermaid
erDiagram
  users ||--o{ trading_accounts : owns
  users ||--o{ copy_rules : owns
  users ||--o{ trade_events : owns
  users ||--o{ audit_entries : records
  users ||--o{ operational_alerts : receives
  users ||--o{ report_exports : requests
  trading_accounts ||--o{ copy_rules : master_or_follower
  trading_accounts ||--o{ trade_events : publishes
  trade_events ||--o{ copy_executions : fans_out
  copy_rules ||--o{ copy_executions : configures
  copy_rules ||--o{ paper_positions : maps
  trading_accounts ||--o{ paper_positions : holds
```

| Tabella | Campi essenziali | Vincoli / indici |
|---|---|---|
| users | name, email, password hash, email_verified_at, auth_version, secret/pending secret MFA cifrati, contatore TOTP, recovery hash e nonce/scadenza enrollment, copy_paused | email unique; campi MFA/versione nascosti e non mass-assignable |
| trading_accounts | user_id, platform, broker, login, name, mode=paper, currency=EUR, status, min/step/limits micros, max_open_positions nullable | identità unique user/platform/broker/login; user/id; limite posizioni 1..200 |
| copy_rules | user_id, master_account_id, follower_account_id, multiplier_bps, fixed_volume_micros nullable, symbols JSON, symbol_mappings/opening_policy JSON nullable, enabled | follower unique; user/master; mapping espliciti, filtri e dimensionamento nei tre motori |
| trade_events | user_id, master_account_id, event_id UUID, payload_hash, position_ref, kind, symbol, side, volume_micros | user/event_id unique; master/position_ref/kind unique |
| copy_executions | user_id, trade_event_id, copy_rule_id, status pending/simulated/rejected/failed, reason, volume_micros, processed_at | event/rule unique; user/id; user/status/created_at |
| paper_positions | user_id, copy_rule_id, follower_account_id, position_ref, symbol, side, volume_micros, status | rule/position unique; follower/status |
| audit_entries | user_id, action, context JSON, created_at | user/id |
| operational_alerts | user/fingerprint, code/source/entity, severity/count, status pending/active/resolved, generation, first/last seen, activated/resolved/read/email_queued_at | user/fingerprint unique; indici user/status, user/activated/id e user/read/activated; nessun payload broker |
| jobs, failed_jobs | standard Laravel database queue | queue e failed UUID |
| report_exports | user/request_key, source/filters, watermark, status/generation, token/lease, disk/file_key, rows/bytes, timestamps/error_code | user/request_key unique; user/id, user/status/expires, status/lease, expires/id, cleanup/id; percorsi privati |
| password_reset_tokens | email, token hash, created_at | un token attivo per email, scadenza e consumo monouso del broker |
| sessions, cache | standard Laravel session e rate limiter/cache | tabelle infrastrutturali |
| ctrader_connections | user_id, access/refresh token cifrati, expires_at, status, last_error, heartbeat, lease | un collegamento per user; token e lease_owner nascosti dall'API |
| ctrader_symbols | trading_account_id, broker_symbol_id, name, lot_size, min/max/step volume, digits/base_currency/quote_currency nullable, enabled, details_at | account/symbol ID e account/name unique; digits unsigned tinyint, valute varchar(3) |
| ctrader_copies | user_id, copy_rule_id, master/follower position ID, symbol sorgente, target_symbol/source_broker_symbol_id/target_broker_symbol_id/source_side nullable, volumi iniziali/attuali, status | rule/master position unique; target e identità broker assegnati alla copia |
| ctrader_commands | UUID comando, connection/copy ID, kind, payload, status, error_code, broker IDs, datetime e queued_at_ms/dispatched_at_ms/confirmed_at_ms nullable | UUID unique; copy/status per riconciliazione; user/status/created_at; user/confirmed_at_ms/id per campioni |
| terminal_links | user/account ID, platform/login/server, token_hash, sessione/sequence, lease, ultimo snapshot/risposta | identità broker globale unique; token hash unique e nascosto |
| terminal_snapshots | link ID, account_state/symbols/positions JSON, continuity_ok, observed_at | uno snapshot autorevole per link |
| terminal_copies | rule ID, source_position_ref, follower_position_ref, simbolo sorgente e target_symbol nullable congelato, ticket corrente, volumi iniziali/attuali, status | rule/source ref unique; target null legacy usa symbol |
| terminal_commands | UUID, link/copy ID, kind, payload, magic, status, volumi, consegna/scadenza, queued/dispatched/receipt/confirmed_at_ms | UUID unique, magic delle aperture unique, indici link/status, copy/status, user/status/created_at e user/confirmed_at_ms/id |
| billing_plans | code/name, prezzo mensile in centesimi, valuta, coppie incluse, quota trade, active, stripe_price_id | code e prezzo Stripe univoci; Free iniziale 1/60 |
| billing_subscriptions | user/plan, subscription/customer/price provider, snapshot piano, stato, paid_until, scadenza, annullamento, versione sync | subscription provider unique; indice user/status/paid_until |
| billing_checkouts | user/plan, request_key cliente, checkout_key server, snapshot, sessione/url/stato/scadenza | user/request_key, checkout_key e sessione provider unique |
| billing_invoices | user/subscription, invoice provider, importo pagato, valuta/stato/data, URL fattura controllato | invoice provider unique; storico scoped al proprietario |
| billing_webhook_events | event provider, tipo, hash del corpo, stato, istante provider | event unique; nessun payload integrale o dato carta conservato |
| billing_usages | user, riferimento stabile apertura, mese originale UTC, stato reserved/consumed/released | user/reference unique; indice user/mese/stato |
| billing_usage_periods | user/mese UTC, numero riservato e consumato | user/mese unique; contatori aggiornati sotto lock proprietario |
| billing_provider_settings | code stripe/paypal/bancasella, nome, enabled | tutti inizialmente disattivati; nessun segreto provider in questa tabella |
| billing_mandates | user/subscription, First payment ID, token cifrato, consenso/versione, scadenza, importo/valuta e prossima ricorrenza Axerve | un mandato per subscription; token nascosto nelle risposte |
| billing_renewals | user/subscription/mandato, periodo, UUID richiesta, payment ID, importo, stato e istante avvio addebito | unique subscription/periodo e payment ID; unknown mai reinviato automaticamente |

Piani, checkout, abbonamenti, pagamenti ed eventi contengono riferimenti distinti per provider. I precedenti campi Stripe restano nullable per compatibilità; i vincoli provider/identificativo distinguono PayPal e Axerve. Il piano contiene `paypal_plan_id` e `bancasella_enabled` oltre al riferimento Stripe. Il consenso Axerve viene registrato sul checkout e sul mandato; gli esiti e i rinnovi condividono l'owner lock e gli stessi diritti commerciali dei connettori di trading. Il rollback della migrazione multiprovider rifiuta di eliminare questo schema se esistono record non Stripe.

Gli utenti contengono anche `operational_email_enabled` (false) e `operational_email_min_severity` (critical), modificabili soltanto dalla rotta preferenze autorizzata. Ogni avviso conserva l'ultima occorrenza della stessa condizione; la ricomparsa incrementa generation e resetta lettura e accodamento. Il marcatore email e il job cifrato notifications vengono committati sulla stessa connessione database.

`symbol_mappings` associa una famiglia a nomi esatti master/follower; null significa identità. `terminal_copies.symbol` conserva il sorgente, `target_symbol` il follower assegnato alla copia: la gestione delle posizioni non rilegge il target dal mapping corrente. Non serve backfill delle copie precedenti. Il rollback della migrazione rifiuta di eliminare configurazioni alias o binding non identità, anche storici: usare una migrazione correttiva senza perdere il ledger.

La stessa configurazione `symbol_mappings` è disponibile fra due `ctrader_demo` HEDGED della stessa autorizzazione OAuth. Per gli alias, entrambi i simboli devono avere valute della famiglia selezionata, `digits` uguali nell'intervallo 0–10 e `lot_size` coincidente e positivo. Le specifiche devono essere abilitate e aggiornate entro `CTRADER_SYMBOL_MAX_AGE_SECONDS` (default 86400). L'identità canonica conserva la compatibilità con cataloghi legacy privi dei nuovi metadata; le valute presenti devono comunque essere coerenti. I metadata sono letti dai dettagli e dal catalogo asset cTrader, senza inferirli dal nome: valori mancanti, invalidi o riferimenti asset ambigui diventano null e sostituiscono quelli precedenti al resync.

In `ctrader_copies`, `target_symbol` conserva il nome follower; gli ID broker sorgente/target e `source_side` (1=BUY, 2=SELL) fissano l'identità delle nuove copie. Chiusure, riduzioni, SL/TP e riconciliazione usano questi binding. Per righe legacy senza nuovi campi, il target nominale ricade su `symbol`; ID target e lato derivano dal payload del primo comando `open` per ID, mai dal mapping corrente. L'identità sorgente legacy viene verificata rispetto al simbolo originario sul conto master. Se non è possibile verificare l'identità, il worker non adotta un'altra posizione. Non è previsto un backfill distruttivo. La migrazione cTrader rifiuta il rollback se esistono configurazioni alias cTrader o target assegnati diversi dal sorgente.

Le modifiche effettive dei mapping vengono ricontrollate sotto lock del proprietario. Per cTrader sono bloccate da copie con stato diverso da closed/externally_closed/ignored/rejected o da comandi prepared/submitting/submitted/accepted/partially_filled/unknown/retry_requested, anche se la relativa copia è già terminata. Il ledger conserva il target assegnato anche dopo la chiusura; filtro e moltiplicatore restano modificabili secondo la validazione della regola.

I token degli EA non sono password broker: vengono mostrati una sola volta e conservati soltanto come SHA-256. Le credenziali autorizzano esclusivamente un'identità piattaforma/login/server. Le snapshot non contengono password. Il server normalizza i numeri prima di confrontare sequence e magic; i prezzi restano stringhe decimali. Il volume iniziale della copia deriva dal volume eseguito nella ricevuta confermata, distinto da eventuali riduzioni manuali già visibili nello snapshot.

La migrazione cTrader aggiunge a trading_accounts il collegamento OAuth, broker_account_id e account_type. L'identità demo del broker è unica tra workspace, per evitare esecuzioni concorrenti sullo stesso conto attraverso utenti diversi. Le quantità cTrader sono centesimi di unità broker, non micro-lotti: il worker converte mediante lot_size con aritmetica intera a precisione arbitraria (brick/math), poi arrotonda allo step. I token richiedono APP_KEY stabile e non sono contenuti nei comandi.

I tre nuovi timestamp cTrader sono unsigned bigint epoch-ms dell'orologio server. `queued_at_ms` nasce all'ingresso nella procedura di invio, `dispatched_at_ms` nel record persistito prima della richiesta API e `confirmed_at_ms` nella conferma verificata sotto lease valido. Usano gli aggiornamenti di ledger già necessari e non nuove richieste broker. Gli istanti iniziali mancanti dei record legacy restano null, senza backfill dai datetime a secondi; una nuova prova valida può registrare la conferma attuale, lasciando il campione incompleto. Il rollback elimina queste misure diagnostiche e il relativo indice; non cambia stati, payload o legami broker. In produzione preferire una migrazione correttiva per preservare lo storico.

Gli avvisi quota non richiedono nuove tabelle: leggono il periodo billing corrente tramite unique(user_id,period_start) e i limiti effettivi dell'abbonamento, senza caricare le regole di copia. Usano `operational_alerts` con source=billing e fingerprint `billing:period_start:codice`, distinta per mese e per livello warning/critical. Ogni mese può conservare entrambe le condizioni storiche, con una sola condizione corrente; la riapparizione nello stesso mese usa le generazioni esistenti. La retention del centro deve considerare anche questa crescita mensile. Il marcatore di accodamento non dimostra consegna: la validità della quota viene ricontrollata prima dell'invio email.

Un lotto = 1.000.000 micro-lotti, 1× = 10.000 basis points. Le grandezze usano interi a 64 bit, non float. La UI converte i valori per la presentazione; il backend usa aritmetica intera. Le specifiche paper sono uguali per ogni piattaforma: non riutilizzare queste assunzioni per broker reali.

Ogni mutation, ingestione e worker prende `SELECT FOR UPDATE` sul proprietario; query applicative scoped a user_id. I legami tra conti e regole dello stesso proprietario sono validati in applicazione sotto tale lock, non mediante foreign key composite. Restrict on delete preserva il ledger. Non esiste eliminazione di conti/regole nel MVP: sospendere senza perdere la storia. SQLite è solo per sviluppo: non dimostra i lock o il throughput MySQL.

MySQL usa InnoDB e collation `utf8mb4_0900_bin` per distinguere i riferimenti per maiuscole. Il worker risolve il proprietario fuori dalla transazione e prende il suo lock prima di qualsiasi lettura ordinaria nella transazione: questo evita snapshot di rischio obsoleti sotto REPEATABLE READ. Le operazioni critiche non leggono dalle repliche.

L'audit applicativo non è un archivio immutabile/WORM. Per esigenze di retention e immutabilità esportarlo in storage dedicato con policy e accessi separati. Eseguire backup e provare il ripristino di database e APP_KEY, tenendoli separati.
