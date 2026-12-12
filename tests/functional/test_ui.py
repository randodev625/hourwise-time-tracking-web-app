import csv

from playwright.sync_api import expect


def check(lab):
    page = lab.page
    expect(page.locator('[name=start_timer]')).to_have_text('Start')
    lab.start()
    expect(page.locator('[name=start_timer]')).to_have_text('Switch Timer')
    expect(page.locator('#switch_hint')).to_be_visible()
    lab.submit('[name=stop_timer]')
    lab.sql('TRUNCATE TABLE time_records')
    lab.go('/entries')
    expect(page.get_by_text('No time entries yet.', exact=False)).to_be_visible()
    expect(page.locator('#load_more')).to_have_count(0)

    row = "(2,104,104,'2026-03-08 06:30:00','2026-03-08 07:30:00',3600)"
    lab.sql('INSERT INTO time_records(user_id,project_id,category_id,start_time,end_time,duration) VALUES '
            + ','.join([row] * 36))
    lab.go('/entries?project_name=Build')
    rows = page.locator('#entries_tbody tr')
    more = page.locator('#load_more')
    expect(rows).to_have_count(15)
    page.route('**/api/entries?*', lambda route: route.fulfill(status=503), times=1)
    more.click()
    expect(page.locator('#load_status')).to_contain_text('Try again')
    expect(more).to_be_focused()
    page.fill('#project_name', 'Unapplied')
    for count in (30, 36):
        more.click()
        expect(rows).to_have_count(count)
    assert rows.evaluate_all('rows => rows.map(r => Number(r.dataset.entryId))') == list(range(36, 0, -1))
    expect(more).to_be_hidden()
    with page.expect_download() as download:
        page.locator('[data-export-scope=filtered]').click()
    with download.value.path().open(encoding='utf-8-sig') as file:
        assert len(list(csv.DictReader(file))) == 36

    for width, height in [(1366, 800), (768, 1024), (390, 844)]:
        page.set_viewport_size(dict(width=width, height=height))
        edit = rows.last.get_by_role('link', name='Edit')
        box = edit.bounding_box()
        assert box['x'] >= 0 and box['x'] + box['width'] <= width
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth')
        expect(page.locator('#entries_filter_form')).to_be_visible(visible=width >= 768)

    toggle = page.locator('#toggle_filters')
    toggle.focus()
    toggle.press('Enter')
    page.keyboard.press('Tab')
    expect(page.locator('#client_name')).to_be_focused()
    page.fill('#project_name', 'Nonexistent')
    page.locator('#entries_filter_form [type=submit]').click()
    expect(page.locator('#load_more')).to_have_count(0)
    page.get_by_role('link', name='Clear filters').click()
    expect(rows).to_have_count(15)
    rows.first.get_by_role('link', name='Edit').click()
    preview = page.locator('#duration_preview')
    expect(preview).to_have_text('1:00:00')
    page.fill('#end_time', '2026-03-08T01:29:00')
    lab.submit('button[value=save]')
    expect(preview).to_contain_text('earlier')
    page.fill('#end_time', '2026-03-08T03:45:05')
    expect(preview).to_have_text('1:15:05')
    assert lab.sql('SELECT duration FROM time_records WHERE id=36') == '3600'
    lab.submit('button[value=save]')
    assert lab.sql('SELECT duration FROM time_records WHERE id=36') == '4505'
