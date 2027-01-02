CREATE TABLE move_journal (
    account_id INTEGER NOT NULL REFERENCES accounts(id) ON DELETE CASCADE,
    folder TEXT NOT NULL,
    validity INTEGER NOT NULL,
    uid INTEGER NOT NULL,
    target TEXT NOT NULL,
    phase TEXT NOT NULL CHECK(phase IN ('copying','copied','deleting')),
    PRIMARY KEY (account_id,folder,validity,uid)
);
