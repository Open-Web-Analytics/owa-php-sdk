<?php

namespace OwaSdk\Tests\Tracker;

use OwaSdk\Http\Response;
use OwaSdk\Tests\Support\FakeTransport;
use OwaSdk\Tracker\State;
use OwaSdk\Tracker\TrackerClient;
use OwaSdk\Tracker\TrackingEvent;
use PHPUnit\Framework\TestCase;

class TrackerClientTest extends TestCase {

    const SITE = 'aaaabbbbccccddddeeeeffff00001111';

    private FakeTransport $transport;

    /** @var list<array{name: string, value: string, options: array}> */
    private array $written = [];

    protected function setUp(): void {

        $_SERVER = [
            'HTTP_HOST'         => 'www.example.com',
            'REQUEST_URI'       => '/products?id=7',
            'HTTPS'             => 'on',
            'HTTP_USER_AGENT'   => 'Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0',
            'REMOTE_ADDR'       => '203.0.113.9',
        ];
        $_GET = [];

        $this->transport = new FakeTransport();
        $this->written = [];
    }

    private function tracker( array $cookies = [], array $config = [] ): TrackerClient {

        $tracker = new TrackerClient( $config + [
            'instance_url'  => 'https://owa.example.com/owa',
            'transport'     => $this->transport,
            'cookies'       => $cookies,
            'cookie_writer' => function ( $name, $value, $options ) {
                $this->written[] = [ 'name' => $name, 'value' => $value, 'options' => $options ];
            },
        ] );

        $tracker->setSiteId( self::SITE );

        return $tracker;
    }

    /**
     * A cookie as the JS tracker writes it.
     */
    private function jsCookie( array $value, string $domain = '.example.com' ): string {

        $value += [ 'cdh' => State::crc32AsHex( $domain ), 'sv' => 1 ];

        return State::jsEscape( json_encode( $value, JSON_UNESCAPED_SLASHES ) );
    }

    /**
     * Last value written to a cookie, decoded; '' for an erase, null if never written.
     */
    private function cookieValue( string $name ): array|string|null {

        foreach ( array_reverse( $this->written ) as $w ) {

            if ( $w['name'] === $name ) {

                return $w['value'] === '' ? '' : State::decodeValue( $w['value'] );
            }
        }

        return null;
    }

    private function assertJsId( string $id, string $what ): void {

        $this->assertMatchesRegularExpression( '/^\d{19}$/', $id, $what );
        $this->assertGreaterThanOrEqual( 1 << 62, (int) $id, "$what is in [2^62, 2^63)" );
    }

    public function testFirstPageViewOfNewVisitor(): void {

        $tracker = $this->tracker();
        $tracker->setPageTitle( 'Products' );

        $this->assertTrue( $tracker->trackPageView() );

        $req = $this->transport->last();
        $this->assertSame( 'GET', $req['method'] );
        $this->assertStringStartsWith( 'https://owa.example.com/owa/log.php?', $req['url'] );

        $p = $this->transport->lastParams();

        $this->assertSame( 'page_view', $p['event_type'] );
        $this->assertSame( '2', $p['beacon_version'] );
        $this->assertSame( self::SITE, $p['site_id'] );
        $this->assertSame( 'Products', $p['page_title'] );
        $this->assertSame( 'https://www.example.com/products?id=7', $p['page_location'] );
        $this->assertJsId( $p['visitor_id'], 'visitor_id' );
        $this->assertJsId( $p['session_id'], 'session_id' );
        $this->assertSame( 'true', $p['is_new_session_start'] );
        $this->assertSame( 'true', $p['is_new_visitor_created'] );
        $this->assertSame( '0', $p['nps'] );
        $this->assertSame( '1', $p['event_seq'] );
        $this->assertSame( $p['fsts'], $p['sts'] );
        $this->assertEqualsWithDelta( time(), (int) $p['sts'], 5 );

        // not in the 2.x beacon: OWA would drop them
        foreach ( [ 'page_url', 'guid', 'timestamp', 'last_req', 'is_new_session', 'is_new_visitor', 'landing_url',
                    'session_referer', 'attribs', 'prior_session_id', 'psts', 'HTTP_USER_AGENT', 'ip_address' ] as $gone ) {

            $this->assertArrayNotHasKey( $gone, $p, $gone );
        }

        foreach ( array_keys( $p ) as $name ) {

            $this->assertStringStartsNotWith( 'owa_', $name, 'log.php params carry no prefix' );
        }

        $v = $this->cookieValue( 'owa_v' );
        $this->assertSame( $p['visitor_id'], $v['vid'] );
        $this->assertSame( '0', $v['nps'] );
        $this->assertSame( 1, $v['sv'] );
        $this->assertSame( State::crc32AsHex( '.example.com' ), $v['cdh'] );

        $s = $this->cookieValue( 'owa_s_' . self::SITE );
        $this->assertSame( $p['session_id'], $s['sid'] );
        $this->assertSame( 1, $s['seq'] );
        $this->assertSame( (int) $p['sts'], $s['last_req'] );
    }

