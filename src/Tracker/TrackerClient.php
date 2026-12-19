<?php

namespace OwaSdk\Tracker;
use OwaSdk\Tracker\State;
use OwaSdk\OwaClient;
use OwaSdk\Tracker\TrackingEvent;
use OwaSdk\sdk as sdk;

/**
 * Open Web Analytics - An Open Source Web Analytics Framework
 * Licensed under GPL v2.0 http://www.gnu.org/copyleft/gpl.html
 *
 */

/**
 * Tracker Class
 *
 * Server-side counterpart of the OWA 2.x JavaScript tracker
 * (modules/Base/src/tracker/Tracker.js). It derives the same visitor and
 * session state from the same cookies and sends the properties of the
 * tracker's beacon format 2 to log.php, so a visitor tracked from both PHP
 * and JS keeps one visitor id and one session.
 *
 * @author      Peter Adams <peter@openwebanalytics.com>
 * @license     http://www.gnu.org/copyleft/gpl.html GPL v2.0
 */
class TrackerClient extends OwaClient {

    const LOG_ENDPOINT = 'log.php';

    /**
     * Longer log.php URLs are sent as a POST body, as the JS tracker does.
     */
    const GET_CHARACTER_LIMIT = 2000;

    /**
     * The JS tracker's BEACON_FORMAT_VERSION: OWA decodes a beacon of this
     * version once, as PHP has already decoded it.
     */
    const BEACON_VERSION = 2;

    /**
     * Custom event and property names, as OWA admits them.
     */
    const NAME_PATTERN = '/^[A-Za-z][A-Za-z0-9_]{0,39}$/';

    /**
     * Event names OWA keeps for its own events; trackCustomEvent() refuses them.
     */
    const RESERVED_EVENT_NAMES = [
        'page_view', 'click', 'purchase', 'refund',
        'user_engagement', 'scroll', 'file_download',
        'form_start', 'form_submit', 'view_search_results',
        'exception', 'session_start', 'first_visit',
    ];

    /**
     * Request headers forwarded from the visitor's browser, beside User-Agent,
     * X-Forwarded-For and Accept-Language. OWA's strict spam detection reads
     * them; without them it scores a modern browser's hit as automated.
     */
    const FORWARDED_BROWSER_HEADERS = [
        'Sec-Fetch-Site'      => 'HTTP_SEC_FETCH_SITE',
        'Sec-Fetch-Mode'      => 'HTTP_SEC_FETCH_MODE',
        'Sec-Fetch-Dest'      => 'HTTP_SEC_FETCH_DEST',
        'Sec-CH-UA'           => 'HTTP_SEC_CH_UA',
        'Sec-CH-UA-Mobile'    => 'HTTP_SEC_CH_UA_MOBILE',
        'Sec-CH-UA-Platform'  => 'HTTP_SEC_CH_UA_PLATFORM',
        'Accept-Encoding'     => 'HTTP_ACCEPT_ENCODING',
    ];

    public State $state;

    public ?TrackingEvent $commerce_event = null;

    public TrackingEvent $pageview_event;

    /** @var array<string, mixed> */
    public array $global_event_properties = [];

    public bool $stateInit = false;

    public string $site_id = '';

    /**
     * Page-scoped values: the JS tracker's 'd' store. Never persisted.
     *
     * @var array<string, mixed>
     */
    private array $page_state = [];

    private bool $pendingSessionStart = false;

    private bool $pendingVisitorCreated = false;

    private ?string $ip_address = null;

    /**
     * Custom variables set in this request, by slot: the property each became.
     *
     * @var array<int, array{name: string, value: string, key: string}>
     */
    private array $custom_vars = [];

    private ?string $user_agent = null;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct( array $config = [] ) {

        $defaults = [

            'instance_url'                      => '',
            // inactivity, in seconds, after which the next request starts a new session
            'session_length'                    => 1800,
            // prefix of the tracker's cookie names
            'ns'                                => 'owa_',
            'cookie_domain'                     => '',
            // false makes every cookie a session cookie
            'cookie_persistence'                => true,
            'hash_cookies_to_domain'            => true,
            // query parameters trackSiteSearch() reads, in order
            'siteSearchParams'                  => [ 'q', 's', 'search', 'query', 'keyword' ],
            // the JS tracker does not run for a browser sending DNT: 1 or Sec-GPC: 1
            'respect_do_not_track'              => true,
            // for tests: raw cookies by name, and a fn( $name, $value, $options ) cookie writer
            'cookies'                           => null,
            'cookie_writer'                     => null,
        ];

        // parent will override the default config with passed values.
        parent::__construct( array_merge( $defaults, $config ) );

        $this->state = new State(
            [
                'cookie_domain'          => self::resolveCookieDomain( (string) $this->getSetting( 'cookie_domain' ), (string) $this->getServerParam( 'HTTP_HOST' ) ),
                'ns'                     => $this->getSetting( 'ns' ),
                'cookie_persistence'     => $this->getSetting( 'cookie_persistence' ),
                'hash_cookies_to_domain' => $this->getSetting( 'hash_cookies_to_domain' ),
            ],
            $this->getSetting( 'cookies' ),
            $this->getSetting( 'cookie_writer' )
        );

        $this->setSetting( 'cookie_domain', $this->state->getSetting( 'cookie_domain' ) );

        $this->state->registerStore( 'v', 364 );
        // legacy stores, read only to migrate them
        $this->state->registerStore( 's', 364 );
        $this->state->registerStore( 'b', null );

        $this->pageview_event = $this->makeEvent();
        $this->pageview_event->setEventType( 'page_view' );
    }

