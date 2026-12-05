#!/usr/bin/env python3
"""1.1 schema checks: private notes, settings, e-mail queue and daily de-duplication."""
import pathlib, sqlite3, tempfile, time, unittest
SCHEMA=(pathlib.Path(__file__).parent.parent/'db'/'schema.sql').read_text(encoding='utf-8')

class FeatureTests(unittest.TestCase):
    def setUp(self):
        self.tmp=tempfile.TemporaryDirectory()
        self.conn=sqlite3.connect(pathlib.Path(self.tmp.name)/'kp.sqlite')
        self.conn.executescript(SCHEMA)
        n=int(time.time())
        self.conn.execute("INSERT INTO users(username,display_name,password_hash,role,created_at) VALUES (?,?,?,?,?)",('test','Teszt','hash','user',n))
        self.conn.execute("INSERT INTO users(username,display_name,password_hash,role,created_at) VALUES (?,?,?,?,?)",('admin','Admin','hash','admin',n))
        self.conn.execute('INSERT INTO tickets(user_id,title,created_at,updated_at) VALUES (?,?,?,?)',(1,'Próba',n,n))
        self.conn.commit()
    def tearDown(self):
        self.conn.close();self.tmp.cleanup()
    def test_password_change_required_default_and_admin_preferences(self):
        fields=self.conn.execute("SELECT must_change_password,notify_changes,notify_daily,email FROM users WHERE id=1").fetchone()
        self.assertEqual(fields,(1,0,0,''))
        self.conn.execute("UPDATE users SET email='admin@example.test', notify_changes=1,notify_daily=1 WHERE id=2")
        self.assertEqual(self.conn.execute('SELECT notify_daily FROM users WHERE id=2').fetchone()[0],1)
    def test_private_note_and_email_queue(self):
        self.conn.execute("INSERT INTO internal_notes(ticket_id,author_type,body,created_at) VALUES (1,'agent','Titkos belső napló',?)",(int(time.time()),))
        self.assertEqual(self.conn.execute('SELECT body FROM internal_notes').fetchone()[0],'Titkos belső napló')
        now=int(time.time())
        self.conn.execute('INSERT INTO mail_queue(recipient,subject,body,next_attempt_at,created_at) VALUES (?,?,?,?,?)',
                          ('admin@example.test','Jegy','Szöveg',now,now))
        self.assertEqual(self.conn.execute("SELECT COUNT(*) FROM mail_queue WHERE status='queued'").fetchone()[0],1)
    def test_daily_run_unique_per_admin(self):
        now=int(time.time())
        self.conn.execute('INSERT OR IGNORE INTO daily_reminder_runs VALUES (?,?,?)',('2026-12-05',2,now))
        self.conn.execute('INSERT OR IGNORE INTO daily_reminder_runs VALUES (?,?,?)',('2026-12-05',2,now))
        self.assertEqual(self.conn.execute('SELECT COUNT(*) FROM daily_reminder_runs').fetchone()[0],1)
    def test_private_note_only_agent_or_admin(self):
        with self.assertRaises(sqlite3.IntegrityError):
            self.conn.execute("INSERT INTO internal_notes(ticket_id,author_type,body,created_at) VALUES (1,'user','Sose',?)",(int(time.time()),))

if __name__=='__main__': unittest.main()
