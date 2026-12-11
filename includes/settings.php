<?php

namespace TADL\SiteStats;

defined( 'ABSPATH' ) || exit;

const SETTINGS_PAGE = 'tadl-site-stats-settings';
const SETTINGS_GROUP = 'wp-site-stats-settings';
const SETTINGS_OPTION = 'wp_site_stats_settings';

function settings_url( array $query = array() ): string {
	return add_query_arg( array( 'page' => SETTINGS_PAGE ) + $query, admin_url( 'options-general.php' ) );
}

function default_settings(): array {
	return array(
		'property_id'      => '',
		'stream_id'        => '',
		'measurement_id'   => '',
		'tracking_enabled' => false,
		'tracking_host'    => '',
		'tracking_consent' => 'required',
		'report_roles'     => array(),
	);
}

function get_settings(): array {
	return wp_parse_args( get_option( SETTINGS_OPTION, array() ), default_settings() );
}

function reporting_is_configured(): bool {
	return (bool) get_catalog_connection() || '' !== get_settings()['property_id'];
}

function can_view_reports(): bool {
	if ( current_user_can( 'manage_options' ) ) {
		return true;
	}

	return current_user_can( 'read' )
		&& (bool) array_intersect( wp_get_current_user()->roles, get_settings()['report_roles'] );
}

function shareable_roles(): array {
	return array_filter(
		wp_roles()->roles,
		static function ( array $role ): bool {
			return ! empty( $role['capabilities']['read'] ) && empty( $role['capabilities']['manage_options'] );
		}
	);
}

function setting_text( array $input, string $key ): string {
	return is_string( $input[ $key ] ?? null ) ? trim( $input[ $key ] ) : '';
}

function sanitize_settings( $input ): array {
	$input = is_array( $input ) ? $input : array();
	$previous = get_settings();
	$settings = default_settings();
	foreach ( array( 'property_id', 'stream_id' ) as $key ) {
		$settings[ $key ] = array_key_exists( $key, $input ) ? setting_text( $input, $key ) : $previous[ $key ];
	}
	$settings['measurement_id'] = strtoupper( setting_text( $input, 'measurement_id' ) );
	$settings['tracking_enabled'] = true === ( $input['tracking_enabled'] ?? null ) || '1' === setting_text( $input, 'tracking_enabled' );
	$settings['tracking_consent'] = 'not_required' === setting_text( $input, 'tracking_consent' ) ? 'not_required' : 'required';
	$settings['report_roles'] = array_values(
		array_intersect( array_keys( shareable_roles() ), array_filter( (array) ( $input['report_roles'] ?? array() ), 'is_string' ) )
	);

	$error = '';
	foreach ( array( 'property_id', 'stream_id' ) as $key ) {
		if ( '' !== $settings[ $key ] && ! preg_match( '/^[1-9][0-9]{0,19}$/D', $settings[ $key ] ) ) {
			$error = __( 'Use the numeric GA4 property ID and, if specified, the numeric data stream ID.', 'wp-site-stats' );
		}
	}

	if ( ( '' !== $settings['measurement_id'] || $settings['tracking_enabled'] )
		&& ! preg_match( '/^G-[A-Z0-9]{1,30}$/D', $settings['measurement_id'] ) ) {
		$error = __( 'Enter a GA4 measurement ID beginning with G- to place the Google tag.', 'wp-site-stats' );
	}

	if ( $settings['tracking_enabled'] ) {
		$settings['tracking_host'] = $previous['tracking_enabled'] && '' !== $previous['tracking_host']
			? $previous['tracking_host']
			: strtolower( rtrim( (string) wp_parse_url( home_url(), PHP_URL_HOST ), '.' ) );
		if ( '' === $settings['tracking_host'] ) {
			$error = __( 'WordPress must have a valid public site hostname before you can enable the Google tag.', 'wp-site-stats' );
		}
	}

	if ( '' !== $error ) {
		add_settings_error( SETTINGS_OPTION, 'invalid_site_stats_settings', $error );
		return $previous;
	}

	return $settings;
}

add_action(
	'admin_init',
	static function (): void {
		register_setting(
			SETTINGS_GROUP,
			SETTINGS_OPTION,
			array(
				'type'              => 'object',
				'default'           => default_settings(),
				'sanitize_callback' => __NAMESPACE__ . '\\sanitize_settings',
			)
		);
	}
);

