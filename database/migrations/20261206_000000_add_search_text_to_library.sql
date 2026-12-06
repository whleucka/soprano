-- Each name as search compares it (App\Library\SearchText): lower case, no
-- accents, punctuation as single spaces. Written with the row, and filled in
-- by the library sync for rows that came before it. Null until then, so a
-- name that normalises to nothing is not looked at again.
ALTER TABLE tracks ADD COLUMN search_title VARCHAR(512) NULL AFTER title;
ALTER TABLE albums ADD COLUMN search_title VARCHAR(512) NULL AFTER title;
ALTER TABLE artists ADD COLUMN search_name VARCHAR(512) NULL AFTER name;
