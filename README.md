# Open Web Analytics SDK for PHP

The OWA Software Development Kit for PHP adds [Open Web Analytics](https://github.com/Open-Web-Analytics/Open-Web-Analytics) tracking to any PHP application and talks to OWA's REST API. It works with OWA 2.0 and later. The SDK is licensed under GPL v2.0.

## Resources

- [User Guide](https://github.com/Open-Web-Analytics/owa-php-sdk/wiki)
- [Issues](https://github.com/Open-Web-Analytics/owa-php-sdk/issues)

## Getting Help

We use Github for managing bugs and feature requests and have limited bandwidth to provide general support. If you do require support [please consider sponsoring the project](https://github.com/sponsors/padams).

## Opening Issues

If you find a bug in the SDK, please let us know about it. Before you create the ticket please search the existing issues. Include the SDK version, the PHP version, the OWA version and your operating system, plus a stack trace and steps to reproduce when appropriate.

## Requirements

- **OWA 2.0** or later. For OWA 1.14, use SDK 1.2.
- **PHP 8.2** or later, with ext-json and ext-iconv. ext-curl is used when it is installed; otherwise the SDK uses PHP streams, which need `allow_url_fopen`.

The SDK has no other runtime dependencies.

## Installation

```
composer require open-web-analytics/owa-php-sdk
```

Without Composer, download a release and `require 'owa-autoloader.php';`.

## Tracking

```php
$sdk = new OwaSdk\sdk( [
    'instance_url'  => 'https://owa.example.com/',   // where OWA is installed
    'cookie_domain' => 'example.com',
] );

$tracker = $sdk->createTracker();
$tracker->setSiteId( '9ceefbab8a804bc03cb0be196abe12f8' );   // the Observation Profile's tracking id
$tracker->setPageTitle( 'Home' );
$tracker->trackPageView();
```

Call the tracker **before any output is sent**: it sets the same `owa_*` cookies as OWA's JavaScript tracker, so a visitor tracked by both keeps one visitor id and one session.

Tracking methods return `true` when OWA received the request. OWA answers before it processes an event, so `true` does not mean the event was stored: OWA still refuses an unknown site id, an excluded IP address or a request it scores as spam. On failure `$tracker->getLastErrors()` says why, and the failure is written to PHP's error log without credentials or visitor data.

### Events

| Method | Sends |
|---|---|
| `trackPageView()` | `page_view` |
| `trackCustomEvent( $name, $properties )` | a custom event. `$name` starts with a letter and holds only letters, digits and underscores, at most 40; OWA's own event names are refused |
| `trackSiteSearch( $params )` | `view_search_results` with the search term, when the page URL carries one in `q`, `s`, `search`, `query` or `keyword` (`setSearchQueryParams()` changes the list); otherwise nothing |
| `trackPurchase( $purchase )`, `trackRefund( $refund )` | `purchase`, `refund`; see [Ecommerce](#ecommerce) |

The methods have the names and arguments of the JavaScript tracker's commands. A custom event's properties are sent under the names given, so custom properties carry their prefix, `eps_` for text and `epn_` for a number:

```php
$tracker->trackCustomEvent( 'video_play', [ 'eps_title' => 'Intro', 'epn_seconds' => 42 ] );
```

### Properties

```php
$tracker->setEventProperty( 'section', 'shop' );   // sent with every event from this tracker
$tracker->setUserProperty( 'plan', 'pro' );        // recorded by OWA against the visitor
$tracker->setUserId( $account->id );               // your own id for a signed-in person; setUserId() on sign-out
$tracker->setContentGroup( 'article' );            // the page's content group
$tracker->setCurrency( 'EUR' );
$tracker->setConsentState( 'granted' );            // or 'denied'
```

Property names follow the rule for event names. A string is sent as a text property, an integer or float as a number. `setUserId()` is kept in the visitor cookie, which the JavaScript tracker shares.

### Ecommerce

```php
$tracker->trackPurchase( [
    'transaction_id' => 'T-1001',
    'value'          => 30.00,      // revenue, without tax and shipping
    'tax'            => 2.40,
    'shipping'       => 5.00,
    'currency'       => 'EUR',
    'affiliation'    => 'web shop',
    'coupon'         => 'SPRING',
    'items'          => [
        [ 'item_id' => 'SKU-1', 'item_name' => 'Mug', 'item_category' => 'kitchen', 'price' => 15.00, 'quantity' => 2 ],
    ],
] );

$tracker->trackRefund( [ 'transaction_id' => 'T-1001', 'value' => 30.00 ] );
```

An item takes `item_id`, `item_name`, `item_category`, `item_brand`, `item_variant`, `coupon`, `price`, `quantity` and `discount`; one with neither `item_id` nor `item_name` is dropped. A refund without `items` refunds the whole purchase.

`addTransaction()`, `addTransactionLineItem()` and `trackTransaction()` send a `purchase` too, as the JavaScript tracker's commands of those names do.

### Purchases sent later

A purchase confirmed after the visit, by a payment webhook or a cron job, has no visitor cookies to read. Store the visitor and session ids with the order while the visitor is on your site:

```php
$order->owa_visitor_id = $tracker->getVisitorId();
$order->owa_session_id = $tracker->getSessionId();
```

and pass them when the purchase is sent:

```php
$tracker->trackPurchase( [
    'transaction_id' => $order->id,
    'value'          => $order->total,
    'visitor_id'     => $order->owa_visitor_id,
    'session_id'     => $order->owa_session_id,
] );
```

Such a purchase is sent without the current request's cookies, IP address or user agent, and sets no cookies. OWA dates every event by when it arrives, so the purchase is recorded at the time it is sent. OWA refuses an event without both ids, so the SDK does not send one: it returns `false` and writes the reason to PHP's error log.

`trackStatelessEvent()` sends any event this way.

### The visitor's IP address and user agent

OWA reads the IP address, user agent and language from the HTTP request it receives, never from event properties. The SDK therefore forwards them as request headers:

| Header | Sent from |
|---|---|
| `User-Agent` | `setUserAgent()`, else the visitor's `User-Agent` |
| `X-Forwarded-For` | `setIpAddress()`, else the incoming `X-Forwarded-For` chain plus `REMOTE_ADDR` |
| `Accept-Language` | the visitor's `Accept-Language` |

OWA takes the rightmost address in `X-Forwarded-For` that is neither private nor a trusted proxy. **Add the address of the server running the SDK to `OWA_TRUSTED_PROXIES` in OWA's `owa-config.php`**, and the addresses of any public proxy or CDN in front of your site, or OWA records one of those as the visitor. An SDK server that reaches OWA from a private address needs no entry.

If your application knows the real client address, pass it explicitly:

```php
$tracker->setIpAddress( $trustedClientIp );
```

The visitor's `Sec-Fetch-*`, `Sec-CH-UA*` and `Accept-Encoding` headers are forwarded too, and `Referer` is set to the page's origin, as a browser sends it with the JavaScript tracker's request. OWA's strict spam detection reads them.

### Geolocation

OWA resolves location from the IP address above. Turn on the **MaxMind GeoIP** module in OWA under Administration > Modules; the SDK needs no configuration.

### Do Not Track and Global Privacy Control

Like the JavaScript tracker, the SDK does not track a browser that sends `DNT: 1` or `Sec-GPC: 1`, and it expires the tracker's cookies. Set `'respect_do_not_track' => false` to change that.

## REST API

The REST API signs in with an **application password**: a named, revocable credential an OWA user creates under My Preferences > Application Passwords. It acts with its user's role and access to Properties.

```php
$profiles = $sdk->createProfiles( [
    'credentials' => [ 'app_password' => '...' ],   // 44 characters, shown once when created
] );

$list    = $profiles->listProfiles();
$profile = $profiles->addProfile( [ 'domain' => 'https://shop.example.com', 'propertyName' => 'Shop' ] );
```

| Client | Method | Route |
|---|---|---|
| `createProfiles()` | `listProfiles()` | `GET base/v2/profiles` |
| | `addProfile( $params )` | `POST base/v2/profiles` |
| | `addUser( $profileId, $userId )` | `POST base/v2/profiles/<profileId>/users` |
| `createUsers()` | `listUsers()` | `GET base/v2/users` |
| | `addUser( $params )` | `POST base/v2/users` |
| | `deleteUser( $userId )` | `DELETE base/v2/users/<userId>` |
| `createReports()` | `query( $query )` | `POST base/v2/reports` |

Each method returns the response's `data`, or `null` (`false` for `deleteUser()`) with the reason in `getLastErrors()`. The parameters and answers of each route are on OWA's [REST API](https://github.com/Open-Web-Analytics/Open-Web-Analytics/wiki/REST-API) page.

```php
$reports = $sdk->createReports( [ 'credentials' => [ 'app_password' => '...' ] ] );

$rs = $reports->query( [
    'propertyId'       => '3',
    'metrics'          => [ 'sessions', 'pageViews' ],
    'dimensions'       => [ 'pagePath' ],
    'period'           => 'last_seven_days',
    'dimensionFilters' => [ [ 'dimension' => 'deviceType', 'value' => 'mobile' ] ],
    'sort'             => [ [ 'name' => 'pageViews', 'descending' => true ] ],
    'resultsPerPage'   => 10,
] );

foreach ( $rs['resultsRows'] as $row ) {

    echo $row['pagePath']['value'], ' ', $row['pageViews']['value'], "\n";
}
```

The query's parameters are on OWA's [Reporting API](https://github.com/Open-Web-Analytics/Open-Web-Analytics/wiki/Reporting-API) page.

Instead of passing `credentials`, you can set the `OWA_APP_PASSWORD` environment variable or constant, or create `~/.owa/credentials`:

```ini
[defaults]
app_password = AbCdEfGhIjKl0123456789abcdefghijABCDEFGHIJ01
```

The SDK does not send an application password to an `http://` `instance_url`; the request fails with `Application password not sent: instance_url is not https`. OWA refuses one over plain HTTP too, unless the install turns `app_passwords_require_https` off; for such an install, set `allow_insecure_app_password` to `true`.

Requests reach the route through `api/index.php?rest_params=<route>`, which needs no rewrite rule on the OWA server.

## Configuration

| Key | Default | |
|---|---|---|
| `instance_url` | | URL of the OWA install |
| `cookie_domain` | the request host, `www.` removed | domain for the `owa_*` cookies |
| `session_length` | `1800` | seconds of inactivity that end a session |
| `cookie_persistence` | `true` | `false` makes every cookie a session cookie |
| `respect_do_not_track` | `true` | honour `DNT: 1` and `Sec-GPC: 1` |
| `timeout` / `connect_timeout` | `5` / `2` | seconds |
| `transport` | curl or streams | an `OwaSdk\Http\Transport` |
| `allow_insecure_app_password` | `false` | send an application password to an `http://` `instance_url` |
| `debug` / `debug_log` | `false` / PHP's error log | debug messages and where they go |

## Upgrading from 1.x

Tracking code written for SDK 1.x keeps working: every 1.x tracker method is still there, and none throws. Code that uses the REST API or creates sites has to be rewritten.

- OWA 2.0 is required. OWA 1.14 sites stay on SDK 1.2.
- **REST:** `createSites()` and `SitesClient` are removed: use `createProfiles()`. A site is an Observation Profile, and its `site_id` is the `profileId`. `addProfile()` takes `propertyName` where `addSite()` took `name`, and has no `site_family`. API keys and request signatures are no longer sent (OWA 2.0 refuses them): use an application password. `generateRequestSignature()`, `setDefaultParams()` and `ns()` are removed, and `makeRequest()` takes a method, the route segments, a query and a body.
- **Events** are sent in the JavaScript tracker's current format: `page_view` and `purchase` instead of `base.page_request` and `ecommerce.transaction`, without the `owa_` prefix, and each with its position in the session (`event_seq`).
- **SDK 1.x tracker methods still work**, and are deprecated in favour of the JavaScript tracker's current commands:

  | 1.x | Sends | New code |
  |---|---|---|
  | `trackAction( $name, $group, $label, $value )` | `track.action`, which OWA records as a custom event named from `$name`, with `group`, `label` and `value` | `trackCustomEvent()` |
  | `trackSyndicationFeed( $format, $id )` | the custom event `feed_request`, with `feed_format` and `feed_subscription_id` | `trackCustomEvent()` |
  | `setCustomVar( $slot, $name, $value, $scope )` | an event property, or a user property for the `visitor` scope, named `$name` lower-cased; the slot is ignored | `setEventProperty()`, `setUserProperty()` |
  | `setPageType( $type )` | the content group | `setContentGroup()` |
  | `setUserName( $name )`, `setUserEmail( $email )` | the user properties `user_name` and `user_email`. The user name is no longer kept in the visitor cookie | `setUserProperty()` |
  | `getCustomVar()`, `deleteCustomVar()` | nothing; `getCustomVar()` returns `''` | |
  | `setCampaign*Key()`, `addOrganicSearchEngine()` | nothing: campaign parameters are set on the Property in OWA | |

- `addTransaction()`'s billing city, state and country are accepted and not sent. Line items are sent as `item_id`, `item_name`, `item_category`, `price` and `quantity`; one with neither a sku nor a product name is dropped, and `addTransactionLineItem()` returns `false` for it.
- **A delayed transaction needs the visitor id** as well as the session id: `addTransaction()` takes `$visitor_id` after `$session_id`, or use `trackPurchase()` with both; see [Purchases sent later](#purchases-sent-later). SDK 1.x sent only `original_session_id`, which OWA 2.0 drops.
- Campaign attribution is made by OWA from the page URL. The SDK no longer writes the `owa_c` cookie; `trafficAttributionMode`, `campaignAttributionWindow`, `campaign_params` and `max_prior_campaigns` are ignored, and `getCampaignProperties()`, `getCampaignState()` and `setCampaignCookie()` are removed.
- `setProperty()` and `createSiteId()` are removed. Custom values go through `setEventProperty()` and `setUserProperty()`, and OWA assigns a Profile's tracking id.
- A new visitor always starts a new session, as in the JavaScript tracker.
- `Sec-GPC: 1` is honoured like `DNT: 1`, and both erase the tracker's cookies.
- Visitor and session ids are random numbers from 2^62 to 2^63, as the JavaScript tracker mints them.

## Development

```
composer install
composer test
composer phpstan
```

Two more suites check the SDK against OWA Server. CI runs both against OWA's newest 2.x release and master, on every pull request, weekly, and when OWA is released:

| Suite | Needs |
|---|---|
| `composer test:contract` | `OWA_SOURCE_DIR`: an OWA Server checkout. Checks the tracker's methods against the JS tracker's commands, and what it sends against OWA's beacon contract and tracking properties |
| `composer test:integration` | a running scratch install: `OWA_LIVE_URL`, `OWA_LIVE_SITE_ID`, `OWA_LIVE_APP_PASSWORD` and `OWA_LIVE_DB_HOST`, `_PORT`, `_USER`, `_PASSWORD`, `_NAME`. Group `tracking` sends events and reads them back from the database; group `rest` calls every REST route, after `php cli.php cmd=cube-rebuild` has built the cube its report query reads. It adds and deletes a user |

### Releasing

Run **Actions → Release** with the version and the branch, `master` or `1.x`. It opens the `sdk::VERSION` bump as a pull request, runs CI on it (and, from master, the OWA compatibility checks), merges it, and makes a draft release on the merge commit. Publish the draft to tag the release; Packagist picks the tag up. A tag whose commit carries another `sdk::VERSION` fails the Tag check workflow.

## Related OWA Products

- [Open Web Analytics Core](https://github.com/Open-Web-Analytics/open-web-analytics)
- [WordPress Integration Plugin](https://github.com/Open-Web-Analytics/owa-wordpress-plugin)
- [MediaWiki Integration Extension](https://github.com/Open-Web-Analytics/owa-mediawiki-extension/)
