<?php

namespace TADL\SiteStats;

define( 'ABSPATH', __DIR__ );

function add_action(): void {}

function __( string $label ): string {
	return $label;
}

require __DIR__ . '/../includes/reporting.php';

$timezone = new \DateTimeZone( 'America/Detroit' );
$cases = array(
	'2026-12-06T04:59:59Z' => array( '2026-11-22', '2026-11-28' ),
	'2026-12-06T05:00:00Z' => array( '2026-11-29', '2026-12-05' ),
	'2026-01-04T05:00:00Z' => array( '2025-12-28', '2026-01-03' ),
	'2026-03-08T08:00:00Z' => array( '2026-03-01', '2026-03-07' ),
);

foreach ( $cases as $now => $expected ) {
	$week = report_periods( $timezone, new \DateTimeImmutable( $now ) )['last-week'];
	if ( $expected !== array( $week['start'], $week['end'] ) ) {
		throw new \RuntimeException( sprintf( 'Unexpected last week for %s: %s through %s.', $now, $week['start'], $week['end'] ) );
	}
}

echo "Sunday–Saturday reporting checks passed.\n";
