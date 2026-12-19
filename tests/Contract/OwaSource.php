<?php

namespace OwaSdk\Tests\Contract;

/**
 * Files of an OWA Server checkout, named by OWA_SOURCE_DIR. The contract
 * suite fails without one: a contract test that skips proves nothing.
 */
final class OwaSource {

    const BEACON_CONTRACTS    = 'tests/fixtures/beacon_contracts.json';
    const TRACKING_PROPERTIES = 'modules/Base/config/tracking_properties.json';
    const TRACKER_JS          = 'modules/Base/src/tracker/Tracker.js';

    public static function path( string $file ): string {

        $dir = (string) getenv( 'OWA_SOURCE_DIR' );

        if ( $dir === '' ) {

            throw new \RuntimeException( 'Set OWA_SOURCE_DIR to an OWA Server checkout to run the contract suite.' );
        }

        $path = rtrim( $dir, '/' ) . '/' . $file;

        if ( ! is_readable( $path ) ) {

            throw new \RuntimeException( "OWA_SOURCE_DIR has no {$file}." );
        }

        return $path;
    }

    public static function json( string $file ): array {

        $data = json_decode( (string) file_get_contents( self::path( $file ) ), true );

        if ( ! is_array( $data ) ) {

            throw new \RuntimeException( "{$file} is not a JSON object." );
        }

        return $data;
    }

    /**
     * The JS tracker's commands: the methods of Tracker.js whose docblock
     * carries @command, with their parameter names.
     *
     * @return array<string, list<string>>
     */
    public static function trackerCommands(): array {

        $js = (string) file_get_contents( self::path( self::TRACKER_JS ) );

        preg_match_all( '~/\*\*((?:(?!\*/).)*?)\*/\s*\n\s{4}([A-Za-z_][A-Za-z0-9_]*)\s*\(([^)]*)\)\s*\{~s', $js, $m, PREG_SET_ORDER );

        $commands = [];

        foreach ( $m as [ , $doc, $name, $params ] ) {

            if ( ! preg_match( '/@command\b/', $doc ) ) {

                continue;
            }

            $commands[ $name ] = array_values( array_filter( array_map(
                fn( $p ) => trim( (string) preg_replace( '/=.*$/s', '', $p ) ),
                explode( ',', $params )
            ), fn( $p ) => $p !== '' ) );
        }

        return $commands;
    }
}
