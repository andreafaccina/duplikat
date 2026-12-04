# UI architecture

Riferimento funzionale: cockpit autenticato di trade-copier.com consultato con autorizzazione dell'utente il 1 dicembre 2026. Consultazione HTML delle sezioni e delle etichette; nessuna modifica alle configurazioni, nessun invio di ordini. Non è stata eseguita una comparazione visiva del sito autenticato. Credenziali e dati del conto di riferimento non sono stati salvati nel repository.

Duplikat riprende il modello mentale account → master/follower → impostazioni copia → reporting. Grafica e componenti sono originali: sidebar chiara, accenti verde petrolio, login diviso in due colonne, card di riepilogo, tabella conti, rete di copia e drawer per configurare.

| Vista | Funzioni |
|---|---|
| Login / registrazione | Sessione, challenge MFA con app/recovery code, password dimenticata e reset, CSRF aggiornato |
| Sicurezza account | Verifica email, cambio password, setup manuale MFA, codici monouso, rigenerazione e disattivazione |
| Cockpit | Metriche persistite, rete master/follower, sospensione aperture, apertura/chiusura paper |
| Conti | Creazione, sospensione, limiti volume e esposizione |
| Impostazioni copia | Master/follower, moltiplicatore, filtro, toggle e scelta esplicita dei nomi broker per MT4/MT5 e cTrader demo |
| Registro | Esiti pending/simulated/rejected/failed, motivi e paginazione cursor |
| Monitoraggio | Stato dei propri collegamenti, anomalie e p50/p95/massimo; centro notifiche con lettura, rientro, cursore e preferenze email |
| Audit | Configurazioni ed eventi accettati, paginazione cursor |
| cTrader demo | Stato configurazione server, OAuth, import demo e metadata simboli, heartbeat, copie con simbolo master/follower assegnato, comandi e rivalutazione dei soli close/amend rifiutati |
| MT4 / MT5 demo | Pairing, token monouso, sorgenti EA/include, snapshot recenti, copie, comandi, tempi coda/conferma, revoca/rotazione e rivalutazione dei rifiuti noti |
| Abbonamento | Piano effettivo, coppie incluse, quota UTC e prenotazioni, provider disponibili, consenso Axerve, checkout, disdetta/portale e pagamenti |
| Amministrazione piani | Catalogo mensile, prezzi/valuta/limiti, riferimenti Stripe/PayPal e abilitazione Axerve; interruttori provider separati; visibile solo is_admin, autorizzazione anche server |

Il monitoraggio si carica soltanto all'apertura della pagina o su aggiornamento manuale. Un aggiornamento fallito conserva la rilevazione precedente con un avviso; logout e perdita della sessione cancellano i dati. I collegamenti alle sezioni operative non inviano comandi. I tempi indicano finestra, campioni disponibili e assenza di dati; sono misure registrate dal server, non una garanzia di latenza broker. Il riepilogo copre connettività, esiti incerti, attese ed errori paper; i rifiuti broker rimangono consultabili nelle pagine dei connettori.

Il Centro notifiche e le preferenze si caricano indipendentemente dallo snapshot: un errore non cancella l'ultimo elenco disponibile né lo presenta come vuoto. Le pagine sono deduplicate per ID e la lettura invia generation; un 409 ricarica l'elenco senza segnare la nuova occorrenza come letta. Le email sono opzionali, disattivate per default, con soglia criticità/avvisi; l'utente può sempre disattivarle. L'abilitazione richiede email verificata e servizio disponibile. Il link `?alerts=1` viene rimosso dall'URL e conserva soltanto l'intento di apertura fino al completamento del login, inclusa MFA.

I token EA esistono soltanto nello stato in memoria del drawer e vengono cancellati alla chiusura, navigazione o logout: non usano localStorage/sessionStorage. Le regole MT4/MT5 possono collegare due terminal_demo anche su piattaforme diverse; terminal_pending resta escluso finché non arriva uno snapshot valido. L'operatore installa un EA per conto sui propri terminali, che devono rimanere attivi. Il simulatore del cockpit resta esclusivamente paper.

Frontend Vue 3 same-origin montato su Blade. `resources/js/api.js` centralizza JSON, cookie, CSRF ed errori. `App.vue` contiene viste e stato dell'MVP; separare componenti e introdurre router/Pinia quando compaiono pagine condivisibili e più flussi, non prima. Bootstrap 5 come base; CSS per layout e tema. Nessun CDN o font remoto necessario. La navigazione attende il completamento delle richieste per non mostrare viste senza averne caricato i dati; i banner spezzano anche messaggi lunghi su mobile. Polling overview ogni 7 secondi quando la scheda è visibile e il drawer chiuso; sostituire con Reverb/SSE aggregato dopo misure sui carichi.

Il drawer regola carica i nomi broker dopo aver selezionato due `terminal_demo` oppure due `ctrader_demo` della stessa autorizzazione; il server verifica anche HEDGED per cTrader. Ignora risposte di coppie precedenti e blocca il salvataggio durante caricamento o errore. Le famiglie disponibili sono EURUSD e GBPUSD, con selettori separati master/follower: non sceglie alias automaticamente. Le corrispondenze sono visibili nella tabella delle regole; con copie o comandi non risolti sono readonly, senza bloccare filtro e moltiplicatore. Passando fra ambienti cancella il draft precedente; al salvataggio paper non invia mapping residui. Le corrispondenze inattive per filtro restano preservabili.

Gli alias cTrader richiedono valute della stessa famiglia, precisione e contratto coincidenti su entrambi i conti. La UI legge il contratto in unità broker dalla discovery (`lot_size / 100`), mentre l'API e il worker ripetono i controlli sui valori originali. I simboli canonici identici mantengono la compatibilità legacy con metadata mancanti. Una selezione non più disponibile resta visibile come tale e non viene sostituita silenziosamente; una coppia incompatibile impedisce il salvataggio. Se mancano i candidati, il drawer indica di fermare il worker e sincronizzare nuovamente i conti dalla pagina cTrader demo. Per MT4/MT5 indica invece di aggiornare gli EA e configurare `DuplikatSymbols`.

La tabella delle copie cTrader mostra sorgente → target assegnato; per righe legacy con target nullo mostra il simbolo sorgente su entrambi i lati. La gestione successiva usa il target e gli ID fissati nella copia, con fallback dal primo comando di apertura per le identità legacy: la selezione corrente del drawer non ridirige chiusure, riduzioni o SL/TP di posizioni già aperte. Gli ID e il payload del comando non sono campi editabili del flusso di configurazione.

Il connettore demo sincronizza SL/TP dalle posizioni master; il paper resta limitato alle aperture/chiusure complete. Reverse, copia pending e configurazioni ereditate non sono operative. Le regole non possono mescolare paper, terminali e cTrader o collegamenti OAuth differenti. Il simulatore crea esclusivamente eventi paper; i trade demo vanno aperti dalla piattaforma del master autorizzato. La UI separa l'autorizzazione salvata dall'ultimo heartbeat, senza dichiarare una connessione broker verificata sulla sola presenza del token.
