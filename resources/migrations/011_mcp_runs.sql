ALTER TABLE mcp_grants ADD COLUMN permissions TEXT NOT NULL DEFAULT '[]';
CREATE TABLE mcp_runs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    account_id INTEGER NOT NULL REFERENCES accounts(id),
    key_id INTEGER NOT NULL,
    client TEXT NOT NULL,
    mode TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at TEXT NOT NULL DEFAULT (datetime('now','+15 minutes')),
    reserved INTEGER NOT NULL,
    matched INTEGER NOT NULL DEFAULT 0,
    disabled_at TEXT
);
ALTER TABLE review_triage ADD COLUMN run_id INTEGER REFERENCES mcp_runs(id);
CREATE INDEX triage_run ON review_triage(run_id);
CREATE VIEW current_triage AS
    SELECT t.* FROM review_triage t LEFT JOIN mcp_runs r ON r.id=t.run_id
    WHERE t.run_id IS NULL OR (r.disabled_at IS NULL AND r.expires_at>CURRENT_TIMESTAMP);
CREATE TRIGGER release_mcp AFTER DELETE ON mcp_grants BEGIN
    UPDATE mcp_runs SET expires_at=CURRENT_TIMESTAMP
    WHERE key_id=OLD.key_id AND account_id=OLD.account_id AND expires_at>CURRENT_TIMESTAMP;
END;
CREATE TABLE mcp_decisions (
    run_id INTEGER NOT NULL REFERENCES mcp_runs(id),
    message TEXT NOT NULL,
    reason TEXT NOT NULL,
    pattern TEXT,
    verdict TEXT,
    rule_id INTEGER REFERENCES rules(id) ON DELETE SET NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY(run_id,message)
);
-- A subsequent human edit or toggle transfers ownership out of the run.
CREATE TRIGGER detach_mcp_rule AFTER UPDATE OF enabled,scope,value,verdict,display_name ON rules BEGIN
    UPDATE mcp_decisions SET rule_id=NULL WHERE rule_id=NEW.id;
END;
CREATE INDEX mcp_rule ON mcp_decisions(rule_id);