    public function testContinuesSessionFromJsTrackerCookies(): void {

        $now = time();
        $tracker = $this->tracker( [
            'owa_v' => [ $this->jsCookie( [ 'vid' => '5000000000123456789', 'fsts' => $now - 86400 * 3, 'nps' => '2', 'user_id' => 'member-17' ] ) ],
            'owa_s_' . self::SITE => [ $this->jsCookie( [
                'sid' => '5000000000987654321',
                'last_req' => $now - 60,
                'sts' => $now - 300,
                'seq' => 4,
                'prior_last_req' => $now - 86400,
            ] ) ],
        ] );

        $tracker->trackPageView();
        $p = $this->transport->lastParams();

        $this->assertSame( '5000000000123456789', $p['visitor_id'] );
        $this->assertSame( '5000000000987654321', $p['session_id'] );
        $this->assertSame( 'member-17', $p['user_id'] );
        $this->assertSame( '2', $p['nps'] );
        $this->assertSame( (string) ( $now - 300 ), $p['sts'] );
        $this->assertSame( '5', $p['event_seq'], 'counts on from the JS tracker' );

        foreach ( [ 'is_new_session_start', 'is_new_visitor_created' ] as $flag ) {

            $this->assertArrayNotHasKey( $flag, $p, $flag );
        }

        $s = $this->cookieValue( 'owa_s_' . self::SITE );
        $this->assertSame( '5000000000987654321', $s['sid'] );
        $this->assertSame( 5, $s['seq'] );
        $this->assertGreaterThanOrEqual( $now, $s['last_req'] );
        $this->assertSame( $now - 86400, $s['prior_last_req'], 'keys the JS tracker wrote are kept' );
    }

    public function testExpiredSessionStartsNewOneAndIncrementsPriorSessions(): void {

        $now = time();
        $tracker = $this->tracker( [
            'owa_v' => [ $this->jsCookie( [ 'vid' => '5000000000123456789', 'fsts' => $now - 86400 * 10, 'nps' => '0' ] ) ],
            'owa_s_' . self::SITE => [ $this->jsCookie( [
                'sid' => '5000000000987654321',
                'last_req' => $now - 3600,
                'sts' => $now - 4000,
                'seq' => 9,
            ] ) ],
        ] );

        $tracker->trackPageView();
        $p = $this->transport->lastParams();

        $this->assertNotSame( '5000000000987654321', $p['session_id'] );
        // "0" is truthy in JS; the 1.0.x SDK reset it to "0" on every session
        $this->assertSame( '1', $p['nps'] );
        $this->assertSame( 'true', $p['is_new_session_start'] );
        $this->assertArrayNotHasKey( 'is_new_visitor_created', $p );
        $this->assertSame( '1', $p['event_seq'], 'the count restarts with the session' );
        $this->assertEqualsWithDelta( $now, (int) $p['sts'], 5 );

        $s = $this->cookieValue( 'owa_s_' . self::SITE );
        $this->assertSame( $p['session_id'], $s['sid'] );
        $this->assertSame( 1, $s['seq'] );
    }

    public function testNewVisitorStartsNewSessionWhateverTheSessionStoreSays(): void {

        $now = time();
        $tracker = $this->tracker( [
            'owa_s_' . self::SITE => [ $this->jsCookie( [ 'sid' => '5000000000987654321', 'last_req' => $now - 30, 'sts' => $now - 60 ] ) ],
        ] );

        $tracker->trackPageView();
        $p = $this->transport->lastParams();

        $this->assertNotSame( '5000000000987654321', $p['session_id'] );
        $this->assertSame( 'true', $p['is_new_visitor_created'] );
        $this->assertSame( 'true', $p['is_new_session_start'] );
    }

    public function testSessionCookieIsNotWrittenWhenLogRequestFails(): void {

        $this->transport->queue( new Response( 503 ) );
        $tracker = $this->tracker();

        $this->assertFalse( @$tracker->trackPageView() );
        $this->assertNull( $this->cookieValue( 'owa_s_' . self::SITE ) );
        $this->assertIsArray( $this->cookieValue( 'owa_v' ) );
        $this->assertSame( [ 'HTTP 503' ], $tracker->getLastErrors() );
    }

    public function testNoContentAndRedirectAreAccepted(): void {

        $this->transport->queue( new Response( 204 ), new Response( 302 ) );
        $tracker = $this->tracker();

        $this->assertTrue( $tracker->trackPageView() );
        $this->assertTrue( $tracker->trackCustomEvent( 'signup' ) );
    }

