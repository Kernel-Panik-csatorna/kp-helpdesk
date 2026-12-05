-- Copyright (C) 2026 Rózsár Gábor – Kernel Pánik YouTube csatorna
-- SPDX-License-Identifier: GPL-2.0-only
PRAGMA foreign_keys = ON;

CREATE TABLE IF NOT EXISTS users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    username TEXT NOT NULL COLLATE NOCASE UNIQUE,
    display_name TEXT NOT NULL,
    password_hash TEXT NOT NULL,
    role TEXT NOT NULL CHECK (role IN ('admin','user')),
    active INTEGER NOT NULL DEFAULT 1 CHECK (active IN (0,1)),
    created_at INTEGER NOT NULL,
    email TEXT NOT NULL DEFAULT '',
    notify_changes INTEGER NOT NULL DEFAULT 0 CHECK (notify_changes IN (0,1)),
    notify_daily INTEGER NOT NULL DEFAULT 0 CHECK (notify_daily IN (0,1)),
    must_change_password INTEGER NOT NULL DEFAULT 1 CHECK (must_change_password IN (0,1))
);

CREATE TABLE IF NOT EXISTS tickets (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL REFERENCES users(id),
    title TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'uj'
        CHECK (status IN ('uj','folyamatban','valaszra_var','lezart')),
    revision INTEGER NOT NULL DEFAULT 1,
    claim_hash TEXT,
    claimed_until INTEGER,
    claimed_by TEXT,
    created_at INTEGER NOT NULL,
    updated_at INTEGER NOT NULL,
    closed_at INTEGER,
    CHECK ((claim_hash IS NULL AND claimed_until IS NULL AND claimed_by IS NULL) OR
           (claim_hash IS NOT NULL AND claimed_until IS NOT NULL AND claimed_by IS NOT NULL))
);
CREATE INDEX IF NOT EXISTS idx_tickets_user ON tickets(user_id, updated_at DESC);
CREATE INDEX IF NOT EXISTS idx_tickets_pending ON tickets(status, claimed_until, updated_at);

CREATE TABLE IF NOT EXISTS messages (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    ticket_id INTEGER NOT NULL REFERENCES tickets(id),
    author_type TEXT NOT NULL CHECK (author_type IN ('user','admin','agent')),
    author_user_id INTEGER REFERENCES users(id),
    body TEXT NOT NULL,
    created_at INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_messages_ticket ON messages(ticket_id, id);

CREATE TABLE IF NOT EXISTS audit_log (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    actor_type TEXT NOT NULL,
    actor_user_id INTEGER REFERENCES users(id),
    action TEXT NOT NULL,
    ticket_id INTEGER REFERENCES tickets(id),
    details TEXT NOT NULL DEFAULT '',
    created_at INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_audit_recent ON audit_log(id DESC);

CREATE TABLE IF NOT EXISTS login_failures (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    ip TEXT NOT NULL,
    created_at INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_login_failures ON login_failures(ip, created_at);

CREATE TABLE IF NOT EXISTS api_credentials (
    id INTEGER PRIMARY KEY CHECK (id=1),
    token_hash TEXT NOT NULL CHECK (length(token_hash)=64),
    created_at INTEGER NOT NULL
);

CREATE TABLE IF NOT EXISTS api_activity (
    id INTEGER PRIMARY KEY CHECK(id=1),
    last_seen_at INTEGER,
    last_pending_count INTEGER NOT NULL DEFAULT 0,
    last_action_at INTEGER,
    last_action TEXT
);
INSERT OR IGNORE INTO api_activity(id) VALUES(1);

-- Belső jegyzetek: kizárólag admin webes nézet és hitelesített agent API.
CREATE TABLE IF NOT EXISTS internal_notes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    ticket_id INTEGER NOT NULL REFERENCES tickets(id),
    author_type TEXT NOT NULL CHECK (author_type IN ('agent','admin')),
    author_user_id INTEGER REFERENCES users(id),
    body TEXT NOT NULL,
    created_at INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_internal_notes_ticket ON internal_notes(ticket_id,id);

CREATE TABLE IF NOT EXISTS mail_queue (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    recipient TEXT NOT NULL,
    subject TEXT NOT NULL,
    body TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'queued' CHECK(status IN ('queued','sending','sent','failed')),
    attempts INTEGER NOT NULL DEFAULT 0,
    next_attempt_at INTEGER NOT NULL,
    locked_at INTEGER,
    last_error TEXT NOT NULL DEFAULT '',
    created_at INTEGER NOT NULL,
    sent_at INTEGER
);
CREATE INDEX IF NOT EXISTS idx_mail_queue_pending ON mail_queue(status,next_attempt_at);

CREATE TABLE IF NOT EXISTS daily_reminder_runs (
    day TEXT NOT NULL,
    admin_user_id INTEGER NOT NULL REFERENCES users(id),
    created_at INTEGER NOT NULL,
    PRIMARY KEY(day,admin_user_id)
);
