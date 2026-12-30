<?php

namespace RaffaelloIdentity;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Client OIDC: gestisce Authorization Code Flow con il server Identity.
 */
class OidcClient {
    /** Backoff dopo un errore di refresh transitorio (Identity irraggiungibile): evita di
     *  ritentare la chiamata bloccante ad ogni page load.
     *  L'intervallo di ricontrollo sessione e il timeout di refresh sono invece configurabili
     *  dalle impostazioni (Settings::getSessionRecheckSeconds/getRefreshTimeoutSeconds). */
    private const REFRESH_RETRY_BACKOFF_SECONDS = 120;

    /** What the user reads for an error of Identity, by its code. The descriptions are for developers: they go to the log. */
    private const IDENTITY_ERROR_MESSAGES = [
        'access_denied'   => "Non hai autorizzato il sito ad accedere ai tuoi dati, quindi l'accesso non è stato completato.",
        // Identity answers this for an email still to be confirmed, but also for a malformed request.
        'invalid_request' => "Non è stato possibile completare l'accesso. Se non hai ancora confermato il tuo indirizzo email, apri il link che ti abbiamo inviato e poi accedi di nuovo. Se succede ancora, contatta l'assistenza.",
        'invalid_grant'   => 'La richiesta di accesso è scaduta prima di essere completata.',
    ];

    /**
     * User meta of the Identity session. The leading underscore makes them protected: activity logs
     * skip them, so token values are not written to a log.
     */
    public const SESSION_META = [
        '_ri_access_token',
        '_ri_refresh_token',
        '_ri_token_expires_at',
        '_ri_refresh_expires_at',
        '_ri_next_check',
        '_ri_refresh_retry_after',
    ];

    private Settings $settings;

    public function __construct(Settings $settings) {
        $this->settings = $settings;
    }

    public function init(): void {
        // Callback OIDC via admin-ajax (compatibile con il redirect_uri già configurato sul server)
        add_action('wp_ajax_nopriv_openid-connect-authorize', [$this, 'handleCallback']);
        add_action('wp_ajax_openid-connect-authorize', [$this, 'handleCallback']);

        // Entrypoint di login via admin-ajax: genera lo state al MOMENTO del click
        // (non al render della pagina). Così l'URL nei menu è statico e safe-to-cache:
        // WP cache plugins possono cachare la home senza invalidare il CSRF state, e
        // chiamate multiple allo stesso URL producono ogni volta uno state fresco,
        // ciascuno con il suo cookie.
        add_action('wp_ajax_nopriv_ri_start_login', [$this, 'handleStartLogin']);
        add_action('wp_ajax_ri_start_login', [$this, 'handleStartLogin']);

        // Logout
        add_action('wp_ajax_ri_logout', [$this, 'handleLogout']);
        add_action('wp_ajax_nopriv_ri_logout', [$this, 'handleLogout']);

        // Logout locale (senza federated). Usato quando l'utente clicca "Esci" dall'header
        // di Identity: Identity fa sign-out locale e rimanda a questo endpoint che chiude
        // solo la sessione WP e redirige a home (o al return_to passato). Evita il loop
        // Identity→WP→Identity del logout federato quando l'utente è già sloggato da Identity.
        add_action('wp_ajax_ri_local_logout', [$this, 'handleLocalLogout']);
        add_action('wp_ajax_nopriv_ri_local_logout', [$this, 'handleLocalLogout']);

        // Entrypoint "profilo": verifica silenziosa (prompt=none) della sessione Identity
        // prima di reindirizzare al profilo. Se Identity non riconosce più l'utente, slogga
        // WP e manda al login — evita lo stato bloccato "WP loggato / Identity sloggato".
        add_action('wp_ajax_ri_account', [$this, 'handleAccountRedirect']);
        add_action('wp_ajax_nopriv_ri_account', [$this, 'handleAccountRedirect']);

        // Token refresh automatico per utenti loggati. Page views only: wc-ajax, wc-api and REST requests
        // end before this priority, and a forced logout there would lose an order or a payment.
        add_action('template_redirect', [$this, 'ensureTokensFresh'], 1);
        add_action('admin_init', [$this, 'ensureTokensFresh']);

        // Sovrascrive l'avatar Gravatar con quello dal server Identity
        add_filter('get_avatar_url', [$this, 'filterAvatarUrl'], 10, 3);

        // Per gli utenti OIDC, tutti i link di logout (WooCommerce, WP, ecc.)
        // devono passare dal logout federato sul server Identity
        add_filter('logout_url', [$this, 'filterLogoutUrl'], 10, 2);

        add_action('delete_user', [$this, 'deleteAvatar']);

        add_filter('woocommerce_data_store_wp_user_read_meta', [$this, 'hideSessionMeta']);
    }

    /**
     * URL di "avvio login" da mettere nei menu/button/shortcode.
     *
     * NON è l'URL diretto di Identity con lo state nel query string. Restituisce
     * un endpoint WP (admin-ajax) che al click genera lo state e redirige a Identity.
     *
     * Motivo: se mettessimo lo state direttamente in questo URL, il plugin genererebbe
     * lo state al RENDER della pagina. Una pagina cachata da WP/Cloudflare servirebbe
     * lo stesso URL (quindi lo stesso state) a utenti diversi senza eseguire PHP, ma il
     * cookie che accompagna lo state è del browser che clicca: mancherebbe al callback.
     *
     * Con l'endpoint proxy invece: URL statico (safe-to-cache), PHP gira al click
     * (mai cachato, è admin-ajax), state e cookie nascono insieme.
     *
     * @param string $return_to Pagina del sito a cui tornare (default: l'impostazione "Dopo il login").
     */
    public function getAuthorizationUrl(string $return_to = ''): string {
        $url = admin_url('admin-ajax.php?action=ri_start_login');
        return $return_to === '' ? $url : add_query_arg('return_to', rawurlencode($return_to), $url);
    }

    /**
     * Handler of the ri_start_login endpoint: starts the authorization request and sends the
     * browser to Identity.
     */
    public function handleStartLogin(): void {
        $return_to = wp_validate_redirect(esc_url_raw(wp_unslash($_GET['return_to'] ?? '')));

        $params = [
            'response_type' => 'code',
            'client_id'     => $this->settings->get('client_id'),
            'redirect_uri'  => $this->settings->getCallbackUrl(),
            'scope'         => $this->settings->getScopes(),
        ] + ri_start_oidc_request('login', $return_to);

        $url = $this->settings->getAuthorizationEndpoint() . '?' . http_build_query($params);

        Logger::info('auth_redirect', 'Avvio login: redirect a Identity', [
            'client_id'    => $params['client_id'],
            'redirect_uri' => $params['redirect_uri'],
            'scope'        => $params['scope'],
            'issuer'       => $this->settings->getIssuer(),
        ]);

        wp_redirect($url);
        exit;
    }