    /**
     * The cookie domain, resolved as the JS tracker's setCookieDomain() does:
     * a leading '.', and 'www.' stripped only when the domain was not passed
     * explicitly.
     */
    public static function resolveCookieDomain( string $domain, string $http_host = '' ): string {

        $explicit = $domain !== '';

        if ( ! $explicit ) {

            // HTTP_HOST may carry a port; document.domain never does
            $domain = (string) preg_replace( '/:\d+$/', '', $http_host );
        }

        $domain = ltrim( $domain, '.' );

        if ( $domain === '' ) {

            return '';
        }

        if ( ! $explicit && str_starts_with( $domain, 'www.' ) ) {

            $domain = substr( $domain, 4 );
        }

        return '.' . $domain;
    }

    public function setPageTitle( string $value ): void {

        $this->page_state['page_title'] = $value;
    }

    /**
     * The page's content group, such as `article` or `product`: the
     * dimension OWA's Page Types report groups by.
     */
    public function setContentGroup( string $value ): void {

        $this->page_state['content_group'] = trim( $value );
    }

    /**
     * A property sent with every event, under the name given. OWA drops a
     * name it does not register; for your own values use setEventProperty().
     */
    public function setProperty( string $name, mixed $value ): void {

        // the 1.x name, as the JS tracker renames it
        $this->setGlobalEventProperty( $name === 'page_url' ? 'page_location' : $name, $value );
    }

    /**
     * A custom event property, sent with every event this tracker sends:
     * eps_<name>, or epn_<name> for a number.
     *
     * @return bool false when the name is refused: it must start with a
     *              letter and hold only letters, digits and underscores, at
     *              most 40 characters
     */
    public function setEventProperty( string $name, string|int|float $value ): bool {

        $key = self::customPropertyKey( 'ep', $name, $value );

        if ( $key === null ) {

            return false;
        }

        $this->setGlobalEventProperty( $key, is_string( $value ) ? $value : $value + 0 );

        return true;
    }

    /**
     * A custom user property, sent with every event this tracker sends and
     * recorded by OWA against the visitor: vps_<name>, or vpn_<name> for a
     * number.
     *
     * @return bool false when the name is refused (see setEventProperty())
     */
    public function setUserProperty( string $name, string|int|float $value ): bool {

        $key = self::customPropertyKey( 'vp', $name, $value );

        if ( $key === null ) {

            return false;
        }

        $this->setGlobalEventProperty( $key, is_string( $value ) ? $value : $value + 0 );

        return true;
    }

    /**
     * Wire name of a custom property: <prefix>s_<name> for a string,
     * <prefix>n_<name> for a number. Null for a refused name.
     */
    private static function customPropertyKey( string $prefix, string $name, mixed $value ): ?string {

        if ( ! preg_match( self::NAME_PATTERN, $name ) ) {

            sdk::debug( 'Property name %s refused: it must start with a letter and contain only letters, digits and underscores (max 40).', $name );
            return null;
        }

        $numeric = is_int( $value ) || ( is_float( $value ) && is_finite( $value ) );

        return $prefix . ( $numeric ? 'n_' : 's_' ) . $name;
    }

    /**
     * Your own id for a signed-in person, sent as user_id. Kept in the visitor
     * cookie, shared with the JS tracker. Called with nothing, it clears the
     * id: call it that way on sign-out.
     */
    public function setUserId( string $value = '' ): void {

        $value = trim( $value );

        if ( $value === '' ) {

            $this->state->clear( 'v', 'user_id' );
            $this->deleteGlobalEventProperty( 'user_id' );

            return;
        }

        $this->state->set( 'v', 'user_id', $value );
    }

    /**
     * ISO 4217 code of the amounts this tracker sends, such as EUR.
     */
    public function setCurrency( string $value ): void {

        $this->setGlobalEventProperty( 'currency', strtoupper( trim( $value ) ) );
    }

    /**
     * The visitor's consent: `granted` or `denied`. Other values are ignored.
     */
    public function setConsentState( string $value ): void {

        $value = strtolower( trim( $value ) );

        if ( ! in_array( $value, [ 'granted', 'denied' ], true ) ) {

            sdk::debug( 'Ignoring consent state "%s": expected granted or denied.', $value );
            return;
        }

        $this->setGlobalEventProperty( 'consent_state', $value );
    }

    /**
     * The visitor's IP address, forwarded to OWA in X-Forwarded-For.
     *
     * OWA reads the address from the request headers, never from an event
     * property. Without this the SDK forwards the incoming X-Forwarded-For
     * chain plus REMOTE_ADDR. OWA takes the rightmost address in that chain
     * that is neither private nor one of its trusted proxies
     * (OWA_TRUSTED_PROXIES), so this server, and any proxy or CDN in front of
     * it, must be listed there. Set it when your own proxy setup tells you
     * the real address.
     */
    public function setIpAddress( string $ip ): void {

        $this->ip_address = $ip;
    }

    /**
     * The visitor's user agent, forwarded to OWA as the User-Agent header.
     * Defaults to the incoming request's User-Agent.
     */
    public function setUserAgent( string $user_agent ): void {

        $this->user_agent = $user_agent;
    }

    private function setGlobalEventProperty( string $name, mixed $value ): void {

        $this->global_event_properties[ $name ] = $value;
    }

    private function deleteGlobalEventProperty( string $name ): void {

        unset( $this->global_event_properties[ $name ] );
    }

    /**
     * Name of this site's session store: s_<siteId>.
     */
    private function sessionStore(): string {

        return 's_' . $this->getSiteId();
    }

