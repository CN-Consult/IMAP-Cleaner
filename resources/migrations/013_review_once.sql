-- Follow the exact unread UID until it leaves the scan scope.
ALTER TABLE scan_cache ADD COLUMN once_verdict TEXT CHECK(once_verdict IN ('white','gray','black'));
CREATE INDEX scan_once ON scan_cache(account_id,folder,validity,uid) WHERE once_verdict IS NOT NULL;
ALTER TABLE reviews ADD COLUMN sender_issue TEXT CHECK(sender_issue IN ('missing','ambiguous','invalid'));