    /**
     * Entrypoint "profilo": prima di mandare l'utente alla pagina profilo su Identity,
     * verifica in modo silenzioso (prompt=none) che la sessione Identity sia ancora attiva.
     *
     * - Utente non loggato su WP → login.
     * - Utente non OIDC → profilo WP standard.
     * - Utente OIDC → redirect a /connect/authorize con prompt=none: Identity NON mostra
     *   alcuna UI, risponde con un code se la sessione è viva o con error=login_required se
     *   l'utente si è sloggato da Identity. La risposta torna al callback normale, che
     *   dall'intento salvato con la richiesta la dirotta su handleAccountCheckCallback, dove
     *   il code dice anche se su Identity c'è lo stesso utente.
     */
    public function handleAccountRedirect(): void {
        $user_id = get_current_user_id();

        if (!$user_id) {
            wp_redirect($this->getAuthorizationUrl());
            exit;
        }

        $sub = get_user_meta($user_id, 'ri_oidc_sub', true);
        if (empty($sub)) {
            // Non è un utente OIDC: mandiamo al profilo WP standard.
            wp_safe_redirect(admin_url('profile.php'));
            exit;
        }

        // Where to land after the check (a local WP URL): kept with the request, read at the callback.
        $return_to = wp_validate_redirect(esc_url_raw(wp_unslash($_GET['return_to'] ?? '')), home_url('/'));

        Logger::info('account_check_start', 'Verifica silenziosa sessione (prompt=none) prima del profilo', [
            'user_id' => $user_id,
        ]);
        $this->redirectToAccountCheck('account', $return_to, ['prompt' => 'none']);
    }

    /**
     * Asks Identity who is signed in there. The answer goes to handleAccountCheckCallback.
     */
    private function redirectToAccountCheck(string $intent, string $return_to, array $extra_params = []): void {
        $params = [
            'response_type' => 'code',
            'client_id'     => $this->settings->get('client_id'),
            'redirect_uri'  => $this->settings->getCallbackUrl(),
            'scope'         => 'openid', // only who the user is: no refresh token to leave behind
        ] + $extra_params + ri_start_oidc_request($intent, $return_to);

        wp_redirect($this->settings->getAuthorizationEndpoint() . '?' . http_build_query($params));
        exit;
    }

    /**
     * Gestisce la risposta del check avviato da handleAccountRedirect.
     *
     * - error=login_required → l'utente si è sloggato da Identity: chiudiamo anche la
     *   sessione WP e lo mandiamo al login (niente stato bloccato).
     * - code di un altro utente (computer condiviso) → la sessione WP non è di chi è davanti
     *   allo schermo: la chiudiamo allo stesso modo.
     * - code dello stesso utente → procediamo al profilo Identity.
     * - altri errori alla domanda silenziosa (es. interaction_required: scuola da confermare,
     *   profilo da completare) → la ripetiamo senza prompt=none, così Identity mostra le sue
     *   pagine e poi dice chi è l'utente.
     * - errore anche lì, o code che non si riesce a verificare → non intrappoliamo: mandiamo
     *   al profilo Identity.
     */
    private function handleAccountCheckCallback(array $request): void {
        $user_id = get_current_user_id();
        $return_to = $request['return_to'] ?? home_url('/');

        // Another tab signed the user out, or someone else in: the answer is about a session that is gone.
        if (($request['user_id'] ?? null) !== $user_id) {
            wp_safe_redirect($return_to);
            exit;
        }

        if (isset($_GET['error'])) {
            $error = sanitize_text_field($_GET['error']);

            // login_required = nessuna sessione utente su Identity → l'utente è sloggato lì.
            if ($error === 'login_required') {
                Logger::info('account_check_logged_out', "Sessione Identity assente (prompt=none) — logout WP per utente #$user_id", [
                    'user_id' => $user_id,
                ]);
                $this->endCheckedSession($user_id, $return_to);
            }

            // Asked again once: a second error goes on to the profile.
            if ($request['intent'] === 'account') {
                Logger::info('account_check_interactive', "Check sessione: '$error' — domanda ripetuta in modo interattivo", [
                    'user_id' => $user_id,
                ]);
                $this->redirectToAccountCheck('account_interactive', $return_to);
            }

            Logger::warning('account_check_error', "Check sessione: errore '$error' — redirect al profilo", [
                'user_id' => $user_id,
            ]);
            wp_redirect($this->settings->getIdentityAccountUrl($return_to));
            exit;
        }

        $tokens = $this->exchangeCode(sanitize_text_field($_GET['code'] ?? ''), $request['code_verifier']);
        $sub = is_wp_error($tokens)
            ? null
            : $this->getIdTokenSub($tokens['id_token'] ?? '', ri_oidc_nonce($request['code_verifier']));

        if ($sub === null) {
            Logger::warning('account_check_unverified', "Check sessione: utente Identity non verificabile per utente #$user_id — sessione mantenuta");
        } elseif ($sub !== get_user_meta($user_id, 'ri_oidc_sub', true)) {
            Logger::warning('account_check_other_user', "Su Identity c'è un altro utente — logout WP per utente #$user_id", [
                'user_id'      => $user_id,
                'identity_sub' => $sub,
            ]);
            $this->endCheckedSession($user_id, $return_to);
        } else {
            Logger::debug('account_check_ok', "Sessione Identity valida — redirect al profilo per utente #$user_id");
        }

        wp_redirect($this->settings->getIdentityAccountUrl($return_to));
        exit;
    }

    /**
     * The check says the WP session has to end. Its callback comes through admin-ajax, where
     * forceLogout does not redirect: the flag for the "session ended" notice is added here.
     */
    private function endCheckedSession(int $user_id, string $return_to): void {
        do_action('ri_session_expired', $user_id);
        $this->forceLogout($user_id);
        wp_safe_redirect(add_query_arg('ri_session_ended', '1', $return_to));
        exit;
    }