    /**
     * Registers the per-site session store and runs the JS tracker's
     * migrations: legacy owa_s becomes owa_s_<siteId>, and owa_b is folded
     * into it.
     */
    private function initSessionStore(): void {

        $s = $this->sessionStore();

        if ( $this->state->isRegistered( $s ) ) {

            return;
        }

        $this->state->registerStore( $s, 364, true );
        $this->state->migrateCookie( 's', $s, false );
        $this->state->migrateCookie( 'b', $s, true );
        $this->state->registerStore( 'ss_' . $this->getSiteId(), null );
    }

    /**
     * A value from the pre-1.x ss_<siteId> store: 's' (session id) or 'last_req'.
     */
    private function legacySessionValue( string $key ): mixed {

        return $this->state->get( 'ss_' . $this->getSiteId(), $key );
    }

    private function manageState( TrackingEvent $event ): void {

        $now = $event->getTimestamp();

        if ( ! $this->stateInit ) {

            $this->initSessionStore();

            $this->setVisitorId();
            $this->setFirstSessionTimestamp( $now );
            // the session decision is made against the previous request,
            // before the last-request time is advanced below
            $this->setSessionId( $now );
            $this->stateInit = true;
        }

        // advanced for every event, so the session timeout measures inactivity
        $this->state->set( $this->sessionStore(), 'last_req', $now );

        $this->stampEventSequence( $event );
    }

    private function setVisitorId(): void {

        $visitor_id = $this->state->get( 'v', 'vid' );

        if ( ! $visitor_id ) {

            // very old trackers stored the bare id as the whole cookie
            $old = $this->state->get( 'v' );

            if ( is_string( $old ) && $old !== '' ) {

                $visitor_id = $old;
                $this->state->replace( 'v', [] );
            }
        }

        if ( ! $visitor_id ) {

            $visitor_id = TrackingEvent::generateRandomGuid();
            $this->pendingVisitorCreated = true;
            sdk::debug( 'Creating new visitor id' );
        }

        $this->state->set( 'v', 'vid', (string) $visitor_id );
    }

    private function setFirstSessionTimestamp( int $now ): void {

        if ( ! $this->state->get( 'v', 'fsts' ) ) {

            $this->state->set( 'v', 'fsts', $now );
        }
    }

    private function setSessionId( int $now ): void {

        $s = $this->sessionStore();

        $previous_request = $this->state->get( $s, 'last_req' )
            ?? $this->state->getPersisted( $s, 'last_req' )
            ?? $this->legacySessionValue( 'last_req' );

        // a new visitor starts a new session whatever the session store says
        $is_new_session = $this->pendingVisitorCreated || $this->isNewSession( $now, (int) $previous_request );

        // a new session discards what the cookie holds; a continuing one merges it in
        $this->state->settle( $s, $is_new_session );

        $session_id = $is_new_session ? null : ( $this->state->get( $s, 'sid' ) ?: $this->legacySessionValue( 's' ) );

        if ( $session_id ) {

            sdk::debug( 'This request is part of an active session.' );

        } else {

            sdk::debug( 'This request is the start of a new session.' );
            $session_id = TrackingEvent::generateRandomGuid();
            $this->state->set( $s, 'sts', $now );
            $this->pendingSessionStart = true;
            $this->setNumberPriorSessions();
        }

        if ( ! $this->state->get( $s, 'sts' ) ) {

            $this->state->set( $s, 'sts', $now );
        }

        $this->state->set( $s, 'sid', (string) $session_id );
    }

    /**
     * The event's position in its session, counted from 1 in the session
     * store and sent as event_seq. OWA orders a session's events by it.
     */
    private function stampEventSequence( TrackingEvent $event ): void {

        $s = $this->sessionStore();
        $seq = $this->state->get( $s, 'seq' );
        $seq = is_numeric( $seq ) ? (int) $seq + 1 : 1;

        $this->state->set( $s, 'seq', $seq );
        $event->set( 'event_seq', $seq );
    }

    /**
     * The visitor id, once an event has been tracked. Store it with an order
     * to send a delayed purchase for the visitor later.
     */
    public function getVisitorId(): ?string {

        $vid = $this->state->get( 'v', 'vid' );

        return $vid ? (string) $vid : null;
    }

    public function getSessionId(): ?string {

        if ( ! $this->getSiteId() ) {

            return null;
        }

        $s = $this->sessionStore();
        $sid = $this->state->get( $s, 'sid' ) ?? $this->state->getPersisted( $s, 'sid' );

        return $sid === null ? null : (string) $sid;
    }

    /**
     * Check to see if request is a new or active session
     */
    private function isNewSession( int $timestamp = 0, int $last_req = 0 ): bool {

        if ( ! $timestamp ) {

            $timestamp = time();
        }

        return ( $timestamp - $last_req ) >= (int) $this->getSetting( 'session_length' );
    }

    private function setNumberPriorSessions(): void {

        $nps = $this->state->get( 'v', 'nps' );

        // "0" on the first session: a string, as the JS tracker stores it
        $nps = ( $nps === null || $nps === '' ) ? '0' : (int) $nps + 1;

        $this->state->set( 'v', 'nps', $nps );
    }

    /**
     * Whether the visitor's browser asks not to be tracked: DNT: 1 or Sec-GPC: 1.
     */
    public function sendsPrivacySignal(): bool {

        return $this->getServerParam( 'HTTP_DNT' ) === '1' || $this->getServerParam( 'HTTP_SEC_GPC' ) === '1';
    }

