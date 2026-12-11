<?php

namespace TADL\SiteStats;

defined( 'ABSPATH' ) || exit;

const CATALOG_CONNECTION_OPTION = 'wp_site_stats_catalog_connection';
const CATALOG_REJECTION_OPTION = 'tadl_site_stats_rejected_connection';
const CATALOG_REPORTS_URL = 'https://wordpress.tools.tadl.org/site-stats/v1/reports';
const CATALOG_SETTINGS_URL = 'https://wordpress.tools.tadl.org/admin/site-stats';
const CATALOG_REPORT_TIMEOUT = 35;

function get_catalog_connection(): array {
	$connection = get_option( CATALOG_CONNECTION_OPTION, array() );
	return is_array( $connection ) ? $connection : array();
}

function valid_catalog_key( string $key ): bool {
	return 1 === preg_match( '/\Awpss_[A-Za-z0-9_-]{43}\z/', $key );
}

function catalog_rejected( array $connection ): bool {
	return is_string( $connection['key'] ?? null ) &&
		hash( 'sha256', $connection['key'] ) === get_option( CATALOG_REJECTION_OPTION );
}

function catalog_access_error(): \WP_Error {
	return new \WP_Error( 'tadl_site_stats_catalog_access', __( 'The catalog rejected this connection. Ask a site administrator to test the saved connection or replace the key in TADL Site Stats settings.', 'wp-site-stats' ) );
}

function site_hostname(): string {
	$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	if ( substr( $host, -1 ) === '.' ) {
		$host = substr( $host, 0, -1 );
	}

	$label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';
	return preg_match( '/\A(?=.{1,253}\z)' . $label . '(?:\.' . $label . ')*\z/', $host ) ? $host : '';
}

function catalog_host_matches( string $host ): bool {
	if ( '' === $host || site_hostname() !== $host ) {
		return false;
	}

	$request_host = $_SERVER['HTTP_HOST'] ?? '';
	if ( '' === $request_host && 'cli' === PHP_SAPI ) {
		return true;
	}
	return is_string( $request_host ) &&
		1 === preg_match( '/\A' . preg_quote( $host, '/' ) . '\\.?(?::[0-9]{1,5})?\z/i', $request_host );
}

function catalog_hostname_error(): \WP_Error {
	return new \WP_Error( 'tadl_site_stats_catalog_host', __( 'The catalog connection is only available on its registered site hostname. Check your WordPress Site Address and catalog connection.', 'wp-site-stats' ) );
}

/** @return array|\WP_Error */
function request_catalog_report( array $connection, string $report, string $start, string $end, string $interval = '' ) {
	$body = array(
		'site_host'  => $connection['host'],
		'report'     => $report,
		'start_date' => $start,
		'end_date'   => $end,
	);
	if ( '' !== $interval ) {
		$body['interval'] = $interval;
	}

	$response = post_analytics_request(
		CATALOG_REPORTS_URL,
		array( 'Authorization' => 'Bearer ' . $connection['key'], 'Content-Type' => 'application/json' ),
		(string) wp_json_encode( $body ),
		65536,
		CATALOG_REPORT_TIMEOUT
	);
	if ( is_wp_error( $response ) ) {
		return unavailable_catalog_response();
	}

	$status = (int) wp_remote_retrieve_response_code( $response );
	if ( 401 === $status || 403 === $status ) {
		// Cache eviction must never re-enable reports after a definitive denial.
		update_option( CATALOG_REJECTION_OPTION, hash( 'sha256', $connection['key'] ), false );
		return catalog_access_error();
	}
	if ( 429 === $status || $status >= 500 ) {
		return unavailable_catalog_response();
	}
	if ( $status < 200 || $status >= 300 ) {
		return new \WP_Error( 'tadl_site_stats_catalog_request', __( 'The catalog could not run this report. Check the dates and the property assigned to this site in the TADL WordPress catalog.', 'wp-site-stats' ) );
	}

	$data = json_decode( wp_remote_retrieve_body( $response ), true, 32 );
	return is_array( $data ) ? $data : invalid_google_response();
}

function unavailable_catalog_response(): \WP_Error {
	return new \WP_Error( 'tadl_site_stats_catalog_unavailable', __( 'Reports from the TADL WordPress catalog are temporarily unavailable. Try again in a few minutes.', 'wp-site-stats' ), true );
}
