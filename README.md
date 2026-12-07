# WP Site Stats

WP Site Stats gives library staff GA4 reports in WordPress and can place a site's Google tag. See [USAGE.md](USAGE.md) for credentials, date ranges, and tag migration.

## Development

Run the calendar and synthetic GA4 API checks with:

    php tests/reporting.php
    php tests/analytics.php

Check PHP syntax under a supported runtime, then build the catalog ZIP with the [TADL WordPress packaging and local test procedure](https://github.com/tadl/TADLWordpress/blob/main/AGENTS.md#test-a-change-locally). Verify the authorized staff experience with a custom fiscal-year range, each preset, and the Explore chart. Check the widget with and without cached data, report access for an unselected role, and anonymous tag placement with consent and through a cloned hostname.

The test suite uses synthetic service-account credentials and mock HTTP responses. Real service-account keys belong outside the web root and outside this repository.

## License

[GNU General Public License v2.0 or later](https://www.gnu.org/licenses/gpl-2.0.html)
