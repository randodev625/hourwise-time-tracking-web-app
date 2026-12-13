# Functional regression tests

Only use an isolated, disposable Linux VM with a fresh checkout, a blank MySQL
server and no existing app configuration. These checks create a database and
a local user named `hw_test`, write installer files outside the document root
and reset the fixture time records between cases. Destroy the VM after testing.

Serve the repository at `http://127.0.0.1` with Apache rewrite rules enabled,
PHP 8.3 with PDO MySQL and mbstring, and a writable sibling `secrets` directory.
Keep mail local and block inbound access. Install Playwright for Python and
its Chromium browser. The test process needs local MySQL administrative access
through the mysql client for fixture creation and the database clock check.

From the repository root run `HOURWISE_DISPOSABLE=1 python3 tests/functional/run.py`.
The runner creates two synthetic accounts. Each test starts signed in as the
New York account with an empty time log. A failed assertion exits nonzero.

The upgrade case also needs PHP CLI, mysqldump and a free loopback port 18081.
It creates hw_legacy and hw_restored on the disposable MySQL server. It copies
the app into a temporary directory, enables the documented setup override only
there, then runs browser setup over a populated copy of the initial schema.
The backup stays in memory. A restore into a separate empty database must match
the legacy accounts, ownership, labels, timestamps, durations and totals.
