<?php

/**
 * Sealed Fates' autonomous correspondence for CHIM: written evidence, NPC replies/forwards/mediation, offscreen
 * NPC-to-NPC mail and the sending of every letter an NPC wrote. Ported from CHIM (Legacy)'s autonomy and offscreen
 * services.
 *
 * It runs only in the mail worker and in the deferred dialogue.reply.completed hook, never while the game waits, so it
 * may call the model. The limits are CHIM (Legacy)'s: a reply decision waits two game hours after the NPC read the
 * letter, one model decision per game hour for the playthrough, six game hours per NPC, three NPC-written letters per
 * thread (physical: replies to the player's letter; offscreen: the initiation and two replies), one attempt per source
 * letter, diary entry or waiting episode, and twelve game hours of transit (one hour when both NPCs stand near the
 * player).
 */
declare(strict_types=1);

namespace ChimSealedFates;

use Chim\Lib\Logger;
use Chim\Managers\PluginManager\Api\PluginContext;
use DomainException;
use InvalidArgumentException;
use LogicException;
use Throwable;

final class Correspondent {
    private const REPLY_WAIT_HOURS = 2;
    private const GLOBAL_COOLDOWN_HOURS = 1;
    private const ACTOR_COOLDOWN_HOURS = 6;
    private const TRANSIT_HOURS = 12;
    private const NEAR_TRANSIT_HOURS = 1;
    private const MAX_DEPTH = ['physical' => 3, 'offscreen' => 2];
    private const INITIATE_DIARY_HOURS = 48;
    private const MAX_CONTACTS = 32;
    private const CLAIM_SECONDS = 180;

    public function __construct(private readonly PluginContext $context, private readonly LetterBook $letters) {
    }

    /**
     * Records each newly exposed letter as the event plugin.chim-sealed-fates.letter_read and hands it to Mind
     * Poisoning when that plugin offers its written_evidence service. Returns how many letters it recorded.
     */
    public function publishEvidence(int $limit = 5): int {
        $database = $this->context->database();
        // The worker and the deferred hook may run at once: only the run holding the lock records, so each letter gets
        // one letter_read event. The other run skips (waiting could pass the plugin SQL timeout); the next run takes
        // what is left.
        $recorded = $database->transactional(function () use ($database, $limit): int {
            $locked = $database->fetchOne("SELECT pg_try_advisory_xact_lock(hashtext('chim-sealed-fates:evidence')) AS locked")['locked'] ?? false;
            if (!in_array($locked, [true, 't', 'true', 1, '1'], true)) {
                return 0;
            }
            $recorded = 0;
            foreach ($this->letters->unrecordedExposures($limit) as $letter) {
                $eventId = $this->context->core()->recordEvent('letter_read', [(int) $letter['recipient_id']], ['recipient'], [
                    'document_id' => $letter['letter_id'],
                    'claimed_sender' => mb_substr($letter['sender_name'], 0, 200),
                    'text' => mb_substr($letter['recipient_name'] . ' read a letter signed ' . $letter['sender_name'] . '.', 0, 500),
                ]);
                // The event takes the playthrough's newest game time; save rewind compares against it.
                $this->letters->markRecorded($letter['letter_id'], $eventId, (int) $this->now());
                $recorded++;
            }

            return $recorded;
        });
        $this->handToMindPoisoning($limit);

        return $recorded;
    }

    /**
     * Sends the NPC letters whose transit ended: offscreen mail arrives in the recipient's prompt, physical letters run
     * DeliverLetter or the courier. A waiting-companion check-in goes only while the same wait still holds.
     */
    public function deliverDue(Companions $companions, int $limit = 3): int {
        $now = $this->now();
        if ($now === null) {
            return 0;
        }
        $done = 0;
        foreach ($this->letters->dueLetters($now, $limit) as $letter) {
            if ($letter['channel'] === 'offscreen') {
                $sender = $this->eligible((int) $letter['sender_id']);
                $recipient = $this->eligible((int) $letter['recipient_id']);
                if ($sender === false || $recipient === false) {
                    $this->letters->retire($letter['letter_id'], 'actor_ineligible');
                } elseif ($sender && $recipient) {
                    $this->letters->arrive($letter['letter_id'], $now);
                    $done++;
                }
                continue;
            }
            if ($letter['origin'] === 'companion') {
                $waiting = $companions->stillWaiting($letter, $now);
                if ($waiting === 'no') {
                    $this->letters->retire($letter['letter_id'], 'wait_ended');
                    continue;
                }
                if ($waiting === 'later') {
                    continue;
                }
            }
            if ($letter['recipient_id'] !== null && $this->eligible((int) $letter['recipient_id']) === false && $letter['origin'] !== 'companion') {
                $this->letters->retire($letter['letter_id'], 'actor_ineligible');
                continue;
            }
            $this->letters->release($letter['letter_id']);
            try {
                $this->letters->dispatch($letter['letter_id'], true);
                $done++;
            } catch (DomainException) {
                // Another run claimed it, or it was closed in the meantime.
            }
        }

        return $done;
    }