    /**
     * Tracks an event with the visitor's state and the global properties.
     *
     * @return bool true when OWA received the request
     */
    public function trackEvent( TrackingEvent $event ): bool {

        $this->last_errors = [];

        if ( ! $this->getSiteId() ) {

            $this->last_errors = [ 'No site id set. Call setSiteId() before tracking.' ];
            sdk::debug( $this->last_errors[0] );
            return false;
        }

        if ( $this->getSetting( 'respect_do_not_track' ) && $this->sendsPrivacySignal() ) {

            // as the JS tracker: no identifier is kept from an earlier visit
            $this->state->eraseTrackerCookies();
            sdk::debug( 'Not tracking: the browser sent DNT: 1 or Sec-GPC: 1.' );
            return false;
        }

        // set various state properties.
        $this->manageState( $event );

        $event = $this->setAllGlobalEventProperties( $event );

        $accepted = $this->logEvent( $event, true );

        // the session store reaches the cookie only once a request carrying it is accepted
        if ( $accepted ) {

            $this->state->persist( $this->sessionStore() );
        }

        return $accepted;
    }

    /**
     * Tracks an event without the current request's state, for events sent
     * after the visit: from a cron job, a queue or a payment webhook.
     *
     * The event must carry the visitor_id and session_id it belongs to (see
     * getVisitorId() and getSessionId()); OWA refuses an event without them.
     * OWA dates an event by its arrival, so it is recorded at the time it is
     * sent. The current request's IP and user agent are not forwarded, since
     * they are not the visitor's; use setIpAddress() / setUserAgent() to
     * supply them.
     *
     * @return bool true when OWA received the request
     */
    public function trackStatelessEvent( TrackingEvent $event ): bool {

        $this->last_errors = [];

        if ( ! $event->get( 'site_id' ) ) {

            $event->set( 'site_id', $this->getSiteId() );
        }

        foreach ( [ 'site_id', 'visitor_id', 'session_id' ] as $required ) {

            if ( ! $event->get( $required ) ) {

                $this->last_errors = [ "Not sent: the event has no {$required}." ];
                sdk::debug( $this->last_errors[0] );
                return false;
            }
        }

        // log event to server.
        return $this->logEvent( $event, false );
    }

    /**
     * Add Global properties to Tracking Event
     *
     * Precedence: a property set on the event, then global properties, then
     * page and state properties.
     */
    public function setAllGlobalEventProperties( TrackingEvent $event ): TrackingEvent {

        if ( ! $event->get( 'site_id' ) ) {

            $event->set( 'site_id', $this->getSiteId() );
        }

        self::renameLegacyPageUrl( $event );

        // one-event flags: OWA raises session_start and first_visit from them
        if ( $this->pendingSessionStart ) {

            $this->pendingSessionStart = false;

            if ( ! $event->isSet( 'is_new_session_start' ) ) {

                $event->set( 'is_new_session_start', true );
            }
        }

        if ( $this->pendingVisitorCreated ) {

            $this->pendingVisitorCreated = false;

            if ( ! $event->isSet( 'is_new_visitor_created' ) ) {

                $event->set( 'is_new_visitor_created', true );
            }
        }

        $event->setNewProperties( $this->global_event_properties );
        $event->setNewProperties( $this->collectPageProperties() + $this->collectStateProperties() );

        return $event;
    }

    /**
     * @return array<string, mixed>
     */
    public function getAllEventProperties( TrackingEvent $event ): array {

        $event = $this->setAllGlobalEventProperties( $event );
        return $event->getProperties();
    }

    /**
     * @return array<string, mixed>
     */
    private function collectPageProperties(): array {

        $collected = [
            'page_location' => $this->getCurrentUrl(),
            'HTTP_REFERER'  => (string) $this->getServerParam( 'HTTP_REFERER' ),
        ];

        foreach ( $this->page_state as $k => $v ) {

            if ( $v !== '' ) {

                $collected[ $k ] = $v;
            }
        }

        return $collected;
    }

    /**
     * Properties read from the state stores, as the JS tracker's
     * collectStateProperties().
     *
     * @return array<string, mixed>
     */
    private function collectStateProperties(): array {

        if ( ! $this->stateInit ) {

            return [];
        }

        $s = $this->sessionStore();

        $map = [
            [ 'v', 'vid', 'visitor_id' ],
            [ 'v', 'user_id', 'user_id' ],
            [ 'v', 'nps', 'nps' ],
            [ $s, 'sid', 'session_id' ],
            [ $s, 'sts', 'sts' ],
            [ 'v', 'fsts', 'fsts' ],
        ];

        $collected = [];

        foreach ( $map as [ $store, $key, $name ] ) {

            $value = $this->state->get( $store, $key );

            if ( $value !== null && $value !== '' ) {

                $collected[ $name ] = $value;
            }
        }

        return $collected;
    }

    public function trackPageView( ?TrackingEvent $event = null ): bool {

        if ( $event ) {

            $event->setEventType( 'page_view' );
            $this->pageview_event = $event;
        }

        return $this->trackEvent( $this->pageview_event );
    }

    /**
     * A custom event, as the JS tracker's trackCustomEvent(): the properties
     * are sent under the names given, so custom properties carry their
     * prefix: eps_ for text, epn_ for a number.
     *
     * ```php
     * $tracker->trackCustomEvent( 'video_play', [ 'eps_title' => 'Intro', 'epn_seconds' => 42 ] );
     * ```
     *
     * @param array<string, mixed> $properties
     * @return bool true when OWA received the request; false for a refused
     *              name (see getLastErrors()) or a failed request
     */
    public function trackCustomEvent( string $event_name, array $properties = [] ): bool {

        $this->last_errors = [];

        if ( ! preg_match( self::NAME_PATTERN, $event_name ) ) {

            $this->last_errors = [ "Event name {$event_name} refused: it must start with a letter and contain only letters, digits and underscores (max 40)." ];

        } elseif ( in_array( strtolower( $event_name ), self::RESERVED_EVENT_NAMES, true ) || str_starts_with( strtolower( $event_name ), 'owa_' ) ) {

            $this->last_errors = [ "Event name {$event_name} refused: OWA reserves it." ];
        }

        if ( $this->last_errors ) {

            sdk::debug( $this->last_errors[0] );
            return false;
        }

        return $this->raiseEvent( $event_name, $properties );
    }

