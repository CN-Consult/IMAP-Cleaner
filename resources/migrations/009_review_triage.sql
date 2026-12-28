-- Untouched messages implicitly need triage. A dry UID and a review ID
-- belong to different namespaces, even if they have the same number.
CREATE TABLE review_triage (
    version INTEGER PRIMARY KEY AUTOINCREMENT,
    account_id INTEGER NOT NULL REFERENCES accounts(id) ON DELETE CASCADE,
    review_id INTEGER UNIQUE REFERENCES reviews(id) ON DELETE CASCADE,
    folder TEXT,
    validity INTEGER,
    uid INTEGER,
    state TEXT NOT NULL CHECK(state IN ('needs-triage','in-triage','needs-manual-triage')),
    reason TEXT NOT NULL,
    actor TEXT NOT NULL,
    updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')),
    CHECK ((review_id IS NOT NULL AND folder IS NULL AND validity IS NULL AND uid IS NULL)
        OR (review_id IS NULL AND folder IS NOT NULL AND validity IS NOT NULL AND uid IS NOT NULL)),
    UNIQUE(account_id,folder,validity,uid),
    FOREIGN KEY(account_id,folder,validity,uid) REFERENCES scan_cache(account_id,folder,validity,uid) ON DELETE CASCADE
);
CREATE INDEX triage_account ON review_triage(account_id,version);

CREATE TRIGGER close_triage AFTER UPDATE OF decision ON reviews WHEN NEW.decision IS NOT NULL
BEGIN
    DELETE FROM review_triage WHERE review_id=NEW.id;
END;
