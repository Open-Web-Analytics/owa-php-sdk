<?php

namespace OwaSdk\Tests;

use OwaSdk\Http\Response;
use OwaSdk\OwaClient;
use OwaSdk\Profiles\ProfilesClient;
use OwaSdk\Reports\ReportsClient;
use OwaSdk\Tests\Support\FakeTransport;
use OwaSdk\Users\UsersClient;
use PHPUnit\Framework\TestCase;

class OwaClientTest extends TestCase {

    // the shape OWA 2.x issues: 44 base62 characters
    const APP_PASSWORD = 'AbCdEfGhIjKl0123456789abcdefghijABCDEFGHIJ01';

    const API = 'https://owa.example.com/owa/api/index.php?rest_params=';

    private FakeTransport $transport;

    private string $tmp = '';

    protected function setUp(): void {

        $this->transport = new FakeTransport();
    }

    protected function tearDown(): void {

        putenv( 'OWA_APP_PASSWORD' );

        if ( $this->tmp && is_dir( $this->tmp ) ) {

            exec( 'rm -rf ' . escapeshellarg( $this->tmp ) );
        }
    }

    private function config( array $config = [] ): array {

        return $config + [
            'instance_url'  => 'https://owa.example.com/owa',
            'credentials'   => [ 'app_password' => self::APP_PASSWORD ],
            'transport'     => $this->transport,
        ];
    }

    private function answer( int $status, mixed $data, ?string $error = null ): void {

        $this->transport->queue( new Response( $status, json_encode( [ 'data' => $data, 'error' => $error ] ) ) );
    }

    private function lastJsonBody(): mixed {

        return json_decode( (string) $this->transport->last()['body'], true );
    }

    /**
     * The error log written while $fn runs.
     */
    private function errorLogOf( callable $fn ): string {

        $this->tmp = sys_get_temp_dir() . '/owa-sdk-test-' . bin2hex( random_bytes( 4 ) );
        mkdir( $this->tmp );
        $log = $this->tmp . '/error.log';
        $previous = ini_set( 'error_log', $log );

        try {

            $fn();

        } finally {

            ini_set( 'error_log', (string) $previous );
        }

        return (string) @file_get_contents( $log );
    }

    public function testListProfilesSendsBearerAndReturnsData(): void {

        $profiles = [ [ 'profileId' => 'abc', 'name' => 'Observation Profile 1', 'propertyId' => '3' ] ];
        $this->answer( 200, $profiles );

        $client = new ProfilesClient( $this->config() );

        $this->assertSame( $profiles, $client->listProfiles() );

        $req = $this->transport->last();

        $this->assertSame( 'GET', $req['method'] );
        $this->assertSame( self::API . 'base/v2/profiles', $req['url'] );
        $this->assertSame( 'Bearer ' . self::APP_PASSWORD, $req['headers']['Authorization'] );
        $this->assertSame( 'application/json', $req['headers']['Accept'] );
        $this->assertArrayNotHasKey( 'Content-Type', $req['headers'] );
        $this->assertNull( $req['body'] );

        foreach ( [ 'X-API-KEY', 'X-SIGNATURE' ] as $gone ) {

            $this->assertArrayNotHasKey( $gone, $req['headers'], $gone );
        }
    }

    public function testAddProfilePostsJson(): void {

        $this->answer( 201, [ 'profileId' => 'def' ] );

        $client = new ProfilesClient( $this->config() );
        $profile = $client->addProfile( [ 'domain' => 'https://shop.example.com', 'propertyName' => 'Shop' ] );

        $req = $this->transport->last();

        $this->assertSame( [ 'profileId' => 'def' ], $profile );
        $this->assertSame( 'POST', $req['method'] );
        $this->assertSame( self::API . 'base/v2/profiles', $req['url'] );
        $this->assertSame( 'application/json', $req['headers']['Content-Type'] );
        $this->assertSame( '{"domain":"https://shop.example.com","propertyName":"Shop"}', $req['body'] );
    }

    public function testAddUserToProfileNamesTheProfileInThePath(): void {

        $this->answer( 200, [ 'granted' => false ] );

        $client = new ProfilesClient( $this->config() );

        $this->assertSame( [ 'granted' => false ], $client->addUser( 'abc', 'jordan' ) );
        $this->assertSame( self::API . 'base/v2/profiles/abc/users', $this->transport->last()['url'] );
        $this->assertSame( [ 'userId' => 'jordan' ], $this->lastJsonBody() );
    }

