<?php

namespace OwaSdk\Users;
use OwaSdk\OwaClient;

/**
 * Open Web Analytics - An Open Source Web Analytics Framework
 * Licensed under GPL v2.0 http://www.gnu.org/copyleft/gpl.html
 *
 */

/**
 * Users: the REST routes base/v2/users. Each needs the edit_users capability.
 */
class UsersClient extends OwaClient {

    /**
     * GET base/v2/users. Each user holds userId, realName, emailAddress,
     * role and created (Unix time).
     *
     * @return list<array<string, mixed>>|null null on failure (see getLastErrors())
     */
    public function listUsers(): ?array {

        $res = $this->makeRequest( 'GET', [ 'base', 'v2', 'users' ] );

        return is_array( $res ) ? $res : null;
    }

    /**
     * POST base/v2/users: adds a user and emails them an invitation to set a
     * password.
     *
     * Params: userId, emailAddress and role (admin, analyst or viewer) are
     * required; realName is optional.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>|null the user, with invitationSent, or null on failure (see getLastErrors())
     */
    public function addUser( array $params ): ?array {

        $res = $this->makeRequest( 'POST', [ 'base', 'v2', 'users' ], [], $params );

        return is_array( $res ) ? $res : null;
    }

    /**
     * DELETE base/v2/users/<userId>.
     *
     * @return bool false on failure (see getLastErrors())
     */
    public function deleteUser( string $user_id ): bool {

        $res = $this->makeRequest( 'DELETE', [ 'base', 'v2', 'users', $user_id ] );

        return is_array( $res );
    }
}
