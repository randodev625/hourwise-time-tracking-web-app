def check(lab):
    lab.sql("""INSERT INTO time_records(user_id,project_id,category_id,start_time,end_time,duration)
               VALUES (2,104,104,'2026-01-15 15:00:55','2026-01-15 15:01:05',10),
                      (2,104,104,'2026-11-01 06:30:00','2026-11-01 06:31:00',60)""")
    for record in (1, 2):
        query = f"SELECT start_time,end_time,duration FROM time_records WHERE id={record}"
        before = lab.sql(query)
        lab.edit(record, comment='Revised')
        assert lab.sql(query) == before
        lab.edit(record, project_id=105, category_id=105)
        assert lab.sql(query) == before
        assert lab.sql(f"SELECT COUNT(*) FROM time_records WHERE id={record} "
                       "AND comment='Revised' AND project_id=105 AND category_id=105") == '1'

    lab.edit(1, end_time='2026-01-15T10:01:06')
    assert lab.sql("SELECT duration FROM time_records WHERE id=1") == '11'
    lab.edit(1, start_time='2026-03-08T01:30', end_time='2026-03-08T03:30')
    assert lab.sql("SELECT duration FROM time_records WHERE id=1") == '3600'
    lab.edit(1, start_time='2026-01-31T23:00', end_time='2026-02-01T02:00')
    assert lab.sql("SELECT duration FROM time_records WHERE id=1") == '10800'
