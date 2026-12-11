<?php
/** Server-side access to Google Analytics reports. */

namespace TADL\SiteStats;

defined( 'ABSPATH' ) || exit;

const GOOGLE_TOKEN_URL = 'https://oauth2.googleapis.com/token';
const GOOGLE_DATA_API = 'https://analyticsdata.googleapis.com/v1beta/properties/';
const REPORT_FRESH_FOR = 4 * HOUR_IN_SECONDS;
const REPORT_KEEP_FOR = 30 * DAY_IN_SECONDS;
const REPORT_RETRY_DELAY = 5 * MINUTE_IN_SECONDS;
const TREND_MAX_ROWS = 64;

/**
 * Get totals computed by GA4 for this entire inclusive date range.
 *
 * @return array|\WP_Error
 */
function get_report( string $start, string $end, bool $allow_fetch = true ) {
	if ( ! valid_report_dates( $start, $end ) ) {
		return invalid_report_dates();
	}

	return cached_report(
		'totals',
		$start,
		$end,
		$allow_fetch,
		static function ( array $config ) use ( $start, $end ) {
			return fetch_totals( $config, $start, $end );
		}
	);
}

/** @return array|\WP_Error */
function get_breakdowns( string $start, string $end ) {
	if ( ! valid_report_dates( $start, $end ) ) {
		return invalid_report_dates();
	}

	return cached_report(
		'breakdowns',
		$start,
		$end,
		true,
		static function ( array $config ) use ( $start, $end ) {
			if ( isset( $config['catalog'] ) ) {
				$result = request_catalog_report( $config['catalog'], 'breakdowns', $start, $end );
			} else {
				$reports = array(
					breakdown_request( $config, $start, $end, 'pagePath', 'screenPageViews' ),
					breakdown_request( $config, $start, $end, 'sessionDefaultChannelGroup', 'sessions' ),
				);
				$result = request_ga4( $config, 'batchRunReports', array( 'requests' => $reports ) );
			}
			if ( is_wp_error( $result ) ) {
				return $result;
			}

			$pages = $result['reports'][0] ?? null;
			$channels = $result['reports'][1] ?? null;
			if ( ! is_array( $pages ) || ! is_array( $channels ) ) {
				return invalid_google_response();
			}

			$page_rows = breakdown_rows( $pages, true );
			$channel_rows = breakdown_rows( $channels, false );
			if ( is_wp_error( $page_rows ) || is_wp_error( $channel_rows ) ) {
				return invalid_google_response();
			}

			$page_meta = report_metadata( $config, $pages );
			$channel_meta = report_metadata( $config, $channels );
			return array(
				'pages' => $page_rows,
				'channels' => $channel_rows,
				'timezone' => $page_meta['timezone'] ?: $channel_meta['timezone'],
				'thresholded' => $page_meta['thresholded'] || $channel_meta['thresholded'],
				'sampled' => $page_meta['sampled'] || $channel_meta['sampled'],
				'truncated' => $page_meta['truncated'] || $channel_meta['truncated'],
			);
		}
	);
}

/** @return array|\WP_Error */
function get_trend( string $start, string $end ) {
	if ( ! valid_report_dates( $start, $end ) ) {
		return invalid_report_dates();
	}

	return cached_report(
		'trend',
		$start,
		$end,
		true,
		static function ( array $config ) use ( $start, $end ) {
			return fetch_trend( $config, $start, $end );
		}
	);
}

function reporting_timezone( ?array $config = null ): \DateTimeZone {
	$config = $config ?? analytics_config();
	if ( ! is_wp_error( $config ) && ! catalog_rejected( $config['catalog'] ?? array() ) ) {
		$known = google_timezone( get_transient( report_cache_key( $config, 'timezone' ) ) );
		if ( $known ) {
			return $known;
		}
	}
	return wp_timezone();
}

/** @return array|\WP_Error */
function test_connection() {
	$config = analytics_config();
	if ( is_wp_error( $config ) ) {
		return $config;
	}
	// Relative date keywords are resolved in the property's time zone by Google.
	$report = fetch_totals( $config, 'yesterday', 'yesterday', true );
	if ( is_wp_error( $report ) ) {
		return $report;
	}
	delete_transient( report_cache_key( $config, 'retry' ) );
	if ( catalog_rejected( $config['catalog'] ?? array() ) ) {
		delete_option( CATALOG_REJECTION_OPTION );
	}
	return array( 'timezone' => $report['timezone'] );
}

