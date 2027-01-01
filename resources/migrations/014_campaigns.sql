-- Rebuild the scope constraint inside the upgrade transaction. Foreign keys
-- stay enabled, so preserve both dependent tables before dropping rules.
CREATE TEMP TABLE saved_sources AS SELECT * FROM rule_sources;
CREATE TEMP TABLE saved_links AS SELECT rowid AS id,rule_id,original_rule_id FROM mcp_decisions;
CREATE UNIQUE INDEX saved_link_id ON saved_links(id);
CREATE TABLE new_rules (
    id INTEGER PRIMARY KEY,
    account_id INTEGER NOT NULL REFERENCES accounts(id),
    verdict TEXT NOT NULL CHECK (verdict IN ('white','gray','black')),
    scope TEXT NOT NULL CHECK (scope IN ('sender','domain','wildcard','domain_glob','address_glob')),
    value TEXT NOT NULL,
    display_name TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    enabled INTEGER NOT NULL DEFAULT 1 CHECK(enabled IN (0,1)),
    hits INTEGER NOT NULL DEFAULT 0,
    last_hit TEXT,
    comment TEXT NOT NULL DEFAULT '',
    UNIQUE (account_id, verdict, scope, value)
);
INSERT INTO new_rules SELECT id,account_id,verdict,scope,value,display_name,created_at,enabled,hits,last_hit,comment FROM rules;
DROP TABLE rules;
ALTER TABLE new_rules RENAME TO rules;
INSERT INTO rule_sources SELECT * FROM saved_sources;
UPDATE mcp_decisions AS d SET rule_id=s.rule_id,original_rule_id=s.original_rule_id
    FROM saved_links s WHERE d.rowid=s.id;
DROP TABLE saved_links;
DROP TABLE saved_sources;
CREATE TRIGGER detach_mcp_rule AFTER UPDATE OF enabled,scope,value,verdict,display_name ON rules BEGIN
    UPDATE mcp_decisions SET rule_id=NULL WHERE rule_id=NEW.id;
END;
ALTER TABLE mcp_decisions ADD COLUMN spam_once INTEGER NOT NULL DEFAULT 0 CHECK(spam_once IN (0,1));
ALTER TABLE scan_cache ADD COLUMN once_run INTEGER REFERENCES mcp_runs(id);
