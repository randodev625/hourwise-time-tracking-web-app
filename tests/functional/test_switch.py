import time


def check(lab):
    lab.start()
    time.sleep(1)
    lab.page.reload()
    assert lab.active() == '1'
    lab.page.context.close()
    lab.login()
    assert lab.active() == '1'
    lab.sql("""CREATE TRIGGER fixture_failure BEFORE INSERT ON time_records
               FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Fixture only'""")
    try:
        lab.start(105)
        assert lab.page.locator('.alert-danger').is_visible()
        assert lab.sql("SELECT id FROM time_records WHERE end_time IS NULL AND duration IS NULL") == '1'
    finally:
        lab.sql('DROP TRIGGER fixture_failure')

    lab.start(105)
    assert lab.active() == '1'
    assert lab.sql("""SELECT a.end_time = b.start_time FROM time_records a
                      JOIN time_records b ON b.project_id=105 WHERE a.id=1""") == '1'
    lab.submit('[name=stop_timer]')
    assert lab.active() == '0'
    assert lab.sql("""SELECT COUNT(*) FROM time_records
                      WHERE duration=TIMESTAMPDIFF(SECOND,start_time,end_time)""") == '2'
