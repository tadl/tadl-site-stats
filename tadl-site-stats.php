<?php
/**
 * Plugin Name:       TADL Site Stats
 * Description:       Manage Google Analytics 4 and give library staff date-range reports in WordPress.
 * Version:           0.2.5
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Requires Plugins:  tadl-site-versions
 * Author:            Traverse Area District Library
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wp-site-stats
 * Update URI:        https://wordpress.tools.tadl.org/plugins/tadl-site-stats
 */

namespace TADL\SiteStats;

defined( 'ABSPATH' ) || exit;

const VERSION = '0.2.5';
const PLUGIN_FILE = __FILE__;

( require __DIR__ . '/includes/tadl-plugin-updates.php' )( __FILE__ );

require_once __DIR__ . '/includes/settings.php';
require_once __DIR__ . '/includes/catalog.php';
require_once __DIR__ . '/includes/analytics.php';
require_once __DIR__ . '/includes/reporting.php';
require_once __DIR__ . '/includes/tracking.php';

register_deactivation_hook( __FILE__, __NAMESPACE__ . '\\clear_widget_refresh' );