    /**
     * Sends a view_search_results event carrying the search term, when the
     * page URL has one: the first of $params (else the names
     * setSearchQueryParams() set) present in the query string with a value.
     *
     * @param list<string>|null $params query parameter names
     * @return bool true when OWA received the request; false when the page
     *              has no search term (nothing is sent) or the request failed
     */
    public function trackSiteSearch( ?array $params = null ): bool {

        $this->last_errors = [];

        foreach ( $params ?? (array) $this->getSetting( 'siteSearchParams' ) as $name ) {

            $term = $this->getSearchParam( (string) $name );

            if ( trim( $term ) !== '' ) {

                return $this->raiseEvent( 'view_search_results', [ 'search_term' => $term ] );
            }
        }

        return false;
    }

    /**
     * The query parameters trackSiteSearch() reads a search term from, tried
     * in order. Default: q, s, search, query, keyword.
     *
     * @param list<string> $params
     */
    public function setSearchQueryParams( array $params ): void {

        $names = array_values( array_filter( array_map( fn( $p ) => trim( (string) $p ), $params ), fn( $p ) => $p !== '' ) );

        $this->setSetting( 'siteSearchParams', $names );
    }

    /**
     * The first value of a query parameter of the page URL, decoded as
     * URLSearchParams does; '' when absent.
     */
    private function getSearchParam( string $name ): string {

        $query = (string) parse_url( $this->getCurrentUrl(), PHP_URL_QUERY );

        foreach ( $query === '' ? [] : explode( '&', $query ) as $pair ) {

            [ $key, $value ] = array_pad( explode( '=', $pair, 2 ), 2, '' );

            if ( urldecode( $key ) === $name ) {

                return urldecode( $value );
            }
        }

        return '';
    }

    /**
     * @param array<string, mixed> $properties
     */
    private function raiseEvent( string $event_type, array $properties ): bool {

        $event = $this->makeEvent();
        $event->setEventType( $event_type );

        foreach ( $properties as $name => $value ) {

            $event->set( (string) $name, $value );
        }

        return $this->trackEvent( $event );
    }

    /**
     * Opens a purchase, sent by trackTransaction(), as the JS tracker's
     * addTransaction(). $total includes tax and shipping. $city, $state and
     * $country are accepted and not sent: OWA keeps no billing address.
     *
     * $page_url, $session_id and $visitor_id are SDK 1.x's arguments for a
     * purchase sent after the visit. OWA refuses it without both ids; new code
     * uses trackPurchase() with visitor_id and session_id.
     */
    public function addTransaction(
            string|int $order_id,
            string $order_source = '',
            int|float|string $total = 0,
            int|float|string $tax = 0,
            int|float|string $shipping = 0,
            string $gateway = '',
            string $city = '',
            string $state = '',
            string $country = '',
            string $page_url = '',
            string|int $session_id = '',
            string|int $visitor_id = ''
        ): void {

        $this->commerce_event = $this->makeEvent();
        $this->commerce_event->setEventType( 'purchase' );
        $this->commerce_event->set( 'ct_order_id', (string) $order_id );
        $this->commerce_event->set( 'ct_order_source', $order_source );
        $this->commerce_event->set( 'ct_total', self::amount( $total ) );
        $this->commerce_event->set( 'ct_tax', self::amount( $tax ) );
        $this->commerce_event->set( 'ct_shipping', self::amount( $shipping ) );
        $this->commerce_event->set( 'ct_gateway', $gateway );
        $this->commerce_event->set( 'ct_line_items', [] );

        if ( $page_url !== '' ) {

            $this->commerce_event->set( 'page_location', $page_url );
        }

        if ( $session_id !== '' || $visitor_id !== '' ) {

            $this->commerce_event->set( 'session_id', (string) $session_id );
            $this->commerce_event->set( 'visitor_id', (string) $visitor_id );
        }
    }

    /**
     * Adds an item to the purchase addTransaction() opened.
     *
     * @return bool false when no purchase is open, or the item has neither a
     *              sku nor a product name
     */
    public function addTransactionLineItem( string|int $order_id, string|int $sku = '', string $product_name = '', string $category = '', int|float|string|null $unit_price = null, int|float|string|null $quantity = null ): bool {

        if ( ! $this->commerce_event ) {

            sdk::debug( 'addTransactionLineItem: no transaction is open; call addTransaction() first.' );
            return false;
        }

        $item = self::purchaseItem( [
            'item_id'       => $sku,
            'item_name'     => $product_name,
            'item_category' => $category,
            'price'         => $unit_price,
            'quantity'      => $quantity,
        ] );

        if ( ! $item ) {

            sdk::debug( 'addTransactionLineItem: an item needs a sku or a product name; dropped.' );
            return false;
        }

        $items = $this->commerce_event->get( 'ct_line_items' );
        $items[] = $item;
        $this->commerce_event->set( 'ct_line_items', $items );

        return true;
    }

