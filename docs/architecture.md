# Duplikat — architettura e decisioni

## Obiettivo e perimetro MVP
Configurazione SaaS Laravel 13 / PHP 8.4+, Vue 3, Bootstrap 5, MySQL 8.4 LTS / InnoDB come destinazione di produzione. SQLite per sviluppo e test. Il motore paper offre simulazione e registro; il nuovo connettore cTrader demo aggiunge OAuth, import e copia delle posizioni tramite API ufficiale JSON. Il form manuale crea sempre conti paper: soltanto OAuth può importare conti cTrader demo. L'ambiente live è escluso. Il collaudo con broker deve ancora essere eseguito: l'utente non ha ancora creato app e conti demo.

MT4 e MT5 dispongono ora di EA nativi demo-only con bridge HTTPS account-scoped, senza SDK Python o DLL. Il pairing crea un conto terminal_pending; una prima snapshot demo verificata lo abilita come terminal_demo. Sono supportate reti MT4↔MT5, MT4↔MT4 e MT5↔MT5, separate da cTrader. Entrambi i sorgenti sono stati compilati con MetaEditor esistente, 0 errori e 0 warning; nessun terminale è stato avviato e nessun ordine broker è stato inviato.

Il coordinatore riceve snapshot completi, recenti e con continuità verificata; pianifica aperture market, riduzioni, chiusure e SL/TP. Quantità in micro-lotti; simboli con nome, contract size e precisione compatibili. Comandi committati prima della risposta HTTP, sequenze monotone, UUID, lease e journal locale esclusivo rendono sicuri replay e riavvii senza retry ciechi. Gli unknown richiedono evidenza dal terminale: un magic coincidente non basta per attribuire una posizione. L'identità stabile segue POSITION_IDENTIFIER su MT5 e una lineage dimostrabile del ticket su MT4; in caso di dubbio si sospende la pianificazione.

## Scelta delle tecnologie
| Componente | Scelta | Motivazione / alternative |
|---|---|---|
| Control plane | Laravel 13, PHP 8.4+ | Auth, validazione, transazioni, queue, scheduler; mantenere monolite modulare fino a necessità misurate |
| UI | Vue 3 + Bootstrap 5 + Vite | Un solo deploy, sessioni same-origin e CSRF; router/stores separati quando cresce |
| Persistenza | MySQL | InnoDB, ledger transazionale, vincoli univoci, lock per account; denaro/quantità in interi scalati |
| Queue MVP | Database Laravel | Accodamento nella stessa transazione del ledger; nessun dual-write Redis/DB |
| Queue crescita | Outbox MySQL → Redis Streams / RabbitMQ | Relay idempotente, retry e DLQ; Kafka soltanto con volumi e retention che lo giustificano |
| Connettore cTrader | Worker PHP, JSON su WSS | Eventi bufferizzati, OAuth, heartbeat, rate limiter e riconciliazione immediata; .NET/Protobuf possibile evoluzione |
| Connettore MT4 | EA MQL4 + bridge Windows | Stato terminale e WebRequest; API broker/Manager solo con accordo e diritti verificati |
| Connettore MT5 | EA MQL5 + relay Go locale | OnTradeTransaction segnala cambiamenti; terminale hedged sempre attivo |
| Trasporto MT4/MT5 | Gateway Go SSE + agent Go loopback | Stream persistente fuori da PHP, HTTP asincrono per snapshot, nessuna dipendenza esterna Go |
| Altre piattaforme | Adapter per capability | Dichiarare supporto a market/pending, hedging/netting, partial fill e modifica SL/TP |

Implementazione attuale cTrader: processo Laravel `ctrader:work` con JSON su WSS TLS, usando phrity/websocket 4.1.0; endpoint demo fisso. Un buffer FIFO conserva gli eventi che intercalano le risposte; overflow/disconnessione impongono reconnect e riconciliazione. Il worker attende sul socket, viene svegliato dagli eventi e mantiene un fallback periodico di 15 secondi configurabile. La cache delle autorizzazioni è limitata al socket e al fingerprint del token.

Il percorso veloce MetaTrader usa l'EA con timer locale di 50 ms, un agent sullo stesso host e un gateway sul server. L'EA esegue soltanto WebRequest su loopback; l'agent carica snapshot su cambiamento/heartbeat e riceve comandi sulla SSE. Laravel autentica sessione e tenant e committa la consegna prima che il gateway scriva sulla stream. Il gateway non decide sizing o rischio e non custodisce password broker. La modalità HTTPS diretta a due secondi rimane disponibile per compatibilità.

