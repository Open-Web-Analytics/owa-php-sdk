<?php

namespace OwaSdk\Tests\Integration;

use OwaSdk\Http\CurlTransport;
use OwaSdk\Http\Response;
use OwaSdk\Http\StreamTransport;
use OwaSdk\Http\Transport;
use OwaSdk\sdk;
use OwaSdk\Tracker\TrackerClient;
use PHPUnit\Framework\TestCase;

/**
 * The SDK against a running OWA Server: events are sent to its log.php and
 * read back from its database, and every REST route is called.
 *
 * OWA_LIVE_URL           the install, e.g. http://127.0.0.1:8964/
 * OWA_LIVE_SITE_ID       a Profile's tracking id
 * OWA_LIVE_APP_PASSWORD  an application password of an admin
 * OWA_LIVE_DB_HOST, _PORT, _USER, _PASSWORD, _NAME   its database
 *
 * The suite fails without them. Run it against a scratch install only: it
 * adds and deletes a user. Group `tracking` first; then build the cube
 * (`php cli.php cmd=cube-rebuild`), which the report query of group `rest`
 * reads.
 */
class LiveOwaTest extends TestCase {

    private static ?\PDO $db = null;

    private static function env( string $name ): string {

        $value = getenv( $name );

        if ( $value === false || ( $value === '' && $name !== 'OWA_LIVE_DB_PASSWORD' ) ) {

            throw new \RuntimeException( "Set {$name} to run the integration suite." );
        }

        return (string) $value;
    }

    private static function db(): \PDO {

        return self::$db ??= new \PDO(
            sprintf( 'mysql:host=%s;port=%s;dbname=%s', self::env( 'OWA_LIVE_DB_HOST' ), self::env( 'OWA_LIVE_DB_PORT' ), self::env( 'OWA_LIVE_DB_NAME' ) ),
            self::env( 'OWA_LIVE_DB_USER' ),
            self::env( 'OWA_LIVE_DB_PASSWORD' ),
            [ \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION ]
        );
    }

    /**
     * A visitor's request to a page of the tracked site.
     */
    private static function visit( string $uri ): void {

        $_SERVER = [
            'HTTP_HOST'            => 'shop.example.test',
            'REQUEST_URI'          => $uri,
            'HTTPS'                => 'on',
            'HTTP_USER_AGENT'      => 'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0',
            'HTTP_ACCEPT_LANGUAGE' => 'de-DE,de;q=0.9',
            'REMOTE_ADDR'          => '127.0.0.1',
        ];
    }

    /**
     * @param array<string, string> $jar cookies the tracker writes, by name
     */
    private static function tracker( array &$jar ): TrackerClient {

        $tracker = ( new sdk( [ 'instance_url' => self::env( 'OWA_LIVE_URL' ) ] ) )->createTracker( [
            'cookies'       => array_map( fn( $v ) => [ $v ], $jar ),
            'cookie_writer' => function ( $name, $value ) use ( &$jar ) { $jar[ $name ] = $value; },
        ] );

        $tracker->setSiteId( self::env( 'OWA_LIVE_SITE_ID' ) );

        return $tracker;
    }

