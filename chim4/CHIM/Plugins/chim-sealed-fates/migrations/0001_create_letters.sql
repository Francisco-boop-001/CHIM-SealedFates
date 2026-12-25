-- Runs in the plugin's own schema, plugin_chim_sealed_fates, so plain names land there.
-- One row per letter. The signature (claimed sender) is what the recipient sees; the actual author and the
-- attachment payer stay private. A null *_id column means the player.
CREATE TABLE letters (
    letter_id uuid PRIMARY KEY,
    playthrough_id text NOT NULL,
    request_id uuid NOT NULL,
    request_hash text NOT NULL CHECK (request_hash ~ '^[0-9a-f]{64}$'),
    created_gamets bigint NOT NULL,
    recipient_id bigint,
    recipient_name text NOT NULL,
    sender_id bigint,
    sender_name text NOT NULL,
    author_id bigint,
    author_name text NOT NULL,
    payer_id bigint,
    payer_name text NOT NULL,
    body text NOT NULL CHECK (char_length(body) BETWEEN 1 AND 2000),
    attachments jsonb NOT NULL DEFAULT '[]'::jsonb CHECK (jsonb_typeof(attachments) = 'array'),
    gift boolean NOT NULL DEFAULT FALSE,
    state text NOT NULL CHECK (state IN ('queued','dispatched','delivered','read','failed','unknown')),
    reason text,
    action_request_id text UNIQUE,
    dispatched_gamets bigint,
    delivered_gamets bigint,
    read_gamets bigint,
    closed_gamets bigint,
    UNIQUE (playthrough_id, request_id)
);

CREATE INDEX letters_mailbox ON letters (playthrough_id, created_gamets DESC);
CREATE INDEX letters_inbox ON letters (playthrough_id, recipient_id, delivered_gamets DESC) WHERE state IN ('delivered','read');

-- The game's answer to a DeliverLetter action, kept until a letter takes it. The answer can arrive before the
-- dispatch has stored its request id, so it waits here instead of being lost.
CREATE TABLE action_results (
    request_id text PRIMARY KEY,
    status text NOT NULL,
    detail text NOT NULL DEFAULT '',
    received_at timestamptz NOT NULL DEFAULT now()
);
