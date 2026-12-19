<?php

namespace OwaSdk\Tests\Contract;

use OwaSdk\Tracker\TrackerClient;
use PHPUnit\Framework\TestCase;

/**
 * The tracker's methods against the OWA JS tracker's commands: same names,
 * same parameters in the same order. Each list below needs its reason, and
 * the last test checks every entry still applies.
 */
class TrackerCommandsTest extends TestCase {

    /**
     * Commands with no server-side meaning.
     */
    const BROWSER_ONLY = [
        'setDebug'            => 'browser console logging; the SDK has the debug setting',
        'checkForLinkedState' => 'reads state passed between browser windows',
        'shareStateByLink'    => 'decorates links in the page',
        'shareStateByPost'    => 'decorates forms in the page',
        'setEndpoint'         => 'the SDK has the instance_url setting',
        'setLoggerEndpoint'   => 'the SDK has the instance_url setting',
        'setApiEndpoint'      => 'the SDK has the instance_url setting',
        'trackRouteChanges'   => 'single-page application routing',
        'setOption'           => "the JS tracker's option bag; the SDK takes settings at creation",
        'pause'               => 'pauses the browser command queue',
        'restart'             => 'restarts the browser command queue',
        'makeEvent'           => 'the SDK builds an event with new TrackingEvent()',
        'trackForms'          => 'DOM form listeners',
        'trackExceptions'     => 'browser script errors',
        'trackClicks'         => 'DOM click listeners',
        'trackScroll'         => 'DOM scroll listeners',
    ];

    /**
     * Trailing parameters of a command that only a browser can use.
     */
    const BROWSER_PARAMS = [
        'trackCustomEvent' => [ 'block' ],
        'trackEvent'       => [ 'block' ],
    ];

    /**
     * Commands whose SDK parameters deliberately differ from the JS ones.
     */
    const SIGNATURE_EXCEPTIONS = [
        'trackAction' => 'SDK 1.x took ( action_name, action_group, ... ); the order is kept so 1.x tracking code keeps working',
    ];

    /**
     * Public SDK methods that are not JS commands.
     */
    const SDK_ONLY = [
        'resolveCookieDomain'          => 'cookie domain helper',
        'setIpAddress'                 => "the visitor's address, which a browser sends itself",
        'setUserAgent'                 => "the visitor's user agent, which a browser sends itself",
        'getVisitorId'                 => 'stored with an order for a purchase sent later',
        'getSessionId'                 => 'stored with an order for a purchase sent later',
        'sendsPrivacySignal'           => 'reads DNT and Sec-GPC from the request',
        'trackStatelessEvent'          => 'events sent after the visit',
        'setAllGlobalEventProperties'  => 'event assembly',
        'getAllEventProperties'        => 'event assembly',
        'parse_url'                    => 'URL helper',
        'getServerParam'               => 'request reader',
        'getSiteId'                    => 'getter of setSiteId()',
        'trackSyndicationFeed'         => 'SDK 1.x method, kept for 1.x tracking code',
        'setUserEmail'                 => 'SDK 1.x method, kept for 1.x tracking code',
        'getCustomVar'                 => 'SDK 1.x method, kept for 1.x tracking code',
        'deleteCustomVar'              => 'SDK 1.x method, kept for 1.x tracking code',
        'setCampaignNameKey'           => 'SDK 1.x method, kept for 1.x tracking code',
        'setCampaignMediumKey'         => 'SDK 1.x method, kept for 1.x tracking code',
        'setCampaignSourceKey'         => 'SDK 1.x method, kept for 1.x tracking code',
        'setCampaignSearchTermsKey'    => 'SDK 1.x method, kept for 1.x tracking code',
        'setCampaignAdKey'             => 'SDK 1.x method, kept for 1.x tracking code',
        'setCampaignAdTypeKey'         => 'SDK 1.x method, kept for 1.x tracking code',
    ];

