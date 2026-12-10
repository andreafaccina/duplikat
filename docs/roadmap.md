# Roadmap funzionale

Questa lista descrive lo stato e le evoluzioni previste. Sono implementati il motore paper, i connettori cTrader/MT4/MT5 e il modulo piani/abbonamenti con Stripe, PayPal e Gestpay/Axerve selezionabili dall'amministrazione. Il live è predisposto con gate server e consenso del terminale, spento per default. Il collaudo operativo con broker e merchant dei provider scelti resta necessario.

| Priorità | Funzione | Perimetro |
|---|---|---|
| Implementato, da collaudare sui broker | Connettori broker | MT4/MT5/cTrader, market cross cTrader↔MetaTrader e master NETTED; gate live spento per default, journal osservazioni persistente; altre piattaforme richiedono connettori specifici |
| Implementato, da ampliare nel collaudo operativo | Riconciliazione | Snapshot autorevoli, identità persistenti e gestione conservativa degli esiti incerti; nessun retry cieco dopo timeout |
| Implementato con perimetri distinti | Gestione ordini | Market hedging con SL/TP e riduzioni; incrementi per tranche LIFO con quota propria e guard dopo gap. Pending native cTrader hedged LIMIT/STOP GTC/GTD e follower netting MT5 dedicato/FOK sono opt-in disabilitati per default; pending MT/cross e follower cTrader NETTED restano esclusi |
| Implementato su cataloghi provati, da collaudare sui broker | Mapping simboli | Fino a 10 simboli per regola/modello, coppie compatibili esplicite da asset/ISIN e specifiche coerenti; nome/ID cTrader e autorizzazione comuni da soli non provano un CFD fra conti diversi |
| Implementato con dati verificati e limiti espliciti | Gestione rischio | Equity nella stessa valuta; percentuale su SL e massimo rischio per trade su modelli lineari MT5/Forex MT4, indisponibili su follower cTrader senza prova monetaria. Soglie sul margine corrente e perdita flottante; restano conversioni FX, margine dopo ordine e garanzie di perdita effettiva |
| Implementato nei tre motori, da collaudare sui broker | Posizioni contemporanee | Limite opzionale per follower, conteggio prudente di posizioni rilevate/manuali e aperture in volo; chiusure e protezioni consentite |
| Implementato nei tre motori, da collaudare sui broker | Esposizione per simbolo | Limite opzionale lordo per esatto strumento follower, BUY/SELL sommati, snapshot e aperture in lavorazione, ricontrollo prima della consegna |
| Implementato nei motori demo, da collaudare sui broker | Dimensionamento volumi | Moltiplicatore, lotto fisso oppure policy economica compatibile, con floor allo step e limiti; chiusure sui rapporti iniziali. Le stime allo SL escludono gap/slippage, swap e commissioni |
| Implementato sui dati locali | Anteprima dimensionamento | Esempio dal drawer con aritmetica condivisa, arrotondamenti e limiti statici; nessun controllo di margine/esposizione corrente né autorizzazione all'apertura |
| Implementato nei tre motori, da collaudare sui broker | Filtri nuove aperture | Direzioni BUY/SELL e fino a 28 fasce settimanali UTC per regola, ricontrollo prima della consegna; chiusure e protezioni sempre consentite |
| Implementato, da collaudare la consegna email | Sicurezza utenti | Recupero password, verifica email, MFA TOTP e recovery code, revoca sessioni; segreti cifrati e notifiche su coda separata |
| Implementato, da collaudare sulla VPS | Monitoraggio | Pagina tenant, tempi server, notifiche, readiness/metriche infrastrutturali private e Prometheus con regole iniziali; restano monitoraggio host, consegna allarmi esterna e prove SMTP/broker |
| Implementato, da collaudare nelle sandbox Stripe, PayPal e Axerve | Piani, pagamenti e abbonamenti | Free 1 master → 1 follower fino a 60 aperture/mese UTC; catalogo amministrativo, checkout e portale, webhook firmati, diritti e contatori atomici nei tre motori |
| Implementato e provato su fixture locali, collaudo target necessario | Verifica operativa | system:check/runtime:ready, gruppo MySQL concorrente, backup AES256 con restore su secondo MySQL e load CLI paper multiprocesso; restano dati reali, Linux/VPS, offsite, RTO/RPO e capacità commerciale |
| Baseline implementata, deployment target da eseguire | Produzione VPS | Caddy HTTPS, segreti da file, utenti MySQL distinti, supervisor cTrader con shard, fanout firmato fra gateway; timer backup S3 con verifica e allarmi esterni predisposti. Restano attivazione VPS/provider, HA, retention e storage export condiviso |
| Implementato, da estendere | Amministrazione clienti | Ricerca/dettaglio e pausa amministrativa con audit/versione; restano ruoli granulari e ulteriori strumenti di supporto |
| Implementato sui dati locali | Guida iniziale | Percorsi paper/MT4-MT5/cTrader, sicurezza, conti/regole, collegamenti e prima conferma; nessuna operazione automatica o certificazione broker |
| Implementato per conti e regole | Modifiche concorrenti delle impostazioni | Versione della configurazione, conflitto sulle letture obsolete e ricarica esplicita della bozza; i client API legacy devono inviare expected_version per attivare la protezione |
| Implementato per impostazioni portabili | Modelli personali | Fino a 20 modelli per utente, con dimensionamento/simboli/filtri; applicazione esplicita alla bozza, conti e mapping esclusi, nessuna attivazione automatica |
| Reporting economico implementato, da collaudare su storico broker | Reporting e configurazioni avanzate | Ledger fill/costi/cashflow, revisioni/conflitti, netto per conto/valuta, statistiche lorde per fill, curva realizzata e drawdown EOD, filtri/CSV; storico cTrader automatico e reporter separati MT4/5. Equity osservata e rendimento solo con prove sufficienti; restano confini dei flussi di capitale per TWR completo, gruppi e collaudo broker/carico/storage |
| Implementato sui dati locali | Storico contestuale e riepilogo coppia | Accesso ai report da conti/regole con mese UTC e filtri coerenti; limiti e pause visibili nel pannello regola |

