=== Raffaello Identity ===
Contributors: grupporaffaello
Tags: oidc, openid-connect, identity, sso, login
Requires at least: 5.8
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.8.10
License: GPLv2 or later

Integrazione OIDC con GruppoRaffaello.Identity — login, profilo utente, ruoli e claim configurabili.

== Descrizione ==

Plugin WordPress per l'integrazione SSO con il server GruppoRaffaello.Identity tramite OpenID Connect (Authorization Code Flow).

Funzionalità:
* Login SSO con il server Identity Raffaello
* Mappatura automatica dei profili (Studente, Docente, Concessionario; Utente riceve il ruolo di default) → ruoli WordPress
* Claim e scope configurabili dall'admin WordPress
* Pagina profilo utente frontend con dati Identity
* Auto-registrazione utenti al primo login
* Logout federato
* wp-login.php resta il login locale di WordPress (per gli amministratori)

== Configurazione ==

1. Attivare il plugin in WordPress
2. Andare su Impostazioni → Raffaello Identity
3. Configurare:
   - **Issuer URL**: `https://account.raffaellolibri.it` (produzione) o `https://account-dev.raffaellolibri.it` (sviluppo)
   - **Client ID**: `raffaelloScuolaClient`
   - **Client Secret**: il secret configurato nel server Identity
   - **Scope**: `openid email profile offline_access roles`
4. Configurare il redirect_uri nel server Identity con il valore mostrato nella pagina impostazioni
5. Configurare la mappatura ruoli Identity → WordPress
6. Per ricevere le cancellazioni da Identity: definire in wp-config.php `define('RI_WEBHOOK_KEY', '...');` (chiave alfanumerica lunga) e configurare su Identity, in `Webhooks:DeletedUtente`, l'URL mostrato nella pagina impostazioni con la stessa chiave

== Shortcode ==

Shortcode che restituiscono HTML (pulsante o blocco completo):

* `[ri_login]` — Pulsante di login OIDC (visibile solo se non autenticato)
* `[ri_logout]` — Pulsante di logout federato (visibile solo se autenticato)
* `[ri_login_form]` — Form di login completo con card
* `[ri_profilo]` — Pagina profilo utente completa
* `[ri_user_menu]` — Menu utente con dropdown (login / profilo / logout)

Shortcode che restituiscono SOLO l'URL (utili per costruttori visuali come YooTheme/Elementor):

* `[ri_login_url]` — URL per avviare il login OIDC
* `[ri_logout_url]` — URL del logout federato
* `[ri_account_url]` — URL della pagina Profilo sul server Identity (con returnUrl al sito corrente)
  * Attributo opzionale: `return_to="https://..."` per un URL di ritorno personalizzato

Attributi opzionali per `[ri_login]`:
* `text` — Testo del pulsante (default: "Accedi con Raffaello")
* `class` — Classe CSS aggiuntiva

== Placeholder nei menu WordPress ==

Puoi inserire voci di menu con i seguenti URL speciali; il plugin li sostituisce a runtime con gli URL reali e nasconde la voce se non applicabile allo stato di login:

* `#ri-login` — Voce visibile solo agli utenti non loggati
* `#ri-logout` — Voce visibile solo agli utenti loggati
* `#ri-account` — Voce visibile solo agli utenti loggati, punta al profilo su Identity

== Helper PHP ==

* `ri_login_url()` — string
* `ri_logout_url()` — string
* `ri_account_url(?string $return_to = null)` — string

Esempio pagina profilo:
```
[ri_profilo]
```

Esempio pagina login:
```
[ri_login_form]
```

== Hook disponibili ==

* `ri_user_synced` (action) — Chiamato dopo la sincronizzazione dell'utente. Parametri: `$user_id`, `$userinfo`, `$tokens`

== Changelog ==

= 1.8.10 =
* I token di accesso non compaiono più nel registro attività (per esempio WP Activity Log) né nei dati dei clienti dell'API REST e dei webhook di WooCommerce. Con l'aggiornamento i token già salvati vengono spostati senza scollegare nessuno; le voci già registrate restano nel registro.