    /**
     * Gestisce il callback dal server Identity dopo l'autenticazione.
     */
    public function handleCallback(): void {
        Logger::info('callback_received', 'Callback ricevuto dal server Identity', [
            'has_code'  => isset($_GET['code']),
            'has_state' => isset($_GET['state']),
            'has_error' => isset($_GET['error']),
        ]);

        // admin-ajax would print the bare text of the errors below, with no way back to the login.
        add_filter('wp_die_ajax_handler', fn() => [$this, 'dieWithLoginLink']);

        // The request this browser started, taken back with its state. Without it nothing in
        // the callback is acted on, errors included: no code is exchanged for a request that is
        // not ours or that already served.
        $request = ri_consume_oidc_request(sanitize_text_field(wp_unslash($_GET['state'] ?? '')));
        if ($request === null) {
            $this->handleCallbackWithoutRequest();
            return;
        }

        // Check della sessione avviato da ri_account: non è un login, va gestito a parte per non
        // intrappolare l'utente e per non rifare la sync completa.
        if ($request['intent'] !== 'login') {
            $this->handleAccountCheckCallback($request);
            return;
        }

        // Verifica errori dal server Identity
        if (isset($_GET['error'])) {
            $error = sanitize_text_field($_GET['error']);
            $desc = sanitize_text_field($_GET['error_description'] ?? '');

            Logger::error('auth_error', "Errore dal server Identity: $error", [
                'error'             => $error,
                'error_description' => $desc,
            ]);

            $this->dieWithLoginError(403, $error);
        }

        $code = sanitize_text_field($_GET['code'] ?? '');
        if ($code === '') {
            Logger::error('callback_invalid', 'Code mancante nel callback');
            $this->dieWithLoginError(400);
        }

        // Scambia il code per i token
        Logger::info('token_exchange_start', 'Inizio scambio authorization code per token', [
            'token_endpoint' => $this->settings->getTokenEndpoint(),
        ]);

        $tokens = $this->exchangeCode($code, $request['code_verifier']);
        if (is_wp_error($tokens)) {
            Logger::error('token_exchange_failed', 'Scambio code fallito: ' . $tokens->get_error_message(), [
                'error_code'    => $tokens->get_error_code(),
                'error_message' => $tokens->get_error_message(),
            ]);
            $this->dieWithLoginError(500, $tokens->get_error_code());
        }

        Logger::info('token_exchange_ok', 'Token ricevuti con successo', [
            'has_access_token'  => !empty($tokens['access_token']),
            'has_refresh_token' => !empty($tokens['refresh_token']),
            'has_id_token'      => !empty($tokens['id_token']),
            'token_type'        => $tokens['token_type'] ?? 'N/D',
            'expires_in'        => $tokens['expires_in'] ?? 'N/D',
        ]);

        // Before the access token is used for anything.
        $sub = $this->getIdTokenSub($tokens['id_token'] ?? '', ri_oidc_nonce($request['code_verifier']));
        if ($sub === null) {
            $this->dieWithLoginError(500);
        }

        // Recupera le informazioni utente
        Logger::info('userinfo_start', 'Richiesta informazioni utente', [
            'userinfo_endpoint' => $this->settings->getUserInfoEndpoint(),
        ]);

        $userinfo = $this->getUserInfo($tokens['access_token']);
        if (is_wp_error($userinfo)) {
            Logger::error('userinfo_failed', 'Recupero userinfo fallito: ' . $userinfo->get_error_message(), [
                'error_code'    => $userinfo->get_error_code(),
                'error_message' => $userinfo->get_error_message(),
            ]);
            $this->dieWithLoginError(500);
        }

        if ($userinfo['sub'] !== $sub) {
            Logger::error('userinfo_sub_mismatch', "Il profilo ricevuto non è dell'utente dell'id_token", [
                'id_token_sub' => $sub,
                'userinfo_sub' => $userinfo['sub'],
            ]);
            $this->dieWithLoginError(500);
        }

        Logger::info('userinfo_ok', 'Informazioni utente ricevute', [
            'sub'     => $userinfo['sub'] ?? 'N/D',
            'email'   => $userinfo['email'] ?? 'N/D',
            'nome'    => $userinfo['nome'] ?? $userinfo['given_name'] ?? 'N/D',
            'cognome' => $userinfo['cognome'] ?? $userinfo['family_name'] ?? 'N/D',
            'roles'   => $userinfo['role'] ?? [],
            'profilo' => $userinfo['profilo'] ?? 'N/D',
        ]);

        // Crea o aggiorna l'utente WP
        $user_id = $this->syncUser($userinfo, $tokens);
        if (is_wp_error($user_id)) {
            // link_conflict is an expected refusal, already logged by syncUser.
            if ($user_id->get_error_code() !== 'link_conflict') {
                Logger::error('user_sync_failed', 'Sincronizzazione utente fallita: ' . $user_id->get_error_message(), [
                    'error_code'    => $user_id->get_error_code(),
                    'error_message' => $user_id->get_error_message(),
                    'email'         => $userinfo['email'] ?? 'N/D',
                ]);
            }

            // These two are faults; the other errors are refusals, with a sentence for the user.
            if (in_array($user_id->get_error_code(), ['no_email', 'create_failed'], true)) {
                $this->dieWithLoginError(500);
            }
            wp_die(esc_html($user_id->get_error_message()), 'Accesso non consentito', ['response' => 403]);
        }

        // Login WP
        wp_set_current_user($user_id);
        wp_set_auth_cookie($user_id, true);
        $user_data = get_userdata($user_id);
        do_action('wp_login', $user_data->user_login, $user_data);

        // Salva i token per eventuali usi futuri (refresh, logout)
        $this->saveTokens($user_id, $tokens);

        // Debug mode: salva la risposta userinfo completa (token, claim, timestamp)
        if ($this->settings->get('debug_mode', false)) {
            update_user_meta($user_id, 'ri_debug_userinfo', [
                'userinfo'   => $userinfo,
                'tokens_meta'=> [
                    'has_access_token'  => !empty($tokens['access_token']),
                    'has_refresh_token' => !empty($tokens['refresh_token']),
                    'has_id_token'      => !empty($tokens['id_token']),
                    'token_type'        => $tokens['token_type'] ?? null,
                    'expires_in'        => $tokens['expires_in'] ?? null,
                    'scope'             => $tokens['scope'] ?? null,
                ],
                'timestamp'  => current_time('mysql'),
                'ip'         => $_SERVER['REMOTE_ADDR'] ?? '',
            ]);
            Logger::debug('debug_userinfo_saved', "Dati debug salvati per utente #$user_id");
        }

        /**
         * Filtro: consente di modificare l'URL di redirect post-login.
         *
         * @param string   $redirect URL di redirect.
         * @param \WP_User $user     Utente WordPress appena loggato.
         */
        $redirect = apply_filters('ri_login_redirect', $request['return_to'] ?? $this->settings->get('login_redirect', home_url('/')), $user_data);

        do_action('ri_user_logged_in', $user_data, $tokens, $userinfo);

        Logger::info('login_success', "Login completato per {$user_data->user_email}", [
            'user_id'    => $user_id,
            'email'      => $user_data->user_email,
            'username'   => $user_data->user_login,
            'roles'      => $user_data->roles,
            'redirect'   => $redirect,
        ]);

        wp_safe_redirect($redirect);
        exit;
    }

    /**
     * A callback no request of this browser is waiting for: replayed after a login that went
     * through (back button, refresh), or not started here. The user who is in already goes
     * where the login leads; the others get the way back to the login, with no automatic
     * redirect, which with cookies blocked would loop.
     */
    private function handleCallbackWithoutRequest(): void {
        if (is_user_logged_in()) {
            $user = wp_get_current_user();
            Logger::info('callback_replayed', "Callback senza richiesta per l'utente #{$user->ID} già autenticato: redirect", [
                'user_id' => $user->ID,
            ]);
            wp_safe_redirect(apply_filters('ri_login_redirect', $this->settings->get('login_redirect', home_url('/')), $user));
            exit;
        }

        Logger::error('state_mismatch', 'Callback senza una richiesta avviata da questo browser: state sconosciuto o scaduto');
        wp_die(
            'La richiesta di accesso non è partita da questo browser o è scaduta.',
            'Accesso non completato',
            ['response' => 403]
        );
    }

    private function dieWithLoginError(int $status, string $identity_error = ''): void {
        wp_die(
            self::IDENTITY_ERROR_MESSAGES[$identity_error]
                ?? "Non è stato possibile completare l'accesso. Riprova tra qualche minuto: se succede ancora, contatta l'assistenza.",
            'Accesso non completato',
            ['response' => $status]
        );
    }

    public function dieWithLoginLink($message, $title = '', $args = []): void {
        _default_wp_die_handler($message, $title, wp_parse_args($args, [
            'link_url'  => $this->getAuthorizationUrl(),
            'link_text' => 'Accedi di nuovo',
        ]));
    }

