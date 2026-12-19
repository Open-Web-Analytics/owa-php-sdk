<?php

namespace OwaSdk\Tests\Contract;

use OwaSdk\Tests\Support\FakeTransport;
use OwaSdk\Tracker\TrackerClient;
use PHPUnit\Framework\TestCase;

/**
 * What the tracker sends against what OWA Server reads: the beacon contract
 * its JS tracker is held to (tests/fixtures/beacon_contracts.json) and the
 * properties log.php admits (tracking_properties.json). log.php drops a name
 * it does not admit without a word, so this is the only place such a loss
 * shows.
 */
class BeaconContractTest extends TestCase {

    const SITE = 'aaaabbbbccccddddeeeeffff00001111';

    const CUSTOM_PROPERTY = '/^(eps|epn|vps|vpn)_[A-Za-z][A-Za-z0-9_]{0,39}$/';

    /**
     * Contract names only a browser can send.
     */
    const BROWSER_ONLY_PROPERTIES = [
        'screen_resolution' => 'the screen is the browser\'s',
    ];

    private FakeTransport $transport;

    protected function setUp(): void {

        $_SERVER = [
            'HTTP_HOST'         => 'www.example.com',
            'REQUEST_URI'       => '/results?q=soup',
            'HTTPS'             => 'on',
            'HTTP_USER_AGENT'   => 'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0',
            'HTTP_REFERER'      => 'https://search.example.net/',
            'REMOTE_ADDR'       => '203.0.113.9',
        ];

        $this->transport = new FakeTransport();
    }

    private function tracker(): TrackerClient {

        $tracker = new TrackerClient( [
            'instance_url'  => 'https://owa.example.com/',
            'transport'     => $this->transport,
            'cookies'       => [],
            'cookie_writer' => fn() => null,
        ] );

        $tracker->setSiteId( self::SITE );

        return $tracker;
    }

    /**
     * Every kind of request the tracker sends, with every property it can
     * carry set.
     *
     * @return array<string, array<string, mixed>> scenario => the request's params
     */
    private function sent(): array {

        $t = $this->tracker();
        $t->setPageTitle( 'Results' );
        $t->setContentGroup( 'search' );
        $t->setUserId( 'member-17' );
        $t->setCurrency( 'EUR' );
        $t->setConsentState( 'granted' );
        $t->setEventProperty( 'section', 'shop' );
        $t->setUserProperty( 'plan', 'pro' );
        $t->setUserName( 'Member 17' );

        $sent = [];
        $last = fn() => $this->transport->lastParams();

        $t->trackPageView();                                                   $sent['page_view'] = $last();
        $t->trackSiteSearch();                                                 $sent['view_search_results'] = $last();
        $t->trackCustomEvent( 'video_play', [ 'eps_title' => 'Intro' ] );      $sent['custom'] = $last();
        $t->trackPurchase( [
            'transaction_id' => 'T-1', 'value' => 30, 'tax' => 2, 'shipping' => 5, 'currency' => 'EUR',
            'affiliation' => 'web', 'coupon' => 'SPRING',
            'items' => [ [ 'item_id' => 'SKU-1', 'item_name' => 'Mug', 'item_category' => 'kitchen', 'item_brand' => 'B',
                           'item_variant' => 'red', 'coupon' => 'X', 'price' => 15, 'quantity' => 2, 'discount' => 1 ] ],
        ] );                                                                   $sent['purchase.trackPurchase'] = $last();
        $t->addTransaction( 'T-2', 'web', 12.5, 1, 2, 'stripe' );
        $t->addTransactionLineItem( 'T-2', 'SKU-2', 'Pan', 'kitchen', 9.5, 1 );
        $t->trackTransaction();                                                $sent['purchase'] = $last();
        $t->trackRefund( [ 'transaction_id' => 'T-1', 'value' => 15, 'items' => [ [ 'item_id' => 'SKU-1', 'price' => 15, 'quantity' => 1 ] ] ] );
                                                                               $sent['refund'] = $last();
        $t->trackAction( 'Recipe Print', 'Cooking', 'Soup', 10 );              $sent['track.action'] = $last();
        $t->trackSyndicationFeed( 'rss', 'sub-1' );                            $sent['feed'] = $last();
        $t->trackPurchase( [ 'transaction_id' => 'T-3', 'value' => 7, 'visitor_id' => '5000000000123456789', 'session_id' => '5000000000987654321' ] );
                                                                               $sent['purchase.later'] = $last();

        $this->assertCount( count( $sent ), $this->transport->requests, 'every scenario sent one request' );

        return $sent;
    }