add_action(
	'admin_menu',
	static function (): void {
		$page_hook = add_options_page(
			__( 'TADL Site Stats Settings', 'wp-site-stats' ),
			__( 'TADL Site Stats', 'wp-site-stats' ),
			'manage_options',
			SETTINGS_PAGE,
			__NAMESPACE__ . '\\render_settings'
		);
		if ( $page_hook ) {
			add_action( 'load-' . $page_hook, __NAMESPACE__ . '\\register_connection_notice' );
		}
	}
);

function settings_changed( $old_settings, $new_settings ): void {
	foreach ( array( 'tracking_enabled', 'measurement_id', 'tracking_host', 'tracking_consent' ) as $field ) {
		$default = default_settings()[ $field ];
		if ( ( $old_settings[ $field ] ?? $default ) !== ( $new_settings[ $field ] ?? $default ) ) {
			do_action( 'tadl_page_cache_purge' );
			break;
		}
	}

	if ( ( $old_settings['property_id'] ?? '' ) === ( $new_settings['property_id'] ?? '' )
		&& ( $old_settings['stream_id'] ?? '' ) === ( $new_settings['stream_id'] ?? '' ) ) {
		return;
	}

	reschedule_widget_refresh();
}

function reschedule_widget_refresh(): void {
	clear_widget_refresh();
	if ( reporting_is_configured() ) {
		schedule_widget_refresh();
	}
}

add_action( 'update_option_' . SETTINGS_OPTION, __NAMESPACE__ . '\\settings_changed', 10, 2 );
add_action( 'delete_option_' . SETTINGS_OPTION, static function (): void {
	do_action( 'tadl_page_cache_purge' );
} );
add_action(
	'add_option_' . SETTINGS_OPTION,
	static function ( string $option, array $settings ): void {
		settings_changed( array(), $settings );
	},
	10,
	2
);

function connection_notice_key(): string {
	return 'wp_site_stats_connection_' . get_current_user_id();
}

function register_connection_notice(): void {
	$key = connection_notice_key();
	$notice = get_transient( $key );
	if ( is_array( $notice ) ) {
		delete_transient( $key );
		add_settings_error( SETTINGS_OPTION, 'wp_site_stats_connection', esc_html( $notice['message'] ), $notice['success'] ? 'success' : 'error' );
	}
}

function authorize_connection_action( string $action ): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have permission to manage the Analytics connection.', 'wp-site-stats' ), '', array( 'response' => 403 ) );
	}
	if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
		wp_die( esc_html__( 'Submit the TADL Site Stats settings form to manage the connection.', 'wp-site-stats' ), '', array( 'response' => 405 ) );
	}
	check_admin_referer( $action );
}

function finish_connection_action( bool $success, string $message ): void {
	set_transient( connection_notice_key(), array( 'success' => $success, 'message' => $message ), MINUTE_IN_SECONDS );
	wp_safe_redirect( settings_url() );
	exit;
}

add_action(
	'admin_post_wp_site_stats_save_catalog_connection',
	static function (): void {
		authorize_connection_action( 'wp_site_stats_save_catalog_connection' );
		$previous = get_catalog_connection();
		$key = isset( $_POST['connection_key'] ) && is_string( $_POST['connection_key'] )
			? trim( wp_unslash( $_POST['connection_key'] ) )
			: '';

		if ( '' === $key && $previous ) {
			finish_connection_action( true, __( 'The saved catalog connection key was kept.', 'wp-site-stats' ) );
		}
		if ( ! valid_catalog_key( $key ) ) {
			finish_connection_action( false, __( 'Enter a valid site connection key from the TADL WordPress catalog.', 'wp-site-stats' ) );
		}

		$host = site_hostname();
		if ( ! catalog_host_matches( $host ) ) {
			finish_connection_action( false, catalog_hostname_error()->get_error_message() );
		}

		$connection = array( 'host' => $host, 'key' => $key );
		if ( $connection !== $previous ) {
			if ( ! update_option( CATALOG_CONNECTION_OPTION, $connection, false ) ) {
				finish_connection_action( false, __( 'WordPress could not save the catalog connection key.', 'wp-site-stats' ) );
			}
			if ( ! catalog_rejected( $connection ) ) {
				delete_option( CATALOG_REJECTION_OPTION );
			}
			reschedule_widget_refresh();
		}
		finish_connection_action( true, __( 'Catalog connection saved. Test the saved connection to verify access.', 'wp-site-stats' ) );
	}
);