    /**
     * Makes at most one reply, forward or mediation decision for an NPC that read a letter. Returns what it did.
     */
    public function replyTick(): string {
        if ($this->context->setting('autonomous_replies') !== true) {
            return 'disabled';
        }
        $now = $this->now();
        if ($now === null) {
            return 'no_playthrough';
        }
        $database = $this->context->database();
        $letters = $database->table('letters');
        $rows = $database->fetchAll(
            "SELECT l.letter_id FROM {$letters} l WHERE l.playthrough_id = ? AND l.state = 'read' AND l.recipient_id IS NOT NULL"
                . ' AND l.closed_gamets IS NULL AND l.read_gamets <= ?'
                . " AND l.depth < CASE WHEN l.channel = 'offscreen' THEN ?::integer ELSE ?::integer END"
                . ' AND NOT EXISTS (SELECT 1 FROM ' . $database->table('decisions') . ' d WHERE d.playthrough_id = l.playthrough_id AND d.source_letter_id = l.letter_id)'
                . ' ORDER BY l.read_gamets, l.letter_id LIMIT 10',
            [$this->playthroughId(), $now - Policy::hours(self::REPLY_WAIT_HOURS), self::MAX_DEPTH['offscreen'], self::MAX_DEPTH['physical']],
        );
        foreach ($rows as $row) {
            $found = $this->letters->source((string) $row['letter_id']);
            if ($found === null) {
                continue;
            }
            ['letter' => $letter, 'source' => $source] = $found;
            $selfId = (int) $letter['recipient_id'];
            $eligible = $this->eligible($selfId);
            if ($eligible === null) {
                continue;
            }
            // A letter that cannot get a decision uses up its one attempt without a model call, so it never holds up
            // newer letters in this oldest-first window. It does not count for the cooldowns.
            $self = $eligible ? $this->self($selfId) : null;
            $senderKey = Policy::key($source['claimed_sender']);
            $contacts = $self !== null && $senderKey !== 'npc:' . $selfId ? $this->contacts($selfId, $senderKey, $letter['channel'] === 'physical') : [];
            if ($contacts === []) {
                $this->skip($selfId, $letter['letter_id'], match (true) {
                    !$eligible => 'recipient_ineligible',
                    $self === null => 'recipient_unnamed',
                    $senderKey === 'npc:' . $selfId => 'self_signed',
                    default => 'no_contacts',
                }, $now);
                continue;
            }
            $decisionId = $this->claim('reply', $selfId, $letter['letter_id'], null, $now);
            if ($decisionId === null) {
                return 'cooldown';
            }
            try {
                $raw = $this->chat(Policy::replyMessages($source, $self, $contacts));
            } catch (LogicException) {
                $this->forget($decisionId);

                return 'model_unavailable_here';
            } catch (Throwable) {
                $this->finish($decisionId, 'failed', null, null, 'model_error');

                return 'model_error';
            }
            try {
                $decision = Policy::replyDecision($raw, $source, $contacts);
                if ($decision['action'] === 'none') {
                    $this->finish($decisionId, 'silent', 'none', null, mb_substr($decision['reason'], 0, 160));

                    return 'silence';
                }
                $recipient = $this->actorByKey((string) $decision['recipient'], $contacts);
                $childId = $this->letters->createGenerated('autonomy', $letter['channel'], ['id' => $selfId, 'name' => $self['name']], $recipient,
                    Policy::replyBody($decision, $source), $letter, $decision['action'], $now + $this->transit($selfId, $recipient['id']));
                $this->finish($decisionId, 'sent', $decision['action'], $childId, mb_substr($decision['reason'], 0, 160));

                return $decision['action'];
            } catch (InvalidArgumentException | DomainException $refused) {
                $this->finish($decisionId, 'failed', null, null, 'invalid_decision:' . $refused->getMessage());

                return 'invalid_decision';
            }
        }

        return 'no_source';
    }