    /**
     * Scambia l'authorization code per access/refresh/id token.
     */
    private function exchangeCode(string $code, string $code_verifier) {
        $request = [
            'body' => [
                'grant_type'    => 'authorization_code',
                'code'          => $code,
                'code_verifier' => $code_verifier,
                'redirect_uri'  => $this->settings->getCallbackUrl(),
                'client_id'     => $this->settings->get('client_id'),
                'client_secret' => $this->settings->get('client_secret'),
            ],
            'timeout' => 30,
        ];

        /** @see ri_alter_request */
        $request = apply_filters('ri_alter_request', $request, 'get-token');

        $response = wp_remote_post($this->settings->getTokenEndpoint(), $request);

        if (is_wp_error($response)) {
            Logger::error('token_http_error', 'Errore HTTP nella richiesta token', [
                'error_message' => $response->get_error_message(),
                'endpoint'      => $this->settings->getTokenEndpoint(),
            ]);
            return $response;
        }

        $status = wp_remote_retrieve_response_code($response);
        $raw_body = wp_remote_retrieve_body($response);
        $parsed = json_decode($raw_body, true);

        if (!$this->isTokenResponse($status, $parsed)) {
            $error = $parsed['error_description'] ?? $parsed['error'] ?? 'Risposta non valida dal server token';

            Logger::error('token_response_error', "Risposta token non valida (HTTP $status)", [
                'http_status'       => $status,
                'error'             => $parsed['error'] ?? 'N/D',
                'error_description' => $parsed['error_description'] ?? 'N/D',
                'response_body'     => empty($parsed['access_token']) ? mb_substr($raw_body, 0, 500) : '',
            ]);

            return new \WP_Error($parsed['error'] ?? 'token_error', $error);
        }

        return $parsed;
    }

    /**
     * Bearer is the only type of token this client can use (RFC 6749, 7.1).
     */
    private function isTokenResponse($status, $body): bool {
        return $status === 200 && !empty($body['access_token']) && strcasecmp($body['token_type'] ?? '', 'Bearer') === 0;
    }

    /**
     * The user an id_token is about, or null when it is not valid: issued by Identity, to this
     * client, not expired and for the request with this nonce (OpenID Connect Core, 3.1.3.7).
     * The signature is not checked: the token comes straight from the token endpoint, where the
     * specification accepts TLS in its place.
     */
    private function getIdTokenSub(string $id_token, ?string $nonce = null): ?string {
        $claims = json_decode(base64_decode(strtr(explode('.', $id_token)[1] ?? '', '-_', '+/')), true);

        $wrong = array_keys(array_filter([
            // Identity's issuer ends with a slash, which the setting drops.
            'iss'   => ($claims['iss'] ?? '') !== $this->settings->getIssuer() . '/',
            'aud'   => (array) ($claims['aud'] ?? []) !== [$this->settings->get('client_id')],
            'exp'   => (int) ($claims['exp'] ?? 0) <= time(),
            'sub'   => empty($claims['sub']),
            'nonce' => $nonce !== null && ($claims['nonce'] ?? null) !== $nonce,
        ]));

        if ($wrong) {
            Logger::error('id_token_invalid', 'Id_token rifiutato: ' . implode(', ', $wrong), [
                'iss' => $claims['iss'] ?? 'N/D',
                'aud' => $claims['aud'] ?? 'N/D',
                'exp' => $claims['exp'] ?? 'N/D',
                'sub' => $claims['sub'] ?? 'N/D',
            ]);
            return null;
        }

        return $claims['sub'];
    }

    /**
     * Recupera le informazioni utente dall'endpoint userinfo.
     */
    public function getUserInfo(string $access_token) {
        $request = [
            'headers' => [
                'Authorization' => 'Bearer ' . $access_token,
            ],
            'timeout' => 15,
        ];

        /** @see ri_alter_request */
        $request = apply_filters('ri_alter_request', $request, 'get-userinfo');

        $response = wp_remote_get($this->settings->getUserInfoEndpoint(), $request);

        if (is_wp_error($response)) {
            Logger::error('userinfo_http_error', 'Errore HTTP nella richiesta userinfo', [
                'error_message' => $response->get_error_message(),
                'endpoint'      => $this->settings->getUserInfoEndpoint(),
            ]);
            return $response;
        }

        $status = wp_remote_retrieve_response_code($response);
        $raw_body = wp_remote_retrieve_body($response);
        $parsed = json_decode($raw_body, true);

        if ($status !== 200 || empty($parsed['sub'])) {
            Logger::error('userinfo_response_error', "Risposta userinfo non valida (HTTP $status)", [
                'http_status'   => $status,
                'response_body' => mb_substr($raw_body, 0, 500),
            ]);
            return new \WP_Error('userinfo_error', 'Impossibile recuperare le informazioni utente.');
        }

        return $parsed;
    }