= 1.8.9 =
* Gli errori di accesso sono spiegati con una frase in italiano, sempre con il link per riprovare: email da confermare, autorizzazione rifiutata, richiesta scaduta o problema temporaneo. Codici e descrizioni tecniche di Identity e di WordPress restano solo nel log.
* Chi non è ammesso dal sito (registrazione automatica spenta o filtri `ri_user_login_test` e `ri_user_creation_test`) legge solo il motivo, con stato 403 invece di 500.

= 1.8.8 =
* I campi di Identity nel profilo utente sono di sola lettura anche al salvataggio.
* I contenuti riservati a un ruolo seguono la stessa regola di accesso in tutto il sito, non solo nella loro pagina.
* Chi non ha il ruolo richiesto non trova più i contenuti riservati nella ricerca del sito.

= 1.8.7 =
* "Dettagli account" riconosce un altro utente anche quando Identity deve prima chiedergli qualcosa, come la conferma della scuola: la domanda viene ripetuta con le pagine di Identity invece di lasciare aperta la sessione di prima.
* Se nel frattempo in un'altra scheda la sessione del sito è cambiata, la risposta del controllo viene ignorata e chi è appena entrato non viene fatto uscire.
* Chi rientra da "Il mio account" o dal checkout dopo una sessione terminata non vede più l'invito ad accedere di nuovo.
* `ri_account_url()` passa dallo stesso controllo dei menu e degli shortcode, invece di aprire direttamente Identity.
* Il test della configurazione funziona anche con PHP 7.4 e WordPress 5.8.
* Impostazioni: "Ricontrollo sessione" dice quando si chiude la sessione di un account che non può più accedere.

= 1.8.6 =
* "Dettagli account" controlla che su Identity ci sia lo stesso utente del sito: su un computer condiviso la sessione di chi non è uscito viene chiusa invece di restare a chi è entrato dopo.
* L'email di fatturazione WooCommerce scelta dal cliente non viene più sostituita al login; segue l'email dell'account solo quando è vuota o le è uguale.
* Il client secret definito in `wp-config.php` non compare più nella pagina delle impostazioni e non viene più copiato nel database quando si salva; una copia già salvata viene tolta al primo salvataggio.
* Impostazioni: la descrizione di "Ricontrollo sessione" dice cosa chiude davvero la sessione. Il logout fatto su Identity non la chiude.

= 1.8.5 =
* Accesso conforme a OpenID Connect: ogni richiesta usa PKCE (S256) e un nonce, quindi un codice di accesso vale solo nel browser che lo ha chiesto; l'`id_token` viene controllato (issuer, client, scadenza, nonce) e deve riguardare lo stesso utente del profilo. Con questa versione su Identity si può rendere PKCE obbligatorio per il client del sito.
* Il rinnovo scarta una risposta che non è valida o che riguarda un altro utente; la sessione resta aperta.
* Test di connessione: il 401 di userinfo è indicato come esito previsto, un errore del server non passa più per "credenziali valide" e un issuer diverso da quello configurato viene segnalato.

= 1.8.4 =
* Checkout WooCommerce: chi non è loggato va al login Identity e torna alla stessa pagina con il suo carrello; prima il messaggio di WooCommerce mostrava il link come testo. Vale anche per "Il mio account" e per i link di pagamento di un ordine; gli ordini senza cliente restano accessibili senza login.
* Con "Sostituisci login WooCommerce" attivo la registrazione e il login di WooCommerce sono spenti anche al checkout e i clienti non entrano più con la password del sito; chi ha `edit_posts` continua a usare wp-login.php. Le impostazioni salvate non cambiano: spegnendo l'opzione o il plugin tornano come prima.
* Il controllo della sessione gira solo sul caricamento di una pagina, mai su pagamenti, REST, ajax o checkout: una sessione chiusa su Identity non interrompe più un ordine.
* Un rinnovo rimasto a metà per un errore di rete non fa più uscire l'utente.
* Gli errori di accesso mostrano una pagina con il link per riprovare, non più una riga di testo.
* Nuovi utenti: lo username segue le regole di WordPress; un indirizzo con "+" o un apostrofo dava errore al primo accesso.
* I gestori del negozio possono ancora modificare i clienti che hanno ricevuto un ruolo dal plugin.
* Avviso in amministrazione quando la scheda "Comunicazione" di AutomateWoo è attiva.
* Log: fino a 20.000 eventi invece di 500.

