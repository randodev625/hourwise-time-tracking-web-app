# Loopback mail fixture

Use aiosmtpd and pyotp in the disposable Playwright environment. Generate a
short-lived TLS certificate with a subject alternative IP of 127.0.0.1.
Set HW_MAIL_CERT and HW_MAIL_KEY to its local certificate and private key
paths outside the web root. Configure openssl.cafile for the disposable PHP
server to trust that certificate. Do not change the host trust store.

The test starts an authenticated STARTTLS listener on 127.0.0.1 port 1026.
It configures synthetic mail settings through the admin page, registers a
sample user, confirms an address change and checks password and two-factor
recovery. Messages and codes stay in memory. Disable request tracing and
discard the entire disposable fixture after each run.
