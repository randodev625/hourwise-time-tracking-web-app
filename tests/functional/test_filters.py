import csv
import io


def check(lab):
    for uid in (2, 3):
        if uid == 3:
            lab.login(uid)
        project = 100 + 2 * uid
        lab.sql(f"""
            INSERT INTO time_records(user_id,project_id,category_id,start_time,end_time,duration)
            VALUES ({uid},{project},{project},'2026-01-16 01:00:00','2026-01-16 02:00:00',3600),
                   ({uid},{project},{project},'2026-01-16 04:45:00','2026-01-16 04:55:00',600)
        """)
        for day in ('2026-01-15', '2026-01-16'):
            expected = 2 if (day == '2026-01-15') == (uid == 2) else 0
            query = f'?start_date={day}&end_date={day}'
            lab.go('/dashboard' + query)
            assert lab.page.locator('.dashboard-kpi-value').first.inner_text() == (
                '1:10:00' if expected else '0:00'
            )
            lab.go('/entries' + query)
            assert lab.page.locator('tbody tr').filter(has_text='Build').count() == expected
            token = lab.page.locator('input[name=csrf]').first.input_value()
            for scope, ids, count in [('filtered', '', expected), ('visible', '', 0),
                                      ('visible', '1,3', min(expected, 1))]:
                response = lab.page.request.post(lab.base + '/entries', form=dict(
                    csrf=token, action='export', export_scope=scope, visible_ids=ids,
                    start_date=day, end_date=day
                ))
                assert 'text/csv' in response.headers['content-type']
                rows = list(csv.DictReader(io.StringIO(response.text())))
                assert len(rows) == count
                if count == 2:
                    assert sorted(float(r['Duration (hours)']) for r in rows) == [0.17, 1]