= 1.8.3 =
* La pagina di recesso di WooCommerce resta accessibile senza login.

= 1.8.2 =
* Il login non fa ripubblicare a Mailchimp for WooCommerce l'iscrizione e i consensi del negozio.

= 1.8.1 =
* Fix: "Verifica state CSRF fallita" dopo un login riuscito (Indietro, refresh o doppio invio sul callback) e con due schede di login aperte. Ogni richiesta di autorizzazione ha ora il suo cookie (legato al browser, 30 minuti, solo per admin-ajax) al posto dell'unico state nella sessione PHP; il plugin non apre più sessioni PHP, quindi spariscono PHPSESSID e gli header anti-cache su ogni pagina. Un callback ripetuto dopo l'accesso porta alla pagina post-login; senza accesso mostra il link per riprovare.
* Gli errori rimandati da Identity contano solo per una richiesta avviata dal browser: un link di terzi non può più sloggare l'utente tramite il check prompt=none.
* Tolto il nonce, mai verificato. Le funzioni globali ri_generate_state, ri_verify_state, ri_generate_nonce e ri_verify_nonce non esistono più.

= 1.8.0 =
* Email allineata a Identity a ogni accesso: l'email dell'utente WordPress e quella di fatturazione WooCommerce seguono il profilo Identity, senza la notifica di WordPress al vecchio indirizzo. Se l'indirizzo è ancora usato da un altro account WordPress, l'email dell'account resta com'è (quella di fatturazione si allinea comunque) e il conflitto finisce nel log.
* Collegamento per email: un account WordPress già collegato a un altro account Identity non viene più ricollegato; l'accesso è rifiutato (403) con un messaggio che rimanda al nuovo "Contatto assistenza". Il collegamento automatico per email si può disattivare per sito: in quel caso chi ha un'email già usata sul sito riceve lo stesso messaggio.
* Cancellazione da Identity: endpoint REST `raffaello-identity/v1/utente-eliminato` per il webhook `DeletedUtente`, protetto dalla costante `RI_WEBHOOK_KEY`. L'utente WordPress viene eliminato (gli ordini WooCommerce restano come ordini ospite); chi ha `edit_posts` viene solo scollegato e perde i dati e i ruoli presi da Identity.
* L'avatar copiato da Identity viene cancellato insieme all'utente WordPress.
* Profili: il plugin conosce i quattro profili di Identity (Studente, Docente, Concessionario, Utente); nuovo ruolo `concessionario` mappato di default, Utente riceve il ruolo di default. Il plugin ricorda i ruoli che assegna, così un cambio di mappatura toglie quelli vecchi.
* Aggiornamento del database: dopo un aggiornamento automatico il plugin crea i ruoli mancanti, aggiunge la mappatura di Concessionario, cancella gli `id_token` salvati e ricalcola a lotti (WP-Cron, ripresa automatica se un giro si interrompe) i ruoli degli utenti già collegati; lo stesso ricalcolo riparte da capo quando si cambia la mappatura nelle impostazioni.
* Logout: il logout federato manda a Identity il `client_id` invece dell'`id_token`, così l'URL resta corto e non servono più i buffer nginx ampliati (tolta la tab "Requisiti Server"). L'"Esci" di My Account WooCommerce passa dal logout federato invece del logout solo locale, che rimandava subito al login di Identity.
* My Account WooCommerce: "Dettagli account" porta al profilo su Identity, dove si gestiscono dati e password; anche l'accesso diretto agli endpoint di logout e dettagli account viene deviato. Dopo "Esci" dal profilo Identity si atterra sulla home del sito.
* Icona del menu admin ridisegnata con sole forme piene: WordPress la ricolorava riempiendo l'interno della R.
* Comprende la correzione della 1.7.2, mai rilasciata.

