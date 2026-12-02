# Duplikat

MVP di un servizio di copia tra conti di trading: Laravel 13 / PHP 8.4+, Vue 3, Bootstrap 5, **MySQL 8.4 LTS con InnoDB** in produzione. SQLite soltanto per sviluppo e test veloci.

Il cockpit riprende l'organizzazione funzionale di trade-copier.com: conti, master/follower, impostazioni di copia e registro. Design originale, responsive, senza dipendenze CDN. Il riferimento autenticato è stato consultato in sola lettura; nessuna credenziale del riferimento è inclusa nel progetto.

## Stato reale del prodotto

**Motore paper eseguibile end-to-end. Connettori demo cTrader, MT4 e MT5 implementati, da collaudare operativamente sui broker. Gli EA MT4/MT5 sono stati compilati con i MetaEditor installati, senza aprire terminali o inviare ordini. Non è un copier live pronto al lancio commerciale.**

- Registrazione/login con sessione, CSRF, password hash e rate limit.
- Conti paper con piattaforma prevista MT4, MT5, cTrader o generica.
- Regole master/follower, moltiplicatore di volume, filtro simboli, limiti e sospensione.
- Aperture e chiusure complete, fanout, queue transazionale, deduplicazione eventi, replay e tracciamento posizioni.
- Ledger delle esecuzioni e audit delle configurazioni con isolamento per proprietario.
- Migrazioni, Docker Compose Linux, CI SQLite/MySQL e test backend/browser.

**Non implementato:** ambiente live, copia degli ordini pendenti, netting, incrementi di volume sulla stessa posizione master, copia incrociata cTrader↔MetaTrader, mapping manuale di nomi simbolo differenti, rischio monetario, billing, MFA, reset password e verifica email. Il form manuale crea conti paper; cTrader si importa tramite OAuth, MT4/MT5 si collegano dalla pagina terminali. Il piano gratuito da 60 trade/mese è ancora un requisito della roadmap, non un limite commerciale applicato dal connettore.

## Collegare MT4 e MT5 demo

Sono disponibili EA nativi con include comune, senza Python, DLL o password broker inviate al sito. Le password di trading restano nei terminali. Il bridge supporta **MT4↔MT4, MT5↔MT5 e MT4↔MT5** su conti demo; MT5 richiede modalità hedged. I conti cTrader rimangono in una rete di copia separata.

1. Eseguire `php artisan migrate` e avviare il sito Laravel. In **MT4 / MT5 demo** aggiungere un collegamento per ciascun conto, specificando piattaforma, login, nome esatto del server e limiti di volume.
2. Copiare il token EA mostrato una sola volta. È una credenziale applicativa limitata a quel collegamento; il server ne conserva soltanto l'hash. Se perso, rigenerarlo dalla stessa pagina. Non serve inserire la password broker nel sito.
3. Scaricare sorgente EA e include comune dalla pagina. Conservare questa struttura nella cartella dati del rispettivo terminale:

```text
MQL4/Experts/Duplikat/
  common/DuplikatBridge.mqh
  mt4/DuplikatMT4.mq4
MQL5/Experts/Duplikat/
  common/DuplikatBridge.mqh
  mt5/DuplikatMT5.mq5
```

4. Compilare il sorgente in MetaEditor. Sul workspace attuale entrambi compilano con **0 errori e 0 warning**; log e binari locali si trovano in `.codex/terminal-build/mt4/` e `.codex/terminal-build/mt5/`. La verifica riguarda i sorgenti compilati, non una sessione broker.
5. In ciascun terminale autorizzare l'URL HTTPS del servizio nella lista WebRequest delle opzioni Expert Advisor. Applicare l'EA a **un solo grafico per conto**, impostare AgentToken e URL (`ServiceUrl` su MT4, `DuplikatUrl` su MT5), abilitare i permessi di trading automatico. Gli EA verificano comunque conto demo e identità prima di ogni operazione. `AllowLocalHttp=false` resta il default; l'eccezione opzionale permette HTTP soltanto su loopback per sviluppo locale.
6. Attendere il primo snapshot: il conto passa da `terminal_pending` a `terminal_demo`. Creare una regola tra i conti verificati, con EURUSD o GBPUSD disponibili con identico contract size e precisione prezzo. Aprire poi una **nuova posizione market sul master** e confrontare apertura, SL/TP, chiusure parziali e completa sul follower e nella pagina Duplikat.