    /**
     * Makes at most one offscreen initiation decision: a Background Life NPC may start one private text letter to another
     * NPC from its newest Background Life diary entry. Returns what it did.
     */
    public function initiateTick(): string {
        if ($this->context->setting('offscreen_mail') !== true) {
            return 'disabled';
        }
        $now = $this->now();
        if ($now === null) {
            return 'no_playthrough';
        }
        $database = $this->context->database();
        $seen = [];
        foreach ($this->context->core()->diaries()->recent(null, 20) as $entry) {
            $selfId = $entry['characterId'];
            if (!is_int($selfId) || isset($seen[$selfId]) || $entry['source'] !== 'background_life'
                || $entry['gamets'] < $now - Policy::hours(self::INITIATE_DIARY_HOURS) || trim($entry['text']) === '') {
                continue;
            }
            $seen[$selfId] = true;
            if ($this->eligible($selfId) !== true || ($self = $this->self($selfId)) === null) {
                continue;
            }
            $pending = $database->fetchOne(
                'SELECT 1 AS pending FROM ' . $database->table('letters') . " WHERE playthrough_id = ? AND sender_id = ? AND origin = 'offscreen'"
                    . " AND depth = 0 AND state = 'scheduled' AND closed_gamets IS NULL LIMIT 1",
                [$this->playthroughId(), $selfId],
            );
            $contacts = $pending === null ? $this->contacts($selfId, null, false) : [];
            if ($contacts === []) {
                continue;
            }
            $text = mb_substr(trim($entry['text']), 0, 1000);
            $goal = ['id' => hash('sha256', $text), 'text' => $text];
            $decisionId = $this->claim('initiate', $selfId, null, $goal['id'], $now);
            if ($decisionId === null) {
                continue;
            }
            try {
                $raw = $this->chat(Policy::initiateMessages($self, $goal, $contacts));
            } catch (LogicException) {
                $this->forget($decisionId);

                return 'model_unavailable_here';
            } catch (Throwable) {
                $this->finish($decisionId, 'failed', null, null, 'model_error');

                return 'model_error';
            }
            try {
                $decision = Policy::initiateDecision($raw, $contacts);
                if ($decision['action'] === 'none') {
                    $this->finish($decisionId, 'silent', 'none', null, mb_substr($decision['reason'], 0, 160));

                    return 'silence';
                }
                $recipient = $this->actorByKey((string) $decision['recipient'], $contacts);
                $childId = $this->letters->createGenerated('offscreen', 'offscreen', ['id' => $selfId, 'name' => $self['name']], $recipient,
                    $decision['body'], null, 'letter', $now + $this->transit($selfId, $recipient['id']));
                $this->finish($decisionId, 'sent', 'letter', $childId, mb_substr($decision['reason'], 0, 160));

                return 'letter';
            } catch (InvalidArgumentException | DomainException $refused) {
                $this->finish($decisionId, 'failed', null, null, 'invalid_decision:' . $refused->getMessage());

                return 'invalid_decision';
            }
        }

        return 'no_source';
    }

