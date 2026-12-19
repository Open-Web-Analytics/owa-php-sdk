<?php

namespace OwaSdk\Reports;
use OwaSdk\OwaClient;

/**
 * Open Web Analytics - An Open Source Web Analytics Framework
 * Licensed under GPL v2.0 http://www.gnu.org/copyleft/gpl.html
 *
 */

/**
 * Report queries: the REST route POST base/v2/reports. Needs the
 * view_reports capability on a Profile of the Property.
 */
class ReportsClient extends OwaClient {

    /**
     * Runs a report query: metrics, optionally by dimensions, over a period,
     * read from a Property's reporting cube.
     *
     * ```php
     * $rs = $reports->query( [
     *     'propertyId'       => '3',
     *     'metrics'          => [ 'sessions', 'pageViews' ],
     *     'dimensions'       => [ 'pagePath' ],
     *     'period'           => 'last_seven_days',
     *     'dimensionFilters' => [ [ 'dimension' => 'deviceType', 'value' => 'mobile' ] ],
     *     'sort'             => [ [ 'name' => 'pageViews', 'descending' => true ] ],
     *     'resultsPerPage'   => 10,
     * ] );
     * ```
     *
     * Name the Property with propertyId, or a Profile with siteId. The
     * parameters are those of OWA's Reporting API.
     *
     * @param array<string, mixed> $query
     * @return array<string, mixed>|null the result set (aggregates,
     *         resultsRows, paging and the rest), or null on failure (see
     *         getLastErrors()); a Property without a reporting cube yet fails
     *         with HTTP 409
     */
    public function query( array $query ): ?array {

        $res = $this->makeRequest( 'POST', [ 'base', 'v2', 'reports' ], [], $query );

        return is_array( $res ) ? $res : null;
    }
}