    /**
     * Crea o aggiorna un utente WordPress in base ai dati OIDC.
     */
    private function syncUser(array $userinfo, array $tokens) {
        $sub = sanitize_text_field($userinfo['sub']);
        $email = sanitize_email($userinfo['email'] ?? '');

        if (empty($email)) {
            Logger::error('sync_no_email', 'Email mancante nei dati OIDC', [
                'sub'      => $sub,
                'userinfo' => array_keys($userinfo),
            ]);
            return new \WP_Error('no_email', 'Email mancante nei dati del profilo.');
        }

        // Cerca utente esistente per subject ID
        $users = get_users([
            'meta_key'   => 'ri_oidc_sub',
            'meta_value' => $sub,
            'number'     => 1,
        ]);

        $user = !empty($users) ? $users[0] : null;

        if ($user) {
            Logger::debug('sync_found_by_sub', "Utente esistente trovato per subject ID", [
                'user_id' => $user->ID,
                'sub'     => $sub,
            ]);
        } elseif ($this->settings->get('email_linking')) {
            $user = get_user_by('email', $email);
            if ($user) {
                // Found by email but linked to another sub: the address belonged to another Identity account.
                $linked_sub = get_user_meta($user->ID, 'ri_oidc_sub', true);
                if ($linked_sub !== '') {
                    Logger::warning('sync_link_conflict', "Email già collegata a un altro account Identity: accesso rifiutato", [
                        'user_id'    => $user->ID,
                        'email'      => $email,
                        'sub'        => $sub,
                        'linked_sub' => $linked_sub,
                    ]);
                    return new \WP_Error('link_conflict', $this->getLinkConflictMessage());
                }

                Logger::info('sync_found_by_email', "Utente trovato per email (non per sub), collegamento in corso", [
                    'user_id' => $user->ID,
                    'email'   => $email,
                    'sub'     => $sub,
                ]);
            }
        }

        /**
         * Filtro: consente di modificare i claim utente prima della sincronizzazione.
         *
         * @param array $userinfo Dati utente dal server Identity.
         */
        $userinfo = apply_filters('ri_alter_user_claim', $userinfo);

        /**
         * Filtro: consente di bloccare il login in base ai claim (es. gruppo, ruolo).
         * Restituire false o un WP_Error per bloccare.
         *
         * @param bool  $allow    True per consentire il login.
         * @param array $userinfo Dati utente dal server Identity.
         */
        $allow_login = apply_filters('ri_user_login_test', true, $userinfo);
        if ($allow_login instanceof \WP_Error) {
            return $allow_login;
        }
        if ($allow_login === false) {
            Logger::warning('login_denied_by_filter', 'Login bloccato dal filtro ri_user_login_test', [
                'sub'   => $sub,
                'email' => $email,
            ]);
            return new \WP_Error('login_denied', 'Accesso non consentito per questo utente.');
        }

        $nome = sanitize_text_field($userinfo['nome'] ?? $userinfo['given_name'] ?? '');
        $cognome = sanitize_text_field($userinfo['cognome'] ?? $userinfo['family_name'] ?? '');

        if ($user) {
            // Aggiorna utente esistente
            $update_data = ['ID' => $user->ID];

            if (!empty($nome)) {
                $update_data['first_name'] = $nome;
            }
            if (!empty($cognome)) {
                $update_data['last_name'] = $cognome;
            }
            $update_data['display_name'] = trim("$nome $cognome") ?: $user->display_name;

            // WordPress would mail the old address, which may belong to someone else by now.
            $no_email_change_mail = static fn() => false;

            // The email comes from Identity, unless another WP account still holds that address.
            if (strcasecmp($email, $user->user_email) !== 0) {
                $owner_id = email_exists($email);
                if ($owner_id) {
                    Logger::warning('sync_email_conflict', "Email di Identity già usata dall'utente WP #$owner_id: email non aggiornata", [
                        'user_id'  => $user->ID,
                        'email'    => $email,
                        'owner_id' => $owner_id,
                    ]);
                } else {
                    $update_data['user_email'] = $email;
                    add_filter('send_email_change_email', $no_email_change_mail, PHP_INT_MAX);
                }
            }

            // Written only when something changed: every write fires profile_update for all its listeners.
            $changed = array_filter(
                $update_data,
                static fn($value, $field) => $field !== 'ID' && (string) $value !== (string) $user->$field,
                ARRAY_FILTER_USE_BOTH
            );
            $result = $changed
                ? $this->withoutMailchimpUserSync(static fn() => wp_update_user(['ID' => $user->ID] + $changed))
                : $user->ID;
            remove_filter('send_email_change_email', $no_email_change_mail, PHP_INT_MAX);
            $user_id = $user->ID;

            if (is_wp_error($result)) {
                Logger::warning('sync_update_failed', 'Aggiornamento utente fallito: ' . $result->get_error_message(), [
                    'user_id' => $user_id,
                    'email'   => $email,
                ]);
            } elseif ($changed) {
                Logger::info('sync_user_updated', "Utente aggiornato", [
                    'user_id' => $user_id,
                    'email'   => $email,
                ]);
            }
        } else {
            // Reachable with email linking off: an account with this address exists but may not be linked.
            $owner_id = email_exists($email);
            if ($owner_id) {
                Logger::warning('sync_email_in_use', "Email già usata dall'utente WP #$owner_id e collegamento per email spento: accesso rifiutato", [
                    'user_id' => $owner_id,
                    'email'   => $email,
                    'sub'     => $sub,
                ]);
                return new \WP_Error('link_conflict', $this->getLinkConflictMessage());
            }

            // Auto-registrazione
            if (!$this->settings->get('auto_register')) {
                Logger::warning('sync_auto_register_disabled', "Tentativo di auto-registrazione bloccato (disabilitata)", [
                    'email' => $email,
                    'sub'   => $sub,
                ]);
                return new \WP_Error('no_auto_register', "Il tuo account non è abilitato su questo sito: contatta l'assistenza.");
            }

            /**
             * Filtro: consente di bloccare la creazione di nuovi utenti in base ai claim.
             * Restituire false o un WP_Error per bloccare.
             *
             * @param bool  $allow    True per consentire la creazione.
             * @param array $userinfo Dati utente dal server Identity.
             */
            $allow_create = apply_filters('ri_user_creation_test', true, $userinfo);
            if ($allow_create instanceof \WP_Error) {
                return $allow_create;
            }
            if ($allow_create === false) {
                Logger::warning('creation_denied_by_filter', 'Creazione utente bloccata dal filtro ri_user_creation_test', [
                    'sub'   => $sub,
                    'email' => $email,
                ]);
                return new \WP_Error('creation_denied', "Il tuo account non è abilitato su questo sito: contatta l'assistenza.");
            }

            // As strict and as short as wp_insert_user wants it, or username_exists would check another name.
            $username = mb_substr(sanitize_user(explode('@', $email)[0], true), 0, 50);
            $base_username = $username;
            $counter = 1;
            while (username_exists($username)) {
                $username = $base_username . $counter;
                $counter++;
            }

            $default_role = get_role('customer') ? 'customer' : 'subscriber';

            $user_data = [
                'user_login'   => $username,
                'user_email'   => $email,
                'user_pass'    => wp_generate_password(32, true),
                'first_name'   => $nome,
                'last_name'    => $cognome,
                'display_name' => trim("$nome $cognome") ?: $username,
                'role'         => $default_role,
            ];

            /**
             * Filtro: consente di modificare i dati utente WordPress prima della creazione.
             *
             * @param array $user_data Dati per wp_insert_user().
             * @param array $userinfo  Claim OIDC originali.
             */
            $user_data = apply_filters('ri_alter_user_data', $user_data, $userinfo);

            $user_id = $this->withoutMailchimpUserSync(static fn() => wp_insert_user($user_data));

            if (is_wp_error($user_id)) {
                Logger::error('sync_create_failed', "Creazione utente WP fallita", [
                    'email'         => $email,
                    'username'      => $username,
                    'error_code'    => $user_id->get_error_code(),
                    'error_message' => $user_id->get_error_message(),
                ]);
                return new \WP_Error('create_failed', $user_id->get_error_message());
            }

            Logger::info('sync_user_created', "Nuovo utente WordPress creato", [
                'user_id'  => $user_id,
                'email'    => $email,
                'username' => $username,
            ]);
        }

        // Salva subject ID e claim
        update_user_meta($user_id, 'ri_oidc_sub', $sub);
        update_user_meta($user_id, 'ri_oidc_userinfo', $userinfo);

        // WooCommerce prefills the checkout and sends the order mails to this address: it follows
        // the account, unless the customer chose another one. $user still holds the old email.
        $billing_email = (string) get_user_meta($user_id, 'billing_email', true);
        if ($billing_email === '' || ($user && strcasecmp($billing_email, $user->user_email) === 0)) {
            update_user_meta($user_id, 'billing_email', get_userdata($user_id)->user_email);
        }

        // Scarica e salva l'avatar dal server Identity
        $this->syncAvatar($user_id, $userinfo);

        // Salva claim extra configurati
        foreach ($this->settings->getExtraClaims() as $claim) {
            if (isset($userinfo[$claim])) {
                update_user_meta($user_id, 'ri_claim_' . sanitize_key($claim), sanitize_text_field($userinfo[$claim]));
            }
        }

        // Mappa i ruoli
        Logger::info('roles_mapped', "Ruoli mappati per utente #$user_id", [
            'user_id'        => $user_id,
            'oidc_roles'     => $userinfo['role'] ?? [],
            'profilo'        => $userinfo['profilo'] ?? '',
            'mapped'         => $this->mapRoles($user_id, $userinfo),
            'wp_roles_final' => get_userdata($user_id)->roles,
        ]);

        do_action('ri_user_synced', $user_id, $userinfo, $tokens);

        return $user_id;
    }

