# Deployment e operazioni

## Linux / Docker
Il Compose richiede Docker con container Linux. Nell'ambiente Windows corrente il daemon usa container Windows: non cambiare modalità Docker senza pianificazione degli altri workload. Non è un errore dell'applicazione.

1. Copiare `.env.example` in `.env`, impostare APP_KEY (`php artisan key:generate --show`), APP_URL e password diverse e robuste per DB_PASSWORD e DB_ROOT_PASSWORD. Non committare `.env`.
2. Costruire e avviare: `docker compose build`, `docker compose up -d mysql`.
3. Eseguire migrazioni una sola volta: `docker compose run --rm app php artisan migrate --force`.
4. Avviare web e worker: `docker compose up -d`.
5. Accesso locale tramite `http://127.0.0.1:8080`. Nessuna porta MySQL è pubblicata. Per un dominio pubblico usare ingress TLS e cookie secure. Il binding loopback del Compose è intenzionale.

Le immagini app e web contengono la stessa build frontend; `public/build` non richiede un volume condiviso. Log a stderr, dati MySQL nel volume `mysqldata`. APP_KEY deve rimanere stabile e disponibile ai processi web/worker. Non eseguire migrazioni automaticamente da ogni replica. Il servizio worker va riavviato insieme al deploy dell'immagine, niente aggiornamenti parziali di codice.

Per il rilascio del recupero paper e della sospensione amministrativa, fermare i worker e impedire scritture durante il cambio versione, applicare le migrazioni `dispatch_generation` e `admin_copy_pause*`, quindi avviare web e worker dalla stessa immagine aggiornata. Non esporre le nuove azioni mentre sono ancora attivi worker precedenti: ignorerebbero generazioni e sospensioni amministrative. I job legacy senza generazione sono supportati dai nuovi worker come generazione 1. Il rollback delle colonne paper è rifiutato dopo un recupero; quello della sospensione amministrativa è rifiutato dopo qualsiasi cambio di versione o con un blocco attivo. Conservare il ledger e usare una migrazione correttiva quando necessario.

Configurazione dietro TLS: APP_ENV=production, APP_DEBUG=false, APP_URL=https://dominio, SESSION_SECURE_COOKIE=true, SESSION_SAME_SITE=lax. Configurare trusted proxy soltanto per l'ingress noto; non fidarsi arbitrariamente degli header Forwarded. Usare un database gestito o replica/backup con ripristino provato per la produzione commerciale. Composer e npm lock inclusi; promuovere immagini per digest dopo build verificata.

Il Compose è una baseline di deployment singolo nodo, non una soluzione HA già collaudata. I segreti entrano via ambiente per la baseline; in produzione usare un secret manager. Nginx non termina TLS in questa configurazione. Permessi applicativi separati tra runtime e migrazioni sono un passo ulteriore prima del lancio.

## Worker e affidabilità
Usare `queue:work database --queue=copy --timeout=20 --tries=30`. La database queue usa sempre la stessa connessione del ledger e `after_commit=false`: il job è una riga nello stesso commit, non una chiamata esterna. Non spostare soltanto la queue su Redis: introdurre prima outbox/relay per non perdere eventi nel dual-write.

Monitorare:
- Numero/età dei pending, ritardo queue, failed_jobs, frequenza di retry e deadlock.
- Rifiuti per motivo e latenza ingestione → simulazione.
- Errori login, throttling, disponibilità `/up`, crescita delle tabelle.
- Prima del live: quote/equity age, reconnect, rate limit broker, unknown executions e scostamenti dal broker.

La pagina **Monitoraggio** mostra soltanto dati del proprio account: heartbeat/lease, continuità terminale, esiti incerti, attese oltre 60 secondi ed elaborazioni paper fallite. Si aggiorna manualmente e mostra l'istante della rilevazione; non reinvia comandi. Il centro notifiche è alimentato dallo scanner separato e può accodare email opzionali dal worker notifiche. I rifiuti broker vanno verificati nelle pagine cTrader e MT4/MT5. `healthy` riguarda i controlli disponibili, non la raggiungibilità globale di tutti i servizi.

