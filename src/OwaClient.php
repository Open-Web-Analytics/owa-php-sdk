<?php

namespace OwaSdk;

use OwaSdk\Http\CurlTransport;
use OwaSdk\Http\Response;
use OwaSdk\Http\StreamTransport;
use OwaSdk\Http\Transport;

class OwaClient {

    const USER_AGENT = 'OWA SDK Client';

    /** @var array<string, mixed> */
    public array $config = [];

    public ?Response $last_response = null;

    /**
     * Errors from the last request: a transport failure, or the messages in
     * the REST envelope's 'error' member.
     *
     * @var list<string>
     */
    public array $last_errors = [];

    private ?Transport $transport = null;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct( array $config = [] ) {

        $this->config = [

            'instance_url'      => '',
            'endpoint'          => 'api',
            'credentials'       => [],
            'debug'             => false,
            'timeout'           => 5,
            'connect_timeout'   => 2,
            // send an application password to an http:// instance_url
            'allow_insecure_app_password' => false,
            // an OwaSdk\Http\Transport; null picks curl, or streams without ext-curl
            'transport'         => null,
        ];

        // override default config with config array passed in.
        $this->config = array_merge( $this->config, $config );

        $this->config['instance_url'] = self::normalizeInstanceUrl( (string) $this->config['instance_url'] );

        if ( $this->config['transport'] instanceof Transport ) {

            $this->transport = $this->config['transport'];
        }
    }

    public function getSetting( string $name ): mixed {

        return $this->config[ $name ] ?? null;
    }

    public function setSetting( string $name, mixed $value ): void {

        $this->config[ $name ] = $value;
    }

    /**
     * The application password the REST API signs in with: an OWA user's
     * named, revocable credential, created under My Preferences >
     * Application Passwords and sent as `Authorization: Bearer`.
     *
     * Looked up in order: credentials['app_password'] in the config, the
     * OWA_APP_PASSWORD environment variable, a constant of that name, then
     * app_password in the [defaults] or [default] section of
     * ~/.owa/credentials.
     *
     * @return array{app_password: string}
     */
    public function getCredentials(): array {

        $credentials = $this->config['credentials'];

        if ( is_array( $credentials ) && ! empty( $credentials['app_password'] ) ) {

            return [ 'app_password' => (string) $credentials['app_password'] ];
        }

        $credentials = [ 'app_password' => self::envOrConstant( 'OWA_APP_PASSWORD' ) ];

        if ( $credentials['app_password'] === '' ) {

            $credentials = $this->readCredentialsFile() ?? $credentials;
        }

        $this->config['credentials'] = $credentials;

        return $credentials;
    }

    private static function envOrConstant( string $name ): string {

        $value = getenv( $name );

        if ( $value !== false && $value !== '' ) {

            return $value;
        }

        return defined( $name ) ? (string) constant( $name ) : '';
    }

    /**
     * @return array{app_password: string}|null
     */
    private function readCredentialsFile(): ?array {

        $home = $this->getHomeDirectory();

        if ( ! $home ) {

            return null;
        }

        $file = $home . '/.owa/credentials';

        if ( ! is_readable( $file ) ) {

            return null;
        }

        $ini = parse_ini_file( $file, true, INI_SCANNER_RAW );

        // [defaults], [default], or bare keys
        $section = is_array( $ini ) ? ( $ini['defaults'] ?? $ini['default'] ?? $ini ) : null;

        if ( is_array( $section ) && ! empty( $section['app_password'] ) && is_string( $section['app_password'] ) ) {

            return [ 'app_password' => $section['app_password'] ];
        }

        return null;
    }

    private function getHomeDirectory(): ?string {

        // On Unix systems, use the HOME environment variable
        if ( $home = getenv( 'HOME' ) ) {

            return $home;
        }

        // Get the HOMEDRIVE and HOMEPATH values for Windows hosts
        $home_drive = getenv( 'HOMEDRIVE' );
        $home_path = getenv( 'HOMEPATH' );

        return ( $home_drive && $home_path ) ? $home_drive . $home_path : null;
    }

    public function getHttpClient(): Transport {

        if ( ! $this->transport ) {

            $this->transport = extension_loaded( 'curl' ) ? new CurlTransport() : new StreamTransport();
        }

        return $this->transport;
    }

    /**
     * Full URL of a REST request.
     *
     * The route travels in rest_params (`api/index.php?rest_params=base/v2/profiles`),
     * which needs no rewrite rule on the OWA server. Path segments are
     * percent-encoded.
     *
     * @param list<string>          $route route segments: module, version, name, then any ids
     * @param array<string, mixed>  $query
     */
    public function buildRequestUrl( array $route, array $query = [] ): string {

        $rest_params = implode( '/', array_map( fn( $segment ) => rawurlencode( (string) $segment ), $route ) );

        $url = $this->getSetting( 'instance_url' ) . $this->getSetting( 'endpoint' ) . '/index.php?rest_params=' . $rest_params;

        if ( $query ) {

            $url .= '&' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
        }

        return $url;
    }