function valid_report_dates( string $start, string $end ): bool {
	foreach ( array( $start, $end ) as $date ) {
		if ( ! preg_match( '/\A(\d{4})-(\d{2})-(\d{2})\z/', $date, $parts ) ||
			! checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) ) {
			return false;
		}
	}
	return $start <= $end;
}

function invalid_report_dates(): \WP_Error {
	return new \WP_Error( 'tadl_site_stats_invalid_dates', __( 'Enter a valid start and end date in order.', 'wp-site-stats' ) );
}

/** @return array|\WP_Error */
function analytics_config() {
	$connection = get_catalog_connection();
	if ( $connection ) {
		if ( ! is_string( $connection['key'] ?? null ) || ! valid_catalog_key( $connection['key'] ) ) {
			return new \WP_Error( 'tadl_site_stats_catalog_key', __( 'Enter a valid site connection key from the TADL WordPress catalog.', 'wp-site-stats' ) );
		}
		if ( ! is_string( $connection['host'] ?? null ) || ! catalog_host_matches( $connection['host'] ) ) {
			return catalog_hostname_error();
		}
		return array( 'catalog' => $connection );
	}

	$settings = get_settings();
	$property = $settings['property_id'] ?? '';
	$stream = $settings['stream_id'] ?? '';
	if ( ! is_string( $property ) || ! preg_match( '/\A[1-9][0-9]{0,19}\z/', $property ) ) {
		return new \WP_Error( 'tadl_site_stats_property', __( 'An administrator needs to save a catalog connection key in TADL Site Stats settings.', 'wp-site-stats' ) );
	}
	if ( ! is_string( $stream ) || ( '' !== $stream && ! preg_match( '/\A[1-9][0-9]{0,19}\z/', $stream ) ) ) {
		return new \WP_Error( 'tadl_site_stats_stream', __( 'The GA4 web stream ID must be numeric.', 'wp-site-stats' ) );
	}

	$credentials = service_account_credentials();
	if ( is_wp_error( $credentials ) ) {
		return $credentials;
	}

	return array(
		'property_id' => $property,
		'stream_id' => $stream,
		'credentials' => $credentials,
	);
}

function credentials_file(): string {
	$path = defined( 'TADL_SITE_STATS_CREDENTIALS_FILE' )
		? constant( 'TADL_SITE_STATS_CREDENTIALS_FILE' )
		: getenv( 'TADL_SITE_STATS_CREDENTIALS_FILE' );
	return is_string( $path ) ? $path : '';
}

/** @return array|\WP_Error */
function service_account_credentials() {
	static $loaded = array();

	$path = credentials_file();
	if ( '' === $path ) {
		return new \WP_Error( 'tadl_site_stats_missing_credentials', __( 'An administrator needs to configure GA4 credentials on the server.', 'wp-site-stats' ) );
	}
	if ( isset( $loaded[ $path ] ) ) {
		return $loaded[ $path ];
	}
	if ( false !== strpos( $path, "\0" ) || ! path_is_absolute( $path ) ) {
		return invalid_credentials();
	}

	$resolved = realpath( $path );
	if ( ! $resolved || ! is_file( $resolved ) || ! is_readable( $resolved ) ) {
		return invalid_credentials();
	}

	// Keep both the configured file and its symlink target outside public roots.
	$roots = array( ABSPATH, (string) ( $_SERVER['DOCUMENT_ROOT'] ?? '' ) );
	if ( defined( 'WP_CONTENT_DIR' ) ) {
		$roots[] = WP_CONTENT_DIR;
	}
	foreach ( $roots as $root ) {
		if ( '' === $root ) {
			continue;
		}
		if ( file_in_directory( $path, $root ) || file_in_directory( $resolved, realpath( $root ) ?: $root ) ) {
			return new \WP_Error( 'tadl_site_stats_public_credentials', __( 'Move the GA4 credentials file outside the web root and update its server path.', 'wp-site-stats' ) );
		}
	}

	$body = @file_get_contents( $resolved, false, null, 0, 65537 );
	if ( ! is_string( $body ) || strlen( $body ) > 65536 ) {
		return invalid_credentials();
	}
	$credentials = json_decode( $body, true, 8 );
	if ( ! is_array( $credentials ) || 'service_account' !== ( $credentials['type'] ?? '' ) ||
		! is_string( $credentials['client_email'] ?? null ) || ! is_email( $credentials['client_email'] ) ||
		! is_string( $credentials['private_key'] ?? null ) || '' === $credentials['private_key'] ) {
		return invalid_credentials();
	}

	$loaded[ $path ] = array(
		'email' => $credentials['client_email'],
		'private_key' => $credentials['private_key'],
		'identity' => hash( 'sha256', $body ),
	);
	return $loaded[ $path ];
}

