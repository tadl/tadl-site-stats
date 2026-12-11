<?php

namespace TADL\SiteStats;

defined( 'ABSPATH' ) || exit;

const REPORTS_PAGE = 'tadl-site-stats';
const WIDGET_REFRESH_HOOK = 'tadl_site_stats_refresh_widget';

add_action( 'admin_menu', __NAMESPACE__ . '\\add_reports_page' );
add_action( 'admin_menu', __NAMESPACE__ . '\\redirect_legacy_pages' );
add_action( 'admin_enqueue_scripts', __NAMESPACE__ . '\\enqueue_reports_styles' );
add_action( 'wp_dashboard_setup', __NAMESPACE__ . '\\add_reports_widget' );
add_action( WIDGET_REFRESH_HOOK, __NAMESPACE__ . '\\refresh_widget_reports' );
add_action( 'wp_ajax_tadl_site_stats_panel', __NAMESPACE__ . '\\load_report_panel' );

function add_reports_page(): void {
	if ( can_view_reports() ) {
		add_dashboard_page(
			__( 'TADL Site Stats', 'wp-site-stats' ),
			__( 'TADL Site Stats', 'wp-site-stats' ),
			'read',
			REPORTS_PAGE,
			__NAMESPACE__ . '\\render_reports_page'
		);
	}
}

function enqueue_reports_styles( string $screen ): void {
	if ( in_array( $screen, array( 'index.php', 'dashboard_page_' . REPORTS_PAGE ), true ) && can_view_reports() ) {
		wp_enqueue_style( 'wp-site-stats-admin', plugins_url( 'assets/admin.css', PLUGIN_FILE ), array(), VERSION );
	}
}

function add_reports_widget(): void {
	if ( can_view_reports() ) {
		wp_add_dashboard_widget( 'tadl_site_stats_widget', __( 'TADL Site Stats', 'wp-site-stats' ), __NAMESPACE__ . '\\render_reports_widget' );
	}
}

function schedule_widget_refresh(): void {
	if ( ! wp_next_scheduled( WIDGET_REFRESH_HOOK ) ) {
		wp_schedule_event( intdiv( time(), MINUTE_IN_SECONDS ) * MINUTE_IN_SECONDS, 'hourly', WIDGET_REFRESH_HOOK );
	}
}

function clear_widget_refresh(): void {
	wp_clear_scheduled_hook( WIDGET_REFRESH_HOOK );
}

function refresh_widget_reports(): void {
	if ( ! reporting_is_configured() ) {
		return;
	}
	$initial_periods = report_periods( reporting_timezone() );
	foreach ( $initial_periods as $period ) {
		get_report( $period['start'], $period['end'] );
	}
	// Google can supply the property's timezone after the first successful request.
	foreach ( report_periods( reporting_timezone() ) as $key => $period ) {
		if ( $period !== $initial_periods[ $key ] ) {
			get_report( $period['start'], $period['end'] );
		}
	}
}

function report_periods( \DateTimeZone $timezone, ?\DateTimeImmutable $now = null ): array {
	$today = $now ? $now->setTimezone( $timezone )->setTime( 0, 0 ) : new \DateTimeImmutable( 'today', $timezone );
	$week  = $today->modify( '-' . $today->format( 'w' ) . ' days' );
	$month = $today->modify( 'first day of this month' );
	$year  = $today->setDate( (int) $today->format( 'Y' ), 1, 1 );

	return array(
		'last-week'  => array(
			'label' => __( 'Last week', 'wp-site-stats' ),
			'start' => $week->modify( '-7 days' )->format( 'Y-m-d' ),
			'end'   => $week->modify( '-1 day' )->format( 'Y-m-d' ),
		),
		'last-month' => array(
			'label' => __( 'Last month', 'wp-site-stats' ),
			'start' => $month->modify( '-1 month' )->format( 'Y-m-d' ),
			'end'   => $month->modify( '-1 day' )->format( 'Y-m-d' ),
		),
		'last-year'  => array(
			'label' => __( 'Last year', 'wp-site-stats' ),
			'start' => $year->modify( '-1 year' )->format( 'Y-m-d' ),
			'end'   => $year->modify( '-1 day' )->format( 'Y-m-d' ),
		),
	);
}

