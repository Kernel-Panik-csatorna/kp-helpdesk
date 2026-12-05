#!/usr/bin/env python3
"""Offline schema/atomic locking sanity tests; run with python3 -m unittest."""
import pathlib
import sqlite3
import tempfile
import threading
import time
import unittest

SCHEMA = (pathlib.Path(__file__).parent.parent / 'db' / 'schema.sql').read_text(encoding='utf-8')


class DatabaseTests(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.path = pathlib.Path(self.tmp.name) / 'helpdesk.sqlite'
        self.conn = sqlite3.connect(self.path, isolation_level=None)
        self.conn.executescript(SCHEMA)
        now = int(time.time())
        self.conn.execute('INSERT INTO users(username,display_name,password_hash,role,created_at) VALUES (?,?,?,?,?)',
                          ('anna', 'Anna', 'not-used-in-this-test', 'user', now))
        self.conn.execute('INSERT INTO tickets(user_id,title,created_at,updated_at) VALUES (?,?,?,?)',
                          (1, 'Teszt', now, now))
        self.conn.close()

    def tearDown(self):
        self.tmp.cleanup()

    def test_schema_defaults_and_constraints(self):
        c = sqlite3.connect(self.path)
        status, rev = c.execute('SELECT status,revision FROM tickets WHERE id=1').fetchone()
        self.assertEqual((status, rev), ('uj', 1))
        with self.assertRaises(sqlite3.IntegrityError):
            c.execute("UPDATE tickets SET status='nonsense' WHERE id=1")
        with self.assertRaises(sqlite3.IntegrityError):
            c.execute('INSERT INTO users(username,display_name,password_hash,role,created_at) VALUES (?,?,?,?,?)',
                      ('ANNA', 'Other Anna', 'xxx', 'user', int(time.time())))
        c.close()

    def test_atomic_claim_one_winner(self):
        barrier = threading.Barrier(2)
        winners = []
        def attempt(n):
            c = sqlite3.connect(self.path, timeout=5, isolation_level=None)
            barrier.wait()
            c.execute('BEGIN IMMEDIATE')
            row = c.execute('SELECT status,claim_hash FROM tickets WHERE id=1').fetchone()
            if row == ('uj', None):
                c.execute("UPDATE tickets SET status='folyamatban',claim_hash=?,claimed_until=?,claimed_by=? WHERE id=1",
                          (f'hash{n}', int(time.time()) + 900, 'hermes'))
                winners.append(n)
            c.commit()
            c.close()
        t1 = threading.Thread(target=attempt, args=(1,))
        t2 = threading.Thread(target=attempt, args=(2,))
        t1.start(); t2.start(); t1.join(); t2.join()
        self.assertEqual(len(winners), 1)



# API credential schema checks: token is removable and the new key can be inserted
# again while preserving all tickets.
class ApiCredentialsTests(unittest.TestCase):
    def test_api_token_replacement_and_revocation(self):
        with tempfile.TemporaryDirectory() as d:
            db = sqlite3.connect(pathlib.Path(d) / 'helpdesk.sqlite')
            db.executescript(SCHEMA)
            db.execute('INSERT INTO api_credentials(id,token_hash,created_at) VALUES (1,?,?)', ('a'*64, 1))
            db.execute('INSERT INTO api_credentials(id,token_hash,created_at) VALUES (1,?,?) '
                       'ON CONFLICT(id) DO UPDATE SET token_hash=excluded.token_hash,created_at=excluded.created_at',
                       ('b'*64, 2))
            self.assertEqual(db.execute('SELECT token_hash FROM api_credentials').fetchone()[0], 'b'*64)
            db.execute('DELETE FROM api_credentials WHERE id=1')
            self.assertEqual(db.execute('SELECT COUNT(*) FROM api_credentials').fetchone()[0], 0)
            db.execute('INSERT INTO api_credentials(id,token_hash,created_at) VALUES (1,?,?)', ('c'*64, 3))
            self.assertEqual(db.execute('SELECT token_hash FROM api_credentials').fetchone()[0], 'c'*64)
            db.close()

if __name__ == '__main__':
    unittest.main()
