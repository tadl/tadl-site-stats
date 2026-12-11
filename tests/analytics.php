<?php
/** Synthetic tests for the GA4 backend. Run with php tests/analytics.php. */

namespace TADL\SiteStats {
	function get_settings(): array {
		return $GLOBALS['settings'];
	}
	function time(): int {
		return $GLOBALS['clock'];
	}
}

namespace {
	use function TADL\SiteStats\get_breakdowns;
	use function TADL\SiteStats\get_report;
	use function TADL\SiteStats\get_trend;
	use function TADL\SiteStats\read_widget_reports;
	use function TADL\SiteStats\reporting_timezone;
	use function TADL\SiteStats\test_connection;

	const ABSPATH = __DIR__ . '/';
	const MINUTE_IN_SECONDS = 60;
	const HOUR_IN_SECONDS = 3600;
	const DAY_IN_SECONDS = 86400;

	final class WP_Error {
		private $code;
		private $data;

		public function __construct( string $code, string $message, $data = null ) {
			$this->code = $code;
			$this->data = $data;
		}
		public function get_error_code(): string {
			return $this->code;
		}
		public function get_error_data() {
			return $this->data;
		}
	}

	function __( string $message, string $domain ): string {
		return $message;
	}

	function add_action(): void {}

	function wp_installing(): bool {
		return false;
	}

	function wp_using_ext_object_cache(): bool {
		return ! empty( $GLOBALS['external_cache'] );
	}

	function wp_prime_option_caches( array $options ): void {
		$GLOBALS['primed_options'][] = $options;
	}

	function is_wp_error( $value ): bool {
		return $value instanceof WP_Error;
	}

	function wp_timezone(): DateTimeZone {
		return new DateTimeZone( 'UTC' );
	}

	function get_option( string $name, $default = false ) {
		return $GLOBALS['options'][ $name ] ?? $default;
	}

	function update_option( string $name, $value, bool $autoload ): void {
		check( ! $autoload, 'Keep connection status out of autoload.' );
		$GLOBALS['options'][ $name ] = $value;
	}

	function delete_option( string $name ): void {
		unset( $GLOBALS['options'][ $name ] );
	}

	final class WP_Upgrader {
		public static $locks = array();

		public static function create_lock( string $name, int $timeout ): bool {
			check( $timeout > TADL\SiteStats\CATALOG_REPORT_TIMEOUT, 'Locks must outlast the request timeout.' );
			if ( isset( self::$locks[ $name ] ) ) {
				return false;
			}
			self::$locks[ $name ] = true;
			return true;
		}

		public static function release_lock( string $name ): void {
			unset( self::$locks[ $name ] );
		}
	}

	function home_url(): string {
		return $GLOBALS['home_url'];
	}

	function wp_parse_url( string $url, int $component ) {
		return parse_url( $url, $component );
	}

	function path_is_absolute( string $path ): bool {
		return '/' === $path[0];
	}

	function is_email( string $value ): bool {
		return (bool) filter_var( $value, FILTER_VALIDATE_EMAIL );
	}

	function wp_json_encode( $value ): string {
		return json_encode( $value, JSON_THROW_ON_ERROR );
	}

	function set_transient( string $key, $value, int $ttl ): void {
		$GLOBALS['transients'][ $key ] = array( $value, $GLOBALS['clock'] + $ttl );
	}

	function get_transient( string $key ) {
		$entry = $GLOBALS['transients'][ $key ] ?? array( false, 0 );
		return $entry[1] > $GLOBALS['clock'] ? $entry[0] : false;
	}

	function delete_transient( string $key ): void {
		unset( $GLOBALS['transients'][ $key ] );
	}

	function wp_safe_remote_post( string $url, array $options ): array {
		$expectation = array_shift( $GLOBALS['requests'] );
		check( is_callable( $expectation ), 'Unexpected HTTP request.' );
		$timeout = TADL\SiteStats\CATALOG_REPORTS_URL === $url ? 35 : 8;
		check( $options['redirection'] === 0 && $options['timeout'] === $timeout && $options['limit_response_size'] <= 65536, 'Bounded HTTP request.' );
		return $expectation( $url, $options );
	}

	function wp_remote_retrieve_response_code( array $response ): int {
		return $response[0];
	}

	function wp_remote_retrieve_body( array $response ): string {
		return json_encode( $response[1], JSON_THROW_ON_ERROR );
	}