    public function testUsersRoutes(): void {

        $client = new UsersClient( $this->config() );

        $this->answer( 200, [ [ 'userId' => 'jordan' ] ] );
        $this->assertSame( [ [ 'userId' => 'jordan' ] ], $client->listUsers() );
        $this->assertSame( self::API . 'base/v2/users', $this->transport->last()['url'] );

        $this->answer( 201, [ 'userId' => 'sam', 'invitationSent' => true ] );
        $this->assertSame( 'sam', $client->addUser( [ 'userId' => 'sam', 'emailAddress' => 'sam@example.com', 'role' => 'viewer' ] )['userId'] );
        $this->assertSame( [ 'userId' => 'sam', 'emailAddress' => 'sam@example.com', 'role' => 'viewer' ], $this->lastJsonBody() );

        $this->answer( 200, [ 'userId' => 'sam smith' ] );
        $this->assertTrue( $client->deleteUser( 'sam smith' ) );

        $req = $this->transport->last();

        $this->assertSame( 'DELETE', $req['method'] );
        $this->assertSame( self::API . 'base/v2/users/sam%20smith', $req['url'] );
        $this->assertSame( 'application/json', $req['headers']['Content-Type'], 'OWA refuses any other type, even with no parameters' );
        $this->assertSame( '{}', $req['body'] );
    }

    public function testDeleteUserFailure(): void {

        $this->answer( 404, null, 'No user has that user name.' );

        $client = new UsersClient( $this->config() );

        $this->assertFalse( @$client->deleteUser( 'nobody' ) );
        $this->assertSame( [ 'No user has that user name.' ], $client->getLastErrors() );
    }

    public function testReportQueryPostsTheQueryAsJson(): void {

        $resultSet = [ 'page' => 1, 'aggregates' => [ 'sessions' => [ 'value' => 3 ] ], 'resultsRows' => [] ];
        $this->answer( 200, $resultSet );

        $query = [
            'propertyId'       => '3',
            'metrics'          => [ 'sessions' ],
            'dimensions'       => [ 'pagePath' ],
            'dimensionFilters' => [ [ 'dimension' => 'pagePath', 'operator' => '=@', 'value' => '/blog' ] ],
            'sort'             => [ [ 'name' => 'sessions', 'descending' => true ] ],
        ];

        $client = new ReportsClient( $this->config() );

        $this->assertSame( $resultSet, $client->query( $query ) );
        $this->assertSame( self::API . 'base/v2/reports', $this->transport->last()['url'] );
        $this->assertSame( $query, $this->lastJsonBody() );
    }

    public function testRefusalIsReturnedNotThrown(): void {

        $this->answer( 400, null, 'metrics: Required.' );

        $client = new ReportsClient( $this->config() );

        $this->assertNull( @$client->query( [ 'propertyId' => '3' ] ) );
        $this->assertSame( [ 'metrics: Required.' ], $client->getLastErrors() );
        $this->assertSame( 400, $client->getLastResponse()->status );
    }

    public function testStatusWithoutEnvelopeIsReported(): void {

        $this->transport->queue( new Response( 503, 'Service Unavailable' ) );

        $client = new ProfilesClient( $this->config() );

        $this->assertNull( @$client->listProfiles() );
        $this->assertSame( [ 'HTTP 503' ], $client->getLastErrors() );
    }

    public function testTransportFailureIsReported(): void {

        $this->transport->queue( new Response( 0, '', [], 'Could not resolve host' ) );

        $client = new ProfilesClient( $this->config() );

        $this->assertNull( @$client->listProfiles() );
        $this->assertSame( [ 'Could not resolve host' ], $client->getLastErrors() );
    }

    public function testFailureLogCarriesTheRouteButNoPasswordOrQuery(): void {

        $written = $this->errorLogOf( function () {

            $this->transport->queue( new Response( 401 ) );
            ( new OwaClient( $this->config() ) )->makeRequest( 'GET', [ 'base', 'v2', 'profiles' ], [ 'secret' => 'visitor-data' ] );
        } );

        $this->assertStringContainsString( 'GET ' . self::API . 'base/v2/profiles failed: HTTP 401', $written );
        $this->assertStringNotContainsString( self::APP_PASSWORD, $written );
        $this->assertStringNotContainsString( 'Authorization', $written );
        $this->assertStringNotContainsString( 'visitor-data', $written );
    }