Gli EA usano OnTimer ogni due secondi e richiedono terminali sempre in esecuzione (PC/VPS); non serve un worker PHP separato per questi due connettori. Il server pianifica i comandi quando riceve snapshot completi e recenti da entrambi i conti. Quelli offline, con clock non sincronizzato, snapshot scaduto o continuità non verificabile non autorizzano nuove azioni. La pausa applicativa blocca nuove aperture e lascia consentite le riduzioni/chiusure.

Affidabilità e limiti:
- Comandi registrati prima della consegna; UUID, sequenze e journal locale persistente impediscono il reinvio automatico dopo timeout o riavvio. I comandi consegnati scadono dopo 10 secondi, e un lease di 15 secondi impedisce due EA concorrenti. Comandi già consegnati possono essere in corso quando si revoca un token.
- Un esito incerto resta `unknown`; la riconciliazione usa identità della posizione, magic e commento UUID, oppure ricevuta nativa confermata. Un magic coincidente appartenente a un altro EA non basta. Non vengono ritentate automaticamente aperture dall'esito incerto.
- Le ricevute restano nel journal finché il server non le conferma. Non cancellare i file Duplikat in FILE_COMMON o azzerare il book per forzare un nuovo tentativo: prima verificare posizioni e storico del broker.
- Su MT4 le chiusure parziali possono sostituire il ticket. Il book accetta solo una lineage esplicita, ad esempio un commento broker `from #...`; senza prova pone `continuity_ok=false` e sospende la pianificazione. Anche una chiusura/apertura rapidissima con dati simili può richiedere verifica manuale. Su MT5 viene usato POSITION_IDENTIFIER stabile, distinto dal ticket corrente.
- Quantità in micro-lotti, arrotondate per difetto allo step del follower. Se una riduzione lascerebbe un residuo sotto il minimo broker, il motore chiude il residuo; se la quantità da chiudere è inferiore al minimo, può ridurre di più per ottenere un volume valido. Non si tratta di sizing per perdita monetaria.
- Posizioni preesistenti alla regola, aperture obsolete oltre 30 secondi e incrementi del volume master non vengono replicati. Pending, netting, nomi simbolo diversi e strumenti con specifiche incompatibili restano esclusi.
- Token revocati/rigenerati interrompono nuovi invii; non chiudono automaticamente posizioni già aperte. Gli errori noti close/amend possono essere rivalutati dalla UI; gli unknown richiedono prima riconciliazione.

**Collaudo operativo ancora da eseguire:** non sono stati avviati terminali né modificati i conti installati su questa macchina. I test backend/browser usano snapshot e ricevute controllati; la compilazione reale dei due EA è riuscita. Prima di considerare il collegamento operativo verificare la copia completa tra due conti demo e il recupero dopo interruzione di rete/terminale. Non è dichiarata una capacità di milioni di conti attivi: polling, scritture e fanout richiedono misure di carico e ulteriori ottimizzazioni.

## Collegare cTrader demo

1. Creare un cTrader ID e due conti **demo hedged**, master e follower, presso un broker cTrader. Per il primo collaudo usare lo stesso broker con EURUSD o GBPUSD disponibili su entrambi. Live, netted e limited-risk sono esclusi da questa versione.
2. Registrare un'applicazione nel [portale ufficiale Open API](https://openapi.ctrader.com/), seguendo la [procedura ufficiale](https://help.ctrader.com/open-api/creating-new-app/), e ottenere l'eventuale approvazione richiesta.
3. Registrare il callback Duplikat: dominio/porta effettivi più `/api/v1/ctrader/callback`. Deve corrispondere esattamente a CTRADER_REDIRECT_URI; non usare il callback Playground.
4. Configurare solo sul server le seguenti variabili, senza inviare i segreti in chat o inserirli nel frontend/repository:

```dotenv
CTRADER_CLIENT_ID=your-app-client-id
CTRADER_CLIENT_SECRET=your-app-client-secret
CTRADER_REDIRECT_URI=https://your-domain.example/api/v1/ctrader/callback
CTRADER_REQUEST_TIMEOUT_SECONDS=10
CTRADER_MAX_EVENT_AGE_SECONDS=30
CTRADER_SYMBOL_MAX_AGE_SECONDS=86400
CTRADER_LEASE_SECONDS=120
```