## Piani e pagamenti: requisiti richiesti

- **Gratuito:** copia da un solo conto master a un solo conto follower, fino a **60 trade al mese**.
- **A pagamento:** abbonamento **mensile** necessario per superare i 60 trade mensili oppure attivare ulteriori conti in copia.
- **Amministrazione:** configurazione dei piani mensili, prezzi, valuta, numero di conti in copia inclusi e limiti di trade. Prezzi e soglie dei piani a pagamento non sono ancora stati definiti.

## Funzioni necessarie al modulo abbonamenti

- Checkout e attivazione dei diritti del piano dopo conferma del pagamento.
- Rinnovi mensili, annullamento, scadenze e gestione dei pagamenti non riusciti.
- Verifica della firma delle notifiche del provider e deduplicazione: una notifica ripetuta non deve duplicare attivazioni o rinnovi.
- Contatore mensile dei trade e controllo atomico dei limiti al momento delle nuove aperture, anche con worker concorrenti.
- Area utente con piano attivo, conti inclusi, consumo mensile, prossima scadenza e storico pagamenti.
- Avvisi quota all'80%/limite e avvisi sui problemi di rinnovo implementati sui dati locali, inclusi esiti Axerve incerti e autorizzazioni esplicitamente scadute; restano collaudo delle notifiche reali e gestione dei casi operativi.
- Audit delle modifiche amministrative ai piani e delle variazioni dei diritti dell'utente.

## Decisioni applicate e lavoro rimanente

- **Conteggio applicato:** ogni apertura su un follower vale un trade, anche per una tranche di incremento. Quota globale per utente; fanout N consuma N aperture. Una pending gestita riserva quota al place e la consuma una volta al fill, anche parziale; rifiuto/cancellazione certamente senza fill la libera. Esiti incerti conservano la riserva. Chiusure e modifiche non consumano un'altra apertura.
- **Periodo applicato:** mese solare UTC per il contatore, distinto dall'addebito mensile Stripe. Una conferma tardiva conserva il mese della prenotazione; cambiare piano non azzera il consumo.
- **Limite o scadenza:** bloccano nuove aperture non coperte; rimangono possibili chiusure e protezioni. Nessuna tolleranza aggiuntiva per pagamenti non riusciti e nessuna liquidazione automatica. Al downgrade soltanto le prime N regole abilitate possono aprire nuove copie.
- **Catalogo e cambi:** gli abbonamenti conservano snapshot di prezzo e limiti. Implementati cambio piano esplicito, prorata Stripe, sostituzione alla scadenza PayPal/Axerve e rimborsi amministrativi con verifica del provider. Non abilitarli anche dal portale del provider senza preservare le stesse verifiche.
- **Provider predisposti:** Stripe Checkout/Customer Portal, PayPal Subscriptions e Gestpay/Axerve First/Next con rinnovo pianificato; tutti inizialmente disattivati e ambienti test/sandbox predefiniti. Ricevute HTML e consegna email sono implementate; occorre configurare SMTP e provarne la ricezione. Nessuna chiamata reale ai merchant durante lo sviluppo. Restano collaudo merchant e configurazione fiscale/fatture per il mercato di lancio.

## Attivazioni avanzate e lavoro esterno

`CTRADER_COPY_PENDING_ORDERS=false` conserva il default senza nuovi place pending; l'opt-in ammette una pending per follower e non ammette policy economiche o finestre UTC. `TERMINAL_NETTING_ENABLED=false` conserva il default senza nuove allocazioni netting; il follower MT5 richiede anche `EnableNettingFollower=true`, FOK, simbolo esclusivo e SL/TP condivisi immutabili. Quarantena, prove storiche mancanti ed esiti unknown richiedono riconciliazione o verifica operativa, senza nuovi tentativi automatici.

Il relay Go comprende NETCOMMAND a 16 campi e il wake privato server→gateway per il cross cTrader→MT. Il hint non contiene ordini né autorizza una consegna; heartbeat e claim account-scoped restano il recupero. Prima dell'attivazione distribuire migrazioni, web/worker, relay e tutti gli include EA dalla stessa versione, preservando il journal. Test locali e compilazioni non sostituiscono prove demo reali su ciascuna coppia di piattaforme, su reconnect, fill parziali, storico e interferenze manuali. Nessuna capacità o latenza commerciale è dichiarata senza collaudo e misure.
