CREATE TABLE accounts (
    id INTEGER PRIMARY KEY,
    server TEXT NOT NULL COLLATE NOCASE,
    port INTEGER NOT NULL,
    email TEXT NOT NULL,
    name TEXT NOT NULL,
    imported_at TEXT,
    UNIQUE (server, port, email)
);
CREATE TABLE rules (
    id INTEGER PRIMARY KEY,
    account_id INTEGER NOT NULL REFERENCES accounts(id),
    verdict TEXT NOT NULL CHECK (verdict IN ('white','gray','black')),
    scope TEXT NOT NULL CHECK (scope IN ('sender','domain','wildcard')),
    value TEXT NOT NULL,
    display_name TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (account_id, verdict, scope, value)
);
CREATE TABLE rule_sources (
    rule_id INTEGER NOT NULL REFERENCES rules(id) ON DELETE CASCADE,
    source TEXT NOT NULL,
    PRIMARY KEY (rule_id, source)
);
CREATE TABLE messages (
    id INTEGER PRIMARY KEY,
    account_id INTEGER NOT NULL REFERENCES accounts(id),
    folder TEXT NOT NULL,
    uid_validity INTEGER NOT NULL CHECK (uid_validity > 0),
    uid INTEGER NOT NULL CHECK (uid > 0),
    sender TEXT,
    received_at TEXT NOT NULL,
    UNIQUE (account_id, folder, uid_validity, uid)
);
CREATE TABLE reviews (
    id INTEGER PRIMARY KEY,
    message_id INTEGER NOT NULL UNIQUE REFERENCES messages(id),
    opened_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    decision TEXT,
    decided_at TEXT
);
CREATE TABLE actions (
    id INTEGER PRIMARY KEY,
    review_id INTEGER NOT NULL UNIQUE REFERENCES reviews(id),
    state TEXT NOT NULL DEFAULT 'pending' CHECK (state IN ('pending','running','done','failed')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE events (
    id INTEGER PRIMARY KEY,
    message_id INTEGER NOT NULL REFERENCES messages(id),
    verdict TEXT NOT NULL,
    target TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(message_id, verdict)
);
CREATE TABLE statistics (
    account_id INTEGER NOT NULL REFERENCES accounts(id),
    day TEXT NOT NULL,
    metric TEXT NOT NULL,
    source TEXT NOT NULL,
    amount INTEGER NOT NULL CHECK (amount >= 0),
    PRIMARY KEY (account_id, day, metric, source)
);
CREATE TABLE legacy_identifiers (
    account_id INTEGER NOT NULL REFERENCES accounts(id),
    day TEXT NOT NULL,
    identifier TEXT NOT NULL,
    PRIMARY KEY (account_id, day, identifier)
);