    /**
     * Writes the WordPress user without the user sync of Mailchimp for WooCommerce, which listens to
     * profile_update and user_register in admin context, admin-ajax included: it would send Mailchimp
     * its own subscription flag and GDPR fields, older than the consents managed by Identity.
     */
    private function withoutMailchimpUserSync(callable $write) {
        if (!is_callable(['MailChimp_Service', 'instance'])) {
            return $write();
        }

        $service = \MailChimp_Service::instance();
        $detached = [];
        // Accepted arguments as Mailchimp for WooCommerce registers them.
        foreach ([['profile_update', 'handleUserUpdated', 2], ['user_register', 'handleUserRegistration', 1]] as [$hook, $method, $args]) {
            $priority = has_action($hook, [$service, $method]);
            if ($priority !== false) {
                remove_action($hook, [$service, $method], $priority);
                $detached[] = [$hook, $method, $priority, $args];
            }
        }

        try {
            return $write();
        } finally {
            foreach ($detached as [$hook, $method, $priority, $args]) {
                add_action($hook, [$service, $method], $priority, $args);
            }
        }
    }

    private function getLinkConflictMessage(): string {
        $message = 'Questo indirizzo email è già usato da un altro account del sito, quindi non possiamo farti entrare.';
        $contact = $this->settings->get('support_contact');

        return $contact !== ''
            ? "$message Scrivi a $contact per sistemare l'accesso."
            : "$message Contatta l'assistenza del sito per sistemare l'accesso.";
    }

    /**
     * Turns the account back into a local one: no tokens, no open sessions, no data or roles from Identity.
     */
    public function unlink(int $user_id): void {
        $this->clearTokens($user_id);
        \WP_Session_Tokens::get_instance($user_id)->destroy_all();

        $user = get_userdata($user_id);
        foreach ($this->getPreviousMappedRoles($user_id) as $role) {
            $user->remove_role($role);
        }
        delete_user_meta($user_id, 'ri_mapped_roles');

        delete_user_meta($user_id, 'ri_oidc_userinfo');
        delete_user_meta($user_id, 'ri_debug_userinfo');
        foreach ($this->settings->getExtraClaims() as $claim) {
            delete_user_meta($user_id, 'ri_claim_' . sanitize_key($claim));
        }
        $this->deleteAvatar($user_id);

        // Last: the webhook finds the user by sub, so a retry can finish an interrupted unlink.
        delete_user_meta($user_id, 'ri_oidc_sub');
    }

    public function deleteAvatar(int $user_id): void {
        $path = get_user_meta($user_id, 'ri_avatar_path', true);
        if ($path) {
            @unlink($path);
        }
        delete_user_meta($user_id, 'ri_avatar_url');
        delete_user_meta($user_id, 'ri_avatar_path');
        delete_user_meta($user_id, 'ri_avatar_source_url');
    }

    /**
     * Mappa i ruoli OIDC ai ruoli WordPress. The roles it adds are kept in ri_mapped_roles,
     * so that a later change of the mapping can take them away.
     *
     * @return string[] The assignments, for the log.
     */
    public function mapRoles(int $user_id, array $userinfo): array {
        $role_mapping = $this->settings->getRoleMapping();
        $roles = $userinfo['role'] ?? [];

        if (is_string($roles)) {
            $roles = [$roles];
        }

        $user = get_userdata($user_id);
        if (!$user) {
            return [];
        }

        $mapped = [];
        foreach ($roles as $oidc_role) {
            if (isset($role_mapping[$oidc_role])) {
                $mapped[$oidc_role] = $role_mapping[$oidc_role];
            }
        }

        // Mappa in base al profilo se nessun ruolo è mappato
        $profilo = $userinfo['profilo'] ?? '';
        if (!$mapped && isset($role_mapping[$profilo])) {
            $mapped["profilo:$profilo"] = $role_mapping[$profilo];
        }

        // Only the roles that go: removing and adding back the others would fire role-change hooks for nothing.
        foreach (array_diff($this->getPreviousMappedRoles($user_id), $mapped) as $role) {
            $user->remove_role($role);
        }
        foreach ($mapped as $wp_role) {
            $user->add_role($wp_role);
        }
        update_user_meta($user_id, 'ri_mapped_roles', array_values(array_unique($mapped)));

        $assigned = [];
        foreach ($mapped as $from => $wp_role) {
            $assigned[] = "$from → $wp_role";
        }

        // Se nessun ruolo mappato, assegna "customer" (WooCommerce) se esiste, altrimenti "subscriber"
        if (!$mapped) {
            $default_role = get_role('customer') ? 'customer' : 'subscriber';
            $user->add_role($default_role);
            $assigned[] = "(default) → $default_role";
        }

        return $assigned;
    }

    /**
     * The roles the mapping gave the account. Accounts synced before 1.8.0 have no record:
     * the targets of the mapping of that version, saved by the upgrade, stand in for it.
     */
    private function getPreviousMappedRoles(int $user_id): array {
        $tracked = get_user_meta($user_id, 'ri_mapped_roles', true);
        return is_array($tracked) ? $tracked : get_option('ri_legacy_role_targets', []);
    }

    /**
     * Gestisce il logout federato.
     */
    public function handleLogout(): void {
        $user_id = get_current_user_id();

        Logger::info('logout_start', "Logout avviato per utente #$user_id", [
            'user_id' => $user_id,
        ]);

        // Logout WordPress
        wp_logout();
        $this->clearTokens($user_id);

        // Identity shows its confirmation page either way: client_id is enough, while an
        // id_token_hint made the Location header too large for nginx's default buffers.
        $params = [
            'client_id'                => $this->settings->get('client_id'),
            'post_logout_redirect_uri' => $this->settings->get('logout_redirect', home_url('/')),
        ];

        $logout_url = $this->settings->getEndSessionEndpoint() . '?' . http_build_query($params);

        Logger::info('logout_redirect', 'Redirect al logout Identity', [
            'logout_endpoint'          => $this->settings->getEndSessionEndpoint(),
            'post_logout_redirect_uri' => $params['post_logout_redirect_uri'],
        ]);

        wp_redirect($logout_url);
        exit;
    }

    /**
     * Logout solo-WordPress senza passare da /connect/logout di Identity.
     *
     * Usato quando l'utente clicca "Esci" direttamente sull'header Identity:
     * Identity ha già chiuso la sua sessione e redirige qui per chiudere anche
     * la sessione WP. Non richiamiamo end_session (lo farebbe in loop perché
     * Identity ci rimanderebbe di nuovo qui come post_logout_redirect_uri).
     *
     * Parametro query opzionale "return_to" = URL locale WP dove atterrare dopo
     * il logout. Default: home_url('/').
     */
    public function handleLocalLogout(): void {
        $user_id = get_current_user_id();

        Logger::info('local_logout', "Logout locale WP (richiesto da Identity) per utente #$user_id", [
            'user_id' => $user_id,
        ]);

        wp_logout();
        $this->clearTokens($user_id);

        $return_to = isset($_GET['return_to']) ? esc_url_raw(wp_unslash($_GET['return_to'])) : '';

        // Accetta solo URL dello stesso sito (anti open-redirect).
        if (!empty($return_to) && wp_validate_redirect($return_to, '') !== '') {
            wp_safe_redirect($return_to);
        } else {
            wp_safe_redirect(home_url('/'));
        }
        exit;
    }