	function check( bool $condition, string $message ): void {
		if ( ! $condition ) {
			throw new RuntimeException( $message );
		}
	}

	function check_error( $result, string $code ): void {
		check( is_wp_error( $result ) && $code === $result->get_error_code(), 'Expected error ' . $code );
	}

	function decode_base64url( string $value ): string {
		return base64_decode( strtr( $value, '-_', '+/' ), true );
	}

	function token_request( string $public_key ): callable {
		return static function ( string $url, array $options ) use ( $public_key ): array {
			check( 'https://oauth2.googleapis.com/token' === $url, 'Use the fixed Google token endpoint.' );
			parse_str( $options['body'], $form );
			check( 'urn:ietf:params:oauth:grant-type:jwt-bearer' === $form['grant_type'], 'JWT grant.' );
			list( $header, $claims, $signature ) = explode( '.', $form['assertion'] );
			check( 'RS256' === json_decode( decode_base64url( $header ), true )['alg'], 'RS256 assertion.' );
			$decoded = json_decode( decode_base64url( $claims ), true );
			check( 'fixture@example.org' === $decoded['iss'] && $url === $decoded['aud'], 'Issuer and Google audience.' );
			check( 'https://www.googleapis.com/auth/analytics.readonly' === $decoded['scope'], 'Read-only reporting scope.' );
			check( 1 === openssl_verify( $header . '.' . $claims, decode_base64url( $signature ), $public_key, OPENSSL_ALGO_SHA256 ), 'Valid JWT signature.' );
			return array( 200, array( 'access_token' => 'fixture-token', 'expires_in' => 3600 ) );
		};
	}

	function report_request( string $start, string $end, array $rows, int $status = 200 ): callable {
		return static function ( string $url, array $options ) use ( $start, $end, $rows, $status ): array {
			check( 'https://analyticsdata.googleapis.com/v1beta/properties/123:runReport' === $url, 'Use the configured property.' );
			check( 'Bearer fixture-token' === $options['headers']['Authorization'], 'Report request uses bearer token.' );
			$body = json_decode( $options['body'], true );
			check( ! isset( $body['dimensions'] ) && $body['dateRanges'] === array( array( 'startDate' => $start, 'endDate' => $end ) ), 'A single inclusive, dimensionless date range.' );
			check( array( 'sessions', 'totalUsers', 'screenPageViews' ) === array_column( $body['metrics'], 'name' ), 'Sessions, total users, and views are different metrics.' );
			check( array( 'fieldName' => 'streamId', 'stringFilter' => array( 'matchType' => 'EXACT', 'value' => '456' ) ) === $body['dimensionFilter']['filter'], 'Scope reports to the selected stream.' );
			$data = array(
				'metricHeaders' => array( array( 'name' => 'sessions' ), array( 'name' => 'totalUsers' ), array( 'name' => 'screenPageViews' ) ),
				'metadata' => array( 'timeZone' => 'America/Detroit', 'subjectToThresholding' => true, 'samplingMetadatas' => array( array( 'samplesReadCount' => '1' ) ) ),
			);
			if ( $rows ) {
				$data['rows'] = array( array( 'metricValues' => array_map( static function ( $number ) { return array( 'value' => $number ); }, $rows ) ) );
			}
			return array( $status, $data );
		};
	}

	function trend_request( string $start, string $end, string $dimension, array $counts, array $metadata = array() ): callable {
		return static function ( string $url, array $options ) use ( $start, $end, $dimension, $counts, $metadata ): array {
			check( 'https://analyticsdata.googleapis.com/v1beta/properties/123:runReport' === $url, 'Time series uses the same property.' );
			$body = json_decode( $options['body'], true );
			check( array( 'startDate' => $start, 'endDate' => $end ) === $body['dateRanges'][0], 'Time series applies both exact date bounds.' );
			check( $dimension === $body['dimensions'][0]['name'] && $dimension === $body['orderBys'][0]['dimension']['dimensionName'], 'Time series requests ascending calendar buckets.' );
			check( 'sessions' === $body['metrics'][0]['name'] && '64' === $body['limit'], 'Time series displays sessions with bounded rows.' );
			check( '456' === $body['dimensionFilter']['filter']['stringFilter']['value'], 'Time series uses the same stream filter.' );
			$rows = array();
			foreach ( $counts as $key => $count ) {
				$rows[] = array( 'dimensionValues' => array( array( 'value' => (string) $key ) ), 'metricValues' => array( array( 'value' => $count ) ) );
			}
			return array(
				200,
				array(
					'dimensionHeaders' => array( array( 'name' => $dimension ) ),
					'metricHeaders' => array( array( 'name' => 'sessions' ) ),
					'rowCount' => count( $rows ),
					'rows' => $rows,
					'metadata' => $metadata + array( 'timeZone' => 'America/Detroit' ),
				),
			);
		};
	}