function report_url( array $query = array() ): string {
	return add_query_arg( array( 'page' => REPORTS_PAGE ) + $query, admin_url( 'index.php' ) );
}

function report_query_value( string $key ): string {
	return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? wp_unslash( $_GET[ $key ] ) : '';
}

function redirect_legacy_pages(): void {
	global $pagenow;
	if ( ! in_array( $_SERVER['REQUEST_METHOD'] ?? '', array( 'GET', 'HEAD' ), true ) ) {
		return;
	}

	$page = report_query_value( 'page' );
	if ( 'wp-site-stats' === $page && in_array( $pagenow, array( 'index.php', 'admin.php' ), true ) && can_view_reports() ) {
		$query = array();
		foreach ( array( 'period', 'start', 'end', 'explore' ) as $key ) {
			$value = report_query_value( $key );
			if ( isset( $_GET[ $key ] ) && strlen( $value ) <= 32 ) {
				$query[ $key ] = rawurlencode( $value );
			}
		}
		wp_safe_redirect( report_url( $query ) );
		exit;
	}
	if ( 'wp-site-stats-settings' === $page && in_array( $pagenow, array( 'options-general.php', 'admin.php' ), true ) && current_user_can( 'manage_options' ) ) {
		$query = 'true' === report_query_value( 'settings-updated' ) ? array( 'settings-updated' => 'true' ) : array();
		wp_safe_redirect( settings_url( $query ) );
		exit;
	}
}

function is_report_date( string $date ): bool {
	return 1 === preg_match( '/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $date, $parts )
		&& checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] );
}

function validate_report_range( string $start, string $end, string $today ): string {
	if ( ! is_report_date( $start ) || ! is_report_date( $end ) ) {
		return __( 'Enter a valid start date and end date.', 'wp-site-stats' );
	}
	if ( $start > $end ) {
		return __( 'The start date must be on or before the end date.', 'wp-site-stats' );
	}
	if ( $end > $today ) {
		return __( 'Choose an end date on or before today.', 'wp-site-stats' );
	}
	return '';
}

function report_date_label( string $date ): string {
	$utc = new \DateTimeZone( 'UTC' );
	return wp_date( get_option( 'date_format' ), ( new \DateTimeImmutable( $date, $utc ) )->getTimestamp(), $utc );
}

function render_report_range( string $start, string $end ): void {
	$first = sprintf( '<time datetime="%s">%s</time>', esc_attr( $start ), esc_html( report_date_label( $start ) ) );
	if ( $start === $end ) {
		echo $first; // The markup is assembled from escaped values above.
		return;
	}
	$last = sprintf( '<time datetime="%s">%s</time>', esc_attr( $end ), esc_html( report_date_label( $end ) ) );
	/* translators: 1: Report start date. 2: Report end date. */
	printf( esc_html__( '%1$s through %2$s', 'wp-site-stats' ), $first, $last );
}

function render_reporting_setup(): void {
	if ( current_user_can( 'manage_options' ) ) {
		?>
		<p><?php esc_html_e( 'Connect this site to the TADL WordPress catalog to see your website statistics.', 'wp-site-stats' ); ?></p>
		<p><a href="<?php echo esc_url( settings_url() ); ?>"><?php esc_html_e( 'Go to TADL Site Stats settings', 'wp-site-stats' ); ?></a></p>
		<?php
		return;
	}
	?>
		<p><?php esc_html_e( 'Ask a site administrator to connect website reporting.', 'wp-site-stats' ); ?></p>
	<?php
}

function render_reports_page(): void {
	if ( ! can_view_reports() ) {
		wp_die( esc_html__( 'You do not have permission to view site statistics.', 'wp-site-stats' ), '', array( 'response' => 403 ) );
	}
	?>
	<div class="wrap site-stats-report">
		<h1><?php esc_html_e( 'TADL Site Stats', 'wp-site-stats' ); ?></h1>
		<?php
		if ( ! reporting_is_configured() ) {
			render_reporting_setup();
		} else {
			render_report_content();
		}
		?>
	</div>
	<?php
}

