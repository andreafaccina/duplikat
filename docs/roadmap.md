# Roadmap funzionale

Questa lista descrive lo stato e le evoluzioni previste. Sono implementati il motore paper, i connettori demo cTrader/MT4/MT5 e il modulo piani/abbonamenti con Stripe, PayPal e Gestpay/Axerve selezionabili dall'amministrazione. Il collaudo operativo con broker e merchant dei provider scelti resta necessario. L'ambiente live di trading non è implementato.

| Priorità | Funzione | Perimetro |
|---|---|---|
| Essenziale | Connettori broker | cTrader/MT5/MT4 implementati per demo; restano collaudo operativo, ambiente live e copia incrociata cTrader↔MetaTrader |
| Essenziale | Riconciliazione | Allineamento del ledger con ordini e posizioni broker, recupero eventi e risoluzione degli esiti incerti prima dei retry |
| Essenziale | Gestione ordini | SL/TP, modifiche, chiusure parziali, ordini pendenti, esecuzioni parziali, netting e hedging |
| Implementato per MT4/MT5 e cTrader demo, da estendere | Mapping simboli | Alias espliciti EURUSD/GBPUSD, valute/specs verificate e identità congelata; restano altri strumenti, conversioni e collaudo broker |
| Essenziale | Gestione rischio | Dimensionamento per equity/rischio, margine, esposizione, limiti monetari e controlli su prezzi ed eventi obsoleti |
| Implementato nei tre motori, da collaudare sui broker | Posizioni contemporanee | Limite opzionale per follower, conteggio prudente di posizioni rilevate/manuali e aperture in volo; chiusure e protezioni consentite |
| Implementato nei tre motori, da collaudare sui broker | Esposizione per simbolo | Limite opzionale lordo per esatto strumento follower, BUY/SELL sommati, snapshot e aperture in lavorazione, ricontrollo prima della consegna |
| Implementato nei tre motori, da collaudare sui broker | Dimensionamento volumi | Moltiplicatore oppure lotto fisso follower, step e limiti conservati, chiusure sui volumi iniziali |
| Implementato sui dati locali | Anteprima dimensionamento | Esempio dal drawer con aritmetica condivisa, arrotondamenti e limiti statici; nessun controllo di margine/esposizione corrente né autorizzazione all'apertura |
| Implementato nei tre motori, da collaudare sui broker | Filtri nuove aperture | Direzioni BUY/SELL e fino a 28 fasce settimanali UTC per regola, ricontrollo prima della consegna; chiusure e protezioni sempre consentite |
| Implementato, da collaudare la consegna email | Sicurezza utenti | Recupero password, verifica email, MFA TOTP e recovery code, revoca sessioni; segreti cifrati e notifiche su coda separata |
| Implementato, da estendere prima del lancio | Monitoraggio | Pagina tenant, tempi server MT4/MT5 e cTrader, notifiche quota/rinnovi e recupero paper controllato; restano collaudo SMTP/broker, metriche infrastruttura e altri canali |
| Implementato, da collaudare nelle sandbox Stripe, PayPal e Axerve | Piani, pagamenti e abbonamenti | Free 1 master → 1 follower fino a 60 aperture/mese UTC; catalogo amministrativo, checkout e portale, webhook firmati, diritti e contatori atomici nei tre motori |
| Diagnostica CLI e test concorrenti implementati, collaudo operativo prima del lancio | Verifica operativa | system:check e gruppo MySQL concorrente per posizioni/quota/export; restano failure injection estesa, backup e ripristino, prove di carico |
| Implementato, da estendere | Amministrazione clienti | Ricerca/dettaglio e pausa amministrativa con audit/versione; restano ruoli granulari e ulteriori strumenti di supporto |
| Implementato sui dati locali | Guida iniziale | Percorsi paper/MT4-MT5/cTrader, sicurezza, conti/regole, collegamenti e prima conferma; nessuna operazione automatica o certificazione broker |
| Implementato per conti e regole | Modifiche concorrenti delle impostazioni | Versione della configurazione, conflitto sulle letture obsolete e ricarica esplicita della bozza; i client API legacy devono inviare expected_version per attivare la protezione |
| Implementato per impostazioni portabili | Modelli personali | Fino a 20 modelli per utente, con dimensionamento/simboli/filtri; applicazione esplicita alla bozza, conti e mapping esclusi, nessuna attivazione automatica |
| Report ed export asincrono implementati, da estendere | Reporting e configurazioni avanzate | Filtri fonte/data/stato/conto/regola/simbolo, CSV immediato e privato in background; direzioni/fasce UTC nelle regole; restano risultati economici dai fill broker, gruppi e collaudo carico/storage condiviso |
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

- **Conteggio applicato:** ogni apertura su un follower vale un trade. Quota globale per utente; fanout N consuma N aperture. Esito incerto riservato, conferma consumata una volta, rifiuto certo liberato. Chiusure e modifiche non consumano quota; un'apertura parziale confermata vale comunque una sola apertura.
- **Periodo applicato:** mese solare UTC per il contatore, distinto dall'addebito mensile Stripe. Una conferma tardiva conserva il mese della prenotazione; cambiare piano non azzera il consumo.
- **Limite o scadenza:** bloccano nuove aperture non coperte; rimangono possibili chiusure e protezioni. Nessuna tolleranza aggiuntiva per pagamenti non riusciti e nessuna liquidazione automatica. Al downgrade soltanto le prime N regole abilitate possono aprire nuove copie.
- **Catalogo:** modifiche amministrative valgono per i nuovi checkout; gli abbonamenti esistenti conservano snapshot di prezzo e limiti. Restano da implementare cambi fra due piani paid, prorata e rimborsi automatici. Il portale deve escludere questi cambi.
- **Provider predisposti:** Stripe Checkout/Customer Portal, PayPal Subscriptions e Gestpay/Axerve First/Next con rinnovo pianificato; tutti inizialmente disattivati e ambienti test/sandbox predefiniti. Nessuna chiamata reale effettuata durante lo sviluppo. Restano collaudo merchant, email di ricevute/fatture e configurazione fiscale/fatture per il mercato di lancio.