function file_in_directory( string $path, string $directory ): bool {
	$prefix = rtrim( str_replace( '\\', '/', $directory ), '/' ) . '/';
	return 0 === strncasecmp( str_replace( '\\', '/', $path ), $prefix, strlen( $prefix ) );
}

function invalid_credentials(): \WP_Error {
	return new \WP_Error( 'tadl_site_stats_invalid_credentials', __( 'The server could not load a valid Google service account key. Check the credentials file and server permissions.', 'wp-site-stats' ) );
}

/** @return string|\WP_Error */
function google_access_token( array $credentials, bool $force = false ) {
	static $tokens = array();

	$now = time();
	$identity = $credentials['identity'];
	if ( ! $force && isset( $tokens[ $identity ] ) && $tokens[ $identity ]['expires_at'] > $now + 60 ) {
		return $tokens[ $identity ]['token'];
	}

	if ( ! function_exists( 'openssl_sign' ) ) {
		return new \WP_Error( 'tadl_site_stats_openssl', __( 'The server needs the PHP OpenSSL extension to connect to Google Analytics.', 'wp-site-stats' ) );
	}

	$claims = array(
		'iss' => $credentials['email'],
		'scope' => 'https://www.googleapis.com/auth/analytics.readonly',
		'aud' => GOOGLE_TOKEN_URL,
		'iat' => $now,
		'exp' => $now + 300,
	);
	$unsigned = base64url( '{"alg":"RS256","typ":"JWT"}' ) . '.' . base64url( (string) wp_json_encode( $claims ) );
	$key = @openssl_pkey_get_private( $credentials['private_key'] );
	if ( ! $key ) {
		return invalid_credentials();
	}
	$details = openssl_pkey_get_details( $key );
	if ( ! is_array( $details ) || OPENSSL_KEYTYPE_RSA !== $details['type'] || $details['bits'] < 2048 ||
		! @openssl_sign( $unsigned, $signature, $key, OPENSSL_ALGO_SHA256 ) ) {
		return invalid_credentials();
	}

	$payload = http_build_query(
		array(
			'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
			'assertion' => $unsigned . '.' . base64url( $signature ),
		),
		'',
		'&',
		PHP_QUERY_RFC3986
	);
	$result = google_post( GOOGLE_TOKEN_URL, array( 'Content-Type' => 'application/x-www-form-urlencoded' ), $payload, 16384, true );
	if ( is_wp_error( $result ) ) {
		return $result;
	}

	$token = $result['access_token'] ?? null;
	$expires = read_ga_count( $result['expires_in'] ?? null );
	if ( ! is_string( $token ) || ! preg_match( '/\A[A-Za-z0-9._~+\/=-]{1,8192}\z/', $token ) ||
		null === $expires || $expires < 1 ) {
		return invalid_google_response();
	}
	// Keep bearer tokens in request memory, outside the WordPress database.
	$tokens[ $identity ] = array( 'token' => $token, 'expires_at' => $now + min( $expires, 3600 ) );
	return $token;
}

function base64url( string $value ): string {
	return rtrim( strtr( base64_encode( $value ), '+/', '-_' ), '=' );
}

/** @return array|\WP_Error */
function request_ga4( array $config, string $method, array $body, bool $force_token = false ) {
	$token = google_access_token( $config['credentials'], $force_token );
	if ( is_wp_error( $token ) ) {
		return $token;
	}

	return google_post(
		GOOGLE_DATA_API . $config['property_id'] . ':' . $method,
		array( 'Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json' ),
		(string) wp_json_encode( $body ),
		65536
	);
}

/** @return array|\WP_Error */
function post_analytics_request( string $url, array $headers, string $body, int $response_limit, int $timeout = 8 ) {
	return wp_safe_remote_post(
		$url,
		array(
			'headers' => $headers,
			'body' => $body,
			'timeout' => $timeout,
			'redirection' => 0,
			'limit_response_size' => $response_limit,
		)
	);
}