    /**
     * Claims one model decision, or returns null when a cooldown or an earlier attempt forbids it. The check and the
     * claim run under one lock, so the worker and the deferred hook cannot both decide.
     */
    public function claim(string $kind, int $actorId, ?string $sourceLetterId, ?string $subject, int $now): ?string {
        $database = $this->context->database();
        $decisions = $database->table('decisions');
        $playthroughId = $this->playthroughId();

        return $database->transactional(function () use ($database, $decisions, $playthroughId, $kind, $actorId, $sourceLetterId, $subject, $now): ?string {
            $database->fetchOne("SELECT pg_advisory_xact_lock(hashtext('chim-sealed-fates:decide')) AS locked");
            // A claim whose run died is one spent attempt, as in CHIM (Legacy).
            $database->execute(
                "UPDATE {$decisions} SET status = 'failed', reason = 'claim_timeout' WHERE status = 'claimed' AND claimed_at < now() - interval '"
                    . self::CLAIM_SECONDS . " seconds'",
            );
            $recent = $database->fetchOne(
                "SELECT COUNT(*) FILTER (WHERE created_gamets > ?) AS global, COUNT(*) FILTER (WHERE actor_id = ? AND created_gamets > ?) AS actor"
                    . " FROM {$decisions} WHERE playthrough_id = ? AND created_gamets <= ? AND status <> 'stale'",
                [$now - Policy::hours(self::GLOBAL_COOLDOWN_HOURS), $actorId, $now - Policy::hours(self::ACTOR_COOLDOWN_HOURS), $playthroughId, $now],
            );
            if ((int) ($recent['global'] ?? 0) > 0 || (int) ($recent['actor'] ?? 0) > 0) {
                return null;
            }
            $decisionId = LetterBook::newUuid();
            $inserted = $database->execute(
                "INSERT INTO {$decisions} (decision_id, playthrough_id, kind, actor_id, source_letter_id, subject, status, created_gamets)"
                    . " VALUES (?, ?, ?, ?, ?, ?, 'claimed', ?) ON CONFLICT DO NOTHING",
                [$decisionId, $playthroughId, $kind, $actorId, $sourceLetterId, $subject, $now],
            );

            return $inserted === 1 ? $decisionId : null;
        });
    }

    /**
     * Records that a read letter gets no reply decision (status stale), so the reply window moves past it.
     */
    private function skip(int $actorId, string $letterId, string $reason, int $now): void {
        $database = $this->context->database();
        $database->execute(
            'INSERT INTO ' . $database->table('decisions') . ' (decision_id, playthrough_id, kind, actor_id, source_letter_id, status, reason, created_gamets)'
                . " VALUES (?, ?, 'reply', ?, ?, 'stale', ?, ?) ON CONFLICT DO NOTHING",
            [LetterBook::newUuid(), $this->playthroughId(), $actorId, $letterId, $reason, $now],
        );
    }

    /**
     * Ends a claimed decision with its outcome.
     */
    public function finish(string $decisionId, string $status, ?string $action, ?string $childId, string $reason): void {
        $database = $this->context->database();
        $database->execute(
            'UPDATE ' . $database->table('decisions') . " SET status = ?, action = ?, child_letter_id = ?, reason = ? WHERE decision_id = ? AND status = 'claimed'",
            [$status, $action, $childId, mb_substr($reason, 0, 200), $decisionId],
        );
    }

    /**
     * Drops a claim that never reached the model, so the source stays eligible.
     */
    public function forget(string $decisionId): void {
        $database = $this->context->database();
        $database->execute('DELETE FROM ' . $database->table('decisions') . " WHERE decision_id = ? AND status = 'claimed'", [$decisionId]);
    }

    /**
     * Asks the letter model (the Letter Model setting, or the Global dialogue connector) for one JSON answer.
     *
     * @param list<array{role: string, content: string}> $messages
     */
    public function chat(array $messages): string {
        return $this->context->llm()->chat($messages, 'letter_connector', ['max_tokens' => 900, 'temperature' => 0.7, 'json' => true]);
    }