Il coordinatore preserva gli UUID dei comandi queued ancora validi, annulla quelli divenuti obsoleti e riserva il volume queued/dispatched per l'esposizione. Una raffica non viene esclusa per la sola presenza di un comando dispatched; gli unknown sospendono nuove aperture finché arriva evidenza. La claim serializza un solo comando outstanding per follower, rivalutando sotto lock pausa, regola, snapshot e source; chiusure prima delle nuove aperture. La pagina espone coda e conferma in millisecondi server, senza assumere sincronizzazione submillisecondo degli orologi EA.

Il worker mantiene un lease con fencing, autentica i conti demo importati e usa snapshot autorevoli per copia e riconciliazione. I comandi vengono committati prima dell'invio e le chiamate broker avvengono fuori dalle transazioni. Stati principali: submitting → filled/rejected/unknown; gli unknown non vengono reinviati. Label, clientOrderId e storico ordini consentono il recupero; un fill parziale non viene assunto definitivo senza evidenza terminale. Le chiusure e la gestione delle posizioni continuano durante una sospensione delle nuove aperture.

Perimetro demo: market su conti hedged, EURUSD/GBPUSD, sizing con specifiche broker, chiusure complete/parziali e sincronizzazione SL/TP dopo il fill. MT4/MT5 e cTrader supportano alias espliciti della stessa famiglia con valute, contratto e precisione compatibili. cTrader richiede conti della stessa autorizzazione OAuth. Non copia ordini pendenti, posizioni preesistenti/obsolete né incrementi del volume master; non garantisce latenza o rischio monetario. Setup e limiti del collaudo sono nel README.

Il mapping MT4/MT5 viene configurato per regola e congelato in target_symbol sulla copia. Simbolo sorgente, riferimento stabile e lato restano parte dell'identità master; un cambiamento inatteso richiede revisione. Reconciliation, SL/TP e riduzioni usano il target salvato anche se la configurazione viene alterata; il controllo API impedisce cambi effettivi con ledger attivi o comandi non risolti. La claim ricontrolla mapping, payload e metadata prima di riservare quota. Queste verifiche usano i dati già acquisiti, senza richieste broker aggiuntive; il relay trasporta il nome esatto senza normalizzarlo. Gli EA autorizzano nuove aperture soltanto sulla propria lista esplicita e lasciano la gestione delle posizioni già copiate indipendente da tale lista.

cTrader riusa lo stesso formato di mapping per regola. L'import acquisisce base/quote dagli asset ID del catalogo account e digits dai dettagli simbolo, senza dedurli dal nome e senza nuove richieste broker. Alias richiedono valute, digits e lot_size coincidenti; la coppia canonica identica mantiene il comportamento legacy, inclusa la conversione del volume fra lot size differenti. La copia congela target_symbol, source_broker_symbol_id, target_broker_symbol_id e source_side. Invio, gestione e riconciliazione verificano identità sorgente/target e unicità del candidato remoto; una prova incoerente mantiene l'esito incerto o richiede revisione. Il recupero legacy del target usa il primo payload di apertura persistito, senza indovinare dal mapping corrente; la prova del nome sorgente usa un confronto PHP esatto indipendente dalla collation SQL. Prima della prenotazione quota, sotto lock proprietario, vengono ricontrollati freschezza, mapping e volume ricalcolato con lot size, minimo, massimo e passo correnti, usando il catalogo locale.

Node/TypeScript è una valida alternativa per gateway JSON/WebSocket; Go per un router ad alto throughput. Nessuno dei due elimina i vincoli dei terminali MetaTrader. Preferenza C# per cTrader grazie all'SDK ufficiale; nessun microservizio aggiuntivo per la sola configurazione.