	function catalog_request( string $key, string $report, string $start, string $end, array $data = array(), int $status = 200, string $interval = '' ): callable {
		return static function ( string $url, array $options ) use ( $key, $report, $start, $end, $data, $status, $interval ): array {
			check( 'https://wordpress.tools.tadl.org/site-stats/v1/reports' === $url, 'Use the fixed catalog reporting endpoint.' );
			check( array( 'Authorization' => 'Bearer ' . $key, 'Content-Type' => 'application/json' ) === $options['headers'], 'Send the site key as a bearer credential.' );
			$body = array( 'site_host' => 'www.example.org', 'report' => $report, 'start_date' => $start, 'end_date' => $end );
			if ( '' !== $interval ) {
				$body['interval'] = $interval;
			}
			check( $body === json_decode( $options['body'], true ), 'Send only the site hostname and bounded report parameters to the catalog.' );
			return array( $status, $data );
		};
	}

	require dirname( __DIR__ ) . '/includes/catalog.php';
	require dirname( __DIR__ ) . '/includes/analytics.php';
	require dirname( __DIR__ ) . '/includes/reporting.php';

	$GLOBALS['clock'] = time();
	$GLOBALS['settings'] = array( 'property_id' => '123', 'stream_id' => '456' );
	$GLOBALS['requests'] = array();
	$GLOBALS['transients'] = array();
	$GLOBALS['options'] = array();
	$GLOBALS['home_url'] = 'https://WWW.Example.org./library';

