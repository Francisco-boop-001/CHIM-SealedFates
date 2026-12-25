DROP TABLE IF EXISTS inventory_items;
DROP TABLE IF EXISTS companion_watch;
DROP TABLE IF EXISTS decisions;
DELETE FROM letters WHERE origin <> 'player' OR channel <> 'physical' OR state = 'scheduled';
ALTER TABLE letters DROP CONSTRAINT IF EXISTS letters_state_check;
ALTER TABLE letters ADD CONSTRAINT letters_state_check
    CHECK (state IN ('queued','dispatched','delivered','read','failed','unknown'));
DROP INDEX IF EXISTS letters_due;
DROP INDEX IF EXISTS letters_evidence;
ALTER TABLE letters
    DROP COLUMN IF EXISTS origin,
    DROP COLUMN IF EXISTS channel,
    DROP COLUMN IF EXISTS parent_letter_id,
    DROP COLUMN IF EXISTS root_letter_id,
    DROP COLUMN IF EXISTS depth,
    DROP COLUMN IF EXISTS thread_action,
    DROP COLUMN IF EXISTS due_gamets,
    DROP COLUMN IF EXISTS episode,
    DROP COLUMN IF EXISTS evidence_event_id,
    DROP COLUMN IF EXISTS evidence_gamets,
    DROP COLUMN IF EXISTS evidence_handed,
    DROP COLUMN IF EXISTS handed_gamets,
    DROP COLUMN IF EXISTS check_request_id;