    public function testSessionCookieIsNotWrittenOnTransportFailure(): void {

        $this->transport->queue( new Response( 0, '', [], 'Connection refused' ) );
        $tracker = $this->tracker();

        $this->assertFalse( @$tracker->trackPageView() );
        $this->assertNull( $this->cookieValue( 'owa_s_' . self::SITE ) );
        $this->assertSame( [ 'Connection refused' ], $tracker->getLastErrors() );
    }

    public function testMigratesLegacySessionCookieWrittenBySdk10(): void {

        $now = time();
        $hash = State::crc32AsHex( '.example.com' );
        $legacy = rawurlencode( "sid=>1600000000111222333|||last_req=>" . ( $now - 30 ) . "|||cdh=>$hash" );

        $tracker = $this->tracker( [
            'owa_v' => [ $this->jsCookie( [ 'vid' => '5000000000123456789' ] ) ],
            'owa_s' => [ $legacy ],
        ] );
        $tracker->trackPageView();

        $this->assertSame( '1600000000111222333', $this->transport->lastParams()['session_id'] );
        $this->assertSame( '', $this->cookieValue( 'owa_s' ), 'legacy cookie erased' );
        $this->assertSame( '1600000000111222333', $this->cookieValue( 'owa_s_' . self::SITE )['sid'] );
    }

    public function testLegacyCustomVarStoreIsErasedAndNotSent(): void {

        $now = time();
        $tracker = $this->tracker( [
            'owa_v' => [ $this->jsCookie( [ 'vid' => '5000000000123456789' ] ) ],
            'owa_s_' . self::SITE => [ $this->jsCookie( [ 'sid' => '5000000000987654321', 'last_req' => $now - 30 ] ) ],
            'owa_b' => [ $this->jsCookie( [ 'cv3' => 'tier=gold' ] ) ],
        ] );

        $tracker->trackPageView();

        $this->assertArrayNotHasKey( 'cv3', $this->transport->lastParams() );
        $this->assertSame( '', $this->cookieValue( 'owa_b' ) );
    }

    public function testIgnoresCookiesHashedToAnotherDomain(): void {

        $tracker = $this->tracker( [
            'owa_v' => [ $this->jsCookie( [ 'vid' => '5000000000123456789' ], '.other.org' ) ],
        ] );

        $tracker->trackPageView();

        $this->assertNotSame( '5000000000123456789', $this->transport->lastParams()['visitor_id'] );
    }

    public function testCampaignTagsTravelInThePageLocation(): void {

        $_SERVER['REQUEST_URI'] = '/?utm_medium=email&owa_campaign=fall';

        $this->tracker()->trackPageView();
        $p = $this->transport->lastParams();

        $this->assertSame( 'https://www.example.com/?utm_medium=email&owa_campaign=fall', $p['page_location'] );
        $this->assertArrayNotHasKey( 'attribs', $p );
        $this->assertNull( $this->cookieValue( 'owa_c' ), 'no attribution cookie: OWA attributes on the server' );
    }

    public function testForwardsVisitorHeaders(): void {

        $_SERVER += [
            'HTTP_X_FORWARDED_FOR'      => '198.51.100.7',
            'HTTP_ACCEPT_LANGUAGE'      => 'de-DE,de;q=0.9',
            'HTTP_ACCEPT_ENCODING'      => 'gzip, deflate, br, zstd',
            'HTTP_SEC_FETCH_SITE'       => 'none',
            'HTTP_SEC_FETCH_MODE'       => 'navigate',
            'HTTP_SEC_FETCH_DEST'       => 'document',
            'HTTP_SEC_CH_UA'            => '"Chromium";v="140", "Not=A?Brand";v="24"',
            'HTTP_SEC_CH_UA_MOBILE'     => '?0',
            'HTTP_SEC_CH_UA_PLATFORM'   => '"Linux"',
        ];

        $this->tracker()->trackPageView();
        $h = $this->transport->last()['headers'];

        $this->assertSame( 'Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0', $h['User-Agent'] );
        $this->assertSame( '198.51.100.7, 203.0.113.9', $h['X-Forwarded-For'] );
        $this->assertSame( 'de-DE,de;q=0.9', $h['Accept-Language'] );
        $this->assertSame( 'gzip, deflate, br, zstd', $h['Accept-Encoding'] );
        $this->assertSame( 'navigate', $h['Sec-Fetch-Mode'] );
        $this->assertSame( 'none', $h['Sec-Fetch-Site'] );
        $this->assertSame( 'document', $h['Sec-Fetch-Dest'] );
        $this->assertSame( '"Chromium";v="140", "Not=A?Brand";v="24"', $h['Sec-CH-UA'] );
        $this->assertSame( '?0', $h['Sec-CH-UA-Mobile'] );
        $this->assertSame( '"Linux"', $h['Sec-CH-UA-Platform'] );
        $this->assertSame( 'https://www.example.com/', $h['Referer'], 'the page origin' );
    }