Eseguire `php artisan config:clear` e `php artisan migrate`. Aprire **cTrader demo**, collegare cTrader, autorizzare entrambi i conti con permesso di trading e premere **Sincronizza conti demo**. I token vengono cifrati con APP_KEY e non restituiti al browser. Conservare APP_KEY stabile e protetta.

La callback verifica uno `state` monouso legato a utente/sessione. **L'echo di state da parte di cTrader deve essere verificato nel collaudo reale:** la documentazione pubblica consultata non lo descrive esplicitamente. Una callback senza state valido viene rifiutata, senza bypass.

Creare una regola tra i conti importati e avviare un worker per l'ID del collegamento mostrato nella pagina (sostituire `1` con quello effettivo):

```powershell
php artisan ctrader:work 1 --sleep=2
```

Il worker mantiene il WebSocket TLS verso **demo.ctraderapi.com:5036**, con heartbeat e rate limit. L'endpoint live non è configurabile. `--once` esegue un ciclo e termina. Un lease database impedisce due worker sullo stesso collegamento e protegge ogni invio; i comandi sono persistiti prima della chiamata broker, fuori dalla transazione SQL.

Aprire una nuova posizione **market sul master da cTrader**, dopo la creazione della regola e con worker in esecuzione. Il follower riceve un ordine demo dimensionato usando lot size e step del suo simbolo. Verificare su entrambi i terminali e nella UI: apertura, variazione SL/TP, riduzione parziale e chiusura completa. I limiti di rischio sono sui lotti, non sulla perdita monetaria.

Perimetro del motore:
- Usa snapshot broker continui. Operazioni già concluse prima dello snapshot non vengono riprodotte in ritardo; non offre latenza garantita.
- Ignora posizioni preesistenti alla regola o più vecchie di CTRADER_MAX_EVENT_AGE_SECONDS. Gli incrementi del volume master sono segnalati in audit e non vengono replicati.
- SL/TP sono applicati con modifica successiva al fill market: esiste un intervallo iniziale senza quelle protezioni sul follower.
- La sospensione blocca nuove aperture ma permette chiusure e gestione delle posizioni già copiate. Una posizione follower chiusa manualmente non viene riaperta.
- Un ordine dall'esito incerto diventa `unknown`: il worker cerca label/clientOrderId e, se necessario, lo stato storico dell'ordine. Un fill parziale non è assunto definitivo finché non termina l'ordine. Nessuna risottomissione automatica senza evidenza sufficiente.
- **Rivaluta**, disponibile solo per close/amend esplicitamente rejected, riabilita il calcolo dell'azione sullo stato corrente al ciclo successivo; non reinvia il vecchio payload. Gli unknown richiedono riconciliazione e verifica broker.
- Fermare il worker prima della sincronizzazione manuale di conti/simboli, poi riavviarlo. I metadati scaduti impediscono nuove copie: sincronizzarli prima della scadenza prevista.
- Disconnettere OAuth non chiude le posizioni sul broker e interrompe la loro gestione fino alla nuova autorizzazione.

Con Docker Linux: impostare CTRADER_CONNECTION_ID in `.env`, poi `docker compose --profile ctrader up -d ctrader-worker`. La build Docker e i test MySQL vanno verificati in un ambiente Linux disponibile.

**Stato del collaudo:** 64 test backend e 6 test browser superati; handshake TLS/WebSocket con l'endpoint demo ufficiale verificato senza autenticazione. L'utente deve ancora creare app e conti demo: non sono stati autenticati conti cTrader né inviati ordini a un broker. I test automatici verificano OAuth, cifratura, demo-only, isolamento utenti, lease, copia, perdita di risposte, fill parziali, rischio e UI tramite risposte controllate. Il prossimo passo esterno è il collaudo con due demo reali e confronto degli esiti anche da cTrader. I test database locali usano SQLite; il collaudo MySQL resta da eseguire.

## Analisi e architettura

Leggere [architettura e confronto tecnologie](docs/architecture.md) prima di estendere il motore. Include topologia, scelta dei connettori, vincoli API ufficiali, semantica degli eventi e percorso verso la scala. Ulteriori specifiche:

- [Schema database e relazioni](docs/schema.md)
- [Endpoint e contratti API](docs/api.md)
- [Architettura UI e riferimento funzionale](docs/ui.md)
- [Deployment e gestione operativa](docs/operations.md)
- [Roadmap funzionale, piano gratuito e abbonamenti mensili](docs/roadmap.md)