    /**
     * @return array<string, true> the names log.php admits: registered properties, their wire names, and every name of the current contract
     */
    private static function admitted(): array {

        $names = [];

        foreach ( OwaSource::json( OwaSource::TRACKING_PROPERTIES ) as $name => $property ) {

            $names[ $name ] = true;

            foreach ( (array) ( $property['from'] ?? [] ) as $wire ) {

                $names[ (string) $wire ] = true;
            }
        }

        // OWA's WireSurfaceEnumeratedTest holds every name of the current contract to being declared
        foreach ( self::currentContract() as $fields ) {

            foreach ( $fields as $field ) {

                $names[ $field ] = true;
            }
        }

        return $names;
    }

    /**
     * @return array<string, list<string>> event => property names, of the contract's newest beacon version
     */
    private static function currentContract(): array {

        $contracts = OwaSource::json( OwaSource::BEACON_CONTRACTS );
        $versions = array_filter( array_keys( $contracts ), 'is_numeric' );

        return (array) $contracts[ max( $versions ) ];
    }

    /**
     * @return array<string, true> event types OWA registers properties for
     */
    private static function registeredEvents(): array {

        $events = [];

        foreach ( OwaSource::json( OwaSource::TRACKING_PROPERTIES ) as $property ) {

            foreach ( (array) ( $property['events'] ?? [] ) as $event ) {

                $events[ (string) $event ] = true;
            }
        }

        return $events;
    }

    public function testBeaconVersionIsTheContractsNewest(): void {

        $versions = array_filter( array_keys( OwaSource::json( OwaSource::BEACON_CONTRACTS ) ), 'is_numeric' );

        $this->assertSame( (int) max( $versions ), TrackerClient::BEACON_VERSION );
    }

    public function testEveryNameSentIsOneOwaReads(): void {

        $admitted = self::admitted();
        $v1_action = (array) ( OwaSource::json( OwaSource::BEACON_CONTRACTS )['1']['track.action'] ?? [] );
        $dropped = [];

        foreach ( $this->sent() as $scenario => $params ) {

            foreach ( array_keys( $params ) as $name ) {

                $ok = isset( $admitted[ $name ] )
                    || preg_match( self::CUSTOM_PROPERTY, $name )
                    // OWA reshapes 1.x's track.action from its own fields
                    || ( $params['event_type'] === 'track.action' && in_array( $name, $v1_action, true ) );

                if ( ! $ok ) {

                    $dropped[] = "{$scenario}: {$name}";
                }
            }
        }

        $this->assertSame( [], $dropped, 'names log.php would drop' );
    }

    public function testEveryEventTypeSentIsOneOwaTakes(): void {

        $contract = self::currentContract();
        $known = self::registeredEvents();

        foreach ( array_keys( $contract ) as $key ) {

            $known[ explode( '.', $key )[0] ] = true;
        }

        $refused = [];

        foreach ( $this->sent() as $scenario => $params ) {

            $type = $params['event_type'];
            $custom = $scenario === 'custom' || $scenario === 'feed';

            if ( ! isset( $known[ $type ] ) && $type !== 'track.action' && ! $custom ) {

                $refused[] = "{$scenario}: {$type}";
            }
        }

        $this->assertSame( [], $refused );
    }

    public function testEveryContractPropertyIsSent(): void {

        $sent = $this->sent();
        $contract = self::currentContract();
        $missing = [];

        $pairs = [
            'page_view'              => 'page_view',
            'purchase'               => 'purchase',
            'purchase.trackPurchase' => 'purchase.trackPurchase',
            'refund'                 => 'refund',
            'my_custom_event'        => 'custom',
        ];

        foreach ( $pairs as $contract_key => $scenario ) {

            $this->assertArrayHasKey( $contract_key, $contract, "the contract has no {$contract_key}" );

            foreach ( $contract[ $contract_key ] as $name ) {

                // a custom event's own properties are the caller's
                if ( isset( self::BROWSER_ONLY_PROPERTIES[ $name ] ) || preg_match( self::CUSTOM_PROPERTY, $name ) ) {

                    continue;
                }

                // flags OWA reads only on a session's or a visitor's first event
                if ( in_array( $name, [ 'is_new_session_start', 'is_new_visitor_created' ], true ) && $scenario !== 'page_view' ) {

                    continue;
                }

                if ( ! array_key_exists( $name, $sent[ $scenario ] ) ) {

                    $missing[] = "{$contract_key}: {$name}";
                }
            }
        }

        $this->assertSame( [], $missing, 'the JS tracker sends these and the SDK does not: send them, or list them in BROWSER_ONLY_PROPERTIES with a reason' );
    }

    public function testEveryBrowserOnlyPropertyIsStillInTheContract(): void {

        $all = array_merge( ...array_values( self::currentContract() ) );

        foreach ( array_keys( self::BROWSER_ONLY_PROPERTIES ) as $name ) {

            $this->assertContains( $name, $all, "{$name} is no longer in the contract" );
        }
    }
}
