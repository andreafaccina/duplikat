# Roadmap funzionale

Questa lista descrive lo stato e le evoluzioni previste. Sono implementati il motore paper e i connettori demo cTrader/MT4/MT5, con collaudo operativo broker ancora necessario. Pagamenti, abbonamenti e ambiente live non sono operativi.

| Priorità | Funzione | Perimetro |
|---|---|---|
| Essenziale | Connettori broker | cTrader/MT5/MT4 implementati per demo; restano collaudo operativo, ambiente live e copia incrociata cTrader↔MetaTrader |
| Essenziale | Riconciliazione | Allineamento del ledger con ordini e posizioni broker, recupero eventi e risoluzione degli esiti incerti prima dei retry |
| Essenziale | Gestione ordini | SL/TP, modifiche, chiusure parziali, ordini pendenti, esecuzioni parziali, netting e hedging |
| Essenziale | Mapping simboli | Nomi e suffissi broker, dimensioni del contratto, volumi minimi e arrotondamenti |
| Essenziale | Gestione rischio | Dimensionamento per equity/rischio, margine, esposizione, limiti monetari e controlli su prezzi ed eventi obsoleti |
| Prima del lancio | Sicurezza utenti | Recupero password, verifica email, MFA e gestione protetta dei segreti broker |
| Prima del lancio | Monitoraggio | Errori, disconnessioni, notifiche, ritardi ed esecuzioni bloccate; stato esplicito quando i job esauriscono i tentativi |
| Prima del lancio commerciale | Piani, pagamenti e abbonamenti | Piano gratuito 1 master → 1 follower fino a 60 trade al mese; abbonamenti mensili per superare la soglia o attivare ulteriori conti in copia; configurazione dall'amministrazione |
| Prima del lancio | Verifica operativa | Test concorrenti su MySQL, failure injection, backup e ripristino, prove di carico |
| Commerciale | Amministrazione clienti | Gestione utenti, ruoli e permessi amministrativi |
| Evoluzione | Reporting e configurazioni avanzate | Storico esportabile, risultati delle operazioni, template, gruppi di conti e filtri per simbolo/orario |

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
- Notifiche di avvicinamento alla soglia gratuita, raggiungimento del limite e problemi di rinnovo.
- Audit delle modifiche amministrative ai piani e delle variazioni dei diritti dell'utente.

## Dettagli da definire prima dell'implementazione

- **Conteggio dei trade:** proposta da confermare: una nuova apertura copiata con successo su un follower vale un trade; chiusure, modifiche, retry, duplicati e ordini rifiutati non consumano la quota. Va definito come trattare le esecuzioni parziali e i piani con più follower.
- **Periodo mensile:** mese solare e relativo fuso orario per il gratuito oppure altra finestra esplicita; periodo di fatturazione per l'abbonamento e comportamento del contatore durante upgrade/downgrade.
- **Limite o scadenza:** bloccare le nuove aperture non coperte dal piano, mantenendo consentite le chiusure e la gestione delle posizioni già aperte. Definire un eventuale periodo di tolleranza per i rinnovi non riusciti.
- **Cambi piano:** definire quando decorrono variazioni di prezzo e limiti, eventuale prorata e gestione dei conti aggiuntivi al downgrade, senza liquidazioni automatiche implicite.
- **Provider di pagamento:** ancora da scegliere; il requisito commerciale non dipende da uno specifico fornitore.
