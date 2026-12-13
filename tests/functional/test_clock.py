def check(lab):
    original = lab.sql("SELECT @@global.time_zone")
    try:
        lab.sql("SET GLOBAL time_zone='+02:00'")
        lab.start()
        assert lab.active() == '1'
        offset = lab.sql("SELECT TIMESTAMPDIFF(SECOND,UTC_TIMESTAMP(),start_time) FROM time_records")
        assert -10 <= int(offset) <= 0, offset
        lab.submit('[name=stop_timer]')
        assert lab.sql("SELECT duration BETWEEN 0 AND 10 FROM time_records") == '1'
    finally:
        lab.sql(f"SET GLOBAL time_zone='{original}'")