function render_report_content(): void {
	$timezone = reporting_timezone();
	$periods  = report_periods( $timezone );
	$preset   = report_query_value( 'period' );
	$preset   = isset( $periods[ $preset ] ) ? $preset : 'last-month';
	$custom   = isset( $_GET['start'] ) || isset( $_GET['end'] );
	$start    = $custom ? report_query_value( 'start' ) : $periods[ $preset ]['start'];
	$end      = $custom ? report_query_value( 'end' ) : $periods[ $preset ]['end'];
	$today    = new \DateTimeImmutable( 'today', $timezone );
	$error    = validate_report_range( $start, $end, $today->format( 'Y-m-d' ) );
	$report   = '' === $error ? get_report( $start, $end ) : null;

	$actual_timezone = reporting_timezone();
	if ( $actual_timezone->getName() !== $timezone->getName() ) {
		$timezone = $actual_timezone;
		$today    = new \DateTimeImmutable( 'today', $timezone );
		$periods  = report_periods( $timezone, $today );
		if ( ! $custom && ( $start !== $periods[ $preset ]['start'] || $end !== $periods[ $preset ]['end'] ) ) {
			$start  = $periods[ $preset ]['start'];
			$end    = $periods[ $preset ]['end'];
			$report = get_report( $start, $end );
		}
		$error = validate_report_range( $start, $end, $today->format( 'Y-m-d' ) );
	}

	$explore = in_array( report_query_value( 'explore' ), array( '1', 'trend', 'breakdowns' ), true );
	render_report_filters( $periods, $custom ? '' : $preset, $start, $end, $today->format( 'Y-m-d' ), $explore );

	if ( '' !== $error ) {
		render_report_error( $error );
		return;
	}
	if ( is_wp_error( $report ) ) {
		render_report_error( $report->get_error_message() );
		return;
	}

	render_report_totals( $start, $end, $report, $today );
	render_report_explore( $start, $end, $explore );
}

function render_report_filters( array $periods, string $preset, string $start, string $end, string $max, bool $explore ): void {
	?>
	<div class="site-stats-panel site-stats-filters">
		<nav class="site-stats-periods" aria-label="<?php esc_attr_e( 'Report date presets', 'wp-site-stats' ); ?>">
			<?php foreach ( $periods as $key => $period ) : ?>
				<?php $query = array( 'period' => $key ) + ( $explore ? array( 'explore' => '1' ) : array() ); ?>
				<a class="button<?php echo $key === $preset ? ' button-primary' : ''; ?>" href="<?php echo esc_url( report_url( $query ) ); ?>"<?php echo $key === $preset ? ' aria-current="true"' : ''; ?>><?php echo esc_html( $period['label'] ); ?></a>
			<?php endforeach; ?>
		</nav>
		<form class="site-stats-date-form" action="<?php echo esc_url( admin_url( 'index.php' ) ); ?>" method="get" aria-label="<?php esc_attr_e( 'Custom date range', 'wp-site-stats' ); ?>">
			<input type="hidden" name="page" value="<?php echo esc_attr( REPORTS_PAGE ); ?>">
			<?php if ( $explore ) : ?>
				<input type="hidden" name="explore" value="1">
			<?php endif; ?>
			<label for="site-stats-start"><?php esc_html_e( 'Start date', 'wp-site-stats' ); ?>
				<input type="date" id="site-stats-start" name="start" required max="<?php echo esc_attr( $max ); ?>" value="<?php echo esc_attr( is_report_date( $start ) ? $start : '' ); ?>">
			</label>
			<label for="site-stats-end"><?php esc_html_e( 'End date', 'wp-site-stats' ); ?>
				<input type="date" id="site-stats-end" name="end" required max="<?php echo esc_attr( $max ); ?>" value="<?php echo esc_attr( is_report_date( $end ) ? $end : '' ); ?>">
			</label>
			<button type="submit" class="button button-primary"><?php esc_html_e( 'Run report', 'wp-site-stats' ); ?></button>
		</form>
	</div>
	<?php
}