    /**
     * The stored events of a visitor, waiting for log.php to have written them.
     *
     * @return list<array<string, mixed>>
     */
    private static function storedEvents( string $visitor_id, int $expected ): array {

        $rows = [];

        for ( $i = 0; $i < 50; $i++ ) {

            $st = self::db()->prepare( 'SELECT * FROM owa_event_raw WHERE site_id = ? AND visitor_id = ? ORDER BY created_at, id' );
            $st->execute( [ self::env( 'OWA_LIVE_SITE_ID' ), $visitor_id ] );
            $rows = $st->fetchAll( \PDO::FETCH_ASSOC );

            if ( count( $rows ) >= $expected ) {

                break;
            }

            usleep( 200000 );
        }

        return $rows;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, mixed> the first row of the event type
     */
    private static function row( array $rows, string $type, string $transaction_id = '' ): array {

        foreach ( $rows as $row ) {

            if ( $row['event_type'] === $type && ( $transaction_id === '' || $row['transaction_id'] === $transaction_id ) ) {

                return $row;
            }
        }

        throw new \RuntimeException( "No stored {$type} {$transaction_id} event." );
    }

    /**
     * @return array<string, mixed>
     */
    private static function params( array $row ): array {

        return $row['params'] ? (array) json_decode( (string) $row['params'], true ) : [];
    }

    #[\PHPUnit\Framework\Attributes\Group( 'tracking' )]
    public function testEventsAreStoredAsSent(): void {

        $jar = [];

        self::visit( '/search?query=chicken+soup&utm_source=sdk-ci&utm_medium=test' );
        $t = self::tracker( $jar );
        $t->setPageTitle( 'Search' );
        $t->setContentGroup( 'search' );
        $t->setUserId( 'member-17' );
        $t->setEventProperty( 'section', 'shop' );
        $t->setUserProperty( 'plan', 'pro' );

        $this->assertTrue( $t->trackPageView(), implode( ' ', $t->getLastErrors() ) );
        $this->assertTrue( $t->trackSiteSearch() );
        $this->assertTrue( $t->trackCustomEvent( 'video_play', [ 'eps_title' => 'Intro', 'epn_seconds' => 42 ] ) );
        $this->assertTrue( $t->trackAction( 'Recipe Print', 'Cooking', 'Soup', 10 ) );
        $this->assertTrue( $t->trackSyndicationFeed( 'rss', 'sub-1' ) );

        $visitor_id = (string) $t->getVisitorId();
        $session_id = (string) $t->getSessionId();

        // the next page, from the cookies the first one set
        self::visit( '/checkout/thanks' );
        $t = self::tracker( $jar );
        $this->assertTrue( $t->trackPurchase( [
            'transaction_id' => 'sdk-ci-T1', 'value' => 30, 'tax' => 2.4, 'shipping' => 5, 'currency' => 'EUR',
            'items' => [ [ 'item_id' => 'SKU-1', 'item_name' => 'Mug', 'price' => 15, 'quantity' => 2 ] ],
        ] ) );
        $t->addTransaction( 'sdk-ci-T2', 'web', '12.50', 1, 2, 'stripe' );
        $t->addTransactionLineItem( 'sdk-ci-T2', 'SKU-2', 'Pan', 'kitchen', '9.50', 1 );
        $this->assertTrue( $t->trackTransaction() );
        $this->assertTrue( $t->trackRefund( [ 'transaction_id' => 'sdk-ci-T1', 'value' => 30, 'currency' => 'EUR' ] ) );
        $this->assertSame( $session_id, $t->getSessionId(), 'the session continues from the cookies' );

        // later, from a webhook
        $_SERVER = [];
        $none = [];
        $w = self::tracker( $none );
        $this->assertTrue( $w->trackPurchase( [ 'transaction_id' => 'sdk-ci-T3', 'value' => 7, 'visitor_id' => $visitor_id, 'session_id' => $session_id ] ) );

        // 9 sent; OWA adds session_start and first_visit
        $rows = self::storedEvents( $visitor_id, 11 );
        $types = array_column( $rows, 'event_type' );
        sort( $types );

        $this->assertSame( [ 'feed_request', 'first_visit', 'page_view', 'purchase', 'purchase', 'purchase', 'recipe_print', 'refund',
                             'session_start', 'video_play', 'view_search_results' ], $types );

        foreach ( $rows as $row ) {

            $this->assertSame( $session_id, (string) $row['session_id'], $row['event_type'] . ' is in the session' );
        }

        $page = self::row( $rows, 'page_view' );
        $this->assertSame( 1, (int) $page['event_seq'] );
        $this->assertSame( 2, (int) $page['beacon_version'] );
        $this->assertSame( 'Search', $page['page_title'] );
        $this->assertSame( 'search', $page['content_group'] );
        $this->assertSame( 'member-17', $page['user_id'] );
        $this->assertSame( 'shop', self::params( $page )['section'] ?? null );

        $this->assertSame( 'chicken soup', self::row( $rows, 'view_search_results' )['search_term'] );

        $video = self::params( self::row( $rows, 'video_play' ) );
        $this->assertSame( 'Intro', $video['title'] ?? null );
        $this->assertEquals( 42, $video['seconds'] ?? null );

        $action = self::params( self::row( $rows, 'recipe_print' ) );
        $this->assertSame( 'Cooking', $action['group'] ?? null );
        $this->assertSame( 'Recipe Print', $action['action_name'] ?? null );

        $this->assertSame( 'rss', self::params( self::row( $rows, 'feed_request' ) )['feed_format'] ?? null );

        $t1 = self::row( $rows, 'purchase', 'sdk-ci-T1' );
        $this->assertSame( 'EUR', $t1['currency'] );
        $this->assertSame( 'SKU-1', self::params( $t1 )['items'][0]['item_id'] ?? null );

        // revenue: the total without tax and shipping, in minor units
        $this->assertSame( 950, (int) self::row( $rows, 'purchase', 'sdk-ci-T2' )['revenue'] );
        $this->assertNull( self::row( $rows, 'purchase', 'sdk-ci-T3' )['event_seq'], 'sent later, without state' );

        $seq = array_map( 'intval', array_filter( array_column( $rows, 'event_seq' ), fn( $s ) => $s !== null ) );
        $this->assertSame( 8, max( $seq ), 'eight events with state, counted across both pages' );

        $st = self::db()->prepare( 'SELECT properties, acq_source FROM owa_visitor_acquisition WHERE visitor_id = ?' );
        $st->execute( [ $visitor_id ] );
        $visitor = $st->fetch( \PDO::FETCH_ASSOC );

        $this->assertSame( 'sdk-ci', $visitor['acq_source'], 'attributed from the page URL' );
        $this->assertSame( 'pro', json_decode( (string) $visitor['properties'], true )['plan']['v'] ?? null );
    }

    #[\PHPUnit\Framework\Attributes\Group( 'tracking' )]
    public function testADelayedPurchaseWithoutAVisitorIsNotSent(): void {

        $_SERVER = [];
        $none = [];
        $w = self::tracker( $none );

        $this->assertFalse( @$w->trackPurchase( [ 'transaction_id' => 'sdk-ci-T4', 'session_id' => '5000000000987654321', 'visitor_id' => '' ] ) );
    }

    /**
     * Over plain http, as the CI server is: the request says it arrived over
     * HTTPS, as a TLS-terminating proxy would, which OWA trusts from loopback.
     */
    private static function rest( string $client, string $password = '' ): \OwaSdk\OwaClient {

        $inner = extension_loaded( 'curl' ) ? new CurlTransport() : new StreamTransport();

        $transport = new class( $inner ) implements Transport {

            public function __construct( private Transport $inner ) {}

            public function send( string $method, string $url, array $headers = [], ?string $body = null, array $options = [] ): Response {

                return $this->inner->send( $method, $url, $headers + [ 'X-Forwarded-Proto' => 'https' ], $body, $options );
            }
        };

        return ( new sdk( [ 'instance_url' => self::env( 'OWA_LIVE_URL' ) ] ) )->createClient( $client, [
            'credentials'                 => [ 'app_password' => $password ?: self::env( 'OWA_LIVE_APP_PASSWORD' ) ],
            'allow_insecure_app_password' => true,
            'transport'                   => $transport,
        ] );
    }

    #[\PHPUnit\Framework\Attributes\Group( 'rest' )]
    public function testRestRoutes(): void {

        /** @var \OwaSdk\Profiles\ProfilesClient $profiles */
        $profiles = self::rest( 'profiles' );
        /** @var \OwaSdk\Users\UsersClient $users */
        $users = self::rest( 'users' );
        /** @var \OwaSdk\Reports\ReportsClient $reports */
        $reports = self::rest( 'reports' );

        $list = $profiles->listProfiles();
        $this->assertIsArray( $list, implode( ' ', $profiles->getLastErrors() ) );
        $this->assertContains( self::env( 'OWA_LIVE_SITE_ID' ), array_column( $list, 'profileId' ) );

        $this->assertNull( @$profiles->addProfile( [ 'streamType' => 'app' ] ) );
        $this->assertSame( 422, $profiles->getLastResponse()?->status );
        $this->assertNotEmpty( $profiles->getLastErrors() );

        $user = $users->addUser( [ 'userId' => 'sdk-ci-user', 'emailAddress' => 'sdk-ci-user@example.test', 'role' => 'viewer' ] );
        $this->assertSame( 'sdk-ci-user', $user['userId'] ?? null, implode( ' ', $users->getLastErrors() ) );
        $this->assertContains( 'sdk-ci-user', array_column( (array) $users->listUsers(), 'userId' ) );

        $this->assertTrue( $profiles->addUser( self::env( 'OWA_LIVE_SITE_ID' ), 'sdk-ci-user' )['granted'] ?? false );
        $this->assertFalse( $profiles->addUser( self::env( 'OWA_LIVE_SITE_ID' ), 'sdk-ci-user' )['granted'] ?? true );

        $this->assertTrue( $users->deleteUser( 'sdk-ci-user' ), implode( ' ', $users->getLastErrors() ) );
        $this->assertFalse( @$users->deleteUser( 'sdk-ci-user' ) );
        $this->assertSame( 404, $users->getLastResponse()?->status );

        // the page the tracking group sent, from the cube built since
        $rs = $reports->query( [
            'siteId'           => self::env( 'OWA_LIVE_SITE_ID' ),
            'metrics'          => [ 'pageViews' ],
            'dimensions'       => [ 'pagePath' ],
            'dimensionFilters' => [ [ 'dimension' => 'pagePath', 'value' => '/search' ] ],
            'period'           => 'last_seven_days',
        ] );

        $this->assertIsArray( $rs, implode( ' ', $reports->getLastErrors() ) );
        $this->assertSame( '/search', $rs['resultsRows'][0]['pagePath']['value'] ?? null );
        $this->assertGreaterThanOrEqual( 1, (int) ( $rs['resultsRows'][0]['pageViews']['value'] ?? 0 ) );

        $this->assertNull( @$reports->query( [ 'siteId' => self::env( 'OWA_LIVE_SITE_ID' ), 'metrics' => [ 'noSuchMetric' ] ] ) );
        $this->assertContains( $reports->getLastResponse()?->status, [ 400, 422 ] );

        $bad = self::rest( 'profiles', str_repeat( 'x', 44 ) );
        $this->assertNull( @$bad->listProfiles() );
        $this->assertSame( 401, $bad->getLastResponse()?->status );
    }
}
