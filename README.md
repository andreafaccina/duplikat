# Duplikat

MVP di un servizio di copia tra conti di trading: Laravel 13 / PHP 8.4+, Vue 3, Bootstrap 5, **MySQL 8.4 LTS con InnoDB** in produzione. SQLite soltanto per sviluppo e test veloci.

Il cockpit riprende l'organizzazione funzionale di trade-copier.com: conti, master/follower, impostazioni di copia e registro. Design originale, responsive, senza dipendenze CDN. Il riferimento autenticato è stato consultato in sola lettura; nessuna credenziale del riferimento è inclusa nel progetto.

## Stato reale del prodotto

**Motore paper eseguibile end-to-end. Connettori demo cTrader, MT4 e MT5 implementati, da collaudare operativamente sui broker. Gli EA MT4/MT5 sono stati compilati con i MetaEditor installati, senza aprire terminali o inviare ordini. Non è un copier live pronto al lancio commerciale.**

- Registrazione/login con sessione, CSRF, recupero password, verifica email e 2FA opzionale con app di autenticazione.
- Conti paper con piattaforma prevista MT4, MT5, cTrader o generica.
- Regole master/follower, moltiplicatore, lotto fisso o policy economica compatibile, filtro simboli, limiti e sospensione.
- Filtri BUY/SELL e fasce settimanali UTC delle nuove aperture, ricontrollati prima della consegna.
- Limite opzionale di posizioni sul follower, con conteggio prudente di posizioni rilevate e aperture incerte.
- Aperture e chiusure complete, fanout, queue transazionale, deduplicazione eventi, replay e tracciamento posizioni.
- Ledger delle esecuzioni e audit delle configurazioni con isolamento per proprietario.
- Gestione clienti per amministratori e recupero esplicito delle esecuzioni paper fallite, con audit e protezione dai vecchi job.
- Report attività per paper, MT4/MT5 hedging/netting e cTrader, con filtri UTC/conto/regola/simbolo, paginazione, CSV immediato ed export privato in background.
- Monitoraggio dei propri collegamenti, esiti incerti, attese prolungate, errori paper e tempi MT4/MT5 e cTrader misurati dal server.
- Migrazioni, Docker Compose Linux, CI SQLite/MySQL e test backend/browser.
- Baseline VPS con TLS Caddy, segreti da file, ruoli MySQL separati, healthcheck/metriche private e supervisor cTrader multiutente.

Il live è predisposto ma spento per default: richiede gate server e consenso esplicito nell'EA, con coppie nello stesso ambiente. Il form manuale crea conti paper; cTrader si importa tramite OAuth, MT4/MT5 si collegano dalla pagina terminali. Il piano Free viene applicato ai motori; i pagamenti richiedono configurazione e collaudo dei merchant.

La release aggiunge journal persistente delle osservazioni master, storico economico cTrader automatico, manutenzione per connessione, cambi piano e prorata Stripe, rimborsi amministrativi e ricevute. Comprende installer/servizio Windows con verifica degli aggiornamenti firmati, timer per backup cifrati con verifica S3, Alertmanager e fanout firmato tra gateway. Il dominio di riferimento è `duplikat.trade`. Configurazione e limiti operativi sono in [docs/operations.md](docs/operations.md); VPS, storage, SMTP, certificato di firma e collaudi esterni non sono stati attivati.

## Perimetro avanzato

Le funzioni seguenti sono implementate per conti demo e richiedono collaudo operativo sui broker. I due percorsi opzionali restano disabilitati per default.

| Funzione | Perimetro e limiti |
|---|---|
| Copia market | MT4↔MT5 e cTrader↔MT4/MT5, oltre alle coppie native. Il follower ordinario è hedged; due conti cTrader usano la stessa autorizzazione OAuth. |
| Master netting | MT5 e cTrader NETTED possono essere sorgenti market. Le inversioni ritirano le vecchie tranche prima di ammettere il lato nuovo. cTrader NETTED follower resta escluso. |
| Strumenti | Fino a 10 simboli per regola/modello, con mapping esplicito e prova del catalogo. Coppia di asset distinta oppure ISIN compatibile sostituiscono il confronto del solo nome; contratto, precisione e scadenza devono essere compatibili. Stesso nome o ID cTrader nella stessa autorizzazione non bastano a provare un indice fra conti diversi. |
| Incrementi | Ogni aumento osservato crea una tranche con identità persistente e una propria apertura/quota. Le riduzioni consumano prima le tranche più recenti (LIFO); un gap di osservazione non trasforma una vecchia posizione in una nuova apertura da recuperare. |
| Equity e limiti monetari | Dimensionamento proporzionale all'equity soltanto nella stessa valuta verificata; soglie di margine libero/livello di margine e perdita flottante su snapshot correnti. Dati mancanti, vecchi o incompatibili bloccano l'apertura. |
| Percentuale e rischio per trade | Stima dalla distanza dello SL, tick size e valore di perdita verificati nella valuta follower: modelli lineari MT5 supportati e solo Forex su MT4. Su cTrader il valore monetario del simbolo non è verificato: percentuale su SL e massimo rischio per trade restano indisponibili. |
| Pending nativi cTrader | Solo cTrader→cTrader hedged, LIMIT/STOP GTC/GTD, una pending gestita per follower. Place/amend/cancel, quota riservata e handoff ai fill verificati; niente policy economiche o finestre UTC. `CTRADER_COPY_PENDING_ORDERS=false` per default. |
| Follower netting MT5 | Percorso dedicato, simbolo esclusivo, FOK, allocazioni persistenti e SL/TP iniziali condivisi immutabili: modifiche SL/TP master successive non replicate, protezioni follower alterate poste in quarantena. Servono `TERMINAL_NETTING_ENABLED=true` e `EnableNettingFollower=true` nell'EA; il default server è false. Trading manuale, drift storico o prove incomplete bloccano la gestione automatica. |

Il margine è quello **corrente**, non una previsione dopo l'ordine. La stima sullo SL esclude gap, slippage, commissioni e swap e non garantisce una perdita massima. Lotto fisso e policy economica sono alternativi. L'anteprima seguente resta un esempio statico dei volumi: non simula questi controlli economici. Nessun esito broker `unknown` autorizza un retry cieco; una pending già persistita continua a essere riconciliata e, quando possibile, cancellata anche disattivando il flag.

## Anteprima del dimensionamento

Nel pannello della regola, **Anteprima dimensionamento** calcola un esempio a partire dal volume master inserito e dalle impostazioni della bozza. Mostra volume prima e dopo l'arrotondamento per difetto, minimo, step, massimo broker disponibile e limite per ordine del conto. Il calcolo riusa l'aritmetica delle aperture dei tre motori, anche con lotto fisso e alias del simbolo.

Il risultato usa le specifiche locali e indica quando sono state rilevate. Un cambio di coppia, simbolo, campione, dimensionamento o mapping invalida l'anteprima; applicare un modello richiede un nuovo calcolo esplicito. I lotti sono formattati dal server fino a sei decimali, con indicazione degli eventuali troncamenti. Per cTrader sono disponibili anche le quantità native esatte, espresse in centesimi di unità secondo la [specifica Open API](https://help.ctrader.com/open-api/messages/).

L'anteprima è un calcolo e non riserva quote o volumi. Non verifica posizioni correnti, esposizione complessiva, margine, prezzi o autorizzazione effettiva all'apertura. Salvare la regola e inviare ordini restano azioni separate, soggette ai normali controlli operativi.

## Esposizione massima per simbolo

Ogni conto follower può avere un limite opzionale in lotti per ciascuno strumento esatto. Il controllo somma BUY e SELL senza compensarli, include le posizioni manuali rilevate e le aperture in lavorazione previste dal motore, e si affianca ai limiti per ordine ed esposizione totale. I simboli diversi hanno budget indipendenti; per gli alias conta lo strumento del follower. Lascia il campo vuoto per non applicare il limite per simbolo.

