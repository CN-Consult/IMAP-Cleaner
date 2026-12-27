ALTER TABLE account_settings ADD COLUMN scope TEXT NOT NULL DEFAULT 'all'
    CHECK(scope IN ('all','days','since','new'));
ALTER TABLE account_settings ADD COLUMN scan_days INTEGER;
ALTER TABLE account_settings ADD COLUMN scan_date TEXT;
ALTER TABLE account_settings ADD COLUMN start_validity INTEGER;
ALTER TABLE account_settings ADD COLUMN start_uid INTEGER;

CREATE TABLE scan_cache (
    account_id INTEGER NOT NULL REFERENCES accounts(id) ON DELETE CASCADE,
    folder TEXT NOT NULL,
    validity INTEGER NOT NULL,
    uid INTEGER NOT NULL,
    sender TEXT,
    mail_date TEXT,
    legacy_id TEXT,
    PRIMARY KEY(account_id,folder,validity,uid)
) WITHOUT ROWID;
