-- Only IMAP identifiers from a completed simulation. Previews never enter SQLite.
CREATE TABLE dry_reviews (
    account_id INTEGER PRIMARY KEY REFERENCES account_settings(account_id) ON DELETE CASCADE,
    settings_revision TEXT NOT NULL,
    validity INTEGER NOT NULL,
    rules_hash TEXT NOT NULL,
    revision TEXT NOT NULL,
    uids TEXT NOT NULL,
    total INTEGER NOT NULL
);
CREATE TRIGGER clear_dry_reviews AFTER UPDATE OF revision ON account_settings
BEGIN
    DELETE FROM dry_reviews WHERE account_id=NEW.account_id;
END;
