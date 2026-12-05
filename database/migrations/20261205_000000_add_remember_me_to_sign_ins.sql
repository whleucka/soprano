-- Remember me, kept on the sign-in it remembers: the hash of the validator
-- the browser's cookie carries (never the validator), and when it stops
-- working, in unix seconds like the other times here. Both null for a
-- sign-in that lasts only as long as its session.
ALTER TABLE sign_ins
    ADD COLUMN remember_hash  CHAR(64)     NULL AFTER user_agent,
    ADD COLUMN remember_until INT UNSIGNED NULL AFTER remember_hash;
