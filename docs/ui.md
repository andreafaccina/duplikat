# UI architecture

Riferimento funzionale: cockpit autenticato di trade-copier.com consultato con autorizzazione dell'utente il 1 dicembre 2026. Consultazione HTML delle sezioni e delle etichette; nessuna modifica alle configurazioni, nessun invio di ordini. Non è stata eseguita una comparazione visiva del sito autenticato. Credenziali e dati del conto di riferimento non sono stati salvati nel repository.

Duplikat riprende il modello mentale account → master/follower → impostazioni copia → reporting. Grafica e componenti sono originali: sidebar chiara, accenti verde petrolio, login diviso in due colonne, card di riepilogo, tabella conti, rete di copia e drawer per configurare.

| Vista | Funzioni |
|---|---|
| Login / registrazione | Sessione, validazione, aggiornamento CSRF dopo autenticazione |
| Cockpit | Metriche persistite, rete master/follower, sospensione aperture, apertura/chiusura paper |
| Conti | Creazione, sospensione, limiti volume e esposizione |
| Impostazioni copia | Master/follower, moltiplicatore fisso, filtro simboli, toggle regola |
| Registro | Esiti pending/simulated/rejected, motivi e paginazione cursor |
| Audit | Configurazioni ed eventi accettati, paginazione cursor |

Frontend Vue 3 same-origin montato su Blade. `resources/js/api.js` centralizza JSON, cookie, CSRF ed errori. `App.vue` contiene viste e stato dell'MVP; separare componenti e introdurre router/Pinia quando compaiono pagine condivisibili e più flussi, non prima. Bootstrap 5 come base; CSS per layout e tema. Nessun CDN o font remoto necessario. Polling overview ogni 7 secondi quando la scheda è visibile e il drawer chiuso; sostituire con Reverb/SSE aggregato dopo misure sui carichi.

Le funzioni avanzate del riferimento (SL/TP, reverse, pending, mapping simboli e configurazioni ereditate) non sono presentate come operative. Il contratto UI deve seguire le capability del connettore: un'opzione salvabile senza un effetto reale sull'esecuzione sarebbe fuorviante.