	$key = openssl_pkey_new( array( 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048 ) );
	check( (bool) $key && openssl_pkey_export( $key, $private_key ), 'Generate a synthetic test key in memory.' );
	$path = tempnam( sys_get_temp_dir(), 'site-stats-test-' );
	check( is_string( $path ), 'Create a temporary credential fixture.' );
	try {
		file_put_contents( $path, wp_json_encode( array( 'type' => 'service_account', 'client_email' => 'fixture@example.org', 'private_key' => $private_key, 'token_uri' => 'https://example.org/unused' ) ) );
		putenv( 'TADL_SITE_STATS_CREDENTIALS_FILE=' . $path );
		$_SERVER['DOCUMENT_ROOT'] = dirname( $path );
		check_error( test_connection(), 'tadl_site_stats_public_credentials' );
		unset( $_SERVER['DOCUMENT_ROOT'] );

		check( 'UTC' === reporting_timezone()->getName(), 'Use WordPress time zone before the first successful connection.' );
		check_error( get_report( '2024-07-01', '2025-06-30', false ), 'tadl_site_stats_cache_miss' );
		check_error( get_report( '2025-02-29', '2025-06-30' ), 'tadl_site_stats_invalid_dates' );
		check_error( get_report( '2025-06-30', '2024-07-01' ), 'tadl_site_stats_invalid_dates' );
		$token = token_request( openssl_pkey_get_details( $key )['key'] );
		$GLOBALS['requests'] = array( $token, report_request( 'yesterday', 'yesterday', array() ) );
		check( array( 'timezone' => 'America/Detroit' ) === test_connection(), 'Connection test has Google reporting time zone.' );
		check( 'America/Detroit' === reporting_timezone()->getName(), 'Cache the property time zone.' );

		$GLOBALS['requests'][] = report_request( '2024-07-01', '2025-06-30', array( '7430', '5200', '15600' ) );
		$totals = get_report( '2024-07-01', '2025-06-30' );
		check( 7430 === $totals['sessions'] && 5200 === $totals['visitors'] && 15600 === $totals['views'], 'Return distinct metrics for the annual period.' );
		check( $totals['sampled'] && $totals['thresholded'] && ! $totals['stale'], 'Preserve quality flags.' );
		check( $totals === get_report( '2024-07-01', '2025-06-30', false ), 'Widget reads the cached aggregate without asking Google.' );

		$GLOBALS['requests'][] = report_request( '2024-02-29', '2024-02-29', array() );
		$empty = get_report( '2024-02-29', '2024-02-29' );
		check( 0 === $empty['visitors'] && 0 === $empty['sessions'], 'Return zero for a successful empty single-day report.' );

		$GLOBALS['requests'][] = static function ( string $url, array $options ): array {
			check( 'https://analyticsdata.googleapis.com/v1beta/properties/123:batchRunReports' === $url, 'Batch the breakdowns.' );
			$requests = json_decode( $options['body'], true )['requests'];
			check( 'pagePath' === $requests[0]['dimensions'][0]['name'] && '10' === $requests[0]['limit'], 'Request ten pages grouped without query strings.' );
			check( 'sessionDefaultChannelGroup' === $requests[1]['dimensions'][0]['name'], 'Use session-scoped traffic channels.' );
			check( $requests[0]['dimensionFilter'] === $requests[1]['dimensionFilter'], 'Use the same stream filter for both breakdowns.' );
			$reports = array();
			foreach ( array( '/books%20media?param=fixture#hash', 'Organic Search' ) as $label ) {
				$reports[] = array(
					'metricHeaders' => array( array() ),
					'rows' => array( array( 'dimensionValues' => array( array( 'value' => $label ) ), 'metricValues' => array( array( 'value' => '9' ) ) ) ),
				);
			}
			return array( 200, array( 'reports' => $reports ) );
		};
		$breakdowns = get_breakdowns( '2024-07-01', '2025-06-30' );
		check( array( 'label' => '/books%20media', 'value' => 9 ) === $breakdowns['pages'][0], 'Keep the encoded path and remove query strings and fragments.' );
		check( 'Organic Search' === $breakdowns['channels'][0]['label'], 'Return the named traffic channel.' );

		$GLOBALS['requests'][] = trend_request( '2024-02-28', '2024-03-01', 'date', array( '20240301' => '99', '20240228' => '31' ) );
		$daily = get_trend( '2024-02-28', '2024-03-01' );
		check( 'day' === $daily['interval'], 'Short reports use daily sessions.' );
		check(
			array( array( 'label' => '2024-02-28', 'value' => 31 ), array( 'label' => '2024-02-29', 'value' => 0 ), array( 'label' => '2024-03-01', 'value' => 99 ) ) === $daily['rows'],
			'Daily series is sorted, includes leap day, and fills an omitted ordinary date with zero.'
		);

		$GLOBALS['requests'][] = trend_request( '2024-07-15', '2025-06-10', 'yearMonth', array( '202407' => '51', '202409' => '20' ), array( 'subjectToThresholding' => true ) );
		$monthly = get_trend( '2024-07-15', '2025-06-10' );
		check( 'month' === $monthly['interval'] && 12 === count( $monthly['rows'] ), 'Fiscal-year charts group into 12 months even when boundary months are partial.' );
		check( $monthly['thresholded'] && array( 'label' => '2024-08', 'value' => null ) === $monthly['rows'][1], 'A missing thresholded bucket remains unavailable.' );
		check( '2025-06' === $monthly['rows'][11]['label'] && 51 === $monthly['rows'][0]['value'], 'Keep returned values and month labels.' );

		$GLOBALS['requests'][] = trend_request( '2018-04-01', '2025-01-10', 'year', array( '2018' => '18', '2025' => '25' ) );
		$yearly = get_trend( '2018-04-01', '2025-01-10' );
		check( 'year' === $yearly['interval'] && 8 === count( $yearly['rows'] ) && 25 === $yearly['rows'][7]['value'], 'A long chart moves to calendar years.' );
		check_error( get_trend( '1900-01-01', '2025-01-10' ), 'tadl_site_stats_trend_range' );

		$GLOBALS['clock'] += TADL\SiteStats\REPORT_FRESH_FOR + 1;
		$GLOBALS['requests'] = array( $token, report_request( '2024-07-01', '2025-06-30', array(), 503 ) );
		$stale = get_report( '2024-07-01', '2025-06-30' );
		check( $stale['stale'] && $totals['fetched_at'] === $stale['fetched_at'], 'Keep last good values during a Google outage.' );
		check( $stale === get_report( '2024-07-01', '2025-06-30' ), 'Throttle repeated fetches during a Google outage.' );

		$GLOBALS['clock'] += TADL\SiteStats\REPORT_RETRY_DELAY + 1;
		$GLOBALS['requests'][] = report_request( '2024-07-01', '2025-06-30', array(), 403 );
		check_error( get_report( '2024-07-01', '2025-06-30' ), 'tadl_site_stats_access' );

		$GLOBALS['settings']['stream_id'] = '459';
		check_error( get_report( '2024-07-01', '2025-06-30', false ), 'tadl_site_stats_cache_miss' );
		check( ! $GLOBALS['requests'], 'Consumed all expected requests.' );
		echo "GA4 backend checks passed.\n";
	} finally {
		unlink( $path );
		putenv( 'TADL_SITE_STATS_CREDENTIALS_FILE' );
	}