## Topologia
```mermaid
flowchart LR
  U[Browser Vue + Bootstrap] --> W[Laravel HTTPS / session + CSRF]
  W --> DB[(MySQL: account, rules, events, executions)]
  DB --> Q[Durable database jobs]
  Q --> E[Copy worker: account locks + risk]
  Q --> X[Export worker: letture a blocchi + CSV privati]
  X --> F[(Disco export privato condiviso)]
  W -->|Download autenticato| F
  E --> P[Paper adapter — implementato]
  W --> C[cTrader PHP worker / OAuth / JSON WSS demo]
  M[Windows terminals / MT4 MT5 EA demo] --> L[Agent Go loopback]
  L --> G[Gateway Go / HTTPS uploads]
  G --> A[Bearer ingress / terminal coordinator]
  G -->|SSE persistente| L
  L -->|Comando / journal| M
  A --> DB
  A -->|Claim committata| G
  C --> B[Broker]
  M --> B
  C --> R[Reconciliation / execution reports]
  A --> R
  R --> DB
```

## Semantica del motore implementato

`PositionLimit` applica il limite nullable max_open_positions del follower in modo lazy: con NULL non esegue letture di capacità aggiuntive, con configurazione invalida rifiuta l'apertura. Il paper conta posizioni aperte sotto owner lock. I connettori includono snapshot autorevoli, intenti in volo e copie attive non rappresentate con identità verificata; le ambiguità vengono riservate conservativamente. Le aperture pianificate nel ciclo terminale occupano slot senza penalizzare tutte le vecchie richieste in coda, che vengono rivalutate. Il dispatch rilegge i dati del conto e ricontrolla il limite prima della quota. Chiusure e protezioni usano rami separati. La capacità osservata non vincola le operazioni manuali esterne successive allo snapshot.

Il dimensionamento usa il moltiplicatore oppure `fixed_volume_micros` della regola, con aritmetica intera e floor allo step broker. Il lotto fisso rappresenta lotti follower; cTrader lo converte con il lot_size del simbolo target. I connettori ricontrollano il dimensionamento prima della quota/consegna. Le chiusure usano i volumi iniziali della copia e ignorano modifiche successive della regola. Configurazioni di dimensionamento non valide bloccano le aperture; il calcolo non aggiunge richieste broker.

`OpeningPolicy` è un controllo condiviso senza query, caricato insieme alla regola. Una policy nullable limita direzioni e finestre settimanali UTC delle sole nuove aperture. API e motori condividono la validazione della struttura; la configurazione viene normalizzata in scrittura, mentre dati persistiti non validi impediscono l'apertura. La valutazione usa l'orario corrente e finestre semiaperte dello stesso giorno, fino a 28 per settimana. TerminalCoordinator e cTrader osservano il filtro prima di pianificare; TerminalDelivery e il ramo execute di cTrader lo ricontrollano sulla regola corrente sotto owner lock prima della quota. Il paper lo applica nel job. Chiusure e protezioni restano su rami separati. Nessun polling o roundtrip broker aggiuntivo; le aperture escluse non vengono ripescate alla finestra successiva.
Il client invia un event_id UUID, conto master, position_ref, tipo open/close, lato, simbolo e volume in micro-lotti (1 lotto = 1.000.000). UUID e payload devono coincidere in un replay. Snapshot dei follower nella transazione di ingestione; una esecuzione per coppia evento/regola. Inserimento evento, esecuzioni e database job atomico. Worker serializza gli effetti mediante lock del proprietario, ricontrolla stop, regola e stato conto; i job fuori ordine di chiusura ritentano finché l'apertura pendente termina. Il lock del proprietario è semplice e conservativo: evolvere in lock ordinati per follower prima di volumi elevati.

Stati esecuzione: pending → simulated / rejected / failed. Posizioni paper: open → closed. La chiusura usa il mapping posizione master/follower e il volume effettivamente aperto; non ricalcola il rischio di entrata. Replay non riapre una posizione. Regole disabilitate e sospensioni bloccano nuove aperture, ma consentono chiusure di posizioni già copiate. A tentativi esauriti, `ProcessCopyExecution.failed()` ricontrolla stato e `dispatch_generation` sotto owner lock e registra `failed`/audit soltanto per un'esecuzione ancora pending nella propria generazione. Non sovrascrive un esito già committato e non modifica quote o posizioni. Le mutazioni paper e il consumo quota sono nella stessa transazione: un rollback non lascia riserve da liberare. Una chiusura fallita lascia la posizione aperta; non esiste requeue automatico di esecuzioni terminate.

