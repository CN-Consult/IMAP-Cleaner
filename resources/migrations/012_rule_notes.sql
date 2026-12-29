ALTER TABLE rules ADD COLUMN comment TEXT NOT NULL DEFAULT '';

-- rule_id tracks which rules the run can still disable. Keep history separately.
ALTER TABLE mcp_decisions ADD COLUMN original_rule_id INTEGER REFERENCES rules(id) ON DELETE SET NULL;
UPDATE mcp_decisions SET original_rule_id=rule_id;
CREATE INDEX mcp_original_rule ON mcp_decisions(original_rule_id);