    /**
     * Sends the purchase addTransaction() opened.
     */
    public function trackTransaction(): bool {

        $this->last_errors = [];

        if ( ! $this->commerce_event ) {

            $this->last_errors = [ 'No transaction is open; call addTransaction() first.' ];
            return false;
        }

        $event = $this->commerce_event;
        $this->commerce_event = null;

        // a purchase sent after the visit (addTransaction()'s 1.x arguments)
        if ( $event->isSet( 'session_id' ) ) {

            return $this->trackStatelessEvent( $event );
        }

        return $this->trackEvent( $event );
    }

    /**
     * Records a purchase in one call, as the JS tracker's trackPurchase().
     *
     * Keys: transaction_id (required), value (revenue without tax and
     * shipping), tax, shipping, currency, affiliation, coupon, and items: a
     * list of item_id, item_name, item_category, item_brand, item_variant,
     * coupon, price, quantity, discount. An item with neither item_id nor
     * item_name is dropped.
     *
     * With visitor_id and session_id, the purchase is sent after the visit,
     * as trackStatelessEvent() describes.
     *
     * @param array<string, mixed> $purchase
     */
    public function trackPurchase( array $purchase ): bool {

        return $this->trackOrderEvent( 'purchase', $purchase );
    }

    /**
     * Records a refund of an earlier purchase. Keys as trackPurchase(): the
     * transaction_id of the purchase, the value refunded, and the items
     * refunded; without items the whole purchase is refunded.
     *
     * @param array<string, mixed> $refund
     */
    public function trackRefund( array $refund ): bool {

        return $this->trackOrderEvent( 'refund', $refund );
    }

    /**
     * @param array<string, mixed> $order
     */
    private function trackOrderEvent( string $type, array $order ): bool {

        $this->last_errors = [];

        $id = trim( (string) ( $order['transaction_id'] ?? '' ) );

        if ( $id === '' ) {

            $this->last_errors = [ "Not sent: a {$type} needs a transaction_id." ];
            return false;
        }

        $event = $this->makeEvent();
        $event->setEventType( $type );
        $event->set( 'ct_order_id', $id );

        foreach ( [ 'value' => 'ct_value', 'tax' => 'ct_tax', 'shipping' => 'ct_shipping' ] as $key => $name ) {

            $amount = self::amount( $order[ $key ] ?? null );

            if ( $amount !== null ) {

                $event->set( $name, $amount );
            }
        }

        if ( ! empty( $order['currency'] ) ) {

            $event->set( 'currency', strtoupper( trim( (string) $order['currency'] ) ) );
        }

        if ( $type === 'purchase' && ! empty( $order['affiliation'] ) ) {

            $event->set( 'ct_order_source', (string) $order['affiliation'] );
        }

        if ( $type === 'purchase' && ! empty( $order['coupon'] ) ) {

            $event->set( 'coupon', (string) $order['coupon'] );
        }

        $items = [];

        foreach ( is_array( $order['items'] ?? null ) ? $order['items'] : [] as $item ) {

            $item = is_array( $item ) ? self::purchaseItem( $item ) : null;

            if ( $item ) {

                $items[] = $item;
            }
        }

        if ( $items || $type === 'purchase' ) {

            $event->set( 'ct_line_items', $items );
        }

        if ( isset( $order['session_id'] ) || isset( $order['visitor_id'] ) ) {

            $event->set( 'session_id', (string) ( $order['session_id'] ?? '' ) );
            $event->set( 'visitor_id', (string) ( $order['visitor_id'] ?? '' ) );

            return $this->trackStatelessEvent( $event );
        }

        return $this->trackEvent( $event );
    }

    /**
     * One item as OWA stores it: the known fields only, numbers as numbers.
     * Null for an item naming neither an id nor a name.
     *
     * @param array<string, mixed> $item
     * @return array<string, string|int|float>|null
     */
    private static function purchaseItem( array $item ): ?array {

        $out = [];

        foreach ( [ 'item_id', 'item_name', 'item_category', 'item_brand', 'item_variant', 'coupon' ] as $key ) {

            if ( isset( $item[ $key ] ) && is_scalar( $item[ $key ] ) && (string) $item[ $key ] !== '' ) {

                $out[ $key ] = (string) $item[ $key ];
            }
        }

        foreach ( [ 'price', 'quantity', 'discount' ] as $key ) {

            $n = self::amount( $item[ $key ] ?? null );

            if ( $n !== null ) {

                $out[ $key ] = $n;
            }
        }

        return isset( $out['item_id'] ) || isset( $out['item_name'] ) ? $out : null;
    }

    /**
     * A finite number, or null. A numeric string is kept as written, so its
     * digits are not reformatted.
     */
    private static function amount( mixed $value ): int|float|string|null {

        if ( is_int( $value ) || ( is_float( $value ) && is_finite( $value ) ) ) {

            return $value;
        }

        if ( is_string( $value ) && is_numeric( trim( $value ) ) && is_finite( (float) $value ) ) {

            return trim( $value );
        }

        return null;
    }

    public function createSiteId( string $value ): string {

        return md5( $value );
    }

    // sets cookies domain
    public function setCookieDomain( string $domain ): void {

        if ( $domain !== '' ) {

            $domain = self::resolveCookieDomain( $domain );
            $this->setSetting( 'cookie_domain', $domain );
            $this->state->setSetting( 'cookie_domain', $domain );
        }
    }

    /**
     *  Use this function to parse out the url and query array element from
     *  a url.
     *
     * @return array<string, mixed>
     */
    public static function parse_url( string $url ): array {

        $parts = parse_url( $url );

        if ( ! is_array( $parts ) ) {

            return [];
        }

        if ( isset( $parts['query'] ) ) {

            parse_str( html_entity_decode( $parts['query'] ), $params );
            $parts['query_params'] = $params;
        }

        return $parts;
    }