= 1.7.2 =
* Fix: l'avviso "sessione terminata" ora compare davvero dopo il logout automatico. Il flag veniva perso nel flusso admin-ajax del check prompt=none e il banner PHP non funzionava su pagine in cache: ora il flag e' propagato esplicitamente e il banner e' renderizzato via JavaScript (cache-safe), con testo personalizzabile via filtro ri_session_ended_message.

= 1.7.1 =
* Nessuna modifica funzionale: release di verifica del canale di aggiornamento automatico (release GitHub con asset zip + metadati update-checker).

= 1.7.0 =
* Sincronizzazione del logout WP ↔ Identity: se l'utente si slogga da Identity, WordPress lo disconnette al primo controllo (guard `prompt=none` sul profilo), evitando lo stato bloccato "loggato su WP / sloggato su Identity".
* Avviso "sessione terminata": quando la disconnessione è automatica, l'utente vede un messaggio esplicativo invece di essere sloggato in silenzio (personalizzabile via filtro `ri_session_ended_message`).
* Parametri di sessione (ricontrollo/timeout) configurabili dalle impostazioni del plugin.

= 1.6.5 =
* Fix definitivo CSRF: nuovo endpoint `ri_start_login` che genera state/nonce al click (non al render). Rende gli URL di login safe-to-cache e compatibili con WP Rocket, W3 Total Cache, Cloudflare, opcache, ecc.
* `getAuthorizationUrl()` ora restituisce l'URL proxy admin-ajax, non più l'URL diretto Identity

= 1.6.4 =
* Fix critico CSRF: memoizzazione dell'authorize URL per request. Con i nuovi hook introdotti in 1.6.2-1.6.3 `getAuthorizationUrl()` poteva essere chiamato più volte per pagina e rigenerava lo state in sessione ad ogni invocazione, provocando "Verifica state CSRF fallita" al callback.

= 1.6.3 =
* Nuovo endpoint `ri_local_logout`: sincronizza il logout WP quando l'utente clicca "Esci" dall'header Identity (senza loop con /connect/logout)
* L'URL di Manage Identity ora include il parametro `logoutUrl` usato da Identity per chiudere anche la sessione WP dopo il sign-out

= 1.6.2 =
* Nuovo placeholder menu state-aware `#ri-user`: una sola voce menu gestisce login/logout e profilo in base allo stato dell'utente
* Etichette menu configurabili in Impostazioni (loggato / non loggato) con supporto HTML per icone e placeholder `{name}`
* Campo display name configurabile (nome, cognome, nome+cognome, display_name, username, email)
* Shortcode `[ri_user_name]` e helper PHP `ri_user_display_name()`
* Hook fallback `nav_menu_link_attributes` e `walker_nav_menu_start_el` per compatibilità con walker custom (YooTheme Navbar e simili)
* Nuova tab "Requisiti Server" con istruzioni nginx per prevenire 502 al logout OIDC

= 1.5.0 =
* Nuovi shortcode URL-only: `[ri_login_url]`, `[ri_logout_url]`, `[ri_account_url]`
* Nuovi placeholder menu: `#ri-login`, `#ri-logout`, `#ri-account`
* Helper PHP `ri_login_url()`, `ri_logout_url()`, `ri_account_url()`
* Il link "Il mio profilo" punta di default alla pagina Manage su Identity (con returnUrl)

= 1.4.0 =
* Gestione ruolo "sostegno" e mapping claim

= 1.0.0 =
* Prima release
* Login OIDC con Authorization Code Flow
* Mappatura ruoli Identity → WordPress
* Pagina profilo frontend
* Pannello admin per configurazione scope, claim e ruoli