`PaperExecutionRecovery` consente un recupero esplicito, limitato a esecuzioni paper del proprietario fallite per `queue_attempts_exhausted`. Sotto lo stesso owner lock verifica generazione attesa, ownership dei legami, modalità dei conti e coerenza dei riferimenti. Una nuova apertura non è recuperabile se è già presente un evento di chiusura, una posizione anche chiusa o un consumo quota associato. Una chiusura richiede la posizione aperta e l'apertura originale simulata con binding coerente. Incremento generazione, stato pending, job database e audit sono atomici. Il replay della richiesta accettata non accoda altri job; gli altri conflitti di generazione restituiscono 409. Handle e callback failed ignorano job di generazioni precedenti; i job legacy senza proprietà esplicita restano generazione 1.

Il recupero conserva ID e data di creazione, ma esegue nuovamente i controlli correnti di pausa, regola, rischio e quota. Le aperture usano il mese UTC dell'elaborazione, mentre i report per `created_at` mantengono il mese originale. Una chiusura master arrivata dopo il recupero impedisce comunque la riapertura. Le chiusure recuperate usano il volume della posizione e non consumano nuovamente quota. Il percorso è distinto dalla riconciliazione broker e non esegue retry broker. Audit e `failed_jobs` restano storici; non si usa `queue:retry` generico per cambiare lo stato di dominio. Il rollback della colonna generazione è impedito dopo il suo utilizzo per un recupero.

Il monitoraggio è una lettura tenant-scoped separata dall'esecuzione: rileva heartbeat/lease, continuità terminale, esiti incerti, attese prolungate ed errori paper dai dati persistiti. Nessun owner lock o traffico broker nel report. Seleziona soltanto le colonne necessarie e aggrega i comandi senza caricare payload; le metriche leggono un campione limitato alle ultime 500 conferme valide entro 24 ore. Indici per proprietario/stato/tempo e proprietario/conferma supportano le query. La rilevazione può riflettere commit diversi: è una vista operativa con istante di generazione, non uno snapshot transazionale per decidere ordini. Non sostituisce osservabilità infrastrutturale e collaudo broker.

`alerts:scan` legge il monitoraggio fuori dal motore di copia, con batch, cursore persistente e lock su cache condivisa. Acquisisce il lock dedicato all'utente prima di osservare lo stato e persiste soltanto alert rows sotto lock transazionale. Pending→active richiede osservazioni distinte a distanza minima configurata; resolved registra il rientro e la ricomparsa resetta l'ultima occorrenza con generation incrementata. Il centro è una vista dell'ultima occorrenza per condizione, non un event log completo. I controlli di ownership/deadline causano rollback se si perde il lease; non impiegano il lock proprietario del trading. Lo scheduling ogni minuto non equivale a una scansione ogni minuto per ciascun utente: capacità e ritardo dipendono da batch, candidati e durata e vanno misurati prima di distribuire la scansione su più shard.

Alla nuova attivazione, `OperationalAlertDelivery` accoda al massimo un job logico per generazione sotto lock alert, solo per email verificata, consenso, soglia e gate server attivi. Job cifrato notifications e email_queued_at committano nella stessa connessione database, senza invii remoti durante la transazione. Prima dell'invio il worker rilegge destinatario e condizioni e scarta avvisi rientrati, superati o scaduti. La mail non contiene payload broker e il link richiede login/MFA. Una perdita dell'ack SMTP può produrre duplicati: la deduplicazione dell'accodamento non equivale a consegna esattamente una volta. Il recupero dei trade resta estraneo alle notifiche.

Sizing MVP: rapporto fisso in basis points, arrotondato verso il basso allo step del follower. Ammessi solo simboli espliciti EURUSD/GBPUSD con medesima specifica paper e conti EUR. Limiti per ordine e esposizione aggregata in micro-lotti. Non è sizing monetario del rischio: non include prezzo, SL, conversione FX, margine, drawdown o slippage. Mapping simboli, contract size, specifiche aggiornate e sizing per rischio richiedono dati broker prima del live.

## Sicurezza e produzione

