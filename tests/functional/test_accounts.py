"""Normal browser navigation for visitors, the administrator and two timekeepers."""
import csv
import io
import time
from urllib.parse import urlsplit


def session_cookie(page):
    return next(cookie for cookie in page.context.cookies() if cookie['name'] == 'tt_sess')


def check(lab):
    lab.sql("""
        INSERT INTO time_records(user_id,project_id,category_id,start_time,end_time,duration,comment)
        VALUES (2,104,104,'2026-01-15 15:00:00','2026-01-15 16:00:00',3600,'Design, phase A'),
               (3,106,106,'2026-01-15 15:00:00','2026-01-15 17:00:00',7200,'Review B')
    """)
    for uid, expected in [(2, '1:00:00'), (3, '2:00:00')]:
        lab.login(uid)
        page = lab.page
        own, other = f'Client{uid}', f'Client{5-uid}'
        query = '?start_date=2026-01-15&end_date=2026-01-15'
        lab.go('/dashboard' + query)
        assert page.locator('.dashboard-kpi-value').first.inner_text() == expected
        for path in ['/clients', '/track', '/entries' + query]:
            lab.go(path)
            text = page.locator('body').text_content()
            assert own in text and other not in text, path
        response = page.request.get(lab.base + '/api/entries' + query)
        assert response.ok and own in response.text() and other not in response.text()
        response = page.request.post(lab.base + '/entries', form=dict(
            action='export', export_scope='filtered',
            csrf=page.locator('input[name=csrf]').first.input_value(),
            start_date='2026-01-15', end_date='2026-01-15'
        ))
        rows = list(csv.DictReader(io.StringIO(response.text())))
        assert [row['Client'] for row in rows] == [own]
        assert rows[0]['Comment'] == ('Design, phase A' if uid == 2 else 'Review B')
        assert page.goto(lab.base + '/admin/settings').status == 403
        assert not page.locator('input[value=save_mail]').count()
        page.context.close()
    print('PASS two-account pages, entry list API, exports and role checks', flush=True)

    lab.new_page('UTC')
    page = lab.page
    for path in ['/track', '/admin/settings', '/setup']:
        lab.go(path)
        assert urlsplit(page.url).path == '/login'
    visitor = session_cookie(page)
    csrf = page.locator('input[name=csrf]').first.input_value()
    lab.submit('form:has(#login_email) button[type=submit]',
               email='owner@example.test', password=lab.password)
    lab.go('/admin/settings')
    current = session_cookie(page)
    assert current['httpOnly'] and current['sameSite'] == 'Lax'
    assert visitor['value'] != current['value']
    assert page.locator('input[name=csrf]').first.input_value() != csrf
    assert page.locator('#allow_registration').count() == 1
    assert page.locator('input[value=save_mail]').count() == 1
    assert 'Diagnostics' in page.locator('body').text_content()
    lab.go('/setup')
    assert urlsplit(page.url).path == '/dashboard'
    lab.go('/logout')
    lab.go('/account')
    assert urlsplit(page.url).path == '/login'
    assert session_cookie(page)['value'] != current['value']
    print('PASS installer lock, admin settings, session renewal and logout', flush=True)

    # Shorten only this synthetic browser's cookie lifetime, leaving the server unchanged.
    lab.login()
    cookie = session_cookie(lab.page)
    assert cookie['expires'] > time.time()
    cookie['expires'] = time.time() + 2
    lab.page.context.add_cookies([cookie])
    time.sleep(3)
    assert not any(c['name'] == 'tt_sess' for c in lab.page.context.cookies())
    lab.go('/track')
    assert urlsplit(lab.page.url).path == '/login'
    print('PASS browser cookie expiry requires sign-in', flush=True)