/** @return array|\WP_Error */
function google_post( string $url, array $headers, string $body, int $response_limit, bool $is_token = false ) {
	$response = post_analytics_request( $url, $headers, $body, $response_limit );
	if ( is_wp_error( $response ) ) {
		return unavailable_google_response();
	}
	$status = (int) wp_remote_retrieve_response_code( $response );
	if ( 429 === $status ) {
		return new \WP_Error( 'tadl_site_stats_quota', __( 'Google Analytics is temporarily limiting report requests. Try again in a few minutes.', 'wp-site-stats' ), true );
	}
	if ( $status >= 500 ) {
		return unavailable_google_response();
	}
	if ( $status < 200 || $status >= 300 ) {
		if ( $is_token ) {
			return new \WP_Error( 'tadl_site_stats_auth', __( 'Google rejected the service account sign-in. Check that its key is active and the server clock is correct.', 'wp-site-stats' ) );
		}
		if ( 401 === $status || 403 === $status || 404 === $status ) {
			return new \WP_Error( 'tadl_site_stats_access', __( 'Google denied access to the report. Check the property ID, enable the Google Analytics Data API, and grant the service account Viewer access to the property.', 'wp-site-stats' ) );
		}
		return new \WP_Error( 'tadl_site_stats_google_request', __( 'Google rejected the report request. Check the property, web stream, and dates.', 'wp-site-stats' ) );
	}

	$data = json_decode( wp_remote_retrieve_body( $response ), true, 32 );
	return is_array( $data ) ? $data : invalid_google_response();
}

function unavailable_google_response(): \WP_Error {
	return new \WP_Error( 'tadl_site_stats_google_unavailable', __( 'Google Analytics is temporarily unavailable. Try again in a few minutes.', 'wp-site-stats' ), true );
}

function invalid_google_response(): \WP_Error {
	return new \WP_Error( 'tadl_site_stats_google_response', __( 'Google Analytics returned an incomplete report. Try again in a few minutes.', 'wp-site-stats' ), true );
}

function date_range_request( array $config, string $start, string $end ): array {
	$body = array(
		'dateRanges' => array( array( 'startDate' => $start, 'endDate' => $end ) ),
	);
	if ( '' !== $config['stream_id'] ) {
		$body['dimensionFilter'] = array(
			'filter' => array(
				'fieldName' => 'streamId',
				'stringFilter' => array( 'matchType' => 'EXACT', 'value' => $config['stream_id'] ),
			),
		);
	}
	return $body;
}

/** @return array|\WP_Error */
function fetch_totals( array $config, string $start, string $end, bool $force_token = false ) {
	$columns = array(
		'sessions' => 'sessions',
		'totalUsers' => 'visitors',
		'screenPageViews' => 'views',
	);

	// With no dimensions, GA4 deduplicates visitors across the full range.
	if ( isset( $config['catalog'] ) ) {
		$result = request_catalog_report( $config['catalog'], 'totals', $start, $end );
	} else {
		$body = date_range_request( $config, $start, $end );
		$body['metrics'] = array_map( static function ( $name ) { return array( 'name' => $name ); }, array_keys( $columns ) );
		$body['limit'] = '1';
		$result = request_ga4( $config, 'runReport', $body, $force_token );
	}
	if ( is_wp_error( $result ) ) {
		return $result;
	}

	$headers = $result['metricHeaders'] ?? array();
	$rows = $result['rows'] ?? array();
	if ( ! is_array( $headers ) || ! is_array( $rows ) || count( $rows ) > 1 ||
		( ! $rows && ! empty( $result['rowCount'] ) ) ) {
		return invalid_google_response();
	}

	$metrics = array();
	foreach ( $headers as $index => $header ) {
		$name = $header['name'] ?? '';
		if ( is_string( $name ) && isset( $columns[ $name ] ) ) {
			$count = $rows ? read_ga_count( $rows[0]['metricValues'][ $index ]['value'] ?? null ) : 0;
			if ( null === $count ) {
				return invalid_google_response();
			}
			$metrics[ $columns[ $name ] ] = $count;
		}
	}
	if ( count( $metrics ) !== count( $columns ) ) {
		return invalid_google_response();
	}

	return $metrics + report_metadata( $config, $result );
}

function breakdown_request( array $config, string $start, string $end, string $dimension, string $metric ): array {
	return date_range_request( $config, $start, $end ) + array(
		'dimensions' => array( array( 'name' => $dimension ) ),
		'metrics' => array( array( 'name' => $metric ) ),
		'orderBys' => array( array( 'metric' => array( 'metricName' => $metric ), 'desc' => true ) ),
		'limit' => '10',
	);
}