`SystemChecks`, invocato dal comando `system:check`, esegue letture di configurazione, schema e code sul server senza esporre un nuovo endpoint pubblico. Produce codici stabili e messaggi privi di segreti, con esito failed per condizioni incompatibili con il rilascio ed exit code 1. I campioni di backlog sono limitati e separano ready/delayed/reserved/expired; i controlli di cache/sessioni descrivono soltanto la configurazione. Il comando non modifica stato, non effettua probe broker/provider/SMTP e non dimostra l'attività dei worker. `/up` mantiene il controllo Laravel di avvio.
Sessioni HttpOnly, SameSite Lax, CSRF, password hash Laravel, throttling login/registrazione/API. Le query utente sono scoped al proprietario; foreign ID altrui non autorizzano accesso. Nessuna password broker raccolta. Segreti OAuth in secret manager/KMS in produzione, mai nel browser o log. Audit di creazione e modifica configurazioni nella stessa transazione. TLS, cookie secure, APP_DEBUG=false, database privato, backup/PITR e ripristino provato. Il ruolo amministrativo è assegnabile soltanto dalla CLI; ruoli multiutente/workspace condivisi restano un'evoluzione.

`AdminCustomers` espone agli amministratori un DTO esplicito di identità, conteggi aggregati in batch e riepiloghi locali di limiti/quota/rinnovo. Ricerca per prefisso e cursore limitano ogni pagina a 50 utenti. Password, token dei connettori, segreti MFA e payload broker sono esclusi. Le modifiche della sospensione acquisiscono lock ordinati su amministratore e destinatario, ricontrollano ruolo, verifica email e versione della sessione, poi confrontano `admin_copy_pause_version`. La versione monotona distingue cambi successivi anche quando il valore booleano torna uguale; audit con attore, prima/dopo e motivazione è nello stesso commit. Il rollback della migrazione è impedito se esiste un blocco attivo o una versione già incrementata.

La sospensione amministrativa `admin_copy_paused` è indipendente da `copy_paused`: solo l'amministratore può rimuovere la prima e ogni ripresa conserva l'altra. PaperAdapter, TerminalCoordinator/TerminalDelivery e cTrader DemoCopier la verificano sotto owner lock prima di nuove aperture e consumo/prenotazione quota; le aperture terminale in coda vengono cancellate prima della consegna. Chiusure e gestione SL/TP esistenti restano consentite. Una richiesta broker già inviata può completarsi; gli esiti incerti richiedono la normale riconciliazione. Il blocco è applicato dal backend anche se la UI o un client usa dati precedenti. Il deployment richiede migrazioni prima dell'avvio coordinato di web e worker aggiornati.

MFA TOTP, recovery code, verifica email e reset password sono implementati. Login password e challenge MFA sono due fasi: prima della prova OTP non viene creata una sessione autenticata. Consumo OTP/recovery e cambio versione sessioni sono protetti dal lock proprietario. Il reset password mantiene MFA e invalida token precedenti/challenge, senza autenticazione automatica. La versione delle sessioni è distinta dalle credenziali dei connettori: revocare browser non interrompe protezioni e gestione delle posizioni già aperte.

Notifiche di verifica/reset implementano ShouldQueue e ShouldBeEncrypted, su connessione database e coda notifications. Job e dati vengono committati sulla stessa connessione, mentre un worker SMTP separato esegue l'invio; nessuna chiamata email è nel worker copy. I token non sono in chiaro nella queue e i messaggi scaduti vengono scartati. La UI rimuove i token dalla query, li conserva solo in memoria e usa header no-referrer/no-store; il proxy incluso esclude i parametri query dagli access log. I link firmati richiedono l'identità autenticata corrispondente; reset e verifica non possono elevare ruoli o disattivare MFA.

## Diritti commerciali e pagamenti

`RenewalAlerts` legge in modo separato gli stati commerciali locali: prima i rinnovi Axerve irrisolti con collegamenti coerenti, poi l'ultimo abbonamento già pagato. Produce un solo avviso di rinnovo e non deriva un rifiuto dalla sola scadenza della copertura. Monitoraggio e area Abbonamento condividono il DTO pubblico; la consegna email instrada gli avvisi per codice al controllo quota o rinnovi e ne verifica nuovamente la validità. Non chiama provider, non seleziona token dei mandati e non cambia diritti o addebiti.

`Entitlements` legge piani e copertura pagata locali. Nessuna chiamata a Stripe avviene nel percorso di una copia. Quote globali per utente, con ledger per riferimento stabile di apertura e contatori riservato/consumato per mese UTC; l'owner lock serializza riserva, dispatch, consume e release con gli altri vincoli del trading. Il piano Free iniziale include una coppia abilitata e 60 aperture; il piano paid è uno snapshot dei limiti al checkout. Su un downgrade gli altri follower non ricevono nuove aperture, mentre chiusure e SL/TP rimangono gestibili.

