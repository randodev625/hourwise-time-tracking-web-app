"""Rehearse the documented browser upgrade on a separate copy and restore its backup."""
from pathlib import Path
import secrets
import shutil
import socket
import subprocess
import tempfile
import time


def sql(database, statement):
    return subprocess.check_output(
        ['mysql', '-N', '-B', database], input=statement, text=True
    ).strip()


def snapshot(database):
    return sql(database, """
        SELECT id,email,display_name,timezone FROM users ORDER BY id;
        SELECT id,user_id,name FROM clients ORDER BY id;
        SELECT id,user_id,client_id,name,is_active FROM projects ORDER BY id;
        SELECT id,user_id,name FROM work_categories ORDER BY id;
        SELECT id,user_id,project_id,category_id,start_time,end_time,duration,comment
          FROM time_records ORDER BY id;
        SELECT user_id,COUNT(*),SUM(duration) FROM time_records GROUP BY user_id ORDER BY user_id;
    """)


def check(lab):
    password = secrets.token_hex(16)
    lab.sql(f"""
        CREATE DATABASE hw_legacy;
        CREATE DATABASE hw_restored;
        CREATE USER 'hw_legacy'@'localhost' IDENTIFIED BY '{password}';
        GRANT ALL ON hw_legacy.* TO 'hw_legacy'@'localhost';
    """)
    sql('hw_legacy', Path('migrations/0001_initial_schema.sql').read_text())
    sql('hw_legacy', """
        INSERT INTO users(id,email,display_name,password_hash,timezone) VALUES
          (1,'a@example.test','A','unused','America/New_York'),(2,'b@example.test','B','unused','UTC');
        INSERT INTO clients(user_id,name) VALUES(1,'North'),(2,'South');
        INSERT INTO projects(user_id,client_id,name,is_active) VALUES(1,1,'Old',0),(2,2,'New',1);
        INSERT INTO work_categories(user_id,name) VALUES(1,'Design'),(2,'Review');
        INSERT INTO time_records(user_id,project_id,category_id,start_time,end_time,duration,comment)
        VALUES (1,1,1,'2026-01-16 04:45:55','2026-01-16 04:46:05',10,'Historical'),
               (2,2,2,'2026-01-16 02:00:00','2026-01-16 03:00:00',3600,'Complete'),
               (2,2,2,'2026-01-16 03:00:00',NULL,NULL,'In progress');
    """)
    before = snapshot('hw_legacy')
    backup = subprocess.check_output([
        'mysqldump', '--single-transaction', '--no-tablespaces', '--set-gtid-purged=OFF', 'hw_legacy'
    ])

    # Never enable setup override on the installation under test.
    with tempfile.TemporaryDirectory() as temp:
        root = Path(temp) / 'app'
        for directory in ('inc', 'migrations'):
            shutil.copytree(directory, root / directory)
        shutil.copy('index.php', root)
        config = root / 'inc/core/config.php'
        original = config.read_text()
        assert original.count("'enabled' => false") == 1
        config.write_text(original.replace("'enabled' => false", "'enabled' => true"))
        server = subprocess.Popen(
            ['php', '-S', '127.0.0.1:18081', 'index.php'], cwd=root,
            stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL
        )
        previous = lab.base
        try:
            lab.base = 'http://127.0.0.1:18081'
            lab.new_page('UTC')
            for _ in range(50):
                if server.poll() is not None:
                    raise RuntimeError('Fixture web server failed to start')
                try:
                    with socket.create_connection(('127.0.0.1', 18081), timeout=1):
                        break
                except OSError:
                    time.sleep(0.1)
            else:
                raise RuntimeError('Fixture web server did not become ready')
            lab.setup('save_secrets', db_host='localhost', db_name='hw_legacy',
                      db_user='hw_legacy', db_pass=password, app_timezone='UTC',
                      base_url=lab.base, smtp_host='', smtp_user='', from_email='')
            lab.setup('run_migrations')
            assert not lab.page.locator('input[value=create_admin]').count()
            assert sql('hw_legacy', 'SELECT filename FROM schema_migrations ORDER BY filename').splitlines() == sorted(
                path.name for path in Path('migrations').glob('*.sql')
            )
            assert snapshot('hw_legacy') == before
        finally:
            lab.base = previous
            server.terminate()
            server.wait(timeout=10)
            lab.page.context.close()

    subprocess.run(['mysql', 'hw_restored'], input=backup, check=True)
    assert snapshot('hw_restored') == before
    assert not sql('hw_restored', "SHOW TABLES LIKE 'schema_migrations'")
