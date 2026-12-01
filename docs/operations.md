# Deployment e operazioni

## Linux / Docker
Il Compose richiede Docker con container Linux. Nell'ambiente Windows corrente il daemon usa container Windows: non cambiare modalità Docker senza pianificazione degli altri workload. Non è un errore dell'applicazione.

1. Copiare `.env.example` in `.env`, impostare APP_KEY (`php artisan key:generate --show`), APP_URL e password diverse e robuste per DB_PASSWORD e DB_ROOT_PASSWORD. Non committare `.env`.
2. Costruire e avviare: `docker compose build`, `docker compose up -d mysql`.
3. Eseguire migrazioni una sola volta: `docker compose run --rm app php artisan migrate --force`.
4. Avviare web e worker: `docker compose up -d`.
5. Accesso locale tramite `http://127.0.0.1:8080`. Nessuna porta MySQL è pubblicata. Per un dominio pubblico usare ingress TLS e cookie secure. Il binding loopback del Compose è intenzionale.

Le immagini app e web contengono la stessa build frontend; `public/build` non richiede un volume condiviso. Log a stderr, dati MySQL nel volume `mysqldata`. APP_KEY deve rimanere stabile e disponibile ai processi web/worker. Non eseguire migrazioni automaticamente da ogni replica. Il servizio worker va riavviato insieme al deploy dell'immagine, niente aggiornamenti parziali di codice.

Configurazione dietro TLS: APP_ENV=production, APP_DEBUG=false, APP_URL=https://dominio, SESSION_SECURE_COOKIE=true, SESSION_SAME_SITE=lax. Configurare trusted proxy soltanto per l'ingress noto; non fidarsi arbitrariamente degli header Forwarded. Usare un database gestito o replica/backup con ripristino provato per la produzione commerciale. Composer e npm lock inclusi; promuovere immagini per digest dopo build verificata.

Il Compose è una baseline di deployment singolo nodo, non una soluzione HA già collaudata. I segreti entrano via ambiente per la baseline; in produzione usare un secret manager. Nginx non termina TLS in questa configurazione. Permessi applicativi separati tra runtime e migrazioni sono un passo ulteriore prima del lancio.

## Worker e affidabilità
Usare `queue:work database --queue=copy --timeout=20 --tries=30`. La database queue usa sempre la stessa connessione del ledger e `after_commit=false`: il job è una riga nello stesso commit, non una chiamata esterna. Non spostare soltanto la queue su Redis: introdurre prima outbox/relay per non perdere eventi nel dual-write.

Monitorare:
- Numero/età dei pending, ritardo queue, failed_jobs, frequenza di retry e deadlock.
- Rifiuti per motivo e latenza ingestione → simulazione.
- Errori login, throttling, disponibilità `/up`, crescita delle tabelle.
- Prima del live: quote/equity age, reconnect, rate limit broker, unknown executions e scostamenti dal broker.

`php artisan queue:failed` elenca i job falliti; `php artisan queue:retry <uuid>` soltanto dopo analisi. Le esecuzioni restano pending se il job esaurisce i tentativi: alert e intervento operativo sono necessari. Non aggiungere retry ciechi a un adapter reale. L'idempotenza locale evita duplicazioni nel paper, non garantisce idempotenza del broker.

Sospensione globale e regole OFF bloccano nuove aperture al momento dell'elaborazione; non liquidano le posizioni. Le chiusure restano consentite, incluso su conti paper sospesi. Un connettore reale deve distinguere sospensione logica, disconnessione e impossibilità operativa di chiudere. Se la chiusura è in coda prima dell'apertura, attende il suo esito: monitorare i pending e verificare lo stato prima di un requeue manuale.

## Limiti da rimuovere prima del live
Implementare connettori broker e riconciliazione, test multi-worker su MySQL con failure injection, secret storage, token scoped, MFA e recovery utente, osservabilità e runbook di incidente. Il solo test SQLite non dimostra il comportamento dei lock MySQL. La CI include un percorso MySQL 8.4, ma deve essere realmente eseguita nell'ambiente di integrazione.

Per conti molto numerosi: blocchi ordinati per follower invece del lock sul proprietario, fanout a chunk, outbox, politiche di fairness e limiti per tenant. Per i report usare replica con dati eventualmente consistenti; i controlli di rischio devono leggere dal primario. Conservare il ledger necessario alla riconciliazione e archiviare lo storico secondo la retention prevista.