`php artisan queue:failed` elenca i job falliti per l'operatore autorizzato; payload ed eccezioni devono restare privati. A tentativi esauriti il callback paper registra stato `failed`, motivo `queue_attempts_exhausted` e audit soltanto se stato e generazione sono ancora quelli del job. Una chiusura paper fallita conserva la posizione aperta. Il recupero controllato descritto sotto non cancella la riga storica in `failed_jobs` né gli audit. Non usare `queue:retry` come recupero di dominio e non modificare genericamente gli stati: il worker ignora stati non pending e generazioni superate. L'idempotenza locale evita duplicazioni nel paper, non garantisce idempotenza del broker.

Le metriche MT4/MT5 e cTrader sono separate e selezionano ciascuna fino agli ultimi 500 comandi con conferma nelle ultime 24 ore e timestamp server completi/ordinati. p50/p95 usano nearest-rank; la conferma può includere riconciliazione tramite snapshot. cTrader campiona solo `filled`: la preparazione inizia all'ingresso nella procedura di invio, dopo l'osservazione master; la conferma parte dal comando predisposto e può includere attese API, rete e recuperi tardivi. Non confrontarle direttamente con tempi di sola esecuzione broker o assumere valori quando il campione è vuoto. Altri canali di avviso e monitoraggio dei servizi e dei worker email restano da completare.

Per abilitare la raccolta cTrader, applicare la migrazione nullable prima di distribuire il codice a web e worker, quindi riavviare il worker supervisionato. Gli istanti sono salvati negli aggiornamenti già previsti del ledger, senza richieste broker aggiuntive. I comandi precedenti restano privi di misure complete: non eseguire backfill dai datetime a secondi per popolare i grafici. La perdita del lease o una risposta ambigua non producono conferma finché una riconciliazione valida non la registra; il suo tempo include l'attesa trascorsa. Mantenere gli orologi server sincronizzati: sequenze non ordinate e timestamp futuri sono esclusi. La query usa l'indice proprietario/conferma/ID; verificarne il piano e il costo su MySQL con dati rappresentativi prima del carico commerciale.

Il Compose include `scheduler` (`schedule:work`); in locale avviarlo in un processo distinto insieme a `queue:work database --queue=notifications --timeout=20 --tries=5`. Non avviare un secondo cron indipendente senza cache condivisa: `onOneServer`, `withoutOverlapping` e i lock del comando richiedono lo stesso store per tutte le istanze. `alerts:scan --limit=100` usa un cursore persistente e budget di avvio controlli 45s, lock globale 300s e perutente 120s; ogni singola lettura deve comunque terminare. Il batch non garantisce scansione al minuto per ciascun utente. Misurare il giro completo dei candidati e la durata delle query prima di aumentare il limite (massimo 1000) o introdurre shard. Il fallimento di un utente viene registrato soltanto con ID e classe dell'errore e non blocca per sempre i successivi candidati.

Lo scanner include anche utenti con consumi o prenotazioni non nulli nel mese UTC corrente, senza richiedere terminali o job falliti. Il limite viene letto dallo snapshot del piano effettivo; il warning scatta all'80% reale e la criticità a quota consumata+prenotata esaurita. Sono esclusivi e usano una chiave per mese. Upgrade, rinnovo del mese e rilascio di prenotazioni possono risolvere la condizione alla scansione successiva. Le email accodate ricontrollano la quota prima della consegna e vengono scartate se periodo o condizione sono cambiati. Non vengono aggiunte chiamate o notifiche al percorso di copia. I test usano contatori e provider controllati; non modificare contatori o stati di esecuzione per far scomparire un avviso.

`OPERATIONAL_ALERTS_ENABLED=true` abilita la rilevazione e `OPERATIONAL_ALERT_GRACE_SECONDS=120` impone osservazioni distinte prima dell'attivazione. Per l'email serve anche `OPERATIONAL_ALERT_EMAIL_ENABLED=true`, mailer reale, indirizzo verificato e consenso utente; il gate email è false di default. Cambiare il consenso non recupera avvisi già attivi. I messaggi scadono dopo un'ora dall'accodamento e vengono scartati se la condizione è rientrata o la generazione è cambiata. Il marcatore di accodamento non dimostra consegna SMTP. Un timeout dopo accettazione remota può generare duplicati al retry: niente garanzia exactly-once. Prima dell'attivazione eseguire il collaudo SMTP con indirizzi autorizzati; i test usano soltanto trasporto in memoria.

