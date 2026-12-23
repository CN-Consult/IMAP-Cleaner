ALTER TABLE messages ADD COLUMN subject TEXT NOT NULL DEFAULT '';
ALTER TABLE messages ADD COLUMN display_name TEXT NOT NULL DEFAULT '';
ALTER TABLE actions ADD COLUMN outcome TEXT;
CREATE INDEX reviews_pending ON reviews(decision, message_id);
CREATE INDEX actions_state ON actions(state, review_id);