	$option = TADL\SiteStats\CATALOG_CONNECTION_OPTION;
	$catalog_key = 'wpss_' . str_repeat( 'A', 43 );
	$totals_data = array(
		'metricHeaders' => array( array( 'name' => 'sessions' ), array( 'name' => 'totalUsers' ), array( 'name' => 'screenPageViews' ) ),
		'rows' => array( array( 'metricValues' => array( array( 'value' => '701' ), array( 'value' => '601' ), array( 'value' => '801' ) ) ) ),
		'metadata' => array( 'timeZone' => 'America/Detroit' ),
	);
	$GLOBALS['options'][ $option ] = array( 'host' => 'www.example.org', 'key' => $catalog_key );
	$_SERVER['HTTP_HOST'] = 'WWW.Example.org.:443';
	$GLOBALS['requests'][] = catalog_request( $catalog_key, 'totals', 'yesterday', 'yesterday', $totals_data );
	check( array( 'timezone' => 'America/Detroit' ) === test_connection(), 'Save the catalog property time zone without a service account.' );

	$GLOBALS['requests'][] = catalog_request( $catalog_key, 'totals', '2024-07-01', '2025-06-30', $totals_data );
	$lock = TADL\SiteStats\report_cache_key( TADL\SiteStats\analytics_config(), 'totals', '2024-07-01', '2025-06-30' );
	WP_Upgrader::create_lock( $lock, 120 );
	check_error( get_report( '2024-07-01', '2025-06-30' ), 'tadl_site_stats_refreshing' );
	WP_Upgrader::release_lock( $lock );
	$totals = get_report( '2024-07-01', '2025-06-30' );
	check( 601 === $totals['visitors'] && 701 === $totals['sessions'] && 801 === $totals['views'], 'Return the catalog annual metrics without forwarding any property selection.' );
	check( $totals === get_report( '2024-07-01', '2025-06-30', false ), 'Serve a catalog report from its cache.' );

	$GLOBALS['requests'][] = catalog_request( $catalog_key, 'trend', '2024-02-28', '2024-02-29', array(
		'dimensionHeaders' => array( array( 'name' => 'date' ) ),
		'metricHeaders' => array( array( 'name' => 'sessions' ) ),
		'rows' => array( array( 'dimensionValues' => array( array( 'value' => '20240229' ) ), 'metricValues' => array( array( 'value' => '101' ) ) ) ),
	), 200, 'date' );
	$trend = get_trend( '2024-02-28', '2024-02-29' );
	check( array( 'label' => '2024-02-29', 'value' => 101 ) === $trend['rows'][1], 'Render the time series from a catalog report.' );

	$breakdown_data = array( 'metricHeaders' => array( array() ), 'rows' => array( array(
		'dimensionValues' => array( array( 'value' => '/books' ) ),
		'metricValues' => array( array( 'value' => '9' ) ),
	) ) );
	$GLOBALS['requests'][] = catalog_request( $catalog_key, 'breakdowns', '2024-07-01', '2025-06-30', array( 'reports' => array( $breakdown_data, $breakdown_data ) ) );
	$breakdowns = get_breakdowns( '2024-07-01', '2025-06-30' );
	check( '/books' === $breakdowns['pages'][0]['label'], 'Read catalog report breakdowns.' );

	$_SERVER['HTTP_HOST'] = 'clone.example.org';
	check_error( test_connection(), 'tadl_site_stats_catalog_host' );
	check_error( get_report( '2024-07-01', '2025-06-30', false ), 'tadl_site_stats_catalog_host' );
	$GLOBALS['home_url'] = 'https://clone.example.org';
	check_error( test_connection(), 'tadl_site_stats_catalog_host' );
	$GLOBALS['home_url'] = 'https://www.example.org';
	unset( $_SERVER['HTTP_HOST'] );