function render_report_error( string $error ): void {
	?>
	<div class="notice notice-error inline"><p><?php echo esc_html( $error ); ?></p></div>
	<?php
}

function render_report_totals( string $start, string $end, array $report, \DateTimeImmutable $today ): void {
	$metrics = array(
		'sessions' => array( __( 'Website visits', 'wp-site-stats' ), __( 'GA4 sessions', 'wp-site-stats' ) ),
		'visitors' => array( __( 'Visitors', 'wp-site-stats' ), __( 'GA4 total users for the entire date range', 'wp-site-stats' ) ),
		'views'    => array( __( 'Page views', 'wp-site-stats' ), __( 'Includes repeat views', 'wp-site-stats' ) ),
	);
	?>
	<section aria-labelledby="site-stats-totals-heading">
		<h2 id="site-stats-totals-heading"><?php render_report_range( $start, $end ); ?></h2>
		<dl class="site-stats-metrics">
			<?php foreach ( $metrics as $key => $labels ) : ?>
				<div class="site-stats-panel site-stats-metric">
					<dt><?php echo esc_html( $labels[0] ); ?></dt>
					<dd><?php echo esc_html( number_format_i18n( $report[ $key ] ) ); ?>
						<small><?php echo esc_html( $labels[1] ); ?></small>
					</dd>
				</div>
			<?php endforeach; ?>
		</dl>
		<p class="site-stats-report-details">
			<?php
			/* translators: 1: GA4 reporting timezone. 2: Date and time the report was fetched. */
			printf( esc_html__( 'Dates are inclusive in %1$s. Last refreshed %2$s.', 'wp-site-stats' ), esc_html( $report['timezone'] ), esc_html( report_refresh_label( $report['fetched_at'], $today->getTimezone() ) ) );
			?>
		</p>
		<?php render_report_warnings( $report, $end >= $today->modify( '-2 days' )->format( 'Y-m-d' ) ); ?>
	</section>
	<?php
}

function report_refresh_label( int $timestamp, \DateTimeZone $timezone ): string {
	return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp, $timezone );
}

function render_report_warnings( array $report, bool $recent = false ): void {
	$messages = array();
	if ( $report['stale'] ) {
		$messages[] = __( 'Showing the last saved result. Newer data is temporarily unavailable.', 'wp-site-stats' );
	}
	if ( $report['thresholded'] || $report['sampled'] ) {
		$messages[] = __( 'Google flagged this report as sampled or potentially affected by privacy thresholds.', 'wp-site-stats' );
	}
	if ( $recent ) {
		$messages[] = __( 'Recent dates can change while Google Analytics processes the data.', 'wp-site-stats' );
	}
	if ( $messages ) {
		?>
		<div class="notice notice-warning inline">
			<?php foreach ( $messages as $message ) : ?>
				<p><?php echo esc_html( $message ); ?></p>
			<?php endforeach; ?>
		</div>
		<?php
	}
}

function render_report_explore( string $start, string $end, bool $explore ): void {
	$panel = report_query_value( 'explore' );
	?>
	<section id="site-stats-explore" class="site-stats-explore" aria-labelledby="site-stats-explore-heading">
		<h2 id="site-stats-explore-heading"><?php esc_html_e( 'Explore', 'wp-site-stats' ); ?></h2>
		<?php if ( ! $explore ) : ?>
			<a class="button" href="<?php echo esc_url( report_url( array( 'start' => $start, 'end' => $end, 'explore' => '1' ) ) . '#site-stats-explore' ); ?>"><?php esc_html_e( 'Show trends, top pages and traffic sources', 'wp-site-stats' ); ?></a>
		<?php else : ?>
			<?php if ( '1' === $panel ) : ?>
				<?php wp_enqueue_script( 'tadl-site-stats-explore', plugins_url( 'assets/explore.js', PLUGIN_FILE ), array(), VERSION, true ); ?>
			<?php endif; ?>
			<?php foreach ( array( 'trend' => __( 'Show trends', 'wp-site-stats' ), 'breakdowns' => __( 'Show top pages and traffic sources', 'wp-site-stats' ) ) as $name => $label ) : ?>
				<?php if ( $name === $panel ) : ?>
					<?php render_report_panel( $name, $start, $end ); ?>
				<?php else : ?>
					<div class="site-stats-panel-loader" aria-live="polite" data-nonce="<?php echo esc_attr( wp_create_nonce( 'tadl_site_stats_panel' ) ); ?>">
						<p hidden><?php esc_html_e( 'Loading report…', 'wp-site-stats' ); ?></p>
						<a class="button" href="<?php echo esc_url( report_url( array( 'start' => $start, 'end' => $end, 'explore' => $name ) ) . '#site-stats-explore' ); ?>"><?php echo esc_html( $label ); ?></a>
					</div>
				<?php endif; ?>
			<?php endforeach; ?>
		<?php endif; ?>
	</section>
	<?php
}

