<?php
/** Check Explore in a fresh disposable installation with mocked HTTP. */

use const TADL\SiteStats\CATALOG_CONNECTION_OPTION;
use const TADL\SiteStats\CATALOG_REPORTS_URL;
use function TADL\SiteStats\get_report;
use function TADL\SiteStats\render_report_content;

function verify_stats( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

verify_stats( 'cli' === PHP_SAPI && '1' === getenv( 'TADL_STATS_INTEGRATION' ), 'Use TADL_STATS_INTEGRATION=1 only on a disposable site.' );
define( 'DOING_AJAX', true );
$_SERVER['HTTP_HOST'] = '127.0.0.1';
$_SERVER['REQUEST_URI'] = '/';
require rtrim( $argv[1], '/' ) . '/wp-load.php';
verify_stats( 'local' === wp_get_environment_type() && ! get_option( CATALOG_CONNECTION_OPTION ), 'Expected a clean local installation.' );
wp_set_current_user( get_users( array( 'role' => 'administrator', 'fields' => 'ID', 'number' => 1 ) )[0] );
update_option( CATALOG_CONNECTION_OPTION, array( 'host' => '127.0.0.1', 'key' => 'wpss_' . str_repeat( 'Q', 43 ) ), false );
$requests = array();
add_filter( 'pre_http_request', static function ( $result, $args, $url ) use ( &$requests ) {
	verify_stats( CATALOG_REPORTS_URL === $url, 'No external requests.' );
	$body = json_decode( $args['body'], true );
	$requests[] = $body['report'];
	if ( 'totals' === $body['report'] ) {
		$busy = get_report( $body['start_date'], $body['end_date'] );
		verify_stats( is_wp_error( $busy ) && 'tadl_site_stats_refreshing' === $busy->get_error_code(), 'Duplicate refresh is coalesced.' );
		$data = array( 'metricHeaders' => array( array( 'name' => 'sessions' ), array( 'name' => 'totalUsers' ), array( 'name' => 'screenPageViews' ) ) );
	} elseif ( 'trend' === $body['report'] ) {
		$data = array( 'metricHeaders' => array( array( 'name' => 'sessions' ) ), 'dimensionHeaders' => array( array( 'name' => 'date' ) ) );
	} else {
		$empty = array( 'metricHeaders' => array( array() ) );
		$data = array( 'reports' => array( $empty, $empty ) );
	}
	return array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( $data ) );
}, 10, 3 );

$_GET = array( 'start' => '2025-01-01', 'end' => '2025-01-04', 'explore' => '1' );
ob_start();
render_report_content();
$html = ob_get_clean();
verify_stats( array( 'totals' ) === $requests && false !== strpos( $html, 'site-stats-metrics' ) && 2 === substr_count( $html, 'site-stats-panel-loader' ), 'Totals render without either panel request.' );

add_filter( 'wp_die_ajax_handler', static function () {
	return static function ( $message ) {
		throw new RuntimeException( (string) $message );
	};
} );
function panel_request( string $name ): array {
	$_GET['explore'] = $name;
	$_REQUEST['nonce'] = wp_create_nonce( 'tadl_site_stats_panel' );
	ob_start();
	try {
		do_action( 'wp_ajax_tadl_site_stats_panel' );
	} catch ( RuntimeException $error ) {
		if ( '' !== $error->getMessage() ) {
			throw $error;
		}
	}
	return json_decode( ob_get_clean(), true, 16, JSON_THROW_ON_ERROR );
}
foreach ( array( 'trend' => 'site-stats-trend', 'breakdowns' => 'site-stats-breakdowns' ) as $name => $class ) {
	$panel = panel_request( $name );
	verify_stats( $panel['success'] && false !== strpos( $panel['data']['html'], $class ), 'Load ' . $name . ' independently.' );
}
verify_stats( ! panel_request( 'unknown' )['success'], 'Reject unknown panels.' );
$_GET['end'] = '2099-01-01';
verify_stats( ! panel_request( 'trend' )['success'], 'Reject future dates.' );
$_GET['end'] = '2025-01-04';
wp_set_current_user( 0 );
verify_stats( ! panel_request( 'trend' )['success'], 'Check access even with a valid nonce.' );
verify_stats( array( 'totals', 'trend', 'breakdowns' ) === $requests, 'One request per report.' );
echo "WordPress Explore checks passed.\n";
