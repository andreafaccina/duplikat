# API v1

Base URL `/api/v1`. JSON same-origin con cookie di sessione Laravel. Non è un'API pubblica per EA/agent: per quelli serve autenticazione service-to-service dedicata. Prima visita `GET /`, leggi il meta `csrf-token` e invialo nell'header `X-CSRF-TOKEN` con `Accept: application/json`. Login/registrazione rigenerano la sessione e restituiscono il nuovo `csrf_token`; aggiornare l'header. Nessun token broker richiesto o restituito.

| Metodo | Endpoint | Input / risultato |
|---|---|---|
| POST | `/register` | name, email, password, password_confirmation; 201, user + csrf_token |
| POST | `/login` | email, password; 200, user + csrf_token |
| POST | `/logout` | 204, sessione invalidata |
| GET | `/overview` | user, accounts, rules, open positions, stats; liste limitate a 100 |
| GET | `/accounts?cursor=...` | Paginazione cursor, 50 per pagina |
| POST | `/accounts` | name, platform (mt4/mt5/ctrader/paper), broker, login, max_order_micros, max_exposure_micros; 201 |
| PATCH | `/accounts/{id}` | status (active/paused), max_order_micros, max_exposure_micros |
| POST | `/rules` | master_account_id, follower_account_id, multiplier_bps, symbols[]; 201 |
| PATCH | `/rules/{id}` | enabled, multiplier_bps, symbols[] |
| PUT | `/copy-pause` | paused boolean; sospende nuove aperture |
| POST | `/paper-events` | event_id UUID, master_account_id, position_ref, kind, symbol, side, volume_micros; 202 nuovo, 200 replay |
| GET | `/executions?cursor=...` | Esecuzioni con evento e regola, 50 per pagina |
| GET | `/audit?cursor=...` | Audit configurazioni ed eventi accettati, 50 per pagina |
| GET | `/ctrader/status` | Configurazione disponibile, connessione senza token, conti demo, copie e ultimi comandi |
| GET | `/ctrader/connect` | Redirect al consenso cTrader con state legato alla sessione |
| GET | `/ctrader/callback` | Validazione state monouso, scambio code/token e redirect al cockpit |
| POST | `/ctrader/sync` | Import conti demo hedged e simboli; richiede worker fermo; 2 richieste/min |
| DELETE | `/ctrader/connection` | Revoca locale e cancellazione token; non chiude posizioni broker |
| POST | `/ctrader/commands/{id}/retry` | Solo close/amend rejected: abilita rivalutazione al prossimo ciclo; 202 |
| GET | `/terminals` | Collegamenti MT4/MT5, copie e comandi senza token |
| POST | `/terminals` | Pairing nome/piattaforma/login/server/limiti; token agente mostrato una volta |
| POST | `/terminals/{id}/rotate` | Invalida il token precedente e mostra il nuovo una volta |
| DELETE | `/terminals/{id}` | Revoca; non liquida le posizioni broker |
| GET | `/terminals/download/{platform}` | Sorgenti `mt4`, `mt5` oppure include `common` |
| POST | `/terminal-commands/{id}/retry` | Rivalutazione di close/amend rejected; mai open/unknown |

### Ingress degli EA

`POST /api/terminal/v1/exchange` è separato dalle sessioni browser e dalla CSRF web: richiede un bearer token `dt_...` limitato al singolo terminale. Nessuna password broker o user_id proveniente dall'EA viene usata per l'autorizzazione. L'identità piattaforma/login/server deve coincidere con il pairing e il profilo deve essere demo/hedged.

Lo snapshot JSON contiene session_id, sequence, observed_at UTC in millisecondi, account, symbols, positions, receipts e continuity_ok. Le posizioni espongono position_ref stabile, ticket corrente, simbolo/lato, volume_micros, opened_at UTC, stop_loss/take_profit come stringhe decimali, magic e comment. Le ricevute contengono UUID del comando, status filled/rejected/unknown, ticket e volume effettivamente eseguito. Valori numerici vengono normalizzati prima dei confronti di replay e identità.

Risposta text/plain: `OK|sequence|ack_command_uuid` seguito da newline e `NONE` oppure `COMMAND|uuid|kind|symbol|side|volume_micros|ticket|stop_loss|take_profit|magic|issued_at_ms|expires_at_ms`. Massimo un comando per scambio. Un replay identico restituisce la risposta precedente; lo stesso sequence con corpo differente produce 409. Ricevute di comandi già consegnati vengono confermate anche se superseduti/rivalutati, senza riaprire i loro stati terminali. Stato di consegna committato prima della risposta HTTP.

Tutte le rotte tranne login/register richiedono sessione autenticata. Endpoint JSON: 401 non autenticato, 404 risorsa inesistente o altrui, 409 UUID già usato con payload differente, 419 CSRF/sessione scaduta, 422 validazione, 429 throttling. Limiti: login 10/min per IP e 5/min per email, registrazione 10/ora per IP, API autenticata 180/min per utente. In produzione usare cache condivisa e configurare trusted proxy esplicitamente.

## Esempio: apertura e chiusura
```json
{
  "event_id": "98782e90-01d3-444a-b04f-3e588e700d1d",
  "master_account_id": 1,
  "position_ref": "master-position-123",
  "kind": "open",
  "symbol": "EURUSD",
  "side": "buy",
  "volume_micros": 100000
}
```
Per il replay riusare lo stesso UUID e payload. Per chiudere: nuovo UUID, `kind=close`, stesso master/position_ref/symbol/side/volume dell'apertura master. Solo chiusure complete. Invarianti: una apertura e una chiusura per posizione master; una esecuzione per evento/regola; un follower ha al massimo un master; niente catene e cicli.

Il worker usa la configurazione corrente al momento dell'elaborazione. I destinatari sono fissati all'ingestione dell'apertura; una chiusura usa i destinatari originali e il volume follower aperto. Cambiare moltiplicatore dopo l'apertura non cambia il volume da chiudere. La UI espone il volume originale master per chiudere senza inversioni del rapporto o arrotondamenti.

## Contratto dei futuri connettori
Non implementato come endpoint pubblico. Introdurre ingress autenticato per account e capability, snapshot e sequence; ingress non deve fidarsi di user_id inviato dall'agent. Il gateway riceve comandi normalizzati con execution_id stabile, follower account, simbolo risolto, volume in unità broker, tipo azione e position mapping. Restituisce accepted/filled/rejected/unknown e identificativi broker. Un timeout è unknown, non rejected; riconciliare prima di riprovare. La transazione DB non deve rimanere aperta durante chiamate broker.
