def check(lab):
    lab.sql("""INSERT INTO time_records(user_id,project_id,category_id,start_time,end_time,duration)
               VALUES (2,104,104,'2026-01-15 15:00:00','2026-01-15 16:00:00',3600)""")
    lab.start(105)
    lab.edit(1, end_time='')
    assert lab.page.locator('.alert-danger').is_visible()
    assert lab.active() == '1'
    assert lab.sql('SELECT duration FROM time_records WHERE id=1') == '3600'
    lab.go('/track')
    lab.submit('[name=stop_timer]')
    lab.edit(1, end_time='')
    assert lab.sql('SELECT id FROM time_records WHERE duration IS NULL') == '1'
    lab.edit(1, comment='Still working')
    assert lab.sql("SELECT COUNT(*) FROM time_records WHERE duration IS NULL "
                   "AND comment='Still working'") == '1'