add_action(
	'admin_post_wp_site_stats_remove_catalog_connection',
	static function (): void {
		authorize_connection_action( 'wp_site_stats_remove_catalog_connection' );
		if ( get_catalog_connection() && ! delete_option( CATALOG_CONNECTION_OPTION ) ) {
			finish_connection_action( false, __( 'WordPress could not remove the catalog connection key.', 'wp-site-stats' ) );
		}
		reschedule_widget_refresh();
		finish_connection_action( true, __( 'The catalog connection was removed from this site.', 'wp-site-stats' ) );
	}
);

add_action(
	'admin_post_wp_site_stats_test_connection',
	static function (): void {
		authorize_connection_action( 'wp_site_stats_test_connection' );
		$result = test_connection();
		$message = is_wp_error( $result )
			? $result->get_error_message()
			: sprintf(
				/* translators: %s is the GA4 property time zone. */
				__( 'Connected to Google Analytics. Reporting time zone: %s.', 'wp-site-stats' ),
				$result['timezone']
			);
		finish_connection_action( ! is_wp_error( $result ), $message );
	}
);

function render_reporting_connection( array $connection ): void {
	$host = $connection['host'] ?? '';
	?>
	<h2><?php esc_html_e( 'Reporting connection', 'wp-site-stats' ); ?></h2>
	<?php if ( catalog_rejected( $connection ) ) : ?>
		<?php render_report_error( catalog_access_error()->get_error_message() ); ?>
	<?php endif; ?>
	<p>
		<?php esc_html_e( 'Copy the connection key for this site from the TADL WordPress catalog.', 'wp-site-stats' ); ?>
		<a href="<?php echo esc_url( CATALOG_SETTINGS_URL ); ?>"><?php esc_html_e( 'Open Site Stats in the catalog', 'wp-site-stats' ); ?></a>
	</p>
	<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
		<input type="hidden" name="action" value="wp_site_stats_save_catalog_connection">
		<?php wp_nonce_field( 'wp_site_stats_save_catalog_connection' ); ?>
		<label for="wp-site-stats-catalog-key"><?php esc_html_e( 'Catalog connection key', 'wp-site-stats' ); ?></label>
		<input type="password" class="regular-text" id="wp-site-stats-catalog-key" name="connection_key" maxlength="48" spellcheck="false" autocomplete="new-password"<?php echo $connection ? ' aria-describedby="wp-site-stats-catalog-key-help"' : ' required'; ?>>
		<?php if ( $connection ) : ?>
			<p class="description" id="wp-site-stats-catalog-key-help">
				<?php
				/* translators: %s is the site hostname. */
				printf( esc_html__( 'A key is saved for %s. Leave this field blank to keep it.', 'wp-site-stats' ), esc_html( $host ) );
				?>
			</p>
		<?php endif; ?>
		<?php submit_button( __( 'Save catalog connection', 'wp-site-stats' ), 'secondary' ); ?>
	</form>

	<?php if ( reporting_is_configured() ) : ?>
		<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
			<input type="hidden" name="action" value="wp_site_stats_test_connection">
			<?php wp_nonce_field( 'wp_site_stats_test_connection' ); ?>
			<?php submit_button( __( 'Test saved connection', 'wp-site-stats' ), 'secondary', 'test-connection' ); ?>
		</form>
	<?php endif; ?>
	<?php if ( $connection ) : ?>
		<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
			<input type="hidden" name="action" value="wp_site_stats_remove_catalog_connection">
			<?php wp_nonce_field( 'wp_site_stats_remove_catalog_connection' ); ?>
			<?php submit_button( __( 'Remove catalog connection', 'wp-site-stats' ), 'secondary', 'remove-connection' ); ?>
		</form>
	<?php endif; ?>
	<?php
}