Il limite viene ricontrollato prima della consegna e della prenotazione della quota. Abbassarlo non liquida posizioni: chiusure, riduzioni e modifiche SL/TP continuano. Il controllo usa il ledger e gli snapshot disponibili e non impedisce operazioni manuali successive sul broker. Non rappresenta un limite di perdita monetaria o di margine. Per cTrader il confronto del nuovo cap usa le quantità native esatte, evitando sottostime dovute ad arrotondamenti ai micro-lotti.

Le aperture rifiutate non vengono recuperate automaticamente al rialzo del limite. Applicare la migrazione `add_max_symbol_exposure_to_trading_accounts` prima del rilascio e aggiornare web e worker dalla stessa versione del codice. Il rollback non elimina limiti ancora configurati.

## Storico dal contesto

**Vedi attività** su un conto o una regola apre i report del motore pertinente, con il riferimento selezionato e il mese UTC corrente. Filtri precedenti e cursore vengono azzerati; esportare resta un'azione esplicita. Il pannello della regola mostra anche la coppia master → follower e i limiti e le pause disponibili, per verificare il contesto prima di salvare.

## Modelli personali di copia

Nel pannello della regola, **Modelli personali** permette di salvare e riutilizzare dimensionamento, simboli, direzioni e fasce UTC. **Applica alla bozza** sostituisce soltanto queste impostazioni; conti, mapping broker e stato della regola restano separati. Occorre poi salvare normalmente la regola: il server verifica ancora ambiente, piano, limiti e versione della configurazione.

Ogni utente può conservare fino a 20 modelli. Sono copie indipendenti delle impostazioni: per modificarne uno, salvare un nuovo modello con un altro nome. Eliminare un modello non modifica le regole o la bozza aperta. Una richiesta ripetuta con lo stesso nome normalizzato e le stesse impostazioni restituisce il modello esistente; lo stesso nome con contenuto diverso viene rifiutato. Il confronto del nome ignora spazi esterni e maiuscole/minuscole. La gestione dei modelli non consuma trade né attiva coppie di conti aggiuntive.

Applicare la migrazione della tabella `copy_rule_templates` prima del rilascio del backend e del bundle frontend aggiornati.

## Modifiche alle impostazioni da più schede

Conti e regole espongono una versione della configurazione. Il sito conserva quella letta all'apertura del pannello e la invia al salvataggio, anche per abilitare o sospendere una singola risorsa. Se nel frattempo le impostazioni sono cambiate, il server risponde con un conflitto e conserva la configurazione corrente. La bozza resta visibile; **Ricarica impostazioni** sostituisce esplicitamente la bozza con i dati aggiornati. Non vengono ripetuti salvataggi automaticamente.

Applicare la migrazione `add_configuration_versions_to_trading_accounts_and_copy_rules` prima di distribuire il codice aggiornato. Le PATCH API senza `expected_version` restano compatibili e incrementano comunque la versione, ma non rilevano una lettura obsoleta del client. I nuovi client devono inviare la versione letta. Il controllo riguarda il salvataggio delle impostazioni e non aggiunge richieste ai broker.

## Guida iniziale

La pagina **Guida iniziale** accompagna l'utente nei percorsi paper, MT4/MT5 demo e cTrader demo. Legge sicurezza, conti compatibili, collegamenti locali, regola abilitata, pause e prima copia confermata nel ledger. La verifica email è obbligatoria nei percorsi demo; MFA resta consigliata e non aumenta il numero di passaggi obbligatori. Le azioni aprono le pagine pertinenti senza inviare ordini, collegare conti o spedire email automaticamente.

La guida si aggiorna su richiesta e mostra l'ora della lettura. Completare il percorso indica che i controlli locali elencati sono soddisfatti: non certifica la raggiungibilità del broker, l'esecuzione di una futura copia o il collaudo operativo del servizio.

## Amministrazione clienti e recupero paper

La pagina **Clienti**, riservata al ruolo amministratore, offre ricerca per prefisso nome/email, pagine da 50 e dettaglio con verifica email, MFA, conteggi, piano, quota e stato rinnovo. Non espone password, chiavi MFA, token broker o payload delle sessioni. Il comando esistente `billing:admin` assegna questo ruolo amministrativo, che comprende anche piani e provider. Non sono disponibili impersonazione, cancellazione utenti o assegnazione di ruoli dal sito.

La **pausa amministrativa** è distinta dalla pausa personale: i motori la ricontrollano prima delle nuove aperture e il cliente non può rimuoverla. Chiusure e gestione ordinaria delle protezioni restano consentite, con i limiti netting indicati sopra. Una richiesta già predisposta o inviata può ancora essere eseguita; la pausa non garantisce l'annullamento broker. Il percorso pending tenta la cancellazione delle proprie pending quando lo stato è verificato. Ogni modifica richiede conferma, motivo quando si sospende e versione attesa; l'audit conserva attore, prima/dopo e motivo. Rimuovere il blocco non rimuove un'eventuale pausa personale e non recupera le aperture escluse nel frattempo.

Nel **Registro operazioni**, una simulazione paper fallita per esaurimento dei tentativi di coda può essere rivalutata esplicitamente. Il recupero accoda una nuova generazione nello stesso commit di stato e audit; i vecchi job e callback non possono modificarla. Una richiesta duplicata non aggiunge un altro job. Il worker applica quota e rischio correnti; un'apertura recuperata usa il mese UTC corrente. ID e data di creazione restano originali: i report filtrano quella data, mentre la quota usa il mese della nuova elaborazione. Non si può recuperare un'apertura dopo una chiusura master già registrata, nemmeno se la chiusura arriva dopo l'accodamento; una chiusura si recupera soltanto sulla posizione paper originale ancora aperta.

Il recupero riguarda esclusivamente il paper. Non reinvia operazioni MT4/MT5/cTrader, non forza esiti incerti e non cancella `failed_jobs`. Applicare le migrazioni e distribuire lo stesso codice a web e worker prima di usare queste funzioni. Il rollback rifiuta di eliminare generazioni recuperate o lo storico delle versioni di pausa amministrativa: conservare il ledger e usare una migrazione correttiva.

## Diagnostica del server

`php artisan system:check` verifica configurazione, connessione/schema/migrazioni database e compatibilità della coda transazionale. Mostra inoltre uno snapshot limitato delle code copy e notifications, con attese e reservation scadute. `--json` restituisce dati strutturati senza segreti; exit code 1 per errori, 0 per esito positivo o avvisi. Il comando non modifica configurazione, dati o code e non contatta broker, SMTP o provider di pagamento. Una coda vuota non dimostra che un worker sia attivo. Vedere il [runbook operativo](docs/operations.md).

## Limite di posizioni sul follower

Ogni conto può avere un limite opzionale da **1 a 200 posizioni contemporanee**. Il controllo riguarda le nuove copie sul follower: include le posizioni manuali rilevate, quelle già copiate e le aperture in volo non ancora dimostrate nello snapshot. Identità ambigue possono occupare conservativamente uno slot aggiuntivo. Senza limite configurato resta il comportamento precedente.

Il conteggio viene ricontrollato prima della quota e della consegna. Abbassare il limite non liquida posizioni e non blocca chiusure, riduzioni o aggiornamenti SL/TP. Le operazioni manuali o esterne successive allo snapshot restano fuori dal controllo del copier: il limite regola l'ammissione delle copie sulla base dei dati disponibili, non impone un tetto globale al broker.

## Dimensionamento a lotto fisso

Ogni regola può usare il **moltiplicatore del volume master** oppure un **lotto fisso follower**. Il lotto fisso è espresso in lotti, fino a sei decimali; il server usa micro-lotti interi e cTrader converte con la dimensione del lotto del simbolo follower. Lo step viene arrotondato per difetto; un risultato sotto il minimo broker viene rifiutato, senza aumentare il rischio arrotondando in alto. Limiti per ordine/esposizione, quota e filtri continuano ad applicarsi.

