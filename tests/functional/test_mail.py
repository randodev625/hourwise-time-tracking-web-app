"""Exercise registration and recovery with an in-memory loopback mailbox."""
from email import policy
from email.parser import BytesParser
import html
import os
from queue import Queue
import re
import secrets
import ssl
from urllib.parse import urlsplit

from aiosmtpd.controller import Controller
import pyotp


class Mailbox:
    def __init__(self):
        self.messages = Queue()

    async def handle_DATA(self, server, session, envelope):
        self.messages.put((envelope.rcpt_tos, envelope.content))
        return '250 OK'

    def link(self, recipient, path):
        recipients, raw = self.messages.get(timeout=5)
        assert recipients == [recipient]
        body = BytesParser(policy=policy.default).parsebytes(raw).get_body().get_content()
        for url in re.findall(r'href="([^"]+)"', body):
            parsed = urlsplit(html.unescape(url))
            if parsed.netloc == '127.0.0.1' and parsed.path == path:
                return parsed.path + '?' + parsed.query
        raise AssertionError('Missing local action link')


def check(lab):
    context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    context.load_cert_chain(os.environ['HW_MAIL_CERT'], os.environ['HW_MAIL_KEY'])
    mailbox = Mailbox()
    secret = secrets.token_hex(16)
    server = Controller(mailbox, hostname='127.0.0.1', port=1026, tls_context=context,
                        require_starttls=True, auth_required=True,
                        auth_callback=lambda mechanism, user, pw:
                            user == b'fixture' and pw == secret.encode())
    server.start()
    try:
        exercise(lab, mailbox, secret)
    finally:
        server.stop()


def exercise(lab, mailbox, secret):
    login = 'form:has(#login_email) button[type=submit]'
    lab.new_page('UTC')
    lab.go('/login')
    lab.submit(login, email='owner@example.test', password=lab.password)
    lab.go('/admin/settings')
    lab.page.locator('#allow_registration').check()
    lab.submit('form:has(#allow_registration) button[type=submit]')
    lab.submit('form:has(#host) button[type=submit]', host='127.0.0.1', port='1026',
               username='fixture', password=secret, from_email='fixture@example.test')
    assert 'Mail settings saved' in lab.page.locator('body').inner_text()
    lab.go('/logout')

    address = 'signup@example.test'
    new_address = 'revised@example.test'
    lab.go('/register')
    lab.submit('form:has(#register_email) button[type=submit]', display_name='Sample',
               email=address, password=lab.password, password_confirm=lab.password)
    lab.go(mailbox.link(address, '/verify-email'))
    assert lab.page.locator('.alert-success').is_visible()
    print('PASS registration and local email verification', flush=True)
    lab.go('/login')
    lab.submit(login, email=address, password=lab.password)
    lab.go('/account')
    old_csrf = lab.page.locator('[name=csrf]').first.input_value()
    lab.submit('form:has(#display_name) button[type=submit]', email=new_address,
               current_password_for_profile=lab.password)
    assert lab.page.locator('[name=csrf]').first.input_value() != old_csrf
    assert lab.sql("SELECT COUNT(*) FROM users WHERE email='signup@example.test' "
                   "AND pending_email='revised@example.test'") == '1'
    lab.go(mailbox.link(new_address, '/verify-email'))
    assert lab.page.locator('.alert-success').is_visible()
    assert lab.sql("SELECT COUNT(*) FROM users WHERE email='revised@example.test' "
                   "AND pending_email IS NULL") == '1'
    print('PASS pending address and confirmed change', flush=True)

    lab.go('/account')
    lab.submit('form:has(#current_password_2fa) button[type=submit]',
               current_password_2fa=lab.password)
    key = lab.page.locator('#two_factor_setup_key').input_value()
    lab.submit('form:has(#two_factor_code_confirm) button[type=submit]',
               two_factor_code=pyotp.TOTP(key).now())
    codes = lab.page.locator('.alert-warning code').all_text_contents()
    assert codes
    lab.go('/logout')
    lab.go('/password/forgot')
    lab.submit('form:has(#forgot_email) button[type=submit]', email=new_address)
    expired = mailbox.link(new_address, '/password/reset')
    lab.sql("UPDATE password_reset_tokens SET expires_at=UTC_TIMESTAMP() - INTERVAL 1 MINUTE "
            "WHERE user_id=(SELECT id FROM users WHERE email='revised@example.test')")
    lab.go(expired)
    assert 'expired' in lab.page.locator('.alert-danger').inner_text()
    assert not lab.page.locator('#reset_password').count()
    lab.go('/password/forgot')
    lab.submit('form:has(#forgot_email) button[type=submit]', email=new_address)
    reset = mailbox.link(new_address, '/password/reset')
    lab.go(reset)
    password = 'Y7!z' + secrets.token_hex(16)
    lab.submit('form:has(#reset_password) button[type=submit]',
               password=password, password_confirm=password)
    assert urlsplit(lab.page.url).path == '/login'
    lab.go(reset)
    assert 'expired' in lab.page.locator('.alert-danger').inner_text()
    assert not lab.page.locator('#reset_password').count()
    lab.go('/login')
    lab.submit(login, email=new_address, password=password)
    assert urlsplit(lab.page.url).path == '/two-factor'
    lab.submit('form:has(#two_factor_code) button[type=submit]', code=codes[0])
    assert urlsplit(lab.page.url).path == '/dashboard'
    assert int(lab.sql("SELECT JSON_LENGTH(recovery_codes_json) FROM user_two_factor")) == len(codes) - 1
    print('PASS expired and used links, password reset and two-factor recovery', flush=True)