    public function testBrowserHeadersTheVisitorDidNotSendAreNotInvented(): void {

        $this->tracker()->trackPageView();
        $h = $this->transport->last()['headers'];

        foreach ( [ 'Sec-Fetch-Mode', 'Sec-CH-UA', 'Accept-Encoding', 'Accept-Language' ] as $header ) {

            $this->assertArrayNotHasKey( $header, $h, $header );
        }
    }

    public function testExplicitIpAndUserAgentWin(): void {

        $tracker = $this->tracker();
        $tracker->setIpAddress( '192.0.2.44' );
        $tracker->setUserAgent( 'Custom/1.0' );
        $tracker->trackPageView();

        $h = $this->transport->last()['headers'];

        $this->assertSame( '192.0.2.44', $h['X-Forwarded-For'] );
        $this->assertSame( 'Custom/1.0', $h['User-Agent'] );
    }

    public function testTransactionSendsPurchaseWithItemsAndNoBillingAddress(): void {

        $tracker = $this->tracker();
        $tracker->addTransaction( 1001, 'web', '25.00', 0, 5, 'paypal', 'Oakland', 'CA', 'US' );

        $this->assertTrue( $tracker->addTransactionLineItem( 1001, 'SKU-1', 'Mug', 'kitchen', '10.5', 2 ) );
        $this->assertTrue( $tracker->addTransactionLineItem( 1001, '', 'Gift wrap' ) );
        $this->assertFalse( $tracker->addTransactionLineItem( 1001 ), 'neither sku nor name' );

        $tracker->trackTransaction();
        $p = $this->transport->lastParams();

        $this->assertSame( 'purchase', $p['event_type'] );
        $this->assertSame( '1001', $p['ct_order_id'] );
        $this->assertSame( '25.00', $p['ct_total'] );
        $this->assertSame( '5', $p['ct_shipping'] );
        $this->assertSame( 'paypal', $p['ct_gateway'] );

        foreach ( [ 'ct_country', 'ct_state', 'ct_city' ] as $gone ) {

            $this->assertArrayNotHasKey( $gone, $p, $gone );
        }

        $this->assertSame( [
            [ 'item_id' => 'SKU-1', 'item_name' => 'Mug', 'item_category' => 'kitchen', 'price' => '10.5', 'quantity' => '2' ],
            [ 'item_name' => 'Gift wrap' ],
        ], $p['ct_line_items'] );
        $this->assertArrayHasKey( 'session_id', $p );
    }

    public function testLineItemWithoutTransactionIsRefused(): void {

        $this->assertFalse( $this->tracker()->addTransactionLineItem( 1, 'SKU-1' ) );
    }

    public function testTrackPurchase(): void {

        $tracker = $this->tracker();

        $this->assertTrue( $tracker->trackPurchase( [
            'transaction_id' => ' T-77 ',
            'value'          => 30,
            'tax'            => '2.40',
            'shipping'       => 'n/a',
            'currency'       => 'eur',
            'affiliation'    => 'web shop',
            'coupon'         => 'SPRING',
            'items'          => [
                [ 'item_id' => 'SKU-1', 'price' => 15, 'quantity' => 2, 'discount' => 1, 'colour' => 'red' ],
                [ 'price' => 3 ],
            ],
        ] ) );

        $p = $this->transport->lastParams();

        $this->assertSame( 'purchase', $p['event_type'] );
        $this->assertSame( 'T-77', $p['ct_order_id'] );
        $this->assertSame( '30', $p['ct_value'] );
        $this->assertSame( '2.40', $p['ct_tax'] );
        $this->assertArrayNotHasKey( 'ct_shipping', $p, 'not a number' );
        $this->assertSame( 'EUR', $p['currency'] );
        $this->assertSame( 'web shop', $p['ct_order_source'] );
        $this->assertSame( 'SPRING', $p['coupon'] );
        $this->assertSame( [ [ 'item_id' => 'SKU-1', 'price' => '15', 'quantity' => '2', 'discount' => '1' ] ], $p['ct_line_items'] );
    }

    public function testTrackPurchaseLaterForAStoredVisitor(): void {

        $tracker = $this->tracker();

        $this->assertTrue( $tracker->trackPurchase( [
            'transaction_id' => 'T-78',
            'value'          => 9,
            'visitor_id'     => '5000000000123456789',
            'session_id'     => '5000000000987654321',
        ] ) );

        $p = $this->transport->lastParams();

        $this->assertSame( '5000000000123456789', $p['visitor_id'] );
        $this->assertSame( '5000000000987654321', $p['session_id'] );
        $this->assertSame( [], $this->written );
    }

