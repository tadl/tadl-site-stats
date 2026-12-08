# Using TADL Site Stats

## Get a number for an annual report

Open **Dashboard → TADL Site Stats**. Enter the first and last dates of your library's reporting period and choose **Run report**. Both dates are included. The report shows the dates, the GA4 property's time zone, and when the numbers were fetched.

Use **Website visits** for a field that asks for visits or sessions. The Public Libraries Survey defines **Website Visits** as sessions. **Visitors** is GA4's total users over the entire selected period. **Page views** includes repeat views. When the form asks for a fiscal year, use its exact dates so the report matches the period being filed. [Public Libraries Survey definition](https://www.imls.gov/sites/default/files/2025-08/PLS-FY-2023-Data-Documentation-508.pdf#page=102) · [GA4 metric definitions](https://developers.google.com/analytics/devguides/reporting/data/v1/api-schema)

The **Last week**, **Last month**, and **Last year** shortcuts use the prior completed Sunday–Saturday week, calendar month, and calendar year. The WordPress dashboard widget shows visits for all three. Open **Explore** for the visits chart, most-viewed pages, and traffic sources for the selected dates. Recent dates can change as Google processes data. A notice appears when a report is stale, sampled, or subject to privacy thresholds.

## Install and connect a property

Install and activate [TADL Site Versions](https://wordpress.tools.tadl.org/plugins/tadl-site-versions) before activating TADL Site Stats. This release requires WordPress 6.5 or later.

1. Download the [TADL Site Stats ZIP](https://wordpress.tools.tadl.org/plugins/tadl-site-stats). In WordPress, choose **Plugins → Add New Plugin → Upload Plugin**, install the ZIP, and activate it.
2. In the [catalog's Site Stats settings](https://wordpress.tools.tadl.org/admin/site-stats), a catalog administrator connects a Google account with access to the library properties once. The administrator assigns this site's public hostname to its GA4 property and copies its site connection key. A property shared with other sites or apps can also be limited to this site's web stream in the catalog.
3. In WordPress, open **Settings → TADL Site Stats**. Paste the site's key into **Catalog connection key**, select **Save catalog connection**, then select **Test saved connection**.
4. Choose the WordPress roles allowed to view reports under **Reporting settings** and select **Save Changes**.
5. Open **Dashboard → TADL Site Stats** and compare a completed date range with GA4. The widget fills in when WordPress runs its scheduled refresh. Staff who have access can read the reports while signed in to WordPress.

If the key changes, paste the replacement and save the connection again. If the public hostname changes, update the site's connection in the catalog and save the new key in WordPress. **Remove catalog connection** removes the saved key from WordPress. Catalog administrators can revoke keys through the catalog.

Existing service-account installations can continue using their saved property and credentials. A saved catalog key takes priority. Removing the catalog connection restores the previous service-account configuration if one was saved.

## Move Google tag placement to the plugin

1. Keep tag placement off while testing reports. Reporting works with an existing ExactMetrics, theme, or Tag Manager installation.
2. Find the site's existing **G-** measurement ID under **Admin → Data streams**. Enter it under **Settings → TADL Site Stats → Google tag**. Choose the consent behavior for this website. **Require opt-in statistics consent** needs a compatible consent banner using the [WordPress Consent API](https://wordpress.org/plugins/wp-consent-api/) in opt-in mode.
3. At cutover, remove only the previous GA4 placement and turn on **Place the Google tag on this site**. Clear any full-page caches. Check that an eligible signed-out page load sends one pageview to the expected measurement ID. When opt-in is required, verify that a visitor who declines statistics consent sends none. [Google's tag verification guide](https://support.google.com/analytics/answer/10201247)

The plugin records signed-out visits on the saved production hostname. A domain change requires turning placement off and back on after reviewing the new hostname. Leave tag placement off on staging.

## Updates

Install and activate TADL Site Versions before updating an existing installation to TADL Site Stats 0.2.3 or later.

Use **Dashboard → Updates → Check again** to check for a newer TADL Site Stats release from the TADL catalog.