`QuotaAlerts` legge soltanto limiti effettivi e contatori del mese UTC per il monitoraggio e lo scanner separato: warning all'80% intero, criticità al raggiungimento del limite e nessuna condizione per i piani illimitati. Lo scanner include i periodi correnti non vuoti e conserva gli avvisi nella tabella operativa esistente, con fingerprint distinta per mese. Prima dell'email viene verificata nuovamente la condizione corrente per scartare job superati da mese nuovo, upgrade o rilascio prenotazioni. Non aggiunge scritture, owner lock o notifiche al percorso di copia; non modifica diritti o abbonamenti.

`PaymentManager` seleziona Stripe, PayPal oppure Gestpay/Axerve tramite catalogo e registro provider amministrativo, inizialmente tutto disattivato. Cliente, prezzo e nonce derivano dal server; le chiamate provider avvengono fuori dalle transazioni proprietario. Il browser non può attivare piani. Stripe verifica firma e fattura canonica; PayPal verifica la notifica tramite API e richiede transazioni completate; Axerve legge un risultato canonico acquisito, con token e SCA iniziale verificati. Event ID/hash evitano duplicati e la versione di sincronizzazione impedisce commit obsoleti dopo richieste concorrenti. La guardia comune impedisce un secondo abbonamento mentre esistono pagamenti o rinnovi incerti, anche passando fra provider.

PayPal e Stripe gestiscono le loro ricorrenze. Axerve richiede First autenticata e Next merchant-initiated: il comando pianificato usa token cifrato, consenso versionato e ledger univoco subscription/periodo, committato prima del submit. Esiti incerti vengono riconciliati senza ritentare addebiti; disdetta e invio sono serializzati, con eventuali tentativi già iniziati da verificare. Disattivare un provider nel catalogo blocca solo nuovi acquisti. Il portale Stripe è vincolato a pagamento e annullamento a fine periodo; modifiche tra piani paid e prorata restano un'evoluzione.

Per il gateway live: mTLS/service identity, token scoped account, replay protection, sequence per conto, inbox/outbox persistente, lease e fencing dei connettori. Dopo timeout broker stato unknown, riconciliare prima di risottomettere; clientOrderId non implica deduplicazione lato broker. Conservare legami ordine/deal/posizione, partial fill e close proporzionali. Separare demo/live, clock sync, freshness quotes/equity, circuit breaker, kill switch operativo e disaster recovery.

## Report delle attività

I filtri opzionali conto, regola e simbolo master si applicano nella query condivisa prima di cursori, CSV e letture a blocchi. L'OR master/follower del conto è raggruppato sotto i vincoli tenant e combinato con AND agli altri filtri. La validazione richiede riferimenti propri senza vincolare il modo attuale del conto; i join ricontrollano i proprietari anche quando i dati cambiano dopo l'accettazione dell'export. Le chiavi opzionali vuote non entrano nel payload normalizzato, mantenendo gli hash idempotenti dei report legacy.

Il servizio `ExecutionReports` legge una fonte per richiesta con join e colonne esplicite; verifica l'utente anche su copia/evento, regola e conti. Filtro UTC fino a 31 giorni, ordinamento data/ID e indici proprietario/data/ID permettono pagine a cursore da 50. Il CSV immediato materializza al massimo 10.001 righe e rifiuta il superamento di 10.000 prima degli header; durata e costo delle query vanno misurati su dati rappresentativi. Non mantiene una transazione durante il download né chiama broker o provider.

`ReportExports` aggiunge un ledger idempotente e job cifrati sulla coda exports. Accettazione e job sono nello stesso commit; il lock proprietario resta breve. `ExecutionReports::chunks` legge sul primario con keyset data/ID e un limite superiore ID registrato alla richiesta. Blocchi da massimo 500 righe, buffer temporaneo in memoria fino a 1 MiB con spill su disco, limite di 100.000 righe/64 MiB evitano la materializzazione completa in RAM. Query e filesystem avvengono senza lock proprietario. Il worker pubblica soltanto il file completo con generazione/token/lease ancora validi; annullamento e prune invalidano i vecchi job. Il download richiede proprietario, sessione corrente, stato ready e scadenza futura. Dopo 24 ore l'accesso è negato anche se la pulizia fisica non è ancora avvenuta. Ledger e riferimenti restano per idempotenza e per recuperare pulizie tardive. Il volume privato va condiviso fra web, worker export e scheduler; la baseline Compose copre un singolo host, non storage condiviso multinodo già collaudato.