    public function testTrackRefund(): void {

        $tracker = $this->tracker();

        $this->assertTrue( $tracker->trackRefund( [ 'transaction_id' => 'T-77', 'value' => 30, 'currency' => 'EUR', 'coupon' => 'ignored' ] ) );

        $p = $this->transport->lastParams();

        $this->assertSame( 'refund', $p['event_type'] );
        $this->assertSame( 'T-77', $p['ct_order_id'] );
        $this->assertSame( '30', $p['ct_value'] );
        $this->assertArrayNotHasKey( 'ct_line_items', $p, 'no items: the whole purchase' );
        $this->assertArrayNotHasKey( 'coupon', $p );
    }

    public function testOrderWithoutTransactionIdIsNotSent(): void {

        $tracker = $this->tracker();

        $this->assertFalse( $tracker->trackPurchase( [ 'value' => 3 ] ) );
        $this->assertSame( [ 'Not sent: a purchase needs a transaction_id.' ], $tracker->getLastErrors() );
        $this->assertSame( [], $this->transport->requests );
    }

    public function testRespectsDoNotTrackAndErasesTrackerCookies(): void {

        $_SERVER['HTTP_DNT'] = '1';
        $tracker = $this->tracker( [
            'owa_v' => [ $this->jsCookie( [ 'vid' => '5000000000123456789' ] ) ],
            'owa_s_' . self::SITE => [ $this->jsCookie( [ 'sid' => '5000000000987654321' ] ) ],
            'owa_c' => [ $this->jsCookie( [ 'attribs' => [] ] ) ],
            'owa_overlay' => [ 'keep' ],
        ] );

        $this->assertFalse( $tracker->trackPageView() );
        $this->assertSame( [], $this->transport->requests );

        $erased = array_column( $this->written, 'value', 'name' );
        ksort( $erased );

        $this->assertSame( [ 'owa_c' => '', 'owa_s_' . self::SITE => '', 'owa_v' => '' ], $erased );
    }

    public function testRespectsGlobalPrivacyControl(): void {

        $_SERVER['HTTP_SEC_GPC'] = '1';

        $this->assertFalse( $this->tracker()->trackPageView() );
        $this->assertSame( [], $this->transport->requests );
    }

    public function testPrivacySignalsCanBeIgnored(): void {

        $_SERVER['HTTP_DNT'] = '1';
        $_SERVER['HTTP_SEC_GPC'] = '1';

        $this->assertTrue( $this->tracker( [], [ 'respect_do_not_track' => false ] )->trackPageView() );
    }

    public function testNoSiteIdSendsNothing(): void {

        $tracker = $this->tracker();
        $tracker->setSiteId( '' );

        $this->assertFalse( $tracker->trackPageView() );
        $this->assertSame( [], $this->transport->requests );
        $this->assertSame( [ 'No site id set. Call setSiteId() before tracking.' ], $tracker->getLastErrors() );
    }

    public function testLongPayloadIsPosted(): void {

        $tracker = $this->tracker();
        $tracker->setEventProperty( 'notes', str_repeat( 'x', 2500 ) );
        $tracker->trackPageView();

        $req = $this->transport->last();

        $this->assertSame( 'POST', $req['method'] );
        $this->assertSame( 'https://owa.example.com/owa/log.php', $req['url'] );
        $this->assertSame( 'application/x-www-form-urlencoded', $req['headers']['Content-Type'] );
        $this->assertSame( 'page_view', $this->transport->lastParams()['event_type'] );
    }

    public function testSecondEventOnSamePageSharesSessionAndSpendsOneShotFlags(): void {

        $tracker = $this->tracker();
        $tracker->trackPageView();
        $first = $this->transport->lastParams();

        $tracker->trackCustomEvent( 'signup', [ 'eps_form' => 'footer' ] );
        $second = $this->transport->lastParams();

        $this->assertSame( 'signup', $second['event_type'] );
        $this->assertSame( 'footer', $second['eps_form'] );
        $this->assertSame( $first['session_id'], $second['session_id'] );
        $this->assertSame( $first['visitor_id'], $second['visitor_id'] );
        $this->assertSame( '1', $first['event_seq'] );
        $this->assertSame( '2', $second['event_seq'] );
        $this->assertArrayNotHasKey( 'is_new_session_start', $second );
        $this->assertArrayNotHasKey( 'is_new_visitor_created', $second );
        $this->assertSame( 2, $this->cookieValue( 'owa_s_' . self::SITE )['seq'] );
    }

    public function testPageViewOfAnotherUrl(): void {

        $this->tracker()->trackPageView( 'https://www.example.com/virtual/step-2' );

        $p = $this->transport->lastParams();

        $this->assertSame( 'page_view', $p['event_type'] );
        $this->assertSame( 'https://www.example.com/virtual/step-2', $p['page_location'] );
    }