    /**
     * @return array<string, list<string>> public methods declared by TrackerClient, with parameter names
     */
    private static function sdkMethods(): array {

        $methods = [];

        foreach ( ( new \ReflectionClass( TrackerClient::class ) )->getMethods( \ReflectionMethod::IS_PUBLIC ) as $m ) {

            if ( $m->class === TrackerClient::class && ! $m->isConstructor() ) {

                $methods[ $m->name ] = array_map( fn( $p ) => $p->name, $m->getParameters() );
            }
        }

        return $methods;
    }

    public function testTrackerJsIsReadable(): void {

        // a parser that finds nothing would pass every test below
        $this->assertGreaterThan( 25, count( OwaSource::trackerCommands() ), 'commands read from Tracker.js' );
        $this->assertArrayHasKey( 'trackPageView', OwaSource::trackerCommands() );
    }

    public function testEveryCommandIsATrackerMethod(): void {

        $sdk = self::sdkMethods();
        $missing = [];

        foreach ( array_keys( OwaSource::trackerCommands() ) as $command ) {

            if ( ! isset( self::BROWSER_ONLY[ $command ] ) && ! array_key_exists( $command, $sdk ) ) {

                $missing[] = $command;
            }
        }

        $this->assertSame( [], $missing, 'JS commands the SDK lacks: add them, or list them in BROWSER_ONLY with a reason' );
    }

    public function testParametersMatchTheCommand(): void {

        $sdk = self::sdkMethods();
        $drift = [];

        foreach ( OwaSource::trackerCommands() as $command => $params ) {

            if ( isset( self::BROWSER_ONLY[ $command ] ) || isset( self::SIGNATURE_EXCEPTIONS[ $command ] ) || ! isset( $sdk[ $command ] ) ) {

                continue;
            }

            $params = array_values( array_diff( $params, self::BROWSER_PARAMS[ $command ] ?? [] ) );

            // the SDK may take more, after the command's own
            if ( array_slice( $sdk[ $command ], 0, count( $params ) ) !== $params ) {

                $drift[] = sprintf( '%s( %s ) in JS, ( %s ) in the SDK', $command, implode( ', ', $params ), implode( ', ', $sdk[ $command ] ) );
            }
        }

        $this->assertSame( [], $drift );
    }

    public function testEveryTrackerMethodIsACommandOrListed(): void {

        $commands = OwaSource::trackerCommands();
        $unlisted = [];

        foreach ( array_keys( self::sdkMethods() ) as $method ) {

            if ( ! isset( $commands[ $method ] ) && ! isset( self::SDK_ONLY[ $method ] ) ) {

                $unlisted[] = $method;
            }
        }

        $this->assertSame( [], $unlisted, 'SDK methods that are not JS commands: list them in SDK_ONLY with a reason' );
    }

    public function testEveryExceptionStillApplies(): void {

        $commands = OwaSource::trackerCommands();
        $sdk = self::sdkMethods();
        $stale = [];

        foreach ( array_keys( self::BROWSER_ONLY + self::SIGNATURE_EXCEPTIONS + self::BROWSER_PARAMS ) as $command ) {

            if ( ! isset( $commands[ $command ] ) ) {

                $stale[] = "{$command} is no longer a JS command";
            }
        }

        foreach ( self::BROWSER_ONLY as $command => $reason ) {

            if ( isset( $sdk[ $command ] ) ) {

                $stale[] = "{$command} is listed as browser-only but the SDK has it";
            }
        }

        foreach ( self::SIGNATURE_EXCEPTIONS as $command => $reason ) {

            if ( isset( $commands[ $command ], $sdk[ $command ] ) && $commands[ $command ] === $sdk[ $command ] ) {

                $stale[] = "{$command}'s parameters match now";
            }
        }

        foreach ( self::SDK_ONLY as $method => $reason ) {

            if ( isset( $commands[ $method ] ) ) {

                $stale[] = "{$method} is a JS command now";
            }

            if ( ! isset( $sdk[ $method ] ) ) {

                $stale[] = "{$method} is no longer an SDK method";
            }
        }

        $this->assertSame( [], $stale );
    }
}
