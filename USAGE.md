# Using TADL Site Stats

## Run a report

Open **Dashboard → TADL Site Stats**. Enter the first and last dates of the reporting period and choose **Run report**. Both dates are included. The report shows the dates, the GA4 property's time zone, and when the numbers were fetched.

**Website visits** counts GA4 sessions. **Visitors** counts GA4's total users over the selected period. **Page views** includes repeat views. [GA4 metric definitions](https://developers.google.com/analytics/devguides/reporting/data/v1/api-schema)

The **Last week**, **Last month**, and **Last year** shortcuts use the prior completed Sunday–Saturday week, calendar month, and calendar year. The WordPress dashboard widget shows visits for all three. Open **Explore** for the visits chart, most-viewed pages, and traffic sources for the selected dates. Recent dates can change as Google processes data. A notice appears when a report is stale, sampled, or subject to privacy thresholds.

## Install and connect a property

Explore loads charts and breakdowns separately after totals. Without JavaScript, use the individual report links. If a refresh is in progress, you can read the last saved result or retry shortly.

If the catalog rejects the saved key, reports and widget totals stay hidden. An administrator can use **Test saved connection** to confirm restored access or save a replacement key. Temporary outages still allow the last saved report.

Install and activate [TADL Site Versions](https://wordpress.tools.tadl.org/plugins/tadl-site-versions) before activating TADL Site Stats. This release requires WordPress 6.5 or later.

1. Download the [TADL Site Stats ZIP](https://wordpress.tools.tadl.org/plugins/tadl-site-stats). In WordPress, choose **Plugins → Add New Plugin → Upload Plugin**, install the ZIP, and activate it.
2. Request a site connection key from the catalog administrator. Give them your site's public hostname, the GA4 property ID, and the numeric web stream ID if the property is shared and you want to report on a single stream. The administrator needs access to the GA4 property to set up reporting.
3. In WordPress, open **Settings → TADL Site Stats**. Paste the site's key into **Catalog connection key**, select **Save catalog connection**, then select **Test saved connection**.
4. Choose the WordPress roles allowed to view reports under **Reporting settings** and select **Save Changes**.
5. Open **Dashboard → TADL Site Stats** and compare a completed date range with GA4. The widget fills in when WordPress runs its scheduled refresh. Staff who have access can read the reports while signed in to WordPress.

If the public hostname changes, ask the catalog administrator to update the site connection and save the replacement key in WordPress. **Remove catalog connection** clears the saved key in WordPress. Ask the catalog administrator to revoke it if it should no longer work.

A saved catalog key takes priority over an existing service-account connection.

## Place the Google tag

Reporting works with the Google tag already on your site. Use one tag placement to keep page views from being counted twice.

1. To place the tag with this plugin, enter your **G-** measurement ID from **Admin → Data streams** under **Settings → TADL Site Stats → Google tag**. **Require opt-in statistics consent** needs a compatible consent banner using the [WordPress Consent API](https://wordpress.org/plugins/wp-consent-api/) in opt-in mode.
2. Turn off any other placement of that tag and choose **Place the Google tag on this site**. Clear full-page caches and verify that an eligible signed-out page load sends one page view to the expected measurement ID. When opt-in is required, verify that a visitor who declines statistics consent sends none. [Google's tag verification guide](https://support.google.com/analytics/answer/10201247)

The plugin automatically clears TADL Page Cache when you change the tracking settings. Clear any additional full-page caches separately. The plugin records signed-out visits on the saved production hostname. A domain change requires turning placement off and back on after reviewing the new hostname. Leave tag placement off on staging.

## Updates

Use **Dashboard → Updates → Check again** to check for a newer TADL Site Stats release from the TADL catalog.