La rappresentazione usa i binding simbolo delle copie demo e volumi nei rispettivi formati, senza ricostruire lotti cTrader da metadata correnti. Nomi conto e stati possono cambiare; il report non è uno snapshot contabile permanente e non calcola P&L. Errori interni e payload non entrano nel DTO. Il frontend conserva separatamente filtri in modifica e filtri applicati, gestisce cursori e download autenticati, e cancella i dati quando perde la sessione.

## Crescita e capacità
Il monitoraggio calcola distribuzioni separate per comandi MT4/MT5 e cTrader, con finestre di conferma da 24 ore e massimo 500 campioni validi per fonte. I timestamp cTrader epoch-ms sono registrati nei commit già necessari: ingresso nella procedura di invio, comando predisposto prima della richiesta API e prima conferma verificata. Non aggiungono chiamate broker e non comprendono il tempo prima dell'osservazione master. Risposte perse e riconciliazioni possono allungare il tempo di conferma; gli esiti ancora incerti e i dati legacy incompleti non diventano campioni. Le misure server non provano latenza broker o capacità sotto carico reale.

Milioni di utenti registrati non equivalgono a milioni di conti attivi. Misurare master events/sec × follower medi, connessioni attive e limiti broker. Scale-out web stateless con session/cache condivise, pool connessioni, worker per shard follower e fairness tenant. Keyset pagination, indici tenant/time, partizionamento ledger e archivio storico. Fanout a chunk e outbox al posto della transazione unica per master con molti follower. Read replicas per report, mai per controlli rischio. Multi-region con account assegnato a una sola regione primaria; evitare active-active per l'esecuzione dello stesso conto. SLO da definire dopo load test con distribuzione fanout realistica: nessuna capacità dichiarata senza misure.

## Roadmap live
1. Validare il MVP paper, test su MySQL, threat model, backup, osservabilità e load test.
2. cTrader demo end-to-end con OAuth, refresh concorrente protetto, reconnect, heartbeat, rate limit e reconciliation.
3. MT5 e MT4 su VPS Windows con agent supervisionati, distribuzione firmata e telemetria.
4. Supporto SL/TP, partial close, netting/hedging, specifiche broker, rischio monetario e test di failure injection.
5. Revisione dei requisiti contrattuali e normativi applicabili al mercato di lancio con consulenti; non presumere che la sola natura tecnica escluda obblighi.

## Fonti ufficiali verificate il 1 dicembre 2026
- MySQL InnoDB, lock di riga e transazioni: https://dev.mysql.com/doc/refman/8.4/en/innodb-locking-transaction-model.html
- Laravel 13 richiede PHP >=8.3: https://laravel.com/framework/docs/13.x/releases
- cTrader SDK ufficiali C# e Python; limite 50 richieste/s non storiche e 5 storiche per connessione: https://help.ctrader.com/open-api/
- OAuth cTrader: https://help.ctrader.com/open-api/account-authentication/
- Heartbeat cTrader almeno ogni 10 secondi: https://help.ctrader.com/open-api/faq/
- Metadata simboli e asset cTrader, verificati il 4 dicembre 2026: https://help.ctrader.com/open-api/model-messages/ e https://help.ctrader.com/open-api/messages/
- MT5 Python comunica con il terminale: https://www.mql5.com/en/docs/python_metatrader5
- MT4 WebRequest sincrono, URL da autorizzare nel terminale: https://docs.mql4.com/common/webrequest
- Stripe Checkout e ciclo abbonamenti: https://docs.stripe.com/api/checkout/sessions/create e https://docs.stripe.com/billing/subscriptions/webhooks
- PayPal Subscriptions e webhooks: https://developer.paypal.com/api/subscriptions/v1 e https://developer.paypal.com/docs/subscriptions/reference/webhooks/
- Gestpay/Axerve ricorrenze e stati: https://docs.fabrick.com/en/payment-hub-and-orchestra/ecommerce/features/recurring-payments/ e https://docs.fabrick.com/en/payment-hub-and-orchestra/ecommerce/payments-management/transaction-state/