	$GLOBALS['clock'] += TADL\SiteStats\REPORT_FRESH_FOR + 1;
	$GLOBALS['requests'][] = catalog_request( $catalog_key, 'totals', '2024-07-01', '2025-06-30', array(), 503 );
	$stale = get_report( '2024-07-01', '2025-06-30' );
	check( $stale['stale'] && $totals['fetched_at'] === $stale['fetched_at'], 'Keep the last good report during a temporary catalog outage.' );
	$periods = array(
		'last-month' => array( 'start' => '2025-06-01', 'end' => '2025-06-30' ),
		'last-year'  => array( 'start' => '2024-07-01', 'end' => '2025-06-30' ),
	);
	$config = TADL\SiteStats\analytics_config();
	$widget_totals = array( 'last-month' => null, 'last-year' => $stale );
	check( $widget_totals === read_widget_reports( $config, $periods ), 'Keep a stale total and leave a cache miss pending without HTTP.' );
	check( 1 === count( $GLOBALS['primed_options'] ) && 4 === count( $GLOBALS['primed_options'][0] ), 'Prime the two widget transients and their timeouts in one batch.' );
	$GLOBALS['external_cache'] = true;
	check( $widget_totals === read_widget_reports( $config, $periods ), 'Read totals through the configured persistent object cache.' );
	check( 1 === count( $GLOBALS['primed_options'] ), 'Skip option priming for persistent object caches.' );
	unset( $GLOBALS['external_cache'] );

	$GLOBALS['clock'] += TADL\SiteStats\REPORT_RETRY_DELAY + 1;
	$GLOBALS['requests'][] = catalog_request( $catalog_key, 'totals', '2024-07-01', '2025-06-30', array(), 401 );
	check_error( get_report( '2024-07-01', '2025-06-30' ), 'tadl_site_stats_catalog_access' );
	check( ! WP_Upgrader::$locks, 'Release outstanding report locks on errors and success.' );
	check( array( 'last-month' => null, 'last-year' => null ) === read_widget_reports( $config, $periods ), 'Suppress the rejected connection before replacing its key.' );
	check_error( get_report( '2024-07-01', '2025-06-30', false ), 'tadl_site_stats_catalog_access' );
	check_error( get_breakdowns( '2024-07-01', '2025-06-30' ), 'tadl_site_stats_catalog_access' );
	check( 'UTC' === reporting_timezone()->getName(), 'Do not use the rejected property time zone.' );
	$GLOBALS['requests'][] = catalog_request( $catalog_key, 'totals', 'yesterday', 'yesterday', array(), 503 );
	check_error( test_connection(), 'tadl_site_stats_catalog_unavailable' );
	check_error( get_report( '2024-07-01', '2025-06-30' ), 'tadl_site_stats_catalog_access' );
	$GLOBALS['requests'][] = catalog_request( $catalog_key, 'totals', 'yesterday', 'yesterday', $totals_data );
	check( ! is_wp_error( test_connection() ) && $widget_totals === read_widget_reports( $config, $periods ), 'Successful revalidation restores the widget.' );
	$GLOBALS['requests'][] = catalog_request( $catalog_key, 'totals', 'yesterday', 'yesterday', array(), 403 );
	check_error( test_connection(), 'tadl_site_stats_catalog_access' );
	check_error( get_report( '2024-07-01', '2025-06-30' ), 'tadl_site_stats_catalog_access' );

	$GLOBALS['options'][ $option ]['key'] = 'wpss_' . str_repeat( 'Z', 43 );
	check_error( get_report( '2024-07-01', '2025-06-30', false ), 'tadl_site_stats_cache_miss' );
	check( array( 'last-month' => null, 'last-year' => null ) === read_widget_reports( TADL\SiteStats\analytics_config(), $periods ), 'A replacement key cannot read the previous widget totals.' );
	check( 'UTC' === reporting_timezone()->getName(), 'A replacement key cannot read the previous connection cache or timezone.' );
	check( ! $GLOBALS['requests'], 'Consumed all expected catalog requests.' );
	echo "Catalog reporting checks passed.\n";
}