    /**
     * Saves the tokens and their expiry times.
     */
    private function saveTokens(int $user_id, array $tokens): void {
        update_user_meta($user_id, '_ri_access_token', $tokens['access_token']);

        if (!empty($tokens['refresh_token'])) {
            update_user_meta($user_id, '_ri_refresh_token', $tokens['refresh_token']);
        }

        if (!empty($tokens['expires_in'])) {
            update_user_meta($user_id, '_ri_token_expires_at', time() + (int) $tokens['expires_in']);
        }

        if (!empty($tokens['refresh_expires_in'])) {
            update_user_meta($user_id, '_ri_refresh_expires_at', time() + (int) $tokens['refresh_expires_in']);
        }

        // Next forced check of the Identity session (see ensureTokensFresh).
        update_user_meta($user_id, '_ri_next_check', time() + $this->settings->getSessionRecheckSeconds());
    }

    /**
     * Removes tokens and session markers at every sign-out: nothing spendable stays in the database.
     */
    private function clearTokens(int $user_id): void {
        foreach (self::SESSION_META as $key) {
            delete_user_meta($user_id, $key);
        }
        delete_user_meta($user_id, 'ri_id_token'); // saved before 1.8.0
        delete_transient('ri_refreshing_' . $user_id);
    }

    /**
     * WooCommerce returns every user meta of a customer, protected ones included, in its REST API
     * and webhooks: the session meta stay out.
     */
    public function hideSessionMeta(array $meta_data): array {
        return array_filter($meta_data, function ($meta) {
            return !in_array($meta->meta_key, self::SESSION_META, true);
        });
    }

    /**
     * Ad ogni pagina, tranne quelle del checkout: se l'access token è scaduto lo rinnova; inoltre, anche con access
     * token ancora valido, forza periodicamente (intervallo "Ricontrollo sessione" nelle
     * impostazioni) un refresh per
     * rivalidare la sessione lato Identity: se l'account è stato cancellato o non può più
     * accedere, il refresh torna invalid_grant e l'utente viene sloggato anche da WP.
     * Il logout fatto su Identity non revoca i token: da qui non si vede.
     *
     * Distingue gli errori: invalid_grant (account non più ammesso, token scaduto) → logout forzato;
     * errori di rete transitori (Identity down) → sessione mantenuta con backoff, per non
     * sloggare l'utente per un blip e non bloccare ogni richiesta con chiamate lente.
     */
    public function ensureTokensFresh(): void {
        // Nobody is signed out while paying: the next page checks.
        if (!is_user_logged_in() || wp_doing_ajax() || (function_exists('is_checkout') && is_checkout())) {
            return;
        }

        $user_id = get_current_user_id();

        // Verifica che sia un utente OIDC (ha un subject ID)
        $sub = get_user_meta($user_id, 'ri_oidc_sub', true);
        if (empty($sub)) {
            return;
        }

        $now = time();
        $expires_at = (int) get_user_meta($user_id, '_ri_token_expires_at', true);
        $next_check = (int) get_user_meta($user_id, '_ri_next_check', true);

        $access_expired = !empty($expires_at) && $now >= $expires_at;
        $recheck_due    = !empty($next_check) && $now >= $next_check;

        // Niente da fare: access token valido e non è ancora ora di rivalidare la sessione.
        if (!$access_expired && !$recheck_due) {
            return;
        }

        // Backoff: dopo un errore transitorio non ritentiamo la chiamata bloccante
        // ad ogni page load (eviterebbe di saturare i worker se Identity è lento).
        $retry_after = (int) get_user_meta($user_id, '_ri_refresh_retry_after', true);
        if (!empty($retry_after) && $now < $retry_after) {
            return;
        }

        $refresh_token = get_user_meta($user_id, '_ri_refresh_token', true);
        if (empty($refresh_token)) {
            // Access token scaduto e nessun refresh token: sessione non rinnovabile.
            if ($access_expired) {
                Logger::warning('auto_refresh_no_token', "Access token scaduto ma nessun refresh token per utente #$user_id — logout");
                do_action('ri_session_expired', $user_id);
                $this->forceLogout($user_id);
            }
            return;
        }

        // Lock per-utente: evita refresh concorrenti (pagina + admin-ajax + REST) che
        // spenderebbero lo stesso refresh token e potrebbero far scattare la reuse detection
        // di OpenIddict, revocando l'intera catena.
        $lock_key = 'ri_refreshing_' . $user_id;
        if (get_transient($lock_key)) {
            return;
        }
        set_transient($lock_key, 1, 30);

        try {
            $result = $this->refreshToken($user_id);
        } finally {
            delete_transient($lock_key);
        }

        if (is_wp_error($result)) {
            if ($result->get_error_code() === 'invalid_grant') {
                // After a failed attempt the token may have been spent by an answer that never arrived:
                // it no longer tells whether the account can still sign in. The WP session stays.
                if (!empty($retry_after)) {
                    Logger::warning('session_unverifiable', "Refresh token speso da un tentativo fallito per utente #$user_id — sessione mantenuta");
                    $this->clearTokens($user_id);
                    return;
                }

                // Refresh token non più valido: account cancellato, non più ammesso, o token scaduto.
                Logger::info('session_revoked', "Refresh token non più valido per utente #$user_id (invalid_grant) — logout WP", [
                    'user_id' => $user_id,
                ]);
                do_action('ri_session_expired', $user_id);
                $this->forceLogout($user_id);
                return;
            }

            // Errore transitorio (rete/Identity down): mantieni la sessione e applica backoff.
            update_user_meta($user_id, '_ri_refresh_retry_after', $now + self::REFRESH_RETRY_BACKOFF_SECONDS);
            Logger::warning('auto_refresh_failed', "Refresh automatico fallito per utente #$user_id — sessione mantenuta, riprova tra " . self::REFRESH_RETRY_BACKOFF_SECONDS . "s", [
                'error' => $result->get_error_message(),
            ]);
            return;
        }

        // Success: clear any backoff.
        delete_user_meta($user_id, '_ri_refresh_retry_after');
    }

