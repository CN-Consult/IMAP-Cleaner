CREATE TABLE account_key (
    id INTEGER PRIMARY KEY CHECK(id=1),
    salt TEXT NOT NULL,
    verifier TEXT NOT NULL
);
CREATE TABLE account_settings (
    account_id INTEGER PRIMARY KEY REFERENCES accounts(id),
    secret TEXT,
    mailbox TEXT NOT NULL,
    review TEXT NOT NULL,
    spam TEXT NOT NULL,
    gray TEXT NOT NULL,
    interval_seconds INTEGER NOT NULL CHECK(interval_seconds BETWEEN 10 AND 86400),
    mode TEXT NOT NULL CHECK(mode IN ('paused','dry','active','removed')),
    revision TEXT NOT NULL,
    CHECK ((mode='removed') = (secret IS NULL))
);