    /**
     * Tells whether an NPC may take part in autonomous correspondence: alive, on the Background Life roster by its own
     * setting (an explicit opt-in, off by default) and its Send Letters setting not turned off. CHIM (Legacy) needed the
     * same two flags. Null when that cannot be read now, which defers instead of refusing, as in CHIM (Legacy).
     */
    public function eligible(int $characterId): ?bool {
        if ($characterId < 1) {
            return false;
        }
        try {
            $npc = $this->context->core()->npcs()->get($characterId);
            if ($npc === null || ($npc['isDead'] ?? false) === true) {
                return false;
            }

            $config = $this->context->core()->config();

            return $config->getFor('npc', $characterId, 'bgl.enabled')['effective'] === true
                && $config->getFor('npc', $characterId, 'bgl.letters')['effective'] !== false;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The game time of the active playthrough, or null with no save loaded.
     */
    public function now(): ?int {
        $playthrough = $this->context->core()->playthrough();

        return $playthrough === null ? null : (int) $playthrough['gamets'];
    }

    /**
     * Hands recorded exposures to Mind Poisoning's written_evidence service (version 1), once each.
     * Without that plugin, or while it is paused, the letters wait, so turning it on later still judges the recent ones.
     * Any other answer (queued, a repeat's own status, or a permanent invalid) counts as handed, so a letter Mind
     * Poisoning will never take cannot block the ones after it.
     */
    private function handToMindPoisoning(int $limit): void {
        try {
            $judge = $this->context->service('mind-poisoning', 'written_evidence');
        } catch (Throwable) {
            return;
        }
        if ($judge === null || !method_exists($judge, 'version') || $judge->version() !== 1 || !method_exists($judge, 'submit')) {
            return;
        }
        $database = $this->context->database();
        $playthroughId = $this->playthroughId();
        $rows = $database->fetchAll(
            'SELECT letter_id FROM ' . $database->table('letters') . " WHERE playthrough_id = ? AND state = 'read' AND evidence_event_id IS NOT NULL"
                . ' AND NOT evidence_handed AND closed_gamets IS NULL ORDER BY read_gamets LIMIT ' . max(1, $limit),
            [$playthroughId],
        );
        foreach ($rows as $row) {
            $document = $this->letters->evidence((string) $row['letter_id']);
            if ($document === null || $document['event_id'] === null) {
                continue;
            }
            try {
                $answer = $judge->submit(self::envelope($document, fn (string $formId): string => $this->itemName($playthroughId, $formId)));
                $later = is_array($answer) && in_array([$answer['status'] ?? null, $answer['reason'] ?? null], [['skipped', 'plugin_paused'], ['invalid', 'scope_stale']], true);
                if ($later) {
                    // Paused, or another save loaded meanwhile: the next run hands it again.
                    return;
                }
                $this->letters->markHanded((string) $row['letter_id'], (int) $this->now());
            } catch (Throwable $error) {
                $this->context->log(Logger::WARN, 'Mind Poisoning did not take written evidence: ' . $error->getMessage());

                return;
            }
        }
    }

    /**
     * Turns a written_evidence_v1 document into Mind Poisoning's written_evidence submit() envelope (its service version 1): the
     * claimed sender as player or npc, the attachments as {form_id, quantity, name}.
     *
     * @param array<string, mixed> $document
     * @param callable(string): string $itemName
     * @return array<string, mixed>
     */
    public static function envelope(array $document, callable $itemName): array {
        return [
            'schema' => 'written_evidence_v1',
            'document_id' => $document['document_id'],
            'playthrough_id' => $document['playthrough_id'],
            'event_id' => (int) $document['event_id'],
            'recipient_id' => (int) $document['recipient']['id'],
            'sender' => $document['claimed_sender']['kind'] === 'player'
                ? ['kind' => 'player']
                : ['kind' => 'npc', 'id' => (int) $document['claimed_sender']['id']],
            'body' => $document['body'],
            'attachments' => array_map(static fn (array $item): array => [
                'form_id' => $item['form_id'], 'quantity' => min(1000000, (int) $item['quantity']), 'name' => $itemName($item['form_id']),
            ], $document['attachments']),
        ];
    }

    /**
     * An item's name as the item catalog last saw it, "Gold" for gold, or its form id.
     */
    private function itemName(string $playthroughId, string $formId): string {
        if (strcasecmp($formId, LetterBook::GOLD) === 0) {
            return 'Gold';
        }
        $database = $this->context->database();
        $row = $database->fetchOne('SELECT name FROM ' . $database->table('inventory_items') . ' WHERE playthrough_id = ? AND form_id = ? LIMIT 1', [$playthroughId, $formId]);

        return mb_substr($row === null ? $formId : (string) $row['name'], 0, 128);
    }

    /**
     * The deciding NPC as the prompts describe it.
     *
     * @return array{key: string, name: string, personality: string}|null
     */
    private function self(int $characterId): ?array {
        $npc = $this->context->core()->npcs()->get($characterId);
        if ($npc === null || !is_string($npc['name'] ?? null) || $npc['name'] === '') {
            return null;
        }

        return ['key' => 'npc:' . $characterId, 'name' => $npc['name'], 'personality' => mb_substr((string) ($npc['personality'] ?? ''), 0, 2000)];
    }

    /**
     * Who an NPC may write to: the claimed sender first (when it qualifies), then the NPCs it has letters with, its
     * party, NPCs it spoke with and Background Life NPCs, each alive with Send Letters on and with a unique name. At most
     * 32. The player is a contact only for a physical reply to the player's own letter.
     *
     * @return list<array{key: string, name: string}>
     */
    private function contacts(int $selfId, ?string $senderKey, bool $allowPlayer): array {
        $core = $this->context->core();
        $selfName = mb_strtolower((string) ($core->npcs()->get($selfId)['name'] ?? ''), 'UTF-8');
        $contacts = [];
        $names = [$selfName => true];
        if ($senderKey === 'player' && $allowPlayer) {
            $name = (string) ($core->player()->summary()['name'] ?? 'The player');
            $contacts[] = ['key' => 'player', 'name' => $name];
            $names[mb_strtolower($name, 'UTF-8')] = true;
        }
        $ids = [];
        if ($senderKey !== null && str_starts_with($senderKey, 'npc:')) {
            $ids[] = (int) substr($senderKey, 4);
        }
        $database = $this->context->database();
        foreach ($database->fetchAll(
            'SELECT sender_id, recipient_id FROM ' . $database->table('letters') . ' WHERE playthrough_id = ? AND (sender_id = ? OR recipient_id = ?)'
                . ' ORDER BY created_gamets DESC LIMIT 32',
            [$this->playthroughId(), $selfId, $selfId],
        ) as $row) {
            array_push($ids, (int) $row['sender_id'], (int) $row['recipient_id']);
        }
        foreach ($core->party() as $member) {
            $ids[] = (int) $member['characterId'];
        }
        foreach ($core->speech()->recent($selfId, 30) as $line) {
            if (is_int($line['speaker'])) {
                $ids[] = $line['speaker'];
            }
        }
        foreach ($core->diaries()->recent(null, 20) as $entry) {
            if (is_int($entry['characterId']) && $entry['source'] === 'background_life') {
                $ids[] = $entry['characterId'];
            }
        }
        foreach (array_unique($ids) as $id) {
            if ($id < 1 || $id === $selfId || count($contacts) >= self::MAX_CONTACTS || $this->eligible($id) !== true) {
                continue;
            }
            $name = (string) ($core->npcs()->get($id)['name'] ?? '');
            $folded = mb_strtolower($name, 'UTF-8');
            if ($name === '' || isset($names[$folded])) {
                continue;
            }
            $names[$folded] = true;
            $contacts[] = ['key' => 'npc:' . $id, 'name' => $name];
        }
        // A reply needs its addressee: without the claimed sender only forwards and mediation stay possible.
        return $contacts;
    }

    /**
     * Turns a checked recipient key into the id and name stored with the letter.
     *
     * @param list<array{key: string, name: string}> $contacts
     * @return array{id: ?int, name: string}
     */
    private function actorByKey(string $key, array $contacts): array {
        foreach ($contacts as $contact) {
            if ($contact['key'] === $key) {
                return ['id' => $key === 'player' ? null : (int) substr($key, 4), 'name' => $contact['name']];
            }
        }
        throw new InvalidArgumentException('recipient_not_contact');
    }

    /**
     * Transit time: one game hour when both NPCs stand near the player now, twelve otherwise (CHIM (Legacy) used the
     * NPCs' locations, which a plugin cannot read here).
     */
    private function transit(int $senderId, ?int $recipientId): int {
        $near = array_column($this->context->core()->world()->nearbyActors()['actors'] ?? [], 'characterId');
        $close = $recipientId !== null && in_array($senderId, $near, true) && in_array($recipientId, $near, true);

        return Policy::hours($close ? self::NEAR_TRANSIT_HOURS : self::TRANSIT_HOURS);
    }

    /**
     * The active playthrough's id.
     */
    private function playthroughId(): string {
        return (string) ($this->context->core()->playthrough()['id'] ?? '');
    }
}