Disattivare il gate email ferma le consegne non ancora iniziate; fermare soltanto la rilevazione non annulla i job già accodati. Un invio già in corso può comunque completarsi. Il centro conserva l'ultima occorrenza per condizione, senza archivio completo dei cicli; lettura non equivale a risoluzione e non modifica ordini. Leggere un avviso paper_failed non cambia l'esecuzione. Un recupero accettato la riporta pending; il monitoraggio legge il nuovo stato e lo scanner rivaluta la condizione alla scansione successiva.

Per lo sviluppo SQLite, web/cache e worker condividono il file. I default `DB_BUSY_TIMEOUT=5000`, `DB_JOURNAL_MODE=WAL` e `DB_TRANSACTION_MODE=IMMEDIATE` riducono la contesa osservata nel limiter database; richiedono PHP 8.4+ come il progetto. Non modificano la connessione MySQL e non rendono SQLite una soluzione per carichi di produzione. Gli audit e `failed_jobs` conservano gli errori precedenti; il conteggio operativo delle esecuzioni fallite dipende dallo stato corrente. L'archivio completo dei cicli delle segnalazioni resta da implementare.

Sospensione globale e regole OFF bloccano nuove aperture al momento dell'elaborazione; non liquidano le posizioni. Le chiusure restano consentite, incluso su conti paper sospesi. Un connettore reale deve distinguere sospensione logica, disconnessione e impossibilità operativa di chiudere. Se la chiusura è in coda prima dell'apertura, attende il suo esito: monitorare i pending e verificare il ledger prima di intervenire.

## Recupero controllato paper

L'utente può confermare il recupero di una propria esecuzione paper con stato `failed` e motivo `queue_attempts_exhausted` tramite `POST /api/v1/paper-executions/{id}/retry`, inviando la `generation` visualizzata. Sessione, CSRF e limite di 5 richieste al minuto proteggono l'azione. Il servizio acquisisce il lock proprietario e verifica ownership di evento, regola e conti, modalità paper e riferimenti coerenti. Incremento di `dispatch_generation`, ritorno a pending, nuovo job database e audit sono nello stesso commit. Un duplicato della richiesta già accettata restituisce l'esito corrente senza un altro job; una generazione superata restituisce 409 e richiede di ricaricare l'elenco.

Prima di recuperare un'apertura verificare che la sorgente sia ancora aperta e che non esistano già posizione o consumo quota per quell'esecuzione, anche storici: il servizio rifiuta tali incoerenze. Se una chiusura master arriva dopo l'accodamento del recupero, il worker blocca comunque l'apertura recuperata. Una chiusura è recuperabile soltanto con posizione paper ancora aperta e apertura originale simulata, con binding coerente; usa il volume già aperto senza un nuovo consumo quota. I callback handle/failed di generazioni precedenti non possono modificare la nuova esecuzione.

Il worker applica configurazione, sospensioni, rischio e quota attuali. Una nuova apertura recuperata consuma il mese UTC dell'elaborazione. ID e `created_at` dell'esecuzione restano originali: i report filtrati per data di creazione possono quindi mostrare il recupero nel mese originale mentre la quota è consumata nel mese corrente. Il recupero riguarda solo il paper; nessun ordine broker incerto o rifiutato viene reinviato da questa azione.

## Sospensione amministrativa dei clienti

L'area Clienti è riservata agli amministratori: ricerca per prefisso e paginazione limitata mostrano identità, conteggi e riepiloghi locali, senza credenziali broker o segreti MFA. La sospensione richiede email verificata, motivazione e versione corrente; il servizio ricontrolla ruolo e versione della sessione sotto lock di amministratore e destinatario. Ogni cambio registra attore, valori precedente/successivo e motivo nell'audit. Un conflitto di versione richiede di ricaricare il cliente; non ripetere una modifica su dati superati.