    public function getServerParam( string $key ): mixed {

        return $_SERVER[ $key ] ?? null;
    }

    /**
     * Assembles the current URL from request params
     */
    private function getCurrentUrl(): string {

        $host = $this->getServerParam( 'HTTP_HOST' );

        if ( ! $host ) {

            $name = $this->getServerParam( 'SERVER_NAME' );

            if ( ! $name ) {

                return '';
            }

            $port = (int) $this->getServerParam( 'SERVER_PORT' );
            $host = $name . ( $port && $port !== 80 && $port !== 443 ? ':' . $port : '' );
        }

        $https = strtolower( (string) $this->getServerParam( 'HTTPS' ) );
        $secure = ( $https && $https !== 'off' )
            || (int) $this->getServerParam( 'SERVER_PORT' ) === 443
            || strtolower( (string) $this->getServerParam( 'HTTP_X_FORWARDED_PROTO' ) ) === 'https';

        return ( $secure ? 'https' : 'http' ) . '://' . $host . ( $this->getServerParam( 'REQUEST_URI' ) ?? '/' );
    }

    /**
     * Headers that let OWA attribute a request to the visitor rather than to
     * this server: OWA reads the IP, user agent and language from the request,
     * never from event properties, and its spam detection reads the rest.
     *
     * @return array<string, string>
     */
    private function visitorHeaders( bool $from_request, string $page_location ): array {

        $headers = [];

        $ua = $this->user_agent ?? ( $from_request ? $this->getServerParam( 'HTTP_USER_AGENT' ) : null );
        $headers['User-Agent'] = $ua ? (string) $ua : self::USER_AGENT;

        $ip = $this->ip_address;

        if ( $ip === null && $from_request ) {

            $chain = array_filter( [
                trim( (string) $this->getServerParam( 'HTTP_X_FORWARDED_FOR' ) ),
                trim( (string) $this->getServerParam( 'REMOTE_ADDR' ) ),
            ] );

            $ip = $chain ? implode( ', ', $chain ) : null;
        }

        if ( $ip ) {

            $headers['X-Forwarded-For'] = $ip;
        }

        if ( ! $from_request ) {

            return $headers;
        }

        $language = $this->getServerParam( 'HTTP_ACCEPT_LANGUAGE' );

        if ( $language ) {

            $headers['Accept-Language'] = (string) $language;
        }

        foreach ( self::FORWARDED_BROWSER_HEADERS as $header => $server_key ) {

            $value = $this->getServerParam( $server_key );

            if ( is_string( $value ) && $value !== '' ) {

                $headers[ $header ] = $value;
            }
        }

        // the page's origin, as a browser's default referrer policy sends it with the JS tracker's beacon
        $page = parse_url( $page_location );

        if ( is_array( $page ) && isset( $page['scheme'], $page['host'] ) ) {

            $headers['Referer'] = $page['scheme'] . '://' . $page['host'] . ( isset( $page['port'] ) ? ':' . $page['port'] : '' ) . '/';
        }

        return $headers;
    }

    /**
     * Sends an event to log.php.
     *
     * GET normally; a POST form body when the URL would exceed
     * GET_CHARACTER_LIMIT. log.php answers before processing the event (a GIF
     * for GET, 204 for POST), so acceptance means the request was received,
     * not that the event was stored.
     */
    private function logEvent( TrackingEvent $event, bool $from_request ): bool {

        self::renameLegacyPageUrl( $event );

        $params = $event->getProperties();
        $params['event_type'] = $event->getEventType();
        $params['beacon_version'] = self::BEACON_VERSION;

        $query = http_build_query( self::wireValues( $params ), '', '&', PHP_QUERY_RFC3986 );

        $url = $this->getSetting( 'instance_url' ) . self::LOG_ENDPOINT;

        $headers = $this->visitorHeaders( $from_request, (string) ( $params['page_location'] ?? '' ) ) + [
            'Accept' => 'image/avif,image/webp,image/apng,image/*,*/*;q=0.8',
        ];

        if ( strlen( $url ) + 1 + strlen( $query ) > self::GET_CHARACTER_LIMIT ) {

            $method = 'POST';
            $headers['Content-Type'] = 'application/x-www-form-urlencoded';
            $res = $this->send( $method, $url, $headers, $query );

        } else {

            $method = 'GET';
            $res = $this->send( $method, $url . '?' . $query, $headers );
        }

        $accepted = $res->status >= 200 && $res->status < 400;

        if ( ! $accepted && $res->status !== 0 ) {

            $this->last_errors = [ "HTTP {$res->status}" ];
            $this->logFailure( $method, $url, $res );
        }

        return $accepted;
    }

    /**
     * page_url, the 1.x name, becomes page_location, as the JS tracker renames it.
     */
    private static function renameLegacyPageUrl( TrackingEvent $event ): void {

        if ( ! $event->isSet( 'page_url' ) ) {

            return;
        }

        if ( ! $event->isSet( 'page_location' ) ) {

            $event->set( 'page_location', $event->get( 'page_url' ) );
        }

        unset( $event->properties['page_url'] );
    }