/** @return array|\WP_Error */
function breakdown_rows( array $report, bool $pages ) {
	$rows = $report['rows'] ?? array();
	if ( ! is_array( $rows ) || ! is_array( $report['metricHeaders'] ?? null ) ||
		( ! $rows && ! empty( $report['rowCount'] ) ) ) {
		return invalid_google_response();
	}

	$items = array();
	foreach ( array_slice( $rows, 0, 10 ) as $row ) {
		$label = $row['dimensionValues'][0]['value'] ?? null;
		$count = read_ga_count( $row['metricValues'][0]['value'] ?? null );
		if ( ! is_string( $label ) || null === $count ) {
			return invalid_google_response();
		}
		if ( $pages && 0 !== strpos( $label, '/' ) ) {
			continue;
		}
		// Only page paths are requested. Drop query strings and fragments defensively.
		if ( $pages ) {
			$label = strtok( $label, '?#' );
		}
		$label = trim( (string) preg_replace( '/[\x00-\x1F\x7F]/u', '', $label ) );
		if ( '' !== $label ) {
			$items[] = array( 'label' => $label, 'value' => $count );
		}
	}
	return $items;
}

/** @return array|\WP_Error */
function fetch_trend( array $config, string $start, string $end ) {
	$calendar = trend_calendar( $start, $end );
	if ( is_wp_error( $calendar ) ) {
		return $calendar;
	}

	$dimension = $calendar['dimension'];
	if ( isset( $config['catalog'] ) ) {
		$result = request_catalog_report( $config['catalog'], 'trend', $start, $end, $dimension );
	} else {
		$body = date_range_request( $config, $start, $end ) + array(
			'dimensions' => array( array( 'name' => $dimension ) ),
			'metrics' => array( array( 'name' => 'sessions' ) ),
			'orderBys' => array( array( 'dimension' => array( 'dimensionName' => $dimension ) ) ),
			'limit' => (string) TREND_MAX_ROWS,
		);
		$result = request_ga4( $config, 'runReport', $body );
	}
	if ( is_wp_error( $result ) ) {
		return $result;
	}

	$rows = $result['rows'] ?? array();
	if ( ! is_array( $rows ) || (int) ( $result['rowCount'] ?? count( $rows ) ) !== count( $rows ) ||
		$dimension !== ( $result['dimensionHeaders'][0]['name'] ?? null ) ||
		'sessions' !== ( $result['metricHeaders'][0]['name'] ?? null ) ) {
		return invalid_google_response();
	}

	$counts = array();
	foreach ( $rows as $row ) {
		$key = $row['dimensionValues'][0]['value'] ?? null;
		$value = read_ga_count( $row['metricValues'][0]['value'] ?? null );
		if ( ! is_string( $key ) || ! isset( $calendar['buckets'][ $key ] ) || isset( $counts[ $key ] ) || null === $value ) {
			return invalid_google_response();
		}
		$counts[ $key ] = $value;
	}

	$meta = report_metadata( $config, $result );
	$missing = $meta['thresholded'] || $meta['truncated'] ? null : 0;
	$points = array();
	foreach ( $calendar['buckets'] as $key => $label ) {
		$points[] = array( 'label' => $label, 'value' => $counts[ $key ] ?? $missing );
	}
	return array( 'rows' => $points, 'interval' => $calendar['interval'] ) + $meta;
}

/** @return array|\WP_Error */
function trend_calendar( string $start, string $end ) {
	// These are calendar dates already in the property time zone. UTC keeps calendar
	// arithmetic independent of daylight-saving transitions in the chart buckets.
	$utc = new \DateTimeZone( 'UTC' );
	$first = new \DateTimeImmutable( $start, $utc );
	$last = new \DateTimeImmutable( $end, $utc );
	$days = $first->diff( $last )->days + 1;
	$months = ( (int) $last->format( 'Y' ) - (int) $first->format( 'Y' ) ) * 12
		+ (int) $last->format( 'n' ) - (int) $first->format( 'n' ) + 1;

	if ( $days <= TREND_MAX_ROWS ) {
		$interval = 'day';
		$dimension = 'date';
		$api_format = 'Ymd';
		$label_format = 'Y-m-d';
	} elseif ( $months <= TREND_MAX_ROWS ) {
		$interval = 'month';
		$dimension = 'yearMonth';
		$api_format = 'Ym';
		$label_format = 'Y-m';
		$first = $first->modify( 'first day of this month' );
	} else {
		$interval = 'year';
		$dimension = 'year';
		$api_format = 'Y';
		$label_format = 'Y';
		$first = $first->setDate( (int) $first->format( 'Y' ), 1, 1 );
	}

	$buckets = array();
	$increment = '+1 ' . $interval;
	for ( $date = $first; $date <= $last; $date = $date->modify( $increment ) ) {
		if ( count( $buckets ) === TREND_MAX_ROWS ) {
			return new \WP_Error( 'tadl_site_stats_trend_range', __( 'Choose a shorter date range to view the visits chart.', 'wp-site-stats' ) );
		}
		$buckets[ $date->format( $api_format ) ] = $date->format( $label_format );
	}
	return array( 'buckets' => $buckets, 'interval' => $interval, 'dimension' => $dimension );
}