Laravel gestisce configurazione, autenticazione e ledger; il motore paper lavora sulla database queue. Il connettore cTrader demo è un comando PHP persistente che usa l'API JSON ufficiale tramite WebSocket TLS. .NET/Protobuf resta un'alternativa per un gateway separato a scala maggiore. MT4 (EA/bridge) e MT5 (EA oppure Python con terminale) restano da implementare.

MySQL è adeguato: InnoDB, vincoli univoci e lock transazionali coordinano le esecuzioni. Non usare MyISAM. Gli identificativi hanno collation case-sensitive `utf8mb4_0900_bin`, per non confondere riferimenti di posizione che differiscono per maiuscole. Scala e latenza vanno misurate rispetto a eventi/sec, fanout e connessioni broker, non dedotte dal numero di utenti iscritti.

## Avvio locale

Requisiti: PHP 8.4+, Composer 2, Node 24+, estensioni PHP PDO SQLite per sviluppo oppure PDO MySQL per MySQL, mbstring, XML, curl e fileinfo.

```powershell
composer install
Copy-Item .env.example .env
php artisan key:generate
New-Item -ItemType File -Path database/database.sqlite -Force
php artisan migrate
npm ci
npm run build
php artisan serve --host=127.0.0.1 --port=8000
```

In un secondo terminale:

```powershell
php artisan queue:work database --queue=copy --sleep=1 --timeout=20 --tries=30
```

Aprire `http://127.0.0.1:8000` e registrare un account. Aggiungere due conti, creare una regola master/follower e simulare un'apertura dal cockpit. Il worker crea la posizione paper; la UI aggiorna il riepilogo ogni 7 secondi. Il pulsante di chiusura invia un evento master che chiude tutti i follower originariamente coinvolti.

Su questo workspace PHP e Composer sono disponibili in `C:\tools\php`: aggiungere tale directory al PATH; Composer è invocabile con `php C:\tools\php\composer.phar`.

### Usare MySQL anche in sviluppo

Creare un database vuoto e un utente dedicato con privilegi sul solo database applicativo, quindi configurare `.env`:

```dotenv
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=duplikat
DB_USERNAME=duplikat
DB_PASSWORD=your-local-secret
DB_COLLATION=utf8mb4_0900_bin
```

Eseguire `php artisan config:clear` e `php artisan migrate`. Passare da SQLite a MySQL non trasferisce dati esistenti: lo sviluppo corrente non contiene conti broker da migrare. La produzione usa MySQL nel Compose.

## Struttura

```text
app/
  Http/Controllers/       autenticazione e configurazione/API tenant-scoped
  Jobs/                  ProcessCopyExecution, retry e serializzazione effetti
  Models/                conti, regole, eventi, esecuzioni, posizioni, audit
  Services/              EventIngestor, replay e fanout atomico
  Trading/               ExecutionAdapter e PaperAdapter
database/migrations/     schema e vincoli
resources/
  js/App.vue             login, cockpit, conti, copia, registro e audit
  js/api.js              fetch, CSRF ed errori
  css/app.css            tema e responsive
  views/app.blade.php    shell HTML
routes/web.php           endpoint JSON same-origin e sessione
infra/                   Nginx e PHP produzione
scripts/e2e-server.mjs   server/worker con SQLite temporaneo isolato
tests/Feature/           rischio, idempotenza, auth, isolamento, queue
tests/Browser/           percorso utente completo e verifica CSRF
docs/                    architettura, schema, API, UI e operazioni
.github/workflows/       CI SQLite + MySQL 8.4
```

## Verifica

```powershell
php artisan test
npm run build
npx playwright install chromium
npm run test:e2e
```

Per il browser test su questo workspace: `$env:PHP_BINARY = 'C:\tools\php\php.exe'`. Il test usa un database SQLite temporaneo, avvia worker e HTTP sulla porta 8011 e non modifica il database di sviluppo. Richiede `.env` con APP_KEY e build frontend già generata. Screenshot in `test-results/`.

La CI include MySQL; l'esecuzione CI remota e l'immagine Docker Linux non si considerano verificate soltanto perché i file di configurazione sono presenti. Il motore paper non misura la latenza broker e non dimostra capacità di milioni di conti attivi.
