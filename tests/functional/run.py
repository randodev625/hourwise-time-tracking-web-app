"""Run only on an empty disposable host. See README.md in this directory."""
import importlib
import os
from pathlib import Path
import secrets
import subprocess

from playwright.sync_api import sync_playwright


class Fixture:
    base = 'http://127.0.0.1'

    def __init__(self, browser):
        self.browser = browser
        self.password = 'Z9!x' + secrets.token_hex(14)
        self.db_password = secrets.token_hex(16)
        subprocess.run(['mysql'], text=True, check=True, input=f"""
            CREATE DATABASE hw_test;
            CREATE USER 'hw_test'@'localhost' IDENTIFIED BY '{self.db_password}';
            GRANT ALL ON hw_test.* TO 'hw_test'@'localhost';
        """)
        self.new_page('UTC')

    def sql(self, query):
        return subprocess.check_output(
            ['mysql', '-N', '-B', 'hw_test'], input=query, text=True
        ).strip()

    def new_page(self, zone='America/New_York'):
        self.page = self.browser.new_page(timezone_id=zone)
        self.page.set_default_timeout(20000)

    def go(self, path):
        response = self.page.goto(self.base + path, wait_until='domcontentloaded')
        assert response.ok, (path, response.status)

    def submit(self, button, **fields):
        for name, value in fields.items():
            field = self.page.locator(f'[name="{name}"]').first
            if field.evaluate('e => e.tagName') == 'SELECT':
                field.select_option(str(value))
            else:
                field.fill(value)
        with self.page.expect_navigation(wait_until='domcontentloaded'):
            self.page.locator(button).first.click()

    def setup(self, action, **fields):
        self.go('/setup')
        self.submit(f'form:has(input[value="{action}"]) button[type=submit]', **fields)

    def install(self):
        self.setup('save_secrets', db_host='localhost', db_name='hw_test',
                   db_user='hw_test', db_pass=self.db_password, app_timezone='UTC',
                   base_url=self.base, smtp_host='', smtp_user='', from_email='')
        self.setup('run_migrations')
        expected = sorted(f.name for f in Path('migrations').glob('*.sql'))
        assert expected and self.sql(
            'SELECT filename FROM schema_migrations ORDER BY filename'
        ).splitlines() == expected

        # Model an interruption after DDL but before recording completion.
        self.sql("DELETE FROM schema_migrations WHERE filename LIKE '2026-%'")
        self.go('/setup')
        assert self.page.locator('input[value=create_admin]').count() == 0
        self.setup('run_migrations')
        assert self.sql('SELECT filename FROM schema_migrations ORDER BY filename').splitlines() == expected
        self.setup('create_admin', display_name='Owner', email='owner@example.test',
                   password=self.password, password_confirm=self.password, timezone='UTC')
        assert self.sql('SELECT COUNT(*) FROM users') == '1'
        for uid, zone in [(2, 'America/New_York'), (3, 'UTC')]:
            self.sql(f"""
                INSERT INTO users(id,email,display_name,password_hash,timezone,email_verified_at)
                SELECT {uid},'user{uid}@example.test','Tester',password_hash,'{zone}',NOW()
                FROM users WHERE id=1;
                INSERT INTO clients(id,user_id,name) VALUES({uid},{uid},'Client{uid}');
                INSERT INTO projects(id,user_id,client_id,name) VALUES
                  ({100+2*uid},{uid},{uid},'Build'),({101+2*uid},{uid},{uid},'Review');
                INSERT INTO work_categories(id,user_id,name) VALUES
                  ({100+2*uid},{uid},'Work'),({101+2*uid},{uid},'Meeting');
            """)

    def login(self, uid=2):
        self.new_page('UTC' if uid == 3 else 'America/New_York')
        self.go('/login')
        self.submit('form:has(#login_email) button[type=submit]',
                    email=f'user{uid}@example.test', password=self.password)
        self.go('/track')
        assert self.page.locator('[name=start_timer]').count()

    def start(self, project=104):
        self.submit('[name=start_timer]', project_id=project, category_id=project)

    def active(self):
        return self.sql('SELECT COUNT(*) FROM time_records WHERE user_id=2 AND duration IS NULL')

    def edit(self, record, **fields):
        self.go(f'/entries/{record}/edit')
        self.submit('form:has(#start_time) button[value=save]', **fields)


def main():
    if not __debug__ or os.getenv('HOURWISE_DISPOSABLE') != '1':
        raise SystemExit('Use an empty disposable test host with assertions enabled.')
    if Path('../secrets/db_credentials.php').exists():
        raise SystemExit('Refusing to overwrite an existing installation.')
    with sync_playwright() as play:
        browser = play.chromium.launch()
        lab = Fixture(browser)
        lab.install()
        print('PASS fresh install and interrupted migration retry', flush=True)
        for test in sorted(Path(__file__).parent.glob('test_*.py')):
            lab.sql('TRUNCATE TABLE time_records')
            lab.login()
            importlib.import_module(test.stem).check(lab)
            print('PASS', test.stem, flush=True)
        browser.close()


if __name__ == '__main__':
    main()
