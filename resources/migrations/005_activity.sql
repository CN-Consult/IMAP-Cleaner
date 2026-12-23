-- Keep idempotency independent of the lifetime of the user-visible log.
CREATE TABLE processed (
    message_id INTEGER NOT NULL REFERENCES messages(id),
    verdict TEXT NOT NULL,
    PRIMARY KEY (message_id, verdict)
) WITHOUT ROWID;
INSERT INTO processed SELECT message_id, verdict FROM events;

ALTER TABLE events RENAME TO old_events;
CREATE TABLE events (
    id INTEGER PRIMARY KEY,
    account_id INTEGER NOT NULL REFERENCES accounts(id),
    message_id INTEGER REFERENCES messages(id),
    kind TEXT NOT NULL CHECK (kind IN ('classification','review','action','worker','error')),
    verdict TEXT,
    target TEXT,
    reason TEXT NOT NULL,
    rule_scope TEXT,
    pattern TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
INSERT INTO events(account_id,message_id,kind,verdict,target,reason,created_at)
SELECT m.account_id,e.message_id,'classification',e.verdict,e.target,
       'Earlier scan · reason unavailable',e.created_at
FROM old_events e JOIN messages m ON m.id=e.message_id;
DROP TABLE old_events;

INSERT INTO events(account_id,message_id,kind,verdict,reason,created_at)
SELECT m.account_id,m.id,'review',
    CASE WHEN r.decision LIKE 'white:%' OR r.decision='allow:once' THEN 'white'
         WHEN r.decision LIKE 'black:%' OR r.decision='spam:once' THEN 'black'
         WHEN r.decision LIKE 'gray:%' THEN 'gray' END,
    'Earlier review · ' || r.decision || COALESCE(' · ' || a.outcome,''), r.decided_at
FROM reviews r JOIN messages m ON m.id=r.message_id LEFT JOIN actions a ON a.review_id=r.id
WHERE r.decided_at IS NOT NULL;
CREATE INDEX events_timeline ON events(account_id,created_at DESC,id DESC);
CREATE INDEX events_kind ON events(account_id,kind,created_at);
CREATE INDEX events_message ON events(message_id);
CREATE INDEX events_retention ON events(created_at);
UPDATE messages SET subject='', display_name=''
WHERE NOT EXISTS (SELECT 1 FROM reviews WHERE message_id=messages.id AND decision IS NULL);