function load_report_panel(): void {
	check_ajax_referer( 'tadl_site_stats_panel', 'nonce' );
	if ( ! can_view_reports() || ! reporting_is_configured() ) {
		wp_send_json_error( null, 403 );
	}
	$start = report_query_value( 'start' );
	$end = report_query_value( 'end' );
	$panel = report_query_value( 'explore' );
	$today = new \DateTimeImmutable( 'today', reporting_timezone() );
	if ( ! in_array( $panel, array( 'trend', 'breakdowns' ), true ) || '' !== validate_report_range( $start, $end, $today->format( 'Y-m-d' ) ) ) {
		wp_send_json_error( null, 400 );
	}
	ob_start();
	render_report_panel( $panel, $start, $end );
	wp_send_json_success( array( 'html' => ob_get_clean(), 'rejected' => catalog_rejected( get_catalog_connection() ) ) );
}

function render_report_panel( string $panel, string $start, string $end ): void {
	$details = 'trend' === $panel ? get_trend( $start, $end ) : get_breakdowns( $start, $end );
	if ( is_wp_error( $details ) ) {
		render_report_error( $details->get_error_message() );
	} elseif ( 'trend' === $panel ) {
		render_visit_trend( $details );
	} else {
		render_report_warnings( $details );
		?>
		<div class="site-stats-breakdowns">
			<?php render_report_breakdown( __( 'Top pages', 'wp-site-stats' ), __( 'Page path', 'wp-site-stats' ), __( 'Page views', 'wp-site-stats' ), $details['pages'] ); ?>
			<?php render_report_breakdown( __( 'Traffic sources', 'wp-site-stats' ), __( 'Channel', 'wp-site-stats' ), __( 'Visits', 'wp-site-stats' ), $details['channels'], true ); ?>
		</div>
		<?php
	}
}