function render_settings(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$settings = get_settings();
	$connection = get_catalog_connection();
	$legacy_reporting = ! $connection && '' !== $settings['property_id'];
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'TADL Site Stats Settings', 'wp-site-stats' ); ?></h1>
		<?php render_reporting_connection( $connection ); ?>
		<form action="options.php" method="post">
			<?php settings_fields( SETTINGS_GROUP ); ?>
			<h2><?php esc_html_e( 'Reporting settings', 'wp-site-stats' ); ?></h2>
			<table class="form-table" role="presentation">
				<?php if ( $legacy_reporting ) : ?>
				<tr>
					<th scope="row"><label for="wp-site-stats-property"><?php esc_html_e( 'GA4 property ID', 'wp-site-stats' ); ?></label></th>
					<td>
						<input type="text" class="regular-text" id="wp-site-stats-property" name="wp_site_stats_settings[property_id]" value="<?php echo esc_attr( $settings['property_id'] ); ?>" inputmode="numeric" pattern="[1-9][0-9]{0,19}" aria-describedby="wp-site-stats-property-help">
						<p class="description" id="wp-site-stats-property-help"><?php esc_html_e( 'Find the numeric ID in Google Analytics under Admin → Property details.', 'wp-site-stats' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="wp-site-stats-stream"><?php esc_html_e( 'Web stream ID (optional)', 'wp-site-stats' ); ?></label></th>
					<td>
						<input type="text" class="regular-text" id="wp-site-stats-stream" name="wp_site_stats_settings[stream_id]" value="<?php echo esc_attr( $settings['stream_id'] ); ?>" inputmode="numeric" pattern="[1-9][0-9]{0,19}" aria-describedby="wp-site-stats-stream-help">
						<p class="description" id="wp-site-stats-stream-help"><?php esc_html_e( 'Use the numeric stream ID from Data streams when the property also includes other sites or apps. Leave blank to report on the entire property.', 'wp-site-stats' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Service account', 'wp-site-stats' ); ?></th>
					<td>
						<p><?php echo '' !== credentials_file() ? esc_html__( 'This site can still use its existing service account.', 'wp-site-stats' ) : esc_html__( 'No service account credential file is configured on this server.', 'wp-site-stats' ); ?></p>
					</td>
				</tr>
				<?php endif; ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Reporting access', 'wp-site-stats' ); ?></th>
					<td>
						<fieldset>
							<legend class="screen-reader-text"><?php esc_html_e( 'WordPress roles allowed to view reports', 'wp-site-stats' ); ?></legend>
							<p class="description"><?php esc_html_e( 'Administrators can always view reports. Choose any additional roles that should see the dashboard widget and reports.', 'wp-site-stats' ); ?></p>
							<?php foreach ( shareable_roles() as $role_slug => $role ) : ?>
								<label>
									<input type="checkbox" name="wp_site_stats_settings[report_roles][]" value="<?php echo esc_attr( $role_slug ); ?>" <?php checked( in_array( $role_slug, $settings['report_roles'], true ) ); ?>>
									<?php echo esc_html( translate_user_role( $role['name'] ) ); ?>
								</label><br>
							<?php endforeach; ?>
						</fieldset>
					</td>
				</tr>
			</table>

			<h2><?php esc_html_e( 'Google tag', 'wp-site-stats' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="wp-site-stats-measurement"><?php esc_html_e( 'Measurement ID', 'wp-site-stats' ); ?></label></th>
					<td>
						<input type="text" class="regular-text" id="wp-site-stats-measurement" name="wp_site_stats_settings[measurement_id]" value="<?php echo esc_attr( $settings['measurement_id'] ); ?>" pattern="[Gg]-[A-Za-z0-9]{1,30}" aria-describedby="wp-site-stats-measurement-help">
						<p class="description" id="wp-site-stats-measurement-help"><?php esc_html_e( 'Copy the G- ID from the site’s GA4 web stream.', 'wp-site-stats' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Tag placement', 'wp-site-stats' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="wp_site_stats_settings[tracking_enabled]" value="1" <?php checked( $settings['tracking_enabled'] ); ?>>
							<?php esc_html_e( 'Place the Google tag on this site', 'wp-site-stats' ); ?>
						</label>
						<p class="description"><?php esc_html_e( 'Leave off while another plugin, the theme, or Tag Manager places this tag. The plugin measures signed-out visits on the production hostname.', 'wp-site-stats' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="wp-site-stats-consent"><?php esc_html_e( 'Analytics consent', 'wp-site-stats' ); ?></label></th>
					<td>
						<select id="wp-site-stats-consent" name="wp_site_stats_settings[tracking_consent]" aria-describedby="wp-site-stats-consent-help">
							<option value="required" <?php selected( $settings['tracking_consent'], 'required' ); ?>><?php esc_html_e( 'Require opt-in statistics consent', 'wp-site-stats' ); ?></option>
							<option value="not_required" <?php selected( $settings['tracking_consent'], 'not_required' ); ?>><?php esc_html_e( 'Load without checking consent', 'wp-site-stats' ); ?></option>
						</select>
						<p class="description" id="wp-site-stats-consent-help"><?php esc_html_e( 'Opt-in requires a consent banner that sends statistics consent through the WordPress Consent API.', 'wp-site-stats' ); ?></p>
					</td>
				</tr>
			</table>
			<?php submit_button(); ?>
		</form>
	</div>
	<?php
}
