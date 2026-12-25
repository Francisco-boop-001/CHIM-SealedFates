-- Autonomous NPC correspondence, offscreen NPC mail, waiting-companion check-ins, written evidence and the item catalog.
-- Runs in plugin_chim_sealed_fates, after 0001.

-- origin: who started the letter. 'player' is the composer; the others are written by the mail worker and only it
-- sends them (the page can close them, never dispatch or retry them).
-- channel: 'physical' runs DeliverLetter or the courier; 'offscreen' is text-only NPC-to-NPC mail that never reaches
-- the game. 'scheduled' letters wait for due_gamets (transit) before the worker sends them.
ALTER TABLE letters
    ADD COLUMN origin text NOT NULL DEFAULT 'player' CHECK (origin IN ('player','autonomy','offscreen','companion')),
    ADD COLUMN channel text NOT NULL DEFAULT 'physical' CHECK (channel IN ('physical','offscreen')),
    ADD COLUMN parent_letter_id uuid,
    ADD COLUMN root_letter_id uuid,
    ADD COLUMN depth integer NOT NULL DEFAULT 0 CHECK (depth BETWEEN 0 AND 8),
    ADD COLUMN thread_action text CHECK (thread_action IN ('reply','forward','mediate','letter','checkin')),
    ADD COLUMN due_gamets bigint,
    ADD COLUMN episode uuid,
    ADD COLUMN evidence_event_id bigint,
    ADD COLUMN evidence_gamets bigint,
    ADD COLUMN evidence_handed boolean NOT NULL DEFAULT FALSE,
    ADD COLUMN handed_gamets bigint,
    -- Check Outcome's own request id; action_request_id keeps the original DeliverLetter.
    ADD COLUMN check_request_id text UNIQUE;

ALTER TABLE letters DROP CONSTRAINT IF EXISTS letters_state_check;
ALTER TABLE letters ADD CONSTRAINT letters_state_check
    CHECK (state IN ('scheduled','queued','dispatched','delivered','read','failed','unknown'));

CREATE INDEX letters_due ON letters (playthrough_id, due_gamets) WHERE state IN ('scheduled','queued') AND origin <> 'player';
CREATE INDEX letters_evidence ON letters (playthrough_id, read_gamets) WHERE state = 'read' AND recipient_id IS NOT NULL;

-- One model attempt per source letter (reply), per NPC goal (initiate) or per waiting episode (checkin), as in
-- CHIM (Legacy). The newest created_gamets also drives the cooldowns.
CREATE TABLE decisions (
    decision_id uuid PRIMARY KEY,
    playthrough_id text NOT NULL,
    kind text NOT NULL CHECK (kind IN ('reply','initiate','checkin')),
    actor_id bigint NOT NULL,
    source_letter_id uuid,
    subject text,
    status text NOT NULL CHECK (status IN ('claimed','sent','silent','failed','stale')),
    action text,
    child_letter_id uuid,
    reason text,
    created_gamets bigint NOT NULL,
    claimed_at timestamptz NOT NULL DEFAULT now()
);
CREATE UNIQUE INDEX decisions_source ON decisions (playthrough_id, source_letter_id) WHERE source_letter_id IS NOT NULL;
CREATE UNIQUE INDEX decisions_subject ON decisions (playthrough_id, kind, actor_id, subject) WHERE subject IS NOT NULL;
CREATE INDEX decisions_recent ON decisions (playthrough_id, created_gamets DESC);

-- Waiting-companion observations: one row per companion. episode and first_gamets describe the current sampled wait.
CREATE TABLE companion_watch (
    playthrough_id text NOT NULL,
    character_id bigint NOT NULL,
    state text NOT NULL CHECK (state IN ('waiting','nearby','other','unknown','dead')),
    episode uuid,
    first_gamets bigint,
    last_gamets bigint NOT NULL,
    asked_gamets bigint,
    request_id text,
    PRIMARY KEY (playthrough_id, character_id)
);

-- What the game last reported in the player's or an NPC's inventory, for the composer's item search. It does not
-- follow saves; each scan replaces the owner's rows.
CREATE TABLE inventory_items (
    playthrough_id text NOT NULL,
    owner text NOT NULL,
    form_id text NOT NULL,
    name text NOT NULL,
    quantity integer NOT NULL CHECK (quantity > 0),
    scanned_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (playthrough_id, owner, form_id)
);
