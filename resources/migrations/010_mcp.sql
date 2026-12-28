CREATE TABLE mcp_settings (id INTEGER PRIMARY KEY CHECK(id=1), enabled INTEGER NOT NULL DEFAULT 0 CHECK(enabled IN (0,1)));
INSERT INTO mcp_settings(id) VALUES(1);
CREATE TABLE mcp_keys (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    digest TEXT UNIQUE NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_used TEXT
);
CREATE TABLE mcp_grants (
    key_id INTEGER NOT NULL REFERENCES mcp_keys(id) ON DELETE CASCADE,
    account_id INTEGER NOT NULL REFERENCES account_settings(account_id) ON DELETE CASCADE,
    PRIMARY KEY(key_id,account_id)
);
CREATE TRIGGER remove_mcp_access AFTER UPDATE OF mode ON account_settings WHEN NEW.mode='removed'
BEGIN
    DELETE FROM mcp_grants WHERE account_id=NEW.account_id;
END;