function render_visit_trend( array $trend ): void {
	$intervals = array(
		'day'   => array( __( 'Daily visits', 'wp-site-stats' ), 'M j, Y', '' ),
		'month' => array( __( 'Monthly visits', 'wp-site-stats' ), 'M Y', '-01' ),
		'year'  => array( __( 'Yearly visits', 'wp-site-stats' ), 'Y', '-01-01' ),
	);
	list( $caption, $date_format, $date_suffix ) = $intervals[ $trend['interval'] ];
	$values = array_column( $trend['rows'], 'value' );
	$peak   = max( array( 2, ...$values ) );
	$peak  += $peak % 2;
	$utc    = new \DateTimeZone( 'UTC' );
	$rows   = array();
	foreach ( $trend['rows'] as $row ) {
		// Parse dates in UTC so formatting cannot shift the recorded reporting day.
		$date   = new \DateTimeImmutable( $row['label'] . $date_suffix, $utc );
		$rows[] = array( 'label' => wp_date( $date_format, $date->getTimestamp(), $utc ), 'value' => $row['value'] );
	}
	?>
	<div class="site-stats-panel site-stats-trend">
		<h3><?php echo esc_html( $caption ); ?></h3>
		<?php render_report_warnings( $trend ); ?>
		<?php if ( ! empty( $trend['truncated'] ) ) : ?>
			<p><?php esc_html_e( 'Google Analytics returned only part of the requested timeline.', 'wp-site-stats' ); ?></p>
		<?php endif; ?>
		<?php if ( $rows ) : ?>
			<div class="site-stats-trend-visual" aria-hidden="true">
				<div class="site-stats-trend-scale">
					<span><?php echo esc_html( number_format_i18n( $peak ) ); ?></span>
					<span><?php echo esc_html( number_format_i18n( $peak / 2 ) ); ?></span>
					<span>0</span>
				</div>
				<div class="site-stats-trend-bars">
					<?php foreach ( $rows as $row ) : ?>
						<?php if ( null === $row['value'] ) : ?>
							<div class="site-stats-trend-bar site-stats-trend-bar-unavailable" title="<?php echo esc_attr( $row['label'] . ' · ' . __( 'Unavailable', 'wp-site-stats' ) ); ?>"></div>
						<?php else : ?>
							<div class="site-stats-trend-bar" style="height:<?php echo esc_attr( (string) round( 100 * $row['value'] / $peak, 2 ) ); ?>%" title="<?php echo esc_attr( $row['label'] . ' · ' . number_format_i18n( $row['value'] ) ); ?>"></div>
						<?php endif; ?>
					<?php endforeach; ?>
				</div>
				<div class="site-stats-trend-dates">
					<span><?php echo esc_html( $rows[0]['label'] ); ?></span>
					<?php if ( count( $rows ) > 1 ) : ?>
						<span><?php echo esc_html( $rows[ count( $rows ) - 1 ]['label'] ); ?></span>
					<?php endif; ?>
				</div>
			</div>
			<details class="site-stats-trend-data">
				<summary><?php esc_html_e( 'View chart data', 'wp-site-stats' ); ?></summary>
				<?php render_report_table( $caption, __( 'Period', 'wp-site-stats' ), __( 'Visits', 'wp-site-stats' ), $rows ); ?>
			</details>
		<?php else : ?>
			<p><?php esc_html_e( 'Google Analytics returned no rows for these dates.', 'wp-site-stats' ); ?></p>
		<?php endif; ?>
	</div>
	<?php
}

function render_report_breakdown( string $heading, string $label, string $metric, array $rows, bool $show_bars = false ): void {
	?>
	<div class="site-stats-panel site-stats-breakdown">
		<h3><?php echo esc_html( $heading ); ?></h3>
		<?php if ( $rows ) : ?>
			<?php render_report_table( $heading, $label, $metric, $rows, $show_bars ); ?>
		<?php else : ?>
			<p><?php esc_html_e( 'Google Analytics returned no rows for these dates.', 'wp-site-stats' ); ?></p>
		<?php endif; ?>
	</div>
	<?php
}

function render_report_table( string $heading, string $label, string $metric, array $rows, bool $show_bars = false ): void {
	$peak = $show_bars ? max( array( 0, ...array_column( $rows, 'value' ) ) ) : 0;
	?>
	<table class="widefat striped site-stats-table">
		<caption class="screen-reader-text"><?php echo esc_html( $heading ); ?></caption>
		<thead><tr><th scope="col"><?php echo esc_html( $label ); ?></th><th scope="col" class="site-stats-number"><?php echo esc_html( $metric ); ?></th></tr></thead>
		<tbody>
			<?php foreach ( $rows as $row ) : ?>
				<tr>
					<th scope="row">
						<?php echo esc_html( $row['label'] ); ?>
						<?php if ( $peak > 0 ) : ?>
							<span class="site-stats-channel-scale" aria-hidden="true"><span style="width:<?php echo esc_attr( (string) round( 100 * $row['value'] / $peak, 2 ) ); ?>%"></span></span>
						<?php endif; ?>
					</th>
					<td class="site-stats-number"><?php echo esc_html( null === $row['value'] ? __( 'Unavailable', 'wp-site-stats' ) : number_format_i18n( $row['value'] ) ); ?></td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
	<?php
}