`admin_copy_paused` è separato dalla pausa personale e soltanto un amministratore può rimuoverlo. La ripresa richiesta dall'utente non rimuove il blocco amministrativo; la rimozione amministrativa conserva l'eventuale pausa personale. Paper, MT4/MT5 demo e cTrader demo ricontrollano il blocco prima delle nuove aperture e del consumo/prenotazione quota. Le aperture terminale ancora in coda vengono annullate alla consegna. Richieste broker già inviate possono completarsi e gli esiti incerti seguono la riconciliazione ordinaria. Chiusure e aggiornamenti SL/TP delle posizioni esistenti continuano, nei limiti della connettività del connettore. La sospensione non liquida posizioni e il recupero paper non la aggira.

## Aggiornamento del mapping MT4/MT5 demo

Applicare la migrazione prima del deploy dei processi web/worker. Le nuove colonne sono nullable: i binding legacy continuano a usare lo stesso simbolo. Il rollback rifiuta configurazioni alias o binding non identità, anche storici; non cancellare questi dati per forzarlo. Usare una migrazione correttiva e mantenere il ledger.

Distribuire sorgenti EA1.10 e include common aggiornati senza eliminare journal/receipt. Non basta aggiornare Laravel: i vecchi EA rifiutano i nomi alias. Configurare `DuplikatSymbols` separatamente su master e follower (1–10 nomi esatti, default EURUSD,GBPUSD), verificando che ogni nome esista. Su broker con soli alias sostituire il default prima dell'avvio. Gli EA richiedono valute effettive valide anche sui nomi standard; il backend mantiene soltanto la compatibilità legacy dei nomi standard senza metadata.

Attendere snapshot recenti con valute, contratto e precisione, quindi scegliere la corrispondenza nel drawer regola. Gli alias devono appartenere alla stessa famiglia EURUSD/GBPUSD; prefissi differenti, strumenti generici e conversioni restano esclusi. Le nuove aperture sono consentite solo per nomi configurati nell'EA; togliere un nome dalla lista non impedisce chiusure/SLTP delle posizioni già copiate. Non usare il mapping per attribuire una posizione esistente a un simbolo diverso.

Il target della copia resta congelato. Cambi inattesi del simbolo/lato della sorgente richiedono revisione; un cambio di mapping/payload/spec prima del dispatch annulla l'apertura senza consumare quota. Non effettuare retry ciechi. Il collaudo operativo deve verificare apertura, SL/TP, chiusura parziale/completa, riavvio e recupero ricevute tra due demo reali; la compilazione EA e i test con snapshot controllati non sostituiscono tale verifica.

## Aggiornamento del mapping cTrader demo

Fermare `ctrader:work`, applicare la migrazione e distribuire lo stesso codice a web e worker. Le nuove colonne sono nullable e non ricostruiscono automaticamente vecchi binding. Il rollback rifiuta configurazioni alias o target non identità, anche storici: preservare il ledger e usare una migrazione correttiva.

Con il worker fermo, usare **Sincronizza conti demo** per acquisire valute e digits: l'import riusa il catalogo asset già letto e rifiuta collisioni di nome/identificativo. Scegliere gli alias nel drawer fra conti demo hedged della stessa autorizzazione OAuth; non servono EA o `DuplikatSymbols`. Per gli alias occorrono valute coerenti EUR/USD o GBP/USD, digits e lot_size uguali e metadata aggiornati. Non sono previste conversioni di contratto o prezzo. Riavviare il worker dopo aver verificato la configurazione.

Le copie conservano nome follower, ID broker dei simboli e lato sorgente. Le copie legacy richiedono prove nel primo comando di apertura e nella snapshot sorgente; se non bastano passano a revisione. Risposte o posizioni con identità diversa, label multiple ed esiti incerti non autorizzano un nuovo invio. Conservare le prenotazioni ancora incerte e confrontare ledger, ordini e posizioni sulla piattaforma prima di intervenire; non modificare gli stati per sbloccare un'apertura.