    public function testEventPropertyBeatsPageAndState(): void {

        $tracker = $this->tracker();

        $event = new TrackingEvent();
        $event->set( 'page_url', 'https://www.example.com/event' );
        $event->set( 'page_title', 'From the event' );
        $tracker->setPageTitle( 'From the page' );
        $tracker->trackPageView( $event );

        $p = $this->transport->lastParams();

        $this->assertSame( 'https://www.example.com/event', $p['page_location'], 'page_url is the 1.x name' );
        $this->assertArrayNotHasKey( 'page_url', $p );
        $this->assertSame( 'From the event', $p['page_title'] );
    }

    public function testCustomProperties(): void {

        $tracker = $this->tracker();

        $this->assertTrue( $tracker->setEventProperty( 'section', 'shop' ) );
        $this->assertTrue( $tracker->setEventProperty( 'stock', 12 ) );
        $this->assertTrue( $tracker->setUserProperty( 'plan', 'pro' ) );
        $this->assertTrue( $tracker->setUserProperty( 'ltv', 99.5 ) );
        $this->assertFalse( $tracker->setEventProperty( '1st', 'x' ) );
        $this->assertFalse( $tracker->setUserProperty( 'has-dash', 'x' ) );
        $this->assertFalse( $tracker->setEventProperty( str_repeat( 'k', 41 ), 'x' ) );
        $tracker->trackPageView();

        $p = $this->transport->lastParams();

        $this->assertSame( 'shop', $p['eps_section'] );
        $this->assertSame( '12', $p['epn_stock'] );
        $this->assertSame( 'pro', $p['vps_plan'] );
        $this->assertSame( '99.5', $p['vpn_ltv'] );
        $this->assertSame( [], preg_grep( '/1st|has-dash|kkkk/', array_keys( $p ) ) );
        $this->assertArrayNotHasKey( 'plan', $this->cookieValue( 'owa_v' ), 'user properties are not stored in a cookie' );
    }