/** @return array<string, array|null> */
function read_widget_reports( array $config, array $periods ): array {
	if ( catalog_rejected( $config['catalog'] ?? array() ) ) {
		return array_fill_keys( array_keys( $periods ), null );
	}
	$keys = array();
	$options = array();
	foreach ( $periods as $name => $period ) {
		$key = report_cache_key( $config, 'totals', $period['start'], $period['end'] );
		$keys[ $name ] = $key;
		$options[] = '_transient_' . $key;
		$options[] = '_transient_timeout_' . $key;
	}

	// Batch database-backed transients and let get_transient() enforce expiration and filters.
	if ( ! wp_using_ext_object_cache() && ! wp_installing() ) {
		wp_prime_option_caches( $options );
	}

	return array_map( __NAMESPACE__ . '\\read_cached_report', $keys );
}

function render_reports_widget(): void {
	if ( ! can_view_reports() ) {
		return;
	}
	if ( ! reporting_is_configured() ) {
		render_reporting_setup();
		return;
	}

	schedule_widget_refresh();
	$config = analytics_config();
	if ( ! is_wp_error( $config ) && catalog_rejected( $config['catalog'] ?? array() ) ) {
		render_report_error( catalog_access_error()->get_error_message() );
		return;
	}
	$timezone = is_wp_error( $config ) ? wp_timezone() : reporting_timezone( $config );
	$periods = report_periods( $timezone );
	$reports = is_wp_error( $config ) ? array() : read_widget_reports( $config, $periods );
	$refresh_times = array();
	$estimated     = false;
	?>
	<div class="site-stats-widget">
		<table>
			<caption class="screen-reader-text"><?php esc_html_e( 'Website visits by reporting period', 'wp-site-stats' ); ?></caption>
			<thead><tr><th scope="col"><?php esc_html_e( 'Reporting period', 'wp-site-stats' ); ?></th><th scope="col" class="site-stats-number"><?php esc_html_e( 'Visits', 'wp-site-stats' ); ?></th></tr></thead>
			<tbody>
				<?php foreach ( $periods as $key => $period ) : ?>
					<?php
					$report = $reports[ $key ] ?? null;
					if ( $report ) {
						$refresh_times[] = $report['fetched_at'];
						$estimated       = $estimated || $report['sampled'] || $report['thresholded'];
					}
					?>
					<tr>
						<th scope="row"><a href="<?php echo esc_url( report_url( array( 'period' => $key ) ) ); ?>"><?php echo esc_html( $period['label'] ); ?></a>
							<small><?php render_report_range( $period['start'], $period['end'] ); ?></small>
						</th>
						<td class="site-stats-number">
							<?php if ( ! $report ) : ?>
								<span aria-hidden="true">&mdash;</span><span class="screen-reader-text"><?php esc_html_e( 'Unavailable', 'wp-site-stats' ); ?></span>
							<?php else : ?>
								<?php echo esc_html( number_format_i18n( $report['sessions'] ) ); ?>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php if ( count( $refresh_times ) < count( $periods ) ) : ?>
			<p><?php esc_html_e( 'Some totals are pending. Open TADL Site Stats to run a report now.', 'wp-site-stats' ); ?></p>
		<?php endif; ?>
		<?php if ( $refresh_times ) : ?>
			<p class="site-stats-report-details">
				<?php
				/* translators: %s: Oldest refresh time across the displayed totals. */
				printf( esc_html__( 'Totals refreshed %s or later.', 'wp-site-stats' ), esc_html( report_refresh_label( min( $refresh_times ), $timezone ) ) );
				?>
			</p>
		<?php endif; ?>
		<?php if ( $estimated ) : ?>
			<p><?php esc_html_e( 'Some totals may be affected by sampling or privacy thresholds. Open a report for details.', 'wp-site-stats' ); ?></p>
		<?php endif; ?>
		<p><a class="button" href="<?php echo esc_url( report_url() ); ?>"><?php esc_html_e( 'Open TADL Site Stats', 'wp-site-stats' ); ?></a></p>
	</div>
	<?php
}
