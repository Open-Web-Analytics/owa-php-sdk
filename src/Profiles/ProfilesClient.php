<?php

namespace OwaSdk\Profiles;
use OwaSdk\OwaClient;

/**
 * Open Web Analytics - An Open Source Web Analytics Framework
 * Licensed under GPL v2.0 http://www.gnu.org/copyleft/gpl.html
 *
 */

/**
 * Observation Profiles: the REST routes base/v2/profiles.
 *
 * A Profile is what a tracker reports to; its profileId is the site id the
 * tracker is given.
 */
class ProfilesClient extends OwaClient {

    /**
     * GET base/v2/profiles: the Profiles the user may see. Needs the
     * view_site_list capability.
     *
     * Each Profile holds profileId, name, propertyId, propertyName,
     * streamType, domain, appId and description.
     *
     * @return list<array<string, mixed>>|null null on failure (see getLastErrors())
     */
    public function listProfiles(): ?array {

        $res = $this->makeRequest( 'GET', [ 'base', 'v2', 'profiles' ] );

        return is_array( $res ) ? $res : null;
    }

    /**
     * POST base/v2/profiles. Needs the edit_sites capability, and
     * create_properties when it makes a Property.
     *
     * Params: domain (required for a web Profile), propertyId (the Property
     * to add it to; without it, the live Property with the same domain, else
     * a new one), propertyName (required when a new Property is made),
     * streamType (web or app), appId (required for an app Profile),
     * description.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>|null the new Profile, or null on failure (see getLastErrors())
     */
    public function addProfile( array $params ): ?array {

        $res = $this->makeRequest( 'POST', [ 'base', 'v2', 'profiles' ], [], $params );

        return is_array( $res ) ? $res : null;
    }

    /**
     * POST base/v2/profiles/<profileId>/users: gives a user access to the
     * Profile's Property. Needs the edit_sites capability and access to that
     * Property.
     *
     * @return array<string, mixed>|null profileId, propertyId, user and
     *         granted (false when the user had access already), or null on
     *         failure (see getLastErrors())
     */
    public function addUser( string $profile_id, string $user_id ): ?array {

        $res = $this->makeRequest( 'POST', [ 'base', 'v2', 'profiles', $profile_id, 'users' ], [], [ 'userId' => $user_id ] );

        return is_array( $res ) ? $res : null;
    }
}