    /**
     * Wire encoding as the JS tracker sends it: true as 'true', false and null
     * left out.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private static function wireValues( array $params ): array {

        $out = [];

        foreach ( $params as $k => $v ) {

            if ( $v === null || $v === false ) {

                continue;
            }

            if ( $v === true ) {

                $v = 'true';

            } elseif ( is_array( $v ) ) {

                $v = self::wireValues( $v );
            }

            $out[ $k ] = $v;
        }

        return $out;
    }

    private function makeEvent(): TrackingEvent {

        return new TrackingEvent;
    }

    public function setSiteId( string $site_id ): void {

        if ( $this->stateInit && $site_id !== $this->site_id ) {

            sdk::debug( 'Site id changed after state was initialized; session state stays with the first site.' );
        }

        $this->site_id = $site_id;
    }

    public function getSiteId(): string {

        return $this->site_id;
    }

    /*
     * ---- SDK 1.x methods ---------------------------------------------------
     *
     * Kept so code written for SDK 1.x runs unchanged; each sends what its
     * replacement sends.
     */

    /**
     * @deprecated Use trackCustomEvent().
     *
     * Sent as 1.x and the JS tracker send it: a track.action event, which OWA
     * records as a custom event named from $action_name, with the properties
     * group, label and value (and action_name, when the name had to be
     * changed to be an event name).
     */
    public function trackAction( string $action_name, string $action_group = '', string $action_label = '', int|float|string|null $numeric_value = null ): bool {

        $properties = array_filter( [
            'action_name'   => $action_name,
            'action_group'  => $action_group,
            'action_label'  => $action_label,
            'numeric_value' => $numeric_value,
        ], fn( $v ) => $v !== null && $v !== '' );

        return $this->raiseEvent( 'track.action', $properties );
    }

    /**
     * @deprecated Use trackCustomEvent( 'feed_request', [ 'eps_feed_format' => ..., 'eps_feed_subscription_id' => ... ] ).
     */
    public function trackSyndicationFeed( string $feed_format = 'rss', string $feed_subscription_id = '' ): bool {

        return $this->trackCustomEvent( 'feed_request', array_filter( [
            'eps_feed_format'           => $feed_format,
            'eps_feed_subscription_id'  => $feed_subscription_id,
        ], fn( $v ) => $v !== '' ) );
    }

    /**
     * @deprecated Use setContentGroup().
     */
    public function setPageType( string $value ): void {

        $this->setContentGroup( $value );
    }

    /**
     * @deprecated Use setUserProperty( 'user_name', $value ).
     *
     * Sent with this page's events as the user property user_name, as the JS
     * tracker's setUserName(). Not stored in a cookie.
     */
    public function setUserName( string $value ): void {

        $this->page_state['vps_user_name'] = trim( $value );
    }

    /**
     * @deprecated Use setUserProperty( 'user_email', $value ).
     */
    public function setUserEmail( string $value ): void {

        $this->setUserProperty( 'user_email', $value );
    }

    /**
     * @deprecated Use setEventProperty() or setUserProperty().
     *
     * A `visitor` scope sets a user property; any other scope an event
     * property, sent with this request's events. The name is lower-cased, as
     * OWA stores a 1.x custom variable's name, and any run of characters other
     * than letters, digits and underscores becomes an underscore.
     */
    public function setCustomVar( int $slot, string $name, string $value, string $scope = 'page' ): void {

        $this->deleteCustomVar( $slot );

        $property = strtolower( trim( $name ) );
        $property = trim( (string) preg_replace( '/[^a-z0-9_]+/', '_', $property ), '_' );

        if ( $property !== '' && ! ctype_alpha( $property[0] ) ) {

            $property = 'cv_' . $property;
        }

        $property = substr( $property, 0, 40 );
        $user = $scope === 'visitor';

        if ( ! ( $user ? $this->setUserProperty( $property, $value ) : $this->setEventProperty( $property, $value ) ) ) {

            return;
        }

        $this->custom_vars[ $slot ] = [ 'name' => $name, 'value' => $value, 'key' => ( $user ? 'vps_' : 'eps_' ) . $property ];
    }

    /**
     * @deprecated Custom variables are no longer kept in cookies.
     *
     * The slot's `name=value` when setCustomVar() set it in this request, else ''.
     */
    public function getCustomVar( int $slot ): string {

        $cv = $this->custom_vars[ $slot ] ?? null;

        return $cv ? $cv['name'] . '=' . $cv['value'] : '';
    }

    /**
     * @deprecated Custom variables are no longer kept in cookies.
     *
     * Clears what setCustomVar() set in this slot in this request.
     */
    public function deleteCustomVar( int $slot ): void {

        if ( isset( $this->custom_vars[ $slot ] ) ) {

            $this->deleteGlobalEventProperty( $this->custom_vars[ $slot ]['key'] );
            unset( $this->custom_vars[ $slot ] );
        }
    }

    /**
     * @deprecated Does nothing: OWA reads campaign parameters from the page
     * URL, by the names set on the Property in OWA.
     */
    public function setCampaignNameKey( string $key ): void {
    }

    /**
     * @deprecated Does nothing; see setCampaignNameKey().
     */
    public function setCampaignMediumKey( string $key ): void {
    }

    /**
     * @deprecated Does nothing; see setCampaignNameKey().
     */
    public function setCampaignSourceKey( string $key ): void {
    }

    /**
     * @deprecated Does nothing; see setCampaignNameKey().
     */
    public function setCampaignSearchTermsKey( string $key ): void {
    }

    /**
     * @deprecated Does nothing; see setCampaignNameKey().
     */
    public function setCampaignAdKey( string $key ): void {
    }

    /**
     * @deprecated Does nothing; see setCampaignNameKey().
     */
    public function setCampaignAdTypeKey( string $key ): void {
    }

    /**
     * @deprecated Does nothing: OWA recognises search engines itself.
     */
    public function addOrganicSearchEngine( string $domain, string $query_param, bool $prepend = false ): void {
    }
}
