# TADL Site Stats

TADL Site Stats gives library staff GA4 reports in WordPress and can place a site's Google tag. See the [Usage Guide](USAGE.md) for catalog connection, date ranges, and optional tag placement.

## Development

Run the calendar and synthetic GA4 API checks with:

    php tests/reporting.php
    php tests/analytics.php

Run `TADL_STATS_INTEGRATION=1 php tests/wordpress.php /path/to/wordpress` against a new, disposable local WordPress fixture with Site Stats active at 127.0.0.1. The test saves a synthetic connection, mocks HTTP and checks cross-request locking, independent Explore panels and role checks. Discard the fixture afterward.

Check PHP syntax under a supported runtime, then build the catalog ZIP with the [TADL WordPress packaging and local test procedure](https://github.com/tadl/TADLWordpress/blob/main/AGENTS.md#test-a-change-locally). Verify the authorized staff experience with a custom fiscal-year range, each preset, and the Explore chart. Check the widget with and without cached data, report access for an unselected role, and anonymous tag placement with consent and through a cloned hostname.

Tests use mock HTTP responses, synthetic catalog connection keys, and synthetic service-account credentials for older installations.

## License

[GNU General Public License v2.0 or later](https://www.gnu.org/licenses/gpl-2.0.html)