function read_ga_count( $value ): ?int {
	if ( ! is_string( $value ) && ! is_int( $value ) ) {
		return null;
	}
	$count = filter_var( $value, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );
	return false === $count ? null : $count;
}

function google_timezone( $value ): ?\DateTimeZone {
	if ( ! is_string( $value ) || '' === $value ) {
		return null;
	}
	try {
		return new \DateTimeZone( $value );
	} catch ( \Exception $exception ) {
		return null;
	}
}

function report_metadata( array $config, array $result ): array {
	$meta = $result['metadata'] ?? array();
	$zone = google_timezone( $meta['timeZone'] ?? null );
	if ( $zone ) {
		set_transient( report_cache_key( $config, 'timezone' ), $zone->getName(), REPORT_KEEP_FOR );
	}
	return array(
		'timezone' => $zone ? $zone->getName() : '',
		'thresholded' => ! empty( $meta['subjectToThresholding'] ),
		'sampled' => ! empty( $meta['samplingMetadatas'] ),
		'truncated' => ! empty( $meta['dataTruncationReasons'] ),
	);
}

function report_cache_key( array $config, string $resource, string $start = '', string $end = '' ): string {
	$identity = isset( $config['catalog'] )
		? array( 'catalog', $config['catalog']['host'], $config['catalog']['key'] )
		: array( $config['property_id'], $config['stream_id'], $config['credentials']['identity'] );
	return 'tadl_site_stats_' . $resource . '_' . hash( 'sha256', implode( ':', array_merge( $identity, array( $start, $end ) ) ) );
}

function read_cached_report( string $key ): ?array {
	$cached = get_transient( $key );
	if ( ! is_array( $cached ) || ! isset( $cached['fetched_at'] ) ) {
		return null;
	}

	$cached['stale'] = $cached['fetched_at'] + REPORT_FRESH_FOR <= time();
	return $cached;
}

/** @return array|\WP_Error */
function cached_report( string $resource, string $start, string $end, bool $allow_fetch, callable $fetch ) {
	$config = analytics_config();
	if ( is_wp_error( $config ) ) {
		return $config;
	}
	if ( catalog_rejected( $config['catalog'] ?? array() ) ) {
		return catalog_access_error();
	}

	$key = report_cache_key( $config, $resource, $start, $end );
	$cached = read_cached_report( $key );
	if ( $cached && ( ! $cached['stale'] || ! $allow_fetch ) ) {
		return $cached;
	}

	if ( ! $allow_fetch ) {
		return new \WP_Error( 'tadl_site_stats_cache_miss', __( 'This report is waiting for its first refresh.', 'wp-site-stats' ) );
	}

	$retry = report_cache_key( $config, 'retry' );
	if ( get_transient( $retry ) ) {
		return $cached ?? ( isset( $config['catalog'] ) ? unavailable_catalog_response() : unavailable_google_response() );
	}

	// Use WordPress's cross-worker database lock for cache misses only. A
	// crashed worker's lock expires well beyond the catalog request timeout.
	if ( ! class_exists( '\WP_Upgrader' ) ) {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
	}
	if ( ! \WP_Upgrader::create_lock( $key, 2 * MINUTE_IN_SECONDS ) ) {
		return $cached ?? new \WP_Error( 'tadl_site_stats_refreshing', __( 'This report is already refreshing. Try again shortly.', 'wp-site-stats' ) );
	}
	try {
		$result = $fetch( $config );
		if ( is_wp_error( $result ) ) {
			if ( true === $result->get_error_data() ) {
				set_transient( $retry, 1, REPORT_RETRY_DELAY );
				if ( $cached ) {
					return $cached;
				}
			}
			return $result;
		}

		$result['fetched_at'] = time();
		$result['stale'] = false;
		set_transient( $key, $result, REPORT_KEEP_FOR );
		return $result;
	} finally {
		\WP_Upgrader::release_lock( $key );
	}
}
