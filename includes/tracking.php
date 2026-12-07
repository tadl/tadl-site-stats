<?php

namespace TADL\SiteStats;

defined( 'ABSPATH' ) || exit;

// WP Consent API registers its footer script late on this hook.
add_action( 'wp_enqueue_scripts', __NAMESPACE__ . '\\enqueue_tracking', PHP_INT_MAX );

function enqueue_tracking(): void {
	if ( 'production' !== wp_get_environment_type() || is_user_logged_in() || is_preview() || is_customize_preview() ) {
		return;
	}

	$settings = get_settings();
	if ( empty( $settings['tracking_enabled'] ) ) {
		return;
	}

	$measurement_id = $settings['measurement_id'] ?? '';
	$tracking_host = $settings['tracking_host'] ?? '';
	$consent_mode = $settings['tracking_consent'] ?? 'required';
	if ( ! is_string( $measurement_id ) || ! preg_match( '/\AG-[A-Z0-9]{1,30}\z/', $measurement_id ) ||
		! in_array( $consent_mode, array( 'required', 'not_required' ), true ) ) {
		return;
	}

	$home_host = wp_parse_url( home_url(), PHP_URL_HOST );
	$request_host = $_SERVER['HTTP_HOST'] ?? '';
	if ( ! is_string( $tracking_host ) || '' === $tracking_host || ! is_string( $home_host ) ||
		0 !== strcasecmp( rtrim( $home_host, '.' ), $tracking_host ) || ! is_string( $request_host ) ||
		! preg_match( '/\A' . preg_quote( $tracking_host, '/' ) . '\\.?(?::[0-9]{1,5})?\z/i', $request_host ) ) {
		return;
	}

	$config = wp_json_encode(
		array(
			'measurementId'  => $measurement_id,
			'host'           => strtolower( $tracking_host ),
			'requireConsent' => 'required' === $consent_mode,
		),
		JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
	);
	if ( false === $config ) {
		return;
	}

	$handle = 'wp-site-stats-tracking';
	$dependencies = array();
	if ( 'required' === $consent_mode && wp_script_is( 'wp-consent-api', 'registered' ) ) {
		$dependencies[] = 'wp-consent-api';
	}
	wp_enqueue_script( $handle, plugins_url( 'assets/tracking.js', PLUGIN_FILE ), $dependencies, VERSION, true );
	wp_add_inline_script( $handle, 'window.tadlSiteStatsTracking = ' . $config . ';', 'before' );
}