Il cambio riguarda le nuove aperture. Chiusure parziali e complete continuano a usare i volumi originali della copia, anche dopo un cambio di dimensionamento. I connettori ricontrollano la configurazione prima della consegna; una richiesta già inviata può completarsi. Le regole precedenti mantengono il moltiplicatore. La migrazione inversa non elimina lotti fissi ancora configurati.

## Direzioni e fasce delle nuove aperture

Ogni regola può copiare entrambe le direzioni, solo BUY o solo SELL e limitare le nuove aperture a fasce settimanali **UTC**. Sono disponibili fino a 28 fasce, con giorno, inizio incluso e fine esclusa; `24:00` chiude il giorno. Per attraversare mezzanotte inserire una fascia per ciascun giorno. UTC non segue l'ora legale del browser o del broker.

Le regole esistenti restano senza restrizioni. La valutazione usa l'orario server di elaborazione, con ricontrollo prima della consegna nei connettori demo. Le aperture escluse non vengono recuperate quando la fascia riapre. Chiusure, riduzioni e aggiornamenti SL/TP continuano; una richiesta broker già inviata può completarsi. Una configurazione memorizzata non valida blocca le nuove aperture e richiede correzione.

Applicare la nuova migrazione `opening_policy` e aggiornare web e worker insieme prima di attivare i filtri. Il rollback non elimina configurazioni di filtro ancora presenti.

## Report delle attività

La sezione **Report economico** aggiunge un registro distinto dai comandi di copia: fill broker, profitto lordo, commissioni, swap, altre spese e flussi di capitale. Mostra risultati per conto/valuta, win rate e profit factor sui fill di chiusura lordi, curva del risultato realizzato giornaliero e drawdown a fine giornata, più movimenti paginati e CSV autenticato. I depositi non aumentano il profitto e valute diverse non vengono sommate. La curva non è equity broker o rendimento percentuale.

