def check(lab):
    first = lab.page
    lab.login()
    second = lab.page
    for page, project in [(first, '104'), (second, '105')]:
        page.select_option('[name=project_id]', project)
        page.select_option('[name=category_id]', project)

    # Widen the overlap so both requests reach the switch while one is inserting.
    lab.sql("CREATE TRIGGER slow_start BEFORE INSERT ON time_records "
            "FOR EACH ROW SET @delay = SLEEP(0.25)")
    try:
        for attempt in range(3):
            for page in (first, second):
                page.evaluate("""() => {
                    const button = document.querySelector('[name=start_timer]');
                    const body = new FormData(button.form, button);
                    window.started = fetch('/track', {method: 'POST', body}).then(r => r.status);
                }""")
            assert [page.evaluate('window.started') for page in (first, second)] == [200, 200]
            assert lab.active() == '1'
            assert int(lab.sql('SELECT COUNT(*) FROM time_records')) == 2 * (attempt + 1)
            assert lab.sql('SELECT COUNT(*) FROM time_records WHERE duration < 0') == '0'
    finally:
        lab.sql('DROP TRIGGER slow_start')
