=== TADL Site Stats ===
Requires at least: 6.5
Requires PHP: 7.4
Tested up to: 7.2
Stable tag: 0.2.8
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Manage Google Analytics 4 and give library staff date-range reports in WordPress.

== Description ==

Choose inclusive dates for annual and fiscal-year reports, or open the WordPress
dashboard for visits last week, last month, and last year. Explore visits over
time, top pages, and traffic sources from an existing GA4 property.

For setup and instructions, visit https://wordpress.tools.tadl.org/plugins/tadl-site-stats.

== Changelog ==

= 0.2.8 =
* Clear TADL Page Cache when tag placement, consent or tracking identity changes.
* Hide cached reports after a rejected catalog key until the connection is restored.
* Load Explore panels separately and share simultaneous refreshes of the same report.
* Share catalog update checks and verify downloaded ZIPs against the published SHA-256 checksum.

= 0.2.7 =
* Read cached dashboard totals in fewer database queries and validate the reporting connection once per widget render.

= 0.2.6 =
* Use TADL slugs in the reports and settings URLs and redirect older bookmarks.

= 0.2.5 =
* Renamed the plugin to TADL Site Stats and changed its installation slug to tadl-site-stats.

= 0.2.4 =
* Verified compatibility with WordPress 7.2.

= 0.2.3 =
* Require WP Site Versions and WordPress 6.5 or later.

= 0.2.2 =
* Allow more time for slower analytics reports from the catalog.

= 0.2.1 =
* Show settings and connection messages once in the standard WordPress notice area.

= 0.2.0 =
* Connect site reports to the TADL WordPress catalog with a site-specific key.
* Preserve service-account reporting for existing installations.

= 0.1.1 =
* Use the previous completed Sunday–Saturday week in reports and on the dashboard.

= 0.1.0 =
* Add GA4 reports, calendar periods, custom dates, and a dashboard widget.
* Add role-based report access and optional consent-aware Google tag placement.