    /**
     * Sends a REST request with the application password.
     *
     * GET sends $query in the query string; POST and DELETE send $body as a
     * JSON object.
     *
     * @param list<string>          $route route segments, e.g. [ 'base', 'v2', 'users', 'jordan' ]
     * @param array<string, mixed>  $query
     * @param array<string, mixed>  $body
     * @return mixed the response's 'data', or null on failure (see getLastErrors())
     */
    public function makeRequest( string $method, array $route, array $query = [], array $body = [] ): mixed {

        $this->last_errors = [];

        $url = $this->buildRequestUrl( $route, $query );
        $credentials = $this->getCredentials();
        $path = self::loggableUrl( $url );

        if ( $credentials['app_password'] === '' ) {

            $this->last_errors = [ 'No application password: set credentials[app_password], OWA_APP_PASSWORD or ~/.owa/credentials' ];
            error_log( sprintf( 'OWA SDK: %s %s failed: %s', $method, $path, $this->last_errors[0] ) );

            return null;
        }

        // refused before sending: over http the password would travel in clear
        if ( strtolower( (string) parse_url( $url, PHP_URL_SCHEME ) ) !== 'https' && ! $this->getSetting( 'allow_insecure_app_password' ) ) {

            $this->last_errors = [ 'Application password not sent: instance_url is not https' ];
            error_log( sprintf( 'OWA SDK: %s %s failed: %s', $method, $path, $this->last_errors[0] ) );

            return null;
        }

        $headers = [
            'User-Agent'    => self::USER_AGENT . '/' . sdk::VERSION,
            'Accept'        => 'application/json',
            'Authorization' => 'Bearer ' . $credentials['app_password'],
        ];

        $payload = null;

        if ( $method !== 'GET' && $method !== 'HEAD' ) {

            $headers['Content-Type'] = 'application/json';
            $payload = json_encode( (object) $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );
        }

        $res = $this->send( $method, $url, $headers, $payload );

        if ( $res->status === 0 ) {

            return null;
        }

        $json = $res->json();

        if ( is_array( $json ) && ! empty( $json['error'] ) ) {

            $this->last_errors = self::flattenErrors( $json['error'] );
        }

        if ( ! $res->isSuccess() ) {

            if ( ! $this->last_errors ) {

                $this->last_errors[] = "HTTP {$res->status}";
            }

            $this->logFailure( $method, $url, $res );

            return null;
        }

        return is_array( $json ) && array_key_exists( 'data', $json ) ? $json['data'] : null;
    }

    /**
     * @param array<string, string> $headers
     */
    protected function send( string $method, string $url, array $headers, ?string $body = null ): Response {

        $res = $this->getHttpClient()->send( $method, $url, $headers, $body, [
            'timeout'         => (float) $this->getSetting( 'timeout' ),
            'connect_timeout' => (float) $this->getSetting( 'connect_timeout' ),
        ] );

        $this->last_response = $res;

        if ( $res->status === 0 ) {

            $this->last_errors = [ $res->error ];
            $this->logFailure( $method, $url, $res );
        }

        return $res;
    }

    /**
     * Logs a failed request by method and path only: headers carry
     * credentials and a log.php query string carries visitor data.
     */
    protected function logFailure( string $method, string $url, Response $res ): void {

        $what = $res->status === 0 ? $res->error : "HTTP {$res->status}";

        error_log( sprintf( 'OWA SDK: %s %s failed: %s', $method, self::loggableUrl( $url ), $what ) );

        sdk::debug( 'Response body: %s', $res->body );
    }

    /**
     * A URL without its query string, but with the REST route kept: a log.php
     * query carries visitor data and a REST query may carry filter values.
     */
    private static function loggableUrl( string $url ): string {

        $base = (string) strtok( $url, '?' );
        $query = (string) parse_url( $url, PHP_URL_QUERY );

        if ( str_starts_with( $query, 'rest_params=' ) ) {

            return $base . '?' . strtok( $query, '&' );
        }

        return $base;
    }

    /**
     * @return list<string>
     */
    private static function flattenErrors( mixed $error ): array {

        if ( is_scalar( $error ) ) {

            return [ (string) $error ];
        }

        $out = [];

        array_walk_recursive( $error, function ( $v ) use ( &$out ) {
            if ( is_scalar( $v ) && (string) $v !== '' ) {
                $out[] = (string) $v;
            }
        } );

        return $out;
    }

    public function getLastResponse(): ?Response {

        return $this->last_response;
    }

    /**
     * @return list<string>
     */
    public function getLastErrors(): array {

        return $this->last_errors;
    }

    /**
     * Ensures a trailing slash, so 'https://host/owa' and 'https://host/owa/'
     * both resolve log.php and api/ under the install.
     */
    public static function normalizeInstanceUrl( string $url ): string {

        if ( $url === '' ) {

            return '';
        }

        return rtrim( $url, '/' ) . '/';
    }
}