    public function testQueryStringFollowsTheRoute(): void {

        $this->answer( 200, [] );

        ( new OwaClient( $this->config() ) )->makeRequest( 'GET', [ 'base', 'v2', 'profiles' ], [ 'a b' => 'c&d' ] );

        $this->assertSame( self::API . 'base/v2/profiles&a%20b=c%26d', $this->transport->last()['url'] );
    }

    public function testNoAppPasswordSendsNothing(): void {

        $home = getenv( 'HOME' );
        putenv( 'HOME=/nonexistent' );

        try {

            $client = new ProfilesClient( $this->config( [ 'credentials' => [] ] ) );
            $this->assertNull( @$client->listProfiles() );

        } finally {

            putenv( $home === false ? 'HOME' : 'HOME=' . $home );
        }

        $this->assertSame( [ 'No application password: set credentials[app_password], OWA_APP_PASSWORD or ~/.owa/credentials' ], $client->getLastErrors() );
        $this->assertSame( [], $this->transport->requests );
    }

    public function testLegacyApiKeysAreNotSent(): void {

        $home = getenv( 'HOME' );
        putenv( 'HOME=/nonexistent' );

        try {

            $client = new ProfilesClient( $this->config( [ 'credentials' => [ 'api_key' => str_repeat( 'a', 32 ), 'auth_key' => 'x' ] ] ) );
            $this->assertNull( @$client->listProfiles() );

        } finally {

            putenv( $home === false ? 'HOME' : 'HOME=' . $home );
        }

        $this->assertSame( [], $this->transport->requests );
    }

    public function testAppPasswordIsNotSentOverHttp(): void {

        $client = new ProfilesClient( $this->config( [ 'instance_url' => 'http://owa.example.com/owa' ] ) );

        $this->assertNull( @$client->listProfiles() );
        $this->assertSame( [ 'Application password not sent: instance_url is not https' ], $client->getLastErrors() );
        $this->assertSame( [], $this->transport->requests );
    }

    public function testAllowInsecureAppPasswordSendsOverHttp(): void {

        $this->answer( 200, [] );

        $client = new ProfilesClient( $this->config( [ 'instance_url' => 'http://owa.example.com/owa', 'allow_insecure_app_password' => true ] ) );

        $this->assertSame( [], $client->listProfiles() );
        $this->assertSame( 'Bearer ' . self::APP_PASSWORD, $this->transport->last()['headers']['Authorization'] );
    }

    public function testAppPasswordFromEnvironment(): void {

        putenv( 'OWA_APP_PASSWORD=' . self::APP_PASSWORD );

        $client = new OwaClient( [ 'transport' => $this->transport ] );

        $this->assertSame( [ 'app_password' => self::APP_PASSWORD ], $client->getCredentials() );
    }

    /**
     * 1.0.x read [defaults]; its wiki documented [default].
     */
    #[\PHPUnit\Framework\Attributes\TestWith( [ '[defaults]' ] )]
    #[\PHPUnit\Framework\Attributes\TestWith( [ '[default]' ] )]
    #[\PHPUnit\Framework\Attributes\TestWith( [ '' ] )]
    public function testAppPasswordFromFile( string $section ): void {

        $this->tmp = sys_get_temp_dir() . '/owa-sdk-test-' . bin2hex( random_bytes( 4 ) );
        mkdir( $this->tmp . '/.owa', 0700, true );
        file_put_contents( $this->tmp . '/.owa/credentials', "$section\napp_password = " . self::APP_PASSWORD . "\n" );

        $home = getenv( 'HOME' );
        putenv( 'HOME=' . $this->tmp );

        try {

            $creds = ( new OwaClient( [] ) )->getCredentials();

        } finally {

            putenv( $home === false ? 'HOME' : 'HOME=' . $home );
        }

        $this->assertSame( [ 'app_password' => self::APP_PASSWORD ], $creds );
    }

    public function testInstanceUrlGetsTrailingSlash(): void {

        $this->assertSame( 'https://owa.example.com/owa/', OwaClient::normalizeInstanceUrl( 'https://owa.example.com/owa' ) );
        $this->assertSame( 'https://owa.example.com/owa/', OwaClient::normalizeInstanceUrl( 'https://owa.example.com/owa/' ) );
        $this->assertSame( '', OwaClient::normalizeInstanceUrl( '' ) );
    }
}