Lo storico arriva da `ctrader:financial-sync` e dai nuovi reporter EA MT4/MT5 in chart separati, senza aggiungere richieste storiche al percorso degli ordini. Dati mancanti, conflitti, rettifiche e copertura parziale rimangono visibili; il paper non inventa un P&L in assenza di prezzi/fill. Setup e limiti in [operazioni](docs/operations.md#reporting-economico).

È possibile filtrare anche per conto (presente come master oppure follower), regola e simbolo master esatto, inclusi alias come EURUSD.m. I filtri si combinano fra loro e valgono per elenco, pagine successive, CSV immediato ed export in background. I simboli si riferiscono alla copia storica, senza reinterpretarli dal mapping corrente; conto e regola devono appartenere al proprio utente.

La pagina **Report attività** consulta una fonte per volta: paper, comandi MT4/MT5 hedging, comandi netting MT5 oppure comandi cTrader. Il ledger netting ha cursore e stati propri; cTrader include anche `pending_amend` e `pending_cancel`. I filtri comprendono periodo UTC, fino a 31 giorni inclusivi, e stato. Il periodo iniziale va dall'inizio del mese UTC a oggi. I risultati sono ordinati dal più recente, con cursore da 50 righe; il CSV usa tutti i risultati dei filtri applicati, fino a 10.000 righe. Un report più ampio viene rifiutato prima del download: restringere il periodo o lo stato. Sono consentiti cinque tentativi di esportazione al minuto per utente.

Ogni riga riporta azione, stato, conti master/follower, simboli assegnati alla copia, lato e volume nel registro. Paper e MT4/MT5 mostrano lotti; cTrader mostra unità broker, senza ricostruire lotti storici dalle specifiche attuali. I comandi conservano il volume richiesto e le modifiche SL/TP non hanno un volume. La consultazione non calcola utili/perdite, non certifica fill broker e non reinvia operazioni. I nomi dei conti provengono dalla configurazione attuale, mentre i simboli delle copie demo usano i binding salvati all'apertura.

Il report e il CSV verificano il proprietario anche sui dati collegati. Espongono campi selezionati senza payload, credenziali, login broker o errori interni. Il CSV UTF-8 include BOM, quoting standard e un TAB nei campi testuali con prefissi interpretabili come formule o controlli iniziali; il TAB fa parte del dato esportato. Il report immediato non crea snapshot permanenti del ledger; uno stato può cambiare durante la normale riconciliazione.

Per gli storici più grandi, **Prepara CSV in background** accoda un export privato dei filtri applicati: fino a **100.000 righe e 64 MiB**, sempre su un periodo di massimo 31 giorni. Sono ammesse due richieste attive e cinque tentativi di creazione all'ora per utente. Richieste duplicate con la stessa chiave non creano altri job; gli export in attesa o in lavorazione si possono annullare. Un errore richiede una nuova richiesta, senza reinviare operazioni di trading.

Il file è scaricabile soltanto dal proprietario con sessione corrente, entro 24 ore dalla richiesta. La scadenza blocca subito nuovi download; la cancellazione fisica è successiva e ripetuta dallo scheduler. La generazione usa blocchi di righe e un limite superiore ID registrato alla richiesta: stati e nomi sono letti durante il lavoro, quindi il file non è un'istantanea transazionale del database. Il worker `exports` è separato da `copy`; web, worker export e scheduler devono condividere il disco privato. Vedere il [runbook](docs/operations.md).

## Sicurezza account e invio email

La pagina **Sicurezza account** consente di verificare l'email, cambiare password e attivare/disattivare la verifica a due fattori. L'app di autenticazione si configura inserendo una chiave manuale; non si inviano segreti a servizi QR esterni. La conferma richiede un codice valido prima dell'attivazione. I dieci codici di recupero vengono mostrati una sola volta e possono essere rigenerati; conservarli privatamente, perché il reset password non disattiva la 2FA.

Il login con 2FA richiede prima password e poi codice app oppure un codice di recupero. Fino alla seconda verifica il browser non è autenticato e non accede al workspace. La challenge scade dopo cinque minuti; l'enrollment dopo dieci. I codici TOTP usano intervalli di 30 secondi e una tolleranza di un intervallo; un codice già consumato non è riutilizzabile, anche su richieste concorrenti. Per una seconda operazione immediata attendere il prossimo codice oppure usare un backup monouso. Le chiavi sono cifrate con APP_KEY e i codici di recupero sono memorizzati soltanto come hash.

Il link di recupero password scade dopo 60 minuti ed è monouso. Il cambio password invalida anche link precedenti, challenge ed enrollment pendenti. Password reset e modifiche alla 2FA revocano le altre sessioni browser tramite una versione server; il cambio password autenticato mantiene la sessione corrente. I token nei link vengono rimossi dall'URL dalla UI, conservati solo in memoria e protetti da header no-referrer/no-store. Il link di verifica email richiede firma valida e accesso con il suo account destinatario.

La conferma email è necessaria prima di attivare la 2FA, per nuovi collegamenti ai terminali, rotazione dei token, autorizzazione/import cTrader, nuovi checkout e modifiche amministrative ai piani/provider. Restano disponibili consultazione, pausa, revoca/disconnessione, chiusure/gestione delle posizioni e disdetta degli abbonamenti. I connettori già autorizzati usano credenziali proprie e continuano a funzionare anche se viene revocata una sessione del sito.

Per consegnare le email configurare APP_URL con l'origine HTTPS pubblica corretta e un trasporto email con TLS in `MAIL_MAILER`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_SCHEME`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS`. `MAIL_TIMEOUT` è 10 secondi per default. Il mailer `log` serve allo sviluppo locale: registra il contenuto e i link privati, senza consegna reale. In produzione configurare il trasporto effettivo e proteggere APP_KEY e backup.

Avviare il worker email separato:

```powershell
php artisan queue:work database --queue=notifications --sleep=1 --timeout=20 --tries=5
```

Nel Compose Linux è predisposto `notification-worker`; il worker `copy` rimane dedicato alle copie. I job contenenti link di recupero/verifica sono cifrati e salvati nella stessa connessione database, committati con i relativi dati. Le notifiche non più valide vengono scartate prima dell'invio. I test usano mailer in memoria: la consegna SMTP e la configurazione DNS del dominio devono ancora essere collaudate. Nessuna email reale è stata inviata durante questo sviluppo.

## Monitoraggio operativo

La pagina **Monitoraggio** riunisce i collegamenti del proprio account, l'ultimo heartbeat, le segnalazioni e i tempi dei comandi MT4/MT5 e cTrader in tabelle separate. Si aggiorna all'apertura e tramite il pulsante **Aggiorna monitoraggio**; mostra l'istante della rilevazione e conserva i dati precedenti con un avviso se un aggiornamento fallisce. Non effettua chiamate ai broker né modifica o reinvia ordini.

Un collegamento è online soltanto con stato attivo, heartbeat negli ultimi 30 secondi e lease non scaduta. Per MetaTrader indica la comunicazione EA→servizio; un terminale che segnala broker scollegato genera comunque una segnalazione. Sono rilevati anche esiti `unknown`, comandi ancora in lavorazione da oltre 60 secondi, continuità terminale persa, trading disabilitato e job paper falliti. Le connessioni revocate restano visibili senza generare un allarme di disconnessione. Il riepilogo copre questi controlli: i rifiuti broker e gli altri dettagli vanno verificati nelle pagine dei connettori; non è una certificazione del corretto funzionamento di tutte le copie.

I tempi p50/p95/massimo usano fino agli ultimi 500 comandi con timestamp validi e conferma nelle ultime 24 ore, separatamente per connettore. MT4/MT5: coda = creazione → preparazione dell'invio dal server; conferma = invio predisposto → conferma/riconciliazione server; totale = creazione → conferma. La fine della coda non prova la ricezione del comando sul terminale. I percentili usano il rango superiore (`ceil(p × N)`); zero è valido e senza campioni si mostra «Dati insufficienti».

cTrader: preparazione = ingresso nella procedura di invio → registrazione persistente del comando predisposto; conferma = predisposizione → conferma verificata e salvata; totale = ingresso → conferma. La preparazione include attese dei lock, mentre la conferma può includere rate limit, rete e riconciliazione dopo una risposta persa. La misura inizia dopo l'osservazione della variazione master: non include il ritardo precedente né rappresenta il solo tempo broker o l'istante dell'invio sul socket. Sono campionati soltanto comandi `filled` con tre timestamp ordinati e non futuri; esiti incerti, rifiuti e vecchi record senza millisecondi non producono valori inventati. Una conferma tardiva conserva gli istanti iniziali e il suo tempo di recupero. Non vengono aggiunte richieste broker per misurare i tempi.

Un job paper che esaurisce i tentativi passa da `pending` a `failed`, con motivo pubblico `queue_attempts_exhausted` e audit. Non viene riaperto automaticamente; una chiusura fallita lascia la posizione paper aperta e visibile. Il recupero esplicito dal Registro applica i controlli descritti sopra: quando il record non è più failed il conteggio cambia e lo scanner può far rientrare la segnalazione. Gli audit e i job falliti originali restano conservati. Non esiste un'archiviazione generica delle failure ancora irrisolte. Consultare il [runbook operativo](docs/operations.md).

Il **Centro notifiche**, nella stessa pagina, conserva l'ultima occorrenza di ogni condizione. Gli avvisi distinguono stato attivo/rientrato e letto/non letto: segnare come letto non risolve l'anomalia e non modifica il trading. La rilevazione automatica richiede che la condizione sia osservata di nuovo dopo almeno `OPERATIONAL_ALERT_GRACE_SECONDS=120`; un problema transitorio scomparso prima non diventa un avviso. Il rientro è rilevato dai controlli successivi. Una ricomparsa avvia una nuova generazione, azzera lettura e invio e riparte dalla finestra di attesa; durante questa fase la precedente occorrenza non appare nel centro. Non è un registro completo di tutti i cicli passati.

Sono inclusi gli **avvisi sulla quota mensile**: avviso dall'80% effettivo e criticità quando le aperture confermate più quelle prenotate raggiungono il limite. Per Free significano 48 e 60 aperture; valgono anche per i piani a pagamento con limite, mentre i piani illimitati non generano questi avvisi. Le due condizioni sono esclusive e portano alla pagina **Abbonamento**. Monitoraggio mostra confermate, prenotate, disponibili e periodo UTC. I numeri non vengono arrotondati per decidere l'avviso. Un mese nuovo ha una condizione distinta e una nuova attesa iniziale; cambio piano e rilascio delle prenotazioni possono far rientrare quella precedente, alla rilevazione successiva.

`alerts:scan --limit=100` controlla a rotazione gli utenti eleggibili, inclusi quelli solo paper e chi ha consumi o prenotazioni nel mese UTC corrente; limite da 1 a 1000, budget di avvio dei controlli 45 secondi, cursore persistente e lock dedicati su cache condivisa. Lo scheduler lo avvia ogni minuto, ma l'intervallo effettivo per utente dipende da numero di candidati, batch e durata dei controlli: non è garantita una notifica entro due minuti. Nessun lock del proprietario o chiamata email/broker è inserito nel motore di copia. Per carichi elevati servono misure e suddivisione della scansione.

Le email operative richiedono `OPERATIONAL_ALERT_EMAIL_ENABLED=true`, un mailer diverso da log/array, indirizzo verificato e consenso nelle preferenze del proprio account. Per default sono disattivate globalmente e per utente; la soglia iniziale è solo criticità, con possibilità di includere gli avvisi. Sono accodate soltanto alla nuova attivazione, senza promemoria o recupero retroattivo abilitando il consenso. Il worker notifications ricontrolla consenso, soglia, stato, generazione e scadenza di un'ora. Accodamento e relativo marcatore sono transazionali; il job è cifrato. Un timeout SMTP dopo l'accettazione può comunque causare una mail duplicata al retry: non si garantisce consegna esattamente una volta. Nessuna email reale è stata inviata nei test.

Per gli avvisi quota, anche il worker email rilegge piano e contatori correnti: mese nuovo, upgrade, rilascio prenotazioni o passaggio da avviso a criticità possono rendere il messaggio accodato non più valido. Il controllo lo scarta anche se lo scanner non ha ancora aggiornato il centro. L'avviso dell'80% richiede la preferenza che include gli avvisi; la criticità segue la soglia critica. Queste notifiche non avviano acquisti, non cambiano piani e non chiudono posizioni.

Sono disponibili anche gli **avvisi sui rinnovi** in Monitoraggio, Centro notifiche e Abbonamento. Distinguono tre condizioni critiche: abbonamento già pagato in stato past_due/unpaid/paused che richiede verifica; autorizzazione Axerve esplicitamente EXPIRED; esito Axerve unknown oppure submitting da oltre 60 secondi, per un rinnovo già dovuto. Gli addebiti incerti hanno precedenza e restano segnalati anche dopo disdetta o in presenza di un abbonamento successivo, finché il ledger non ne conosce l'esito. Le normali verifiche considerano soltanto l'ultimo abbonamento e ignorano checkout mai pagati e disdette volontarie.

I messaggi usano i dati locali salvati: la sola data di copertura trascorsa non prova un pagamento fallito e non genera questo allarme. Nessuna chiamata al provider viene aggiunta. Le notifiche riusano grace e consenso email; prima dell'invio vengono ricontrollati codice, periodo ed esito corrente per scartare messaggi obsoleti. Risoluzione e rientro nel Centro dipendono dalla scansione successiva; non comportano addebiti, rimborsi o cambi di piano. La UI impedisce l'invito a un nuovo acquisto con esito incerto, coerentemente con la guardia server già esistente.

Il Compose include il servizio `scheduler`; in locale avviare `php artisan schedule:work` insieme al worker email già descritto. `OPERATIONAL_ALERTS_ENABLED=false` sospende le nuove rilevazioni, lasciando consultabili gli avvisi già attivati. Non cancella i job email già accodati: per fermarli disattivare anche il flag globale email. Prima di abilitare l'invio completare il collaudo SMTP con indirizzi autorizzati.

## Piano gratuito, abbonamenti e amministrazione

La migrazione billing crea soltanto **Free: una coppia master/follower abilitata e 60 aperture copiate al mese**. Sono predisposti **Stripe, PayPal e Banca Sella/Gestpay-Axerve**, inizialmente tutti disattivati: si scelgono dall'amministrazione, senza modificare il motore di copia. Non vengono inventati prezzi o attivati abbonamenti. Il limite è globale per utente, condiviso fra paper, terminali e cTrader. Un'apertura su ciascun follower vale un trade; un fanout verso tre follower consuma tre trade. Chiusure e modifiche protettive non consumano quota. Il periodo è il mese solare UTC per tutti i piani, distinto dal ciclo mensile di addebito del provider; upgrade e downgrade non azzerano il consumo già registrato.

Il motore prenota un utilizzo prima di inviare ogni apertura, nella stessa transazione del ledger sotto il lock del proprietario. Un rifiuto certo libera la prenotazione; un esito incerto la mantiene; una conferma consuma una sola apertura anche dopo replay o cambio mese. Le posizioni già aperte continuano a essere gestite dopo esaurimento quota o scadenza del piano, senza liquidazioni automatiche. Al downgrade, soltanto le prime N regole abilitate in ordine di creazione possono aprire nuove copie. Non vengono recuperate automaticamente aperture precedentemente escluse dal piano.

Configurazione:

1. Eseguire `php artisan migrate`. Registrare normalmente un account e assegnargli il ruolo tramite `php artisan billing:admin admin@example.com`. Per revocarlo usare `--revoke`. Il comando richiede un account esistente; nessun utente viene promosso automaticamente e registrazione/API cliente non possono assegnare il ruolo.
2. Nella pagina **Amministrazione piani** configurare nome, prezzo mensile, valuta EUR/USD/GBP, numero di coppie e limite di aperture oppure illimitato. Associare ai piani il `price_...` Stripe, il piano `P-...` PayPal e/o abilitare Banca Sella. Prezzo e valuta dei cataloghi esterni vengono verificati sul server prima del checkout. Disattivare un piano lo toglie dai nuovi acquisti; gli abbonamenti già stipulati conservano lo snapshot dei limiti e del prezzo. Nella sezione provider attivare soltanto quelli desiderati e configurati; la disattivazione riguarda i nuovi acquisti, lasciando gestibili disdetta, esiti e rinnovi già autorizzati.
3. Configurare soltanto sul server `STRIPE_MODE=test`, `STRIPE_SECRET`, `STRIPE_WEBHOOK_SECRET` e `STRIPE_PORTAL_CONFIGURATION_ID` (configurazione `bpc_...` del portale). Non inserire segreti nell'amministrazione, nel browser o nel repository. L'integrazione REST non aggiunge dipendenze Composer e usa la versione API fissata `2026-11-18.endive`.
4. Registrare su Stripe il webhook HTTPS `/api/billing/stripe/webhook` con la stessa versione API e gli eventi `checkout.session.completed`, `customer.subscription.created`, `customer.subscription.updated`, `customer.subscription.deleted`, `invoice.paid`, `invoice.payment_failed`. Separare gli endpoint e i segreti test/live. La firma usa il corpo originale e una tolleranza di cinque minuti; mantenere l'orologio server sincronizzato.
5. Configurare il Customer Portal per aggiornamento del metodo di pagamento e annullamento a fine periodo. **Disabilitare il cambio prezzo/piano nel portale**: il server verifica la configurazione prima di creare una sessione. I cambi fra due piani paid e le prorata non sono ancora implementati. Il percorso corrente copre Free → abbonamento e annullamento/scadenza → Free.

### PayPal

Configurare `PAYPAL_MODE=sandbox`, `PAYPAL_CLIENT_ID`, `PAYPAL_SECRET` e `PAYPAL_WEBHOOK_ID` sul server. Il piano esterno deve essere mensile REGULAR, intervallo 1, senza prova gratuita o quota iniziale, prezzo fisso corrispondente al catalogo e `auto_bill_outstanding=false`: il recupero aggregato degli arretrati non è supportato. Non cambiare il prezzo di un piano PayPal già sottoscritto; creare una nuova versione del piano per nuovi acquisti. Registrare `/api/billing/paypal/webhook` per `PAYMENT.SALE.COMPLETED` e gli eventi `BILLING.SUBSCRIPTION.CREATED`, `ACTIVATED`, `UPDATED`, `CANCELLED`, `SUSPENDED`, `EXPIRED`, `PAYMENT.FAILED`.

L'approvazione ospitata da PayPal non concede diritti da sola: servono abbonamento canonico e transazione completata di importo/valuta corrispondenti. La verifica delle notifiche passa dall'API PayPal, senza scaricare certificati da URL arbitrari. La disdetta è disponibile nella pagina Abbonamento; ferma i rinnovi e conserva il periodo già pagato. Un esito ancora incerto mantiene bloccato un nuovo acquisto anche quando si sceglie un altro provider.

### Banca Sella / Gestpay-Axerve

L'adapter usa le API REST Gestpay/Axerve, checkout ospitato e ricorrenze First `01F` / Next `01N`. Occorrono API abilitate, tokenizzazione e operatività ricorrente sul contratto merchant. Configurare `AXERVE_MODE=sandbox`, `AXERVE_SHOP_LOGIN`, `AXERVE_API_KEY`; impostare `AXERVE_RECURRING_ENABLED=true` soltanto dopo aver verificato queste capacità del proprio esercente. I dati della carta restano nella pagina ospitata; Duplikat conserva il token cifrato, il riferimento First e il consenso versionato. L'accordo implementato dura un anno e richiede poi una nuova autorizzazione iniziale.

Il checkout richiede consenso esplicito agli addebiti mensili, confrontato con prezzo e valuta mostrati. Callback GET/POST su `/api/billing/axerve/callback`: il risultato ricevuto non è autorevole; l'applicazione interroga il dettaglio del pagamento e verifica esercente, ordine, valuta, importo acquisito, token e autenticazione iniziale. Il primo pagamento deve risultare acquisito, non solo autorizzato: configurare l'acquisizione unificata sull'esercente, oppure completare l'acquisizione prima dell'attivazione.

I rinnovi sono eseguiti dal comando `php artisan billing:renew-axerve --limit=100`, pianificato ogni minuto quando Axerve è configurata. In produzione mantenere lo scheduler Laravel (`schedule:work` o cron `schedule:run`) e cache condivisa. La scadenza segue l'anniversario mensile, conservando il giorno iniziale quando il calendario lo permette; il registro univoco impedisce un secondo invio per lo stesso periodo. Timeout ed esiti incerti avviano soltanto riconciliazioni, senza reinviare addebiti. La disdetta nella pagina Abbonamento ferma i futuri rinnovi; un tentativo già iniziato può richiedere prima la conferma del provider.

Un checkout o rinnovo ambiguo senza identificativo canonico non viene liberato dal solo scorrere del tempo. Richiede verifica operativa della richiesta originale nel provider prima di consentire un altro abbonamento; non eliminare i record per forzare un nuovo pagamento. In caso di interruzione prolungata, gap di fatturazione o mandato scaduto, il sistema richiede verifica anziché recuperare automaticamente più addebiti arretrati.

L'area **Abbonamento** mostra piano effettivo, provider disponibili, coppie, aperture consumate/prenotate, prossima finestra UTC, copertura pagata e pagamenti/documenti disponibili. Il ritorno `?billing=success` non attiva alcun diritto: occorre la verifica del pagamento tramite il provider. Rinnovi non riusciti applicano il piano gratuito senza periodo di tolleranza aggiuntivo; la disdetta conserva i diritti fino alla scadenza pagata. I checkout usano riferimenti persistenti e URL controllati; la guardia condivisa impedisce doppi abbonamenti anche passando da un provider all'altro. I record dei pagamenti PayPal/Axerve non sostituiscono la fatturazione fiscale del merchant.

**Collaudo pagamenti:** i test locali simulano le risposte provider e le notifiche; nessun cliente reale, checkout remoto, addebito o abbonamento è stato creato dall'agente. Prima di pubblicare completare acquisto, rinnovo e disdetta nei sandbox dei provider scelti, inclusi callback ritardati e perdita delle risposte. Restano da verificare le capacità effettive del merchant Axerve e la configurazione fiscale/fatture. Non sono implementati rimborsi automatici, cambio diretto fra piani paid, email di ricevute/fatture o gestione fiscale applicativa.

## Collegare MT4 e MT5 demo

Sono disponibili EA nativi con include comuni, senza Python, DLL o password broker inviate al sito. Le password di trading restano nei terminali. Il bridge supporta **MT4↔MT4, MT5↔MT5, MT4↔MT5 e market cTrader↔MT4/MT5** su conti demo. MT5 e cTrader possono essere master NETTED; il follower ordinario è hedged, con il percorso netting MT5 opzionale descritto sopra.

1. Eseguire `php artisan migrate` e avviare il sito Laravel. In **MT4 / MT5 demo** aggiungere un collegamento per ciascun conto, specificando piattaforma, login, nome esatto del server e limiti di volume.
2. Copiare il token EA mostrato una sola volta. È una credenziale applicativa limitata a quel collegamento; il server ne conserva soltanto l'hash. Se perso, rigenerarlo dalla stessa pagina. Non serve inserire la password broker nel sito.
3. Prelevare sorgente EA e tutti gli include dalla medesima release, verificando anche i file helper oltre ai download predisposti nella pagina terminali. Conservare questa struttura nella cartella dati del rispettivo terminale:

```text
MQL4/Experts/Duplikat/
  common/DuplikatBridge.mqh
  common/DuplikatRisk.mqh
  mt4/DuplikatMT4.mq4
MQL5/Experts/Duplikat/
  common/DuplikatBridge.mqh
  common/DuplikatRisk.mqh
  common/DuplikatNetting.mqh
  mt5/DuplikatMT5.mq5
```

4. Compilare il sorgente aggiornato in MetaEditor con tutti gli include della stessa versione. Log e binari di sviluppo si trovano in `.codex/terminal-build/mt4/` e `.codex/terminal-build/mt5/`; una compilazione non dimostra l'esecuzione di una sessione broker.
5. In ciascun terminale autorizzare l'URL HTTPS del servizio nella lista WebRequest delle opzioni Expert Advisor. Applicare l'EA a **un solo grafico per conto**, impostare AgentToken e URL (`ServiceUrl` su MT4, `DuplikatUrl` su MT5), abilitare i permessi di trading automatico. Impostare `DuplikatSymbols`: da 1 a 10 nomi esatti separati da virgola, default `EURUSD,GBPUSD`, che è soltanto una lista iniziale. Tutti i nomi configurati devono esistere: se il broker offre soltanto alias, sostituire il default prima dell'avvio, per esempio `EURUSD.a`. Gli EA verificano comunque conto demo e identità prima di ogni operazione. `AllowLocalHttp=false` resta il default; l'eccezione opzionale permette HTTP soltanto su loopback per sviluppo locale. Un follower netting MT5 richiede inoltre i due flag espliciti indicati nel runbook.
6. Attendere il primo snapshot: il conto passa da `terminal_pending` a `terminal_demo`. Creare una regola tra i conti verificati e scegliere i simboli e le coppie compatibili pubblicati dal catalogo. Aprire poi una **nuova posizione market sul master** e confrontare apertura, SL/TP, incrementi, chiusure parziali e completa sul follower e nella pagina Duplikat.

Il mapping è manuale e per regola, per esempio identificatore `XAUUSD`, nome master `GOLD.m`, nome follower `XAUUSD.a`. Non vengono rimossi o indovinati suffissi. Identificatori e nomi sono case-sensitive, fino a 40 caratteri ASCII alfanumerici o `_.#-`. Il catalogo restituisce `compatible_pairs`: coppie di asset broker distinte e coincidenti oppure ISIN/scadenza compatibili provano l'identità, insieme a contratto e precisione. MT5 pubblica l'ISIN se disponibile; MT4 non lo inventa. Le sole somiglianze fra nomi di indici o altri CFD non bastano. Non viene convertito il prezzo fra strumenti differenti.

Gli EA pubblicano la lista configurata prima dei trade e aggiungono i simboli delle posizioni aperte. Le aperture richiedono il nome esplicitamente autorizzato nell'input; il server verifica le prove del catalogo. Il backend conserva la compatibilità legacy senza metadata soltanto per EURUSD/GBPUSD standard. Per usare gli strumenti generici aggiornare EA e tutti gli include su entrambi i terminali, conservando i journal locali; i vecchi EA non comprendono metadata e comandi nuovi.

Ogni copia conserva separatamente simbolo master e simbolo follower, congelato all'apertura. Chiusure, riduzioni e SL/TP hedging usano questo binding anche rimuovendo un simbolo dalla lista delle nuove aperture dell'EA; per il follower netting valgono i limiti sulle protezioni condivise descritti sopra. L'API blocca cambi effettivi al mapping con copie attive o comandi non risolti; rimangono modificabili pausa, filtro e dimensionamento. Un'apertura ricontrolla mapping e specifiche prima del dispatch e della quota. Cambiare configurazione non recupera posizioni precedentemente escluse. Paper accetta identificatori generici senza simulare la compatibilità di un broker.

La modalità HTTPS diretta mantiene il polling ogni due secondi. Per il percorso a bassa latenza usare il relay streaming descritto sotto. I terminali devono restare in esecuzione (PC/VPS). Il server pianifica i comandi quando riceve snapshot completi e recenti da entrambi i conti. Quelli offline, con clock non sincronizzato, snapshot scaduto o continuità non verificabile non autorizzano nuove azioni. La pausa applicativa blocca nuove aperture e lascia consentite le riduzioni/chiusure.

Affidabilità e limiti:
- Comandi registrati prima della consegna; UUID, sequenze e journal locale persistente impediscono il reinvio automatico dopo timeout o riavvio. I comandi consegnati scadono dopo 10 secondi, e un lease di 15 secondi impedisce due EA concorrenti. Comandi già consegnati possono essere in corso quando si revoca un token.
- Un esito incerto resta `unknown`; la riconciliazione usa identità della posizione, magic e commento UUID, oppure ricevuta nativa confermata. Un magic coincidente appartenente a un altro EA non basta. Non vengono ritentate automaticamente aperture dall'esito incerto.
- Le ricevute restano nel journal finché il server non le conferma. Non cancellare i file Duplikat in FILE_COMMON o azzerare il book per forzare un nuovo tentativo: prima verificare posizioni e storico del broker.
- Su MT4 le chiusure parziali possono sostituire il ticket. Il book accetta solo una lineage esplicita, ad esempio un commento broker `from #...`; senza prova pone `continuity_ok=false` e sospende la pianificazione. Anche una chiusura/apertura rapidissima con dati simili può richiedere verifica manuale. Su MT5 viene usato POSITION_IDENTIFIER stabile, distinto dal ticket corrente.
- Quantità in micro-lotti, arrotondate per difetto allo step del follower. Se una riduzione lascerebbe un residuo sotto il minimo broker, il motore chiude il residuo; se la quantità da chiudere è inferiore al minimo, può ridurre di più per ottenere un volume valido. Non si tratta di sizing per perdita monetaria.
- Posizioni preesistenti alla regola e aperture obsolete oltre 30 secondi restano escluse. Gli incrementi osservati con continuità producono nuove tranche; dopo un gap non si recuperano aumenti vecchi attribuendo loro l'ora di riconnessione. Le pending MetaTrader e quelle cross-platform restano escluse; il supporto pending nativo cTrader e il follower netting MT5 hanno i gate dedicati descritti sopra.
- Token revocati/rigenerati interrompono nuovi invii; non chiudono automaticamente posizioni già aperte. Gli errori noti close/amend possono essere rivalutati dalla UI; gli unknown richiedono prima riconciliazione.

**Collaudo operativo ancora da eseguire:** non sono stati avviati terminali né modificati i conti installati su questa macchina. I test backend/browser usano snapshot e ricevute controllati; la compilazione reale dei due EA è riuscita. Prima di considerare il collegamento operativo verificare la copia completa tra due conti demo e il recupero dopo interruzione di rete/terminale. Non è dichiarata una capacità di milioni di conti attivi: polling, scritture e fanout richiedono misure di carico e ulteriori ottimizzazioni.

## Modalità streaming MT4 / MT5

Sono implementati due processi Go, senza dipendenze esterne: un gateway sul server e un agent locale sul PC/VPS dei terminali. Laravel continua a gestire autorizzazione, rischio e ledger MySQL; la connessione SSE persistente viene mantenuta dal gateway Go, senza occupare un worker PHP per ogni terminale. Le aperture ravvicinate restano in una coda stabile, con volume riservato e una consegna per volta su ciascun follower.

1. Applicare le migrazioni aggiornate. Dal repository, nella cartella `resources/terminal/relay`, verificare `go test ./...` e compilare `./cmd/gateway` e `./cmd/agent`. È installato e verificato Go 1.26.4; `go.mod` dichiara il minimo di linguaggio 1.23. Distribuire i binari compilati per il sistema operativo del server e per Windows sull'host dei terminali.
2. Sul server avviare `go run ./cmd/gateway --laravel https://app.example --listen 127.0.0.1:8090`. Pubblicare il gateway dietro un reverse proxy HTTPS dedicato, ad esempio `https://relay.example`, con streaming/flush abilitati, buffering e caching disabilitati su `/stream`, timeout superiori al keepalive e header Authorization inoltrato. Il gateway deve raggiungere l'origine Laravel effettiva.
3. Sul PC/VPS dei terminali avviare `go run ./cmd/agent --upstream https://relay.example`. L'agent ascolta esclusivamente su `127.0.0.1:8091`; gli EA gli passano i token in memoria. Non inserire token o password nella riga di comando, negli URL o nei log.
4. Negli EA impostare `UseLocalRelay=true` e `LocalRelayUrl=http://127.0.0.1:8091`, autorizzando questo URL nella lista WebRequest. Conservare il normale URL del servizio e AgentToken. Il processo locale deve restare attivo assieme ai terminali.

In modalità relay, gli EA controllano il canale locale ogni 50 ms; MT5 segnala i cambiamenti con OnTradeTransaction, MT4 confronta lo stato dal timer. Gli snapshot viaggiano solo su cambiamento o heartbeat di circa un secondo. I comandi per il follower arrivano dalla stream senza attendere il prossimo snapshot. La WebRequest sincrona rimane limitata al loopback (timeout 150 ms); la rete Internet viene gestita asincronamente dal processo locale. Una ricevuta pendente ha precedenza su ulteriori comandi; il journal persistente e la conferma MySQL rimangono obbligatori.

Il relay aggiornato accetta anche `NETCOMMAND` a 16 campi per il percorso netting dedicato. Per svegliare il gateway dopo il commit di comandi cross cTrader→MT, Laravel usa `TERMINAL_GATEWAY_WAKE_URL` con percorso esatto `/internal/wake` e `TERMINAL_GATEWAY_WAKE_TOKEN`; il gateway legge lo stesso segreto da `DUPLIKAT_WAKE_TOKEN`. Il token resta soltanto sui server. Il hint trasporta scope/link, non ordini o credenziali EA, e non sostituisce la claim autorizzata. Usare HTTPS, oppure HTTP soltanto su loopback; in assenza del hint restano heartbeat e riconciliazione. Dettagli e sequenza di distribuzione sono nel [runbook](docs/operations.md).

Per sviluppo tutto su una macchina, le CLI accettano `--allow-local-http` soltanto verso loopback; il gateway può puntare all'origine locale Laravel e l'agent a `http://127.0.0.1:8090`. In produzione usare HTTPS per entrambi i collegamenti remoti, supervisionare i processi e gestire certificati, restart e health check. Questa modifica non avvia automaticamente servizi né EA sui conti installati.

La pagina MT4/MT5 mostra il tempo in coda e il tempo fino alla conferma dell'esecuzione, misurati dal server in millisecondi. L'intervallo locale di 50 ms è una scelta del timer, **non una latenza broker misurata o garantita**. Il collaudo di rete/broker resta da eseguire su demo. La copia rimane basata su snapshot autorevoli: una posizione aperta e chiusa interamente fra due rilevazioni può non essere replicata.

Su questo workspace i binari Go compilati si trovano in `.codex/relay-build/`: agent Windows amd64, gateway Windows amd64 e gateway Linux amd64. La compilazione Linux è incrociata; il binario Linux non è stato eseguito qui. I sorgenti e i test sono in `resources/terminal/relay/`; i binari locali restano esclusi dal repository.

Il registry delle stream è in memoria: tutti i terminali dello stesso utente devono raggiungere la stessa istanza gateway. Prima di più repliche servono routing per tenant o notifiche condivise e ownership distribuita dei link. L'attuale heartbeat e la riconciliazione scrivono ancora su MySQL: misurare connessioni attive, fanout, query e carico prima di dichiarare capacità elevate. Nessuna prova di milioni di conti attivi è stata eseguita.

## Collegare cTrader demo

1. Creare un cTrader ID e due conti **demo**, inizialmente hedged per il primo collaudo, presso un broker cTrader. Usare lo stesso broker e uno strumento con cataloghi compatibili su entrambi. Un master NETTED è supportato per market; cTrader NETTED follower, live e limited-risk restano esclusi. Le pending native richiedono entrambi i conti hedged.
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

Per aggiornare il mapping, fermare il worker e sincronizzare nuovamente i conti dopo le migrazioni: l'import acquisisce asset base/quotato e precisione dal catalogo broker. Nel drawer scegliere una coppia esplicita fra quelle compatibili. Per due cTrader serve la stessa autorizzazione; per market cross-platform il conto MT deve avere un EA recente e l'autorizzazione cTrader resta necessaria sul lato cTrader. La sola uguaglianza di ID/nome, anche nella stessa autorizzazione, non prova un CFD fra account: senza una coppia di asset distinta e coerente o ISIN compatibile lo strumento generico resta indisponibile. Alias e strumenti generici richiedono anche contratto, precisione e cataloghi aggiornati. Non si configurano EA o `DuplikatSymbols` sul lato cTrader. La compatibilità canonica legacy EURUSD/GBPUSD mantiene il dimensionamento fra lot size differenti.

Ogni nuova copia cTrader salva simbolo follower, identificativi broker di entrambi i simboli e lato master. La gestione successiva verifica questi dati senza ricalcolare il target dal mapping corrente; l'API impedisce cambi al mapping con copie attive o comandi irrisolti. Prima della quota, il motore ricalcola il volume sotto lock con contratto, minimo, massimo e passo correnti: un payload diventato incoerente viene escluso senza invio. Per copie precedenti, ID target e lato possono essere provati dal primo comando di apertura salvato; il nome sorgente viene confrontato esattamente, anche con collation MySQL non sensibili alle maiuscole. Identità non dimostrabile, risposte discordanti o label ambigue richiedono revisione: non giustificano reinvii automatici né consumo della quota su una conferma non verificata. Questi controlli usano dati già acquisiti e non aggiungono richieste broker al percorso di copia.

La callback verifica uno `state` monouso legato a utente/sessione. **L'echo di state da parte di cTrader deve essere verificato nel collaudo reale:** la documentazione pubblica consultata non lo descrive esplicitamente. Una callback senza state valido viene rifiutata, senza bypass.

Creare una regola tra i conti importati e avviare un worker per l'ID del collegamento mostrato nella pagina (sostituire `1` con quello effettivo):

```powershell
php artisan ctrader:work 1 --reconcile-interval=15
```

Il worker mantiene il WebSocket TLS verso **demo.ctraderapi.com:5036**, con heartbeat e rate limit. Gli eventi di esecuzione e protezione svegliano immediatamente la riconciliazione; gli eventi ricevuti durante un'altra richiesta vengono conservati in un buffer limitato, senza essere scartati. Non c'è più lo sleep fisso di due secondi tra i cicli. Il fallback periodico è configurato da `CTRADER_RECONCILE_INTERVAL_SECONDS=15` o `--reconcile-interval`; `--sleep` rimane un alias compatibile. Le autorizzazioni dei conti vengono riutilizzate per connessione/token e invalidate su reconnect o cambio token. L'endpoint live non è configurabile. `--once` esegue un ciclo e termina. Un lease database impedisce due worker sullo stesso collegamento e protegge ogni invio; i comandi sono persistiti prima della chiamata broker, fuori dalla transazione SQL. Gli eventi attivano letture autorevoli e verifiche: non eliminano i round trip broker né garantiscono una latenza specifica.

Aprire una nuova posizione **market sul master**, dopo la creazione della regola e con worker in esecuzione. Il follower riceve un ordine demo dimensionato usando lot size e step del suo simbolo. Verificare sui conti e nella UI apertura, incremento, variazione SL/TP hedging, riduzione parziale e chiusura completa. I limiti in lotti rimangono distinti dai controlli economici opzionali: su follower cTrader la stima monetaria basata sullo SL non è disponibile.

Perimetro del motore:
- Usa snapshot broker continui. Operazioni già concluse prima dello snapshot non vengono riprodotte in ritardo; non offre latenza garantita.
- Ignora posizioni preesistenti alla regola o più vecchie di CTRADER_MAX_EVENT_AGE_SECONDS. Gli incrementi osservati con continuità hanno identità e quota proprie; dopo un gap i riferimenti e gli orari persistiti impediscono un recupero retroattivo non verificato.
- SL/TP sono applicati con modifica successiva al fill market: esiste un intervallo iniziale senza quelle protezioni sul follower.
- La sospensione blocca nuove aperture ma permette chiusure e gestione delle posizioni già copiate. Una posizione follower chiusa manualmente non viene riaperta.
- Un ordine dall'esito incerto diventa `unknown`: il worker cerca label/clientOrderId e, se necessario, lo stato storico dell'ordine. Un fill parziale non è assunto definitivo finché non termina l'ordine. Nessuna risottomissione automatica senza evidenza sufficiente.
- **Rivaluta**, disponibile solo per close/amend esplicitamente rejected, riabilita il calcolo dell'azione sullo stato corrente al ciclo successivo; non reinvia il vecchio payload. Gli unknown richiedono riconciliazione e verifica broker.
- Fermare il worker prima della sincronizzazione manuale di conti/simboli, poi riavviarlo. I metadati scaduti impediscono nuove copie: sincronizzarli prima della scadenza prevista.
- Disconnettere OAuth non chiude le posizioni sul broker e interrompe la loro gestione fino alla nuova autorizzazione.

Con Docker Linux usare `.env.production` e `docker compose --env-file .env.production --profile ctrader up -d ctrader-worker`. Il nuovo `ctrader:supervise` scopre le connessioni OAuth autorizzate e avvia worker entro un limite configurabile, con partizioni e backoff. Non serve impostare un singolo CTRADER_CONNECTION_ID. Il collaudo del container Linux e dei conti demo resta necessario.

**Stato del collaudo:** il progetto include suite backend SQLite/MySQL, concorrenza multiprocesso MySQL, browser e Go gateway/agent/integrazione, con broker e provider controllati nei test. Le verifiche coprono anche market cross, strumenti generici, tranche, rischio economico, pending native e follower netting dedicato, report/export separati e wake privato. La suite Go usa vere connessioni HTTP/SSE con Laravel simulato: non esegue ordini broker. Compilazioni EA e binari Go locali non attestano una sessione operativa. Il precedente handshake TLS/WebSocket con l'endpoint demo ufficiale era senza autenticazione; app e conti cTrader reali devono ancora essere configurati per il collaudo autorizzato. Non sono stati avviati terminali né inviati ordini a un broker durante lo sviluppo. Test, failure injection locale e schema InnoDB non provano latenza commerciale, capacità per milioni di conti, consegna SMTP o disponibilità dei merchant. Collaudo demo per ciascuna capability, sandbox pagamenti, ripristino e prove di carico restano attività operative. La presenza dei job CI e della build Docker non dimostra l'avvenuta esecuzione remota.

## Analisi e architettura

Il [runbook di produzione](docs/operations.md) descrive primo avvio, migrazioni con ruolo dedicato, segreti `_FILE`, TLS, monitoraggio e backup cifrato con restore su un MySQL separato. Include anche `system:load-test`, eseguibile soltanto su un database MySQL vuoto `duplikat_load_*` in local/testing. Restore e carico sono stati provati su fixture locali; deployment sulla VPS e capacità commerciale richiedono misure sul target.

Leggere [architettura e confronto tecnologie](docs/architecture.md) prima di estendere il motore. Include topologia, scelta dei connettori, vincoli API ufficiali, semantica degli eventi e percorso verso la scala. Ulteriori specifiche:

- [Schema database e relazioni](docs/schema.md)
- [Endpoint e contratti API](docs/api.md)
- [Architettura UI e riferimento funzionale](docs/ui.md)
- [Deployment e gestione operativa](docs/operations.md)
- [Roadmap funzionale, piano gratuito e abbonamenti mensili](docs/roadmap.md)

Laravel gestisce configurazione, autenticazione e ledger; il motore paper lavora sulla database queue. Il connettore cTrader demo è un comando PHP persistente che usa l'API JSON ufficiale tramite WebSocket TLS. .NET/Protobuf resta un'alternativa per un gateway separato a scala maggiore. MT4 e MT5 dispongono di EA demo con bridge e relay Go locale; il collaudo operativo con i broker resta da completare.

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

SQLite locale usa `DB_BUSY_TIMEOUT=5000`, `DB_JOURNAL_MODE=WAL` e `DB_TRANSACTION_MODE=IMMEDIATE` per gestire la contesa tra web, cache e worker senza promuovere una transazione di lettura a scrittura dopo aver letto dati. MySQL resta il database di produzione. I test browser usano un database SQLite temporaneo e `APP_DEBUG=false`; il flusso reale di apertura/chiusura verifica anche l'assenza di risposte API 5xx.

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
  Services/Billing/      diritti, quote, tre provider, cambi, rimborsi e ricevute
  Trading/               adapter, MasterSources, PositionSlices e rischio economico
  Trading/CTrader/       client WSS, market/pending, storico e manutenzione
  Trading/Terminal/      coordinatori hedging/netting, journal master e consegna
database/migrations/     schema e vincoli
resources/
  js/App.vue             login, cockpit, conti, copia, registro e audit
  js/*Report.vue         report economico e campioni equity
  js/*Billing*.vue       cambi piano, ricevute e rimborsi amministrativi
  js/api.js              fetch, CSRF ed errori
  css/app.css            tema e responsive
  views/app.blade.php    shell HTML
  terminal/common/      protocollo, journal e IPC loopback degli EA
  terminal/mt4, mt5/    sorgenti nativi con consenso live separato
  terminal/relay/       gateway SSE, agent, operations e test integrazione Go
  terminal/windows/     builder firmato, installer e aggiornamento Windows
routes/web.php           endpoint JSON same-origin e sessione
routes/terminal.php      ingress snapshot, sessione e claim account-scoped
infra/                   container, TLS, metriche, backup/timer e allarmi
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
go -C resources/terminal/relay test ./...
go -C resources/terminal/relay vet ./...
```

Per il browser test su questo workspace: `$env:PHP_BINARY = 'C:\tools\php\php.exe'`. Il test usa un database SQLite temporaneo, avvia worker e HTTP sulla porta 8011 e non modifica il database di sviluppo. Richiede `.env` con APP_KEY e build frontend già generata. Screenshot in `test-results/`.

La CI include MySQL; l'esecuzione CI remota e l'immagine Docker Linux non si considerano verificate soltanto perché i file di configurazione sono presenti. Il motore paper non misura la latenza broker e non dimostra capacità di milioni di conti attivi.