    public function testTrackCustomEventSendsPropertiesUnderTheNamesGiven(): void {

        $tracker = $this->tracker();

        $this->assertTrue( $tracker->trackCustomEvent( 'video_play', [ 'eps_title' => 'Intro', 'epn_seconds' => 42, 'search_term' => 'soup' ] ) );

        $p = $this->transport->lastParams();

        $this->assertSame( 'video_play', $p['event_type'] );
        $this->assertSame( 'Intro', $p['eps_title'] );
        $this->assertSame( '42', $p['epn_seconds'] );
        $this->assertSame( 'soup', $p['search_term'] );
        $this->assertSame( '1', $p['event_seq'] );
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: string}>
     */
    public static function refusedCustomEvents(): array {

        return [
            'reserved'          => [ 'purchase', [], 'Event name purchase refused: OWA reserves it.' ],
            'reserved any case' => [ 'Page_View', [], 'Event name Page_View refused: OWA reserves it.' ],
            'owa_ prefix'       => [ 'owa_thing', [], 'Event name owa_thing refused: OWA reserves it.' ],
            'dotted 1.x name'   => [ 'base.feed_request', [], 'Event name base.feed_request refused: it must start with a letter and contain only letters, digits and underscores (max 40).' ],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider( 'refusedCustomEvents' )]
    public function testRefusedCustomEventIsNotSent( string $name, array $properties, string $error ): void {

        $tracker = $this->tracker();

        $this->assertFalse( $tracker->trackCustomEvent( $name, $properties ) );
        $this->assertSame( [ $error ], $tracker->getLastErrors() );
        $this->assertSame( [], $this->transport->requests );
    }

    public function testSiteSearchSendsTheFirstSearchTermFound(): void {

        $_SERVER['REQUEST_URI'] = '/results?page=2&s=&query=chicken+soup&keyword=later&q2=x';

        $this->assertTrue( $this->tracker()->trackSiteSearch() );

        $p = $this->transport->lastParams();

        $this->assertSame( 'view_search_results', $p['event_type'] );
        $this->assertSame( 'chicken soup', $p['search_term'], 'an empty s is passed over; query comes before keyword' );
    }

    public function testSiteSearchWithItsOwnParameters(): void {

        $_SERVER['REQUEST_URI'] = '/results?q=default&term=%E2%82%AC+deals&term=second';

        $tracker = $this->tracker();
        $tracker->setSearchQueryParams( [ ' term ', '' ] );

        $this->assertTrue( $tracker->trackSiteSearch() );
        $this->assertSame( '€ deals', $this->transport->lastParams()['search_term'], 'the first value' );

        $this->assertTrue( $tracker->trackSiteSearch( [ 'q' ] ) );
        $this->assertSame( 'default', $this->transport->lastParams()['search_term'] );
    }

    public function testNoSearchTermSendsNothing(): void {

        $tracker = $this->tracker();

        $this->assertFalse( $tracker->trackSiteSearch() );
        $this->assertSame( [], $tracker->getLastErrors() );
        $this->assertSame( [], $this->transport->requests );
    }

    public function testSdk1TrackActionIsSentAsTrackAction(): void {

        $tracker = $this->tracker();

        $this->assertTrue( $tracker->trackAction( 'Recipe Print', 'Cooking', 'Soup', 10 ) );

        $p = $this->transport->lastParams();

        $this->assertSame( 'track.action', $p['event_type'] );
        $this->assertSame( 'Recipe Print', $p['action_name'] );
        $this->assertSame( 'Cooking', $p['action_group'] );
        $this->assertSame( 'Soup', $p['action_label'] );
        $this->assertSame( '10', $p['numeric_value'] );

        $tracker->trackAction( 'signup' );
        $p = $this->transport->lastParams();

        foreach ( [ 'action_group', 'action_label', 'numeric_value' ] as $gone ) {

            $this->assertArrayNotHasKey( $gone, $p, $gone );
        }
    }

    public function testSdk1PageAndUserSetters(): void {

        $tracker = $this->tracker();
        $tracker->setPageType( 'article' );
        $tracker->setUserName( ' Member 17 ' );
        $tracker->setUserEmail( 'm17@example.com' );
        $tracker->trackSyndicationFeed( 'atom', 'sub-1' );

        $p = $this->transport->lastParams();

        $this->assertSame( 'feed_request', $p['event_type'] );
        $this->assertSame( 'atom', $p['eps_feed_format'] );
        $this->assertSame( 'sub-1', $p['eps_feed_subscription_id'] );
        $this->assertSame( 'article', $p['content_group'] );
        $this->assertSame( 'Member 17', $p['vps_user_name'] );
        $this->assertSame( 'm17@example.com', $p['vps_user_email'] );
        $this->assertArrayNotHasKey( 'user_name', $this->cookieValue( 'owa_v' ) );
    }

    public function testSdk1CustomVariables(): void {

        $tracker = $this->tracker();
        $tracker->setCustomVar( 1, 'Section', 'shop' );
        $tracker->setCustomVar( 2, 'plan', 'pro', 'session' );
        $tracker->setCustomVar( 3, 'Member Type', 'gold', 'visitor' );
        $tracker->setCustomVar( 4, '2nd-try', 'x' );
        $tracker->deleteCustomVar( 1 );

        $this->assertSame( '', $tracker->getCustomVar( 3 ), 'no-op' );

        $tracker->trackPageView();
        $p = $this->transport->lastParams();

        $this->assertSame( 'shop', $p['eps_section'], 'lower-cased, as OWA stores a 1.x name; deleteCustomVar() does nothing' );
        $this->assertSame( 'pro', $p['eps_plan'] );
        $this->assertSame( 'gold', $p['vps_member_type'] );
        $this->assertSame( 'x', $p['eps_cv_2nd_try'] );
        $this->assertSame( [], preg_grep( '/^cv\\d/', array_keys( $p ) ) );
    }

    public function testSdk1DelayedTransaction(): void {

        $_SERVER['HTTP_SEC_FETCH_MODE'] = 'navigate';

        $tracker = $this->tracker();
        $tracker->addTransaction( 'order-9', 'web', 10.5, 1, 2, 'stripe', 'Berlin', 'BE', 'DE', 'https://www.example.com/thanks', '5000000000987654321', '5000000000123456789' );
        $tracker->addTransactionLineItem( 'order-9', 'SKU-1', 'Mug', 'kitchen', 10, 2 );

        $this->assertTrue( $tracker->trackTransaction() );

        $req = $this->transport->last();
        $p = $this->transport->lastParams();

        $this->assertSame( 'purchase', $p['event_type'] );
        $this->assertSame( '5000000000987654321', $p['session_id'] );
        $this->assertSame( '5000000000123456789', $p['visitor_id'] );
        $this->assertSame( 'https://www.example.com/thanks', $p['page_location'] );
        $this->assertSame( 'SKU-1', $p['ct_line_items'][0]['item_id'] );
        $this->assertArrayNotHasKey( 'event_seq', $p );
        $this->assertSame( TrackerClient::USER_AGENT, $req['headers']['User-Agent'] );
        $this->assertArrayNotHasKey( 'X-Forwarded-For', $req['headers'] );
        $this->assertArrayNotHasKey( 'Sec-Fetch-Mode', $req['headers'] );
        $this->assertSame( [], $this->written, 'stateless tracking sets no cookies' );
    }

    public function testSdk1DelayedTransactionWithoutVisitorIdIsNotSentAndIsLogged(): void {

        $log = tempnam( sys_get_temp_dir(), 'owa-sdk-test-' );
        $previous = ini_set( 'error_log', $log );

        try {

            $tracker = $this->tracker();
            $tracker->addTransaction( 'order-9', 'web', 10.5, 0, 0, '', '', '', '', '', '5000000000987654321' );

            $this->assertFalse( $tracker->trackTransaction() );

        } finally {

            ini_set( 'error_log', (string) $previous );
            $written = (string) file_get_contents( $log );
            unlink( $log );
        }

        $this->assertSame( [ 'Not sent: the event has no visitor_id.' ], $tracker->getLastErrors() );
        $this->assertSame( [], $this->transport->requests );
        $this->assertStringContainsString( 'OWA SDK: purchase Not sent: the event has no visitor_id.', $written );
        $this->assertStringNotContainsString( '5000000000987654321', $written, 'no visitor data in the log' );
    }

    public function testSdk1CampaignSettersDoNothing(): void {

        $_SERVER['REQUEST_URI'] = '/?promo=fall';

        $tracker = $this->tracker( [], [ 'trafficAttributionMode' => 'original', 'campaignAttributionWindow' => 30 ] );
        $tracker->setCampaignNameKey( 'promo' );
        $tracker->setCampaignMediumKey( 'm' );
        $tracker->setCampaignSourceKey( 's' );
        $tracker->setCampaignSearchTermsKey( 't' );
        $tracker->setCampaignAdKey( 'a' );
        $tracker->setCampaignAdTypeKey( 'at' );
        $tracker->addOrganicSearchEngine( 'search.example', 'q' );

        $this->assertTrue( $tracker->trackPageView() );
        $this->assertSame( 'https://www.example.com/?promo=fall', $this->transport->lastParams()['page_location'] );
        $this->assertNull( $this->cookieValue( 'owa_c' ) );
    }

    public function testUserIdIsKeptOnTheVisitorUntilCleared(): void {

        $tracker = $this->tracker();
        $tracker->setUserId( ' member-17 ' );
        $tracker->trackPageView();

        $this->assertSame( 'member-17', $this->transport->lastParams()['user_id'] );
        $this->assertSame( 'member-17', $this->cookieValue( 'owa_v' )['user_id'] );

        $tracker->setUserId();
        $tracker->trackCustomEvent( 'sign_out' );

        $this->assertArrayNotHasKey( 'user_id', $this->transport->lastParams() );
        $this->assertArrayNotHasKey( 'user_id', $this->cookieValue( 'owa_v' ) );
    }

    public function testContentGroupCurrencyAndConsent(): void {

        $tracker = $this->tracker();
        $tracker->setContentGroup( 'article' );
        $tracker->setCurrency( ' eur ' );
        $tracker->setConsentState( 'Granted' );
        $tracker->trackPageView();

        $p = $this->transport->lastParams();

        $this->assertSame( 'article', $p['content_group'] );
        $this->assertSame( 'EUR', $p['currency'] );
        $this->assertSame( 'granted', $p['consent_state'] );

        $tracker->setContentGroup( 'product' );
        $tracker->setConsentState( 'maybe' );
        $tracker->trackCustomEvent( 'view_item' );

        $p = $this->transport->lastParams();

        $this->assertSame( 'product', $p['content_group'] );
        $this->assertSame( 'granted', $p['consent_state'], 'an unknown state is ignored' );
    }

    public function testVisitorAndSessionIdsAreReadableAfterTracking(): void {

        $tracker = $this->tracker();

        $this->assertNull( $tracker->getVisitorId() );

        $tracker->trackPageView();
        $p = $this->transport->lastParams();

        $this->assertSame( $p['visitor_id'], $tracker->getVisitorId() );
        $this->assertSame( $p['session_id'], $tracker->getSessionId() );
    }

    public function testCookiesAreSecureOnHttps(): void {

        $this->tracker()->trackPageView();

        $this->assertTrue( $this->lastWrite( 'owa_v' )['options']['secure'] );
        $this->assertSame( '.example.com', $this->lastWrite( 'owa_v' )['options']['domain'] );
    }

    public function testRunsWithoutWebServerVariables(): void {

        $_SERVER = [];

        $this->assertTrue( $this->tracker()->trackPageView() );
        $this->assertSame( TrackerClient::USER_AGENT, $this->transport->last()['headers']['User-Agent'] );
        $this->assertArrayNotHasKey( 'Referer', $this->transport->last()['headers'] );
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function cookieDomains(): array {

        return [
            'host, www stripped'     => [ '', 'www.example.com', '.example.com' ],
            'host with port'         => [ '', 'example.com:8080', '.example.com' ],
            'explicit keeps www'     => [ 'www.example.com', 'ignored.test', '.www.example.com' ],
            'explicit leading dot'   => [ '.example.com', '', '.example.com' ],
            'nothing to resolve'     => [ '', '', '' ],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider( 'cookieDomains' )]
    public function testResolveCookieDomain( string $domain, string $host, string $expected ): void {

        $this->assertSame( $expected, TrackerClient::resolveCookieDomain( $domain, $host ) );
    }

    private function lastWrite( string $name ): array {

        foreach ( array_reverse( $this->written ) as $w ) {

            if ( $w['name'] === $name ) {

                return $w;
            }
        }

        $this->fail( "$name was never written" );
    }
}
