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
    expect(page.get_by_role('status').filter(has_text='No entries match these filters.')).to_be_visible()
    clear = page.get_by_role('link', name='Clear Filters', exact=True)
    button_style = 'e => { const s = getComputedStyle(e); return [s.font, s.padding, s.borderRadius, s.backgroundColor]; }'
    assert clear.evaluate(button_style) == page.locator('#entries_filter_form [type=submit]').evaluate(button_style)
    clear.focus()
    clear.press('Enter')
    expect(rows).to_have_count(15)
    rows.first.get_by_role('link', name='Edit').click()
    label_font = 'e => getComputedStyle(e).font'
    assert page.locator('label[for=duration_preview]').evaluate(label_font) == page.locator('label[for=end_time]').evaluate(label_font)
    preview = page.locator('#duration_preview')
    expect(preview).to_have_text('1 hour 0 minutes 0 seconds')
    page.fill('#end_time', '2026-03-08T03:01:00')
    expect(preview).to_have_text('31 minutes 0 seconds')
    page.fill('#end_time', '2026-03-08T01:31:01')
    expect(preview).to_have_text('1 minute 1 second')
    page.fill('#end_time', '')
    expect(preview).to_have_text('Running')
    page.fill('#end_time', '2026-03-08T01:29:00')
    lab.submit('button[value=save]')
    expect(preview).to_contain_text('earlier')
    page.fill('#end_time', '2026-03-08T03:45:05')
    expect(preview).to_have_text('1 hour 15 minutes 5 seconds')
    assert lab.sql('SELECT duration FROM time_records WHERE id=36') == '3600'
    lab.submit('button[value=save]')
    assert lab.sql('SELECT duration FROM time_records WHERE id=36') == '4505'