Il collaudo su due demo reali deve verificare apertura alias, SL/TP, riduzione parziale, chiusura completa, riavvio e recupero dopo perdita della risposta. I test locali con risposte controllate non verificano il catalogo effettivo del broker, l'esecuzione reale o la latenza. La compatibilità canonica legacy non dimostra l'equivalenza di strumenti alias.

## Avvisi sui rinnovi

Lo scanner include rinnovi Axerve irrisolti già dovuti e ultimi abbonamenti già pagati con stati problematici o autorizzazione esplicitamente EXPIRED. I vecchi alert pending/active rimangono candidati per rilevare il rientro. Le condizioni sono ricavate soltanto dai dati locali, senza avviare sincronizzazioni o richieste provider; webhook o riconciliazioni in ritardo possono quindi rendere il quadro temporaneamente superato.

Un rinnovo submitting viene segnalato dopo oltre 60 secondi e deve poi superare la grace dello scanner; unknown è immediatamente visibile nello snapshot e segue la stessa grace per la notifica persistita. La scansione per utente resta a rotazione, senza un tempo massimo di attivazione garantito. Prima dell'email viene verificato nuovamente il problema corrente. Il ripristino di un pagamento non viene eseguito dallo scanner: esaminare il ledger e la richiesta originale nel provider prima di intervenire, senza eliminare record o forzare nuovi addebiti.

La scadenza temporale della copertura, senza uno stato che provi un problema, non genera un allarme di pagamento fallito. L'autorizzazione Axerve scaduta è distinta dalla disdetta volontaria. Gli addebiti incerti restano da verificare anche dopo una disdetta e non sono superati automaticamente da un nuovo abbonamento. Nessuna modifica è stata apportata alla concessione dei diritti o alla politica degli addebiti.

## Report ed esportazioni

Distribuire la migrazione degli indici proprietario/created_at/ID sui tre ledger prima del nuovo codice. Il rollback elimina soltanto gli indici, senza toccare lo storico. Le query leggono una fonte per volta, fino a 31 giorni, con cursore da 50 e CSV massimo 10.000 righe. Un risultato più ampio riceve 422 prima del download; per oltrepassare il limite serve un futuro processo asincrono, non un aumento illimitato del timeout HTTP.

Il report esclude credenziali, payload ed errori interni e non modifica il ledger. Verifica proprietario su record e collegamenti. Il CSV materializza un insieme limitato prima dello streaming, con campi scelti e senza transazioni mantenute durante il download; stati e nomi correnti non sono uno snapshot contabile permanente. Le misure di memoria, il piano query e il costo degli indici su MySQL con dati rappresentativi restano da verificare. Il percorso di copia non chiama il servizio report.

I testi con prefissi formula o controlli iniziali sono esportati con TAB e quoting standard, secondo le indicazioni [OWASP CSV Injection](https://community.owasp.org/attacks/CSV_Injection). Il TAB è parte del dato; il comportamento dopo trasformazioni o nuovi salvataggi dipende dal programma di foglio elettronico. Per importazioni automatiche trattare questi campi come testo. Non considerare i volumi richiesti una prova dei fill o un calcolo dei risultati economici.

## Limiti da rimuovere prima del live
Completare e collaudare l'ambiente live dei connettori e la riconciliazione, test multi-worker su MySQL con failure injection, secret storage gestito, osservabilità infrastrutturale, notifiche esterne e ripristino degli incidenti. Connettori demo, credenziali scoped, MFA e recupero account sono implementati; consegna email e collegamenti broker richiedono ancora collaudo operativo. Il solo test SQLite non dimostra il comportamento dei lock MySQL. La CI include un percorso MySQL 8.4, ma deve essere realmente eseguita nell'ambiente di integrazione.

Per conti molto numerosi: blocchi ordinati per follower invece del lock sul proprietario, fanout a chunk, outbox, politiche di fairness e limiti per tenant. Per i report usare replica con dati eventualmente consistenti; i controlli di rischio devono leggere dal primario. Conservare il ledger necessario alla riconciliazione e archiviare lo storico secondo la retention prevista.