    /**
     * Rinnova l'access token usando il refresh token.
     */
    public function refreshToken(int $user_id) {
        $refresh_token = get_user_meta($user_id, '_ri_refresh_token', true);
        if (empty($refresh_token)) {
            Logger::warning('refresh_no_token', "Nessun refresh token per utente #$user_id");
            return new \WP_Error('no_refresh_token', 'Nessun refresh token disponibile.');
        }

        Logger::info('refresh_start', "Rinnovo token per utente #$user_id");

        $request = [
            'body' => [
                'grant_type'    => 'refresh_token',
                'refresh_token' => $refresh_token,
                'client_id'     => $this->settings->get('client_id'),
                'client_secret' => $this->settings->get('client_secret'),
            ],
            'timeout' => $this->settings->getRefreshTimeoutSeconds(),
        ];

        /**
         * Filtro: consente di modificare la richiesta HTTP prima dell'invio al server Identity.
         *
         * @param array  $request   Parametri della richiesta wp_remote_post.
         * @param string $operation Tipo di operazione: 'refresh-token'.
         */
        $request = apply_filters('ri_alter_request', $request, 'refresh-token');

        $response = wp_remote_post($this->settings->getTokenEndpoint(), $request);

        if (is_wp_error($response)) {
            // Errore di trasporto (timeout/DNS/connessione): transitorio, non è invalid_grant.
            Logger::error('refresh_http_error', 'Errore HTTP nel rinnovo token', [
                'error_message' => $response->get_error_message(),
            ]);
            return $response;
        }

        $status = wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (!$this->isTokenResponse($status, $body)) {
            $error = $body['error'] ?? '';

            Logger::error('refresh_failed', 'Rinnovo token fallito', [
                'http_status' => $status,
                'error'       => $error ?: 'N/D',
            ]);

            // invalid_grant / invalid_token: il refresh token non è più valido — scaduto, già
            // usato, o di un account cancellato o non più ammesso. L'utente NON è più autorizzato:
            // codice dedicato così ensureTokensFresh può forzare il logout WP. Ogni altro
            // esito (5xx, risposta malformata) è trattato come transitorio.
            if (in_array($error, ['invalid_grant', 'invalid_token'], true)) {
                return new \WP_Error('invalid_grant', 'La sessione non è più valida.');
            }

            return new \WP_Error('refresh_error', 'Impossibile rinnovare il token.');
        }

        // A refresh may come without a new id_token; when there is one it is about the same user.
        if (isset($body['id_token']) && $this->getIdTokenSub($body['id_token']) !== get_user_meta($user_id, 'ri_oidc_sub', true)) {
            return new \WP_Error('refresh_error', 'Impossibile rinnovare il token.');
        }

        // Salva i nuovi token e le scadenze
        $this->saveTokens($user_id, $body);

        Logger::info('refresh_ok', "Token rinnovato per utente #$user_id");

        do_action('ri_token_refreshed', $user_id, $body);

        return $body;
    }

    /**
     * Scarica l'avatar dal server Identity e lo salva nella cartella uploads di WordPress.
     */
    private function syncAvatar(int $user_id, array $userinfo): void {
        $picture_url = $userinfo['picture'] ?? '';

        if (empty($picture_url)) {
            // Nessun avatar sul server Identity: rimuovi eventuale avatar locale
            $old_path = get_user_meta($user_id, 'ri_avatar_path', true);
            if (!empty($old_path) && file_exists($old_path)) {
                @unlink($old_path);
            }
            delete_user_meta($user_id, 'ri_avatar_url');
            delete_user_meta($user_id, 'ri_avatar_path');
            return;
        }

        // Controlla se l'URL è cambiato dall'ultimo sync
        $current_url = get_user_meta($user_id, 'ri_avatar_source_url', true);
        if ($current_url === $picture_url) {
            return; // Avatar non cambiato
        }

        // Scarica l'immagine dal server Identity
        $response = wp_remote_get($picture_url, ['timeout' => 15]);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            Logger::warning('avatar_download_failed', "Download avatar fallito per utente #$user_id", [
                'picture_url' => $picture_url,
                'error'       => is_wp_error($response) ? $response->get_error_message() : 'HTTP ' . wp_remote_retrieve_response_code($response),
            ]);
            return;
        }

        $image_data = wp_remote_retrieve_body($response);
        $content_type = wp_remote_retrieve_header($response, 'content-type');

        // Determina estensione dal content-type
        $ext_map = [
            'image/jpeg' => '.jpg',
            'image/png'  => '.png',
            'image/gif'  => '.gif',
            'image/webp' => '.webp',
        ];
        $ext = $ext_map[$content_type] ?? '.jpg';

        // Salva nella cartella uploads/ri-avatars/
        $upload_dir = wp_upload_dir();
        $avatar_dir = $upload_dir['basedir'] . '/ri-avatars';
        if (!is_dir($avatar_dir)) {
            wp_mkdir_p($avatar_dir);
        }

        $filename = 'avatar-' . $user_id . $ext;
        $filepath = $avatar_dir . '/' . $filename;
        $fileurl = $upload_dir['baseurl'] . '/ri-avatars/' . $filename;

        // Rimuovi vecchio avatar se estensione diversa
        $old_path = get_user_meta($user_id, 'ri_avatar_path', true);
        if (!empty($old_path) && $old_path !== $filepath && file_exists($old_path)) {
            @unlink($old_path);
        }

        // Scrivi il file
        $written = file_put_contents($filepath, $image_data);
        if ($written === false) {
            Logger::error('avatar_save_failed', "Impossibile salvare avatar per utente #$user_id", [
                'filepath' => $filepath,
            ]);
            return;
        }

        update_user_meta($user_id, 'ri_avatar_url', $fileurl);
        update_user_meta($user_id, 'ri_avatar_path', $filepath);
        update_user_meta($user_id, 'ri_avatar_source_url', $picture_url);

        Logger::info('avatar_synced', "Avatar sincronizzato per utente #$user_id", [
            'picture_url' => $picture_url,
            'local_url'   => $fileurl,
        ]);
    }

    /**
     * Per gli utenti OIDC, sostituisce l'URL di logout standard di WordPress
     * con il logout federato che passa dal server Identity.
     * Risolve il problema del "Logout" WooCommerce che fa solo logout locale.
     */
    public function filterLogoutUrl(string $logout_url, string $redirect): string {
        if (!is_user_logged_in()) {
            return $logout_url;
        }

        $user_id = get_current_user_id();
        $sub = get_user_meta($user_id, 'ri_oidc_sub', true);
        if (empty($sub)) {
            return $logout_url; // Non è un utente OIDC
        }

        return admin_url('admin-ajax.php?action=ri_logout');
    }

    /**
     * Sovrascrive l'URL dell'avatar Gravatar con quello scaricato dal server Identity.
     */
    public function filterAvatarUrl($url, $id_or_email, $args) {
        $user_id = 0;

        if (is_numeric($id_or_email)) {
            $user_id = (int) $id_or_email;
        } elseif ($id_or_email instanceof \WP_User) {
            $user_id = $id_or_email->ID;
        } elseif ($id_or_email instanceof \WP_Post) {
            $user_id = (int) $id_or_email->post_author;
        } elseif ($id_or_email instanceof \WP_Comment) {
            if (!empty($id_or_email->user_id)) {
                $user_id = (int) $id_or_email->user_id;
            }
        } elseif (is_string($id_or_email)) {
            $user = get_user_by('email', $id_or_email);
            if ($user) {
                $user_id = $user->ID;
            }
        }

        if ($user_id > 0) {
            $custom_url = get_user_meta($user_id, 'ri_avatar_url', true);
            if (!empty($custom_url)) {
                return $custom_url;
            }
        }

        return $url;
    }

    /**
     * Forza il logout e redirect alla pagina di login.
     */
    private function forceLogout(int $user_id): void {
        wp_logout();
        $this->clearTokens($user_id);

        $redirect = $this->settings->get('logout_redirect', home_url('/'));

        /**
         * Filtro: consente di modificare l'URL di redirect dopo un logout forzato per sessione scaduta.
         *
         * @param string $redirect URL di redirect.
         * @param int    $user_id  ID dell'utente.
         */
        $redirect = apply_filters('ri_session_expired_redirect', $redirect, $user_id);

        // Segnala alla pagina di destinazione che la disconnessione è automatica (sessione Identity
        // terminata via prompt=none): il Frontend mostra un avviso invece di sloggare in silenzio.
        $redirect = add_query_arg('ri_session_ended', '1', $redirect);

        if (!wp_doing_ajax() && !wp_doing_cron() && !defined('REST_REQUEST')) {
            wp_safe_redirect($redirect);
            exit;
        }
    }
}
