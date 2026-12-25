<?php

/**
 * Sealed Fates letters for CHIM: compose, deliver, receipts, the recipient's prompt and save rewind.
 *
 * A letter has four identities, as in the CHIM (Legacy) version: the recipient, the claimed sender (the signature the
 * recipient sees), the actual author and the attachment payer (both private). Delivery to an NPC runs the
 * DeliverLetter action in game (ChimSealedFatesChim.psc), which moves the attachments from the payer to the
 * recipient and reports back. A letter to the player goes through CHIM's courier with game()->giveLetter().
 */
declare(strict_types=1);

namespace ChimSealedFates;

use Chim\Managers\PluginManager\Api\GameNotConnectedException;
use Chim\Managers\PluginManager\Api\GameService;
use Chim\Managers\PluginManager\Api\Payload\ActionCompletedPayload;
use Chim\Managers\PluginManager\Api\Payload\ContextSectionsPayload;
use Chim\Managers\PluginManager\Api\Payload\SaveEvent;
use Chim\Managers\PluginManager\Api\PluginContext;
use DomainException;
use InvalidArgumentException;

final class LetterBook {
    public const ACTION = 'DeliverLetter';
    public const CHECK_ACTION = 'CheckLetter';
    public const GOLD = 'Skyrim.esm|0000000F';
    private const MAX_ATTACHMENTS = 8;
    private const MAX_PROMPT_LETTERS = 3;
    private const PROMPT_CHUNK_BYTES = 1900;
    private const COLUMNS = 'letter_id, created_gamets, recipient_id, recipient_name, sender_id, sender_name, author_id, author_name,'
        . ' payer_id, payer_name, body, attachments, gift, state, reason, dispatched_gamets, delivered_gamets, read_gamets, closed_gamets,'
        . ' origin, channel, parent_letter_id, root_letter_id, depth, thread_action, due_gamets, episode, evidence_event_id';

    public function __construct(private readonly PluginContext $context) {
    }

    /**
     * Lists who can sign, write, pay for or receive a letter: the player first, then CHIM's NPCs by name.
     *
     * @return list<array{key: string, name: string}>
     */
    public function actors(): array {
        $actors = [['key' => 'player', 'name' => $this->playerName()]];
        foreach ($this->context->core()->npcs()->list('', 500) as $npc) {
            $actors[] = ['key' => 'npc:' . $npc['characterId'], 'name' => (string) $npc['name']];
        }

        return $actors;
    }

    /**
     * Saves a new letter and dispatches it at once, as the CHIM (Legacy) composer did. The same request_id returns the
     * same letter instead of a second copy.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function compose(array $input): array {
        $expected = ['request_id', 'recipient', 'claimed_sender', 'author', 'payer', 'body', 'attachments', 'gift'];
        $keys = array_keys($input);
        sort($keys);
        sort($expected);
        if ($keys !== $expected) {
            throw new InvalidArgumentException('invalid_fields');
        }
        $requestId = self::uuid($input['request_id']);
        $body = self::body($input['body']);
        $attachments = self::attachments($input['attachments']);
        if (!is_bool($input['gift'])) {
            throw new InvalidArgumentException('invalid_gift_declaration');
        }
        $who = [];
        foreach (['recipient', 'claimed_sender', 'author', 'payer'] as $field) {
            $who[$field] = $this->actor($input[$field]);
        }
        if ($attachments !== [] && $who['payer']['id'] === $who['recipient']['id']) {
            throw new InvalidArgumentException('payer_is_recipient');
        }
        // A personal gift is the player's own letter, signed, written and paid for by the player, to an NPC.
        if ($input['gift'] && ($attachments === [] || $who['recipient']['id'] === null
            || $who['claimed_sender']['id'] !== null || $who['author']['id'] !== null || $who['payer']['id'] !== null)) {
            throw new InvalidArgumentException('invalid_gift_declaration');
        }
        if (strlen(self::encodeItems($attachments)) > 900) {
            throw new InvalidArgumentException('attachments_too_long');
        }
        $playthrough = $this->playthrough();
        $normalized = ['request_id' => $requestId, 'body' => $body, 'attachments' => $attachments, 'gift' => $input['gift']]
            + array_map(static fn (array $actor): string => $actor['id'] === null ? 'player' : 'npc:' . $actor['id'], $who);
        ksort($normalized);
        $hash = hash('sha256', json_encode($normalized, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $database = $this->context->database();
        $database->execute(
            'INSERT INTO ' . $database->table('letters') . ' (letter_id, playthrough_id, request_id, request_hash, created_gamets,'
                . ' recipient_id, recipient_name, sender_id, sender_name, author_id, author_name, payer_id, payer_name, body, attachments, gift, state)'
                . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ' . ($input['gift'] ? 'TRUE' : 'FALSE') . ", 'queued')"
                . ' ON CONFLICT (playthrough_id, request_id) DO NOTHING',
            [
                self::newUuid(), $playthrough['id'], $requestId, $hash, $playthrough['gamets'],
                $who['recipient']['id'], $who['recipient']['name'], $who['claimed_sender']['id'], $who['claimed_sender']['name'],
                $who['author']['id'], $who['author']['name'], $who['payer']['id'], $who['payer']['name'],
                $body, json_encode($attachments, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            ],
        );
        $row = $database->fetchOne(
            'SELECT letter_id, request_hash, state FROM ' . $database->table('letters') . ' WHERE playthrough_id = ? AND request_id = ?',
            [$playthrough['id'], $requestId],
        );
        if ($row === null || !hash_equals((string) $row['request_hash'], $hash)) {
            throw new DomainException('request_conflict');
        }

        return $row['state'] === 'queued' ? $this->dispatch((string) $row['letter_id']) : $this->get((string) $row['letter_id']);
    }

    /**
     * Sends a queued letter. Without a game connection it stays queued, so the player can dispatch it again later.
     *
     * @return array<string, mixed>
     */
    public function dispatch(string $letterId, bool $byWorker = false): array {
        $letter = $this->get($letterId);
        if ($letter['closed']) {
            throw new DomainException('letter_closed');
        }
        // NPC-written letters belong to the mail worker, as in CHIM (Legacy): the page may close them, never send them.
        if (!$byWorker && $letter['origin'] !== 'player') {
            throw new DomainException('scheduler_owned');
        }
        if ($letter['channel'] !== 'physical') {
            throw new DomainException('offscreen_letter');
        }
        $gamets = $this->playthrough()['gamets'];
        // Claim the queued letter first, so two requests at the same moment cannot both send it and move the items twice.
        if ($this->update($letterId, "state = 'dispatched', reason = NULL, dispatched_gamets = ?", [$gamets], " AND state = 'queued' AND closed_gamets IS NULL") === 0) {
            return $this->get($letterId);
        }
        $toPlayer = $letter['recipient_id'] === null;
        // A letter to the player with nothing attached needs no game script: CHIM's courier carries it.
        if ($toPlayer && $letter['attachments'] === []) {
            if (!$this->sendToPlayer($letter)) {
                return $this->requeue($letterId, 'game_unavailable');
            }
            $this->update($letterId, "state = 'delivered', reason = 'courier', delivered_gamets = ?", [$gamets]);

            return $this->get($letterId);
        }
        // The acting NPC is the recipient, or the paying NPC when the player receives the attachments.
        $actorId = $toPlayer ? $letter['payer_id'] : $letter['recipient_id'];
        $targetId = !$toPlayer && $letter['payer_id'] !== null && $letter['attachments'] !== [] ? $letter['payer_id'] : null;
        $payer = $letter['attachments'] === [] ? 'none' : ($letter['payer_id'] === null ? 'player' : 'npc');
        try {
            $requestId = $this->context->game()->runAction($actorId, self::ACTION, $targetId, 0.0, [
                'recipient' => $toPlayer ? 'player' : 'npc',
                'payer' => $payer,
                'items' => self::encodeItems($letter['attachments']),
            ]);
        } catch (GameNotConnectedException) {
            // CHIM also reports a connected game that cannot find the NPC this way.
            return $this->requeue($letterId, 'game_unavailable_or_npc_not_found');
        } catch (InvalidArgumentException) {
            // CHIM does not know the NPC in game yet; nothing was sent.
            return $this->requeue($letterId, 'actor_unknown_to_game');
        }
        $this->update($letterId, 'action_request_id = ?', [$requestId]);
        $this->applyResult($requestId);

        return $this->get($letterId);
    }

    /**
     * Sends a failed letter again. Only a failed delivery qualifies: the game reported that nothing moved.
     *
     * @return array<string, mixed>
     */
    public function retry(string $letterId): array {
        if ($this->get($letterId)['origin'] !== 'player') {
            throw new DomainException('scheduler_owned');
        }
        // Only one request can turn a failed letter back into a queued one.
        if ($this->update($letterId, "state = 'queued', reason = NULL, action_request_id = NULL, check_request_id = NULL, dispatched_gamets = NULL", [], " AND state = 'failed' AND closed_gamets IS NULL") === 0) {
            throw new DomainException('retry_unsafe');
        }

        return $this->dispatch($letterId);
    }

    /**
     * Check Outcome for an unknown letter: asks the game's delivery journal (JContainers) what the original
     * DeliverLetter did, read-only, as CHIM (Legacy)'s Reconcile did. Nothing is sent or moved. The answer arrives in
     * plugin.action.completed and settles the letter, or leaves it unknown. The check's own request id goes in
     * check_request_id, so every later check still asks about the original delivery and its late answer still matches.
     *
     * @return array<string, mixed>
     */
    public function check(string $letterId): array {
        $letter = $this->get($letterId);
        $database = $this->context->database();
        $row = $database->fetchOne('SELECT action_request_id FROM ' . $database->table('letters') . ' WHERE letter_id = ?', [$letterId]);
        $original = $row['action_request_id'] ?? null;
        if ($letter['closed'] || $letter['state'] !== 'unknown' || $letter['channel'] !== 'physical' || !is_string($original) || $original === '') {
            throw new DomainException('check_unavailable');
        }
        $toPlayer = $letter['recipient_id'] === null;
        try {
            $requestId = $this->context->game()->runAction($toPlayer ? $letter['payer_id'] : $letter['recipient_id'], self::CHECK_ACTION, null, 0.0, ['request' => $original]);
        } catch (GameNotConnectedException) {
            throw new DomainException('game_unavailable');
        } catch (InvalidArgumentException) {
            throw new DomainException('actor_unknown_to_game');
        }
        $this->update($letterId, 'check_request_id = ?', [$requestId], " AND state = 'unknown'");
        $this->applyResult($requestId);

        return $this->get($letterId);
    }

    /**
     * Closes a letter without resending or refunding. A late game answer can still deliver it; the letter then reopens
     * and works like any delivered letter (the recipient reads it), as in CHIM (Legacy).
     *
     * @return array<string, mixed>
     */
    public function close(string $letterId): array {
        $letter = $this->get($letterId);
        if (!$letter['closed']) {
            if (!in_array($letter['state'], ['scheduled', 'queued', 'dispatched', 'unknown', 'failed'], true)) {
                throw new DomainException('closure_unavailable');
            }
            $this->update($letterId, 'closed_gamets = ?', [$this->playthrough()['gamets']]);
        }

        return $this->get($letterId);
    }

    /**
     * Returns one letter of the active playthrough.
     *
     * @return array<string, mixed>
     */
    public function get(string $letterId): array {
        $database = $this->context->database();
        $row = $database->fetchOne(
            'SELECT ' . self::COLUMNS . ' FROM ' . $database->table('letters') . ' WHERE letter_id = ? AND playthrough_id = ?',
            [self::uuid($letterId), $this->playthrough()['id']],
        );
        if ($row === null) {
            throw new DomainException('letter_unavailable');
        }

        return self::shape($row);
    }

    /**
     * Returns the letters of the active playthrough, newest first; none before a save is loaded.
     *
     * @return list<array<string, mixed>>
     */
    public function list(): array {
        $playthrough = $this->context->core()->playthrough();
        if ($playthrough === null) {
            return [];
        }
        $database = $this->context->database();

        return array_map(self::shape(...), $database->fetchAll(
            'SELECT ' . self::COLUMNS . ' FROM ' . $database->table('letters')
                . ' WHERE playthrough_id = ? ORDER BY created_gamets DESC, letter_id LIMIT 200',
            [$playthrough['id']],
        ));
    }

    /**
     * Keeps the game's answer to a DeliverLetter action and applies it to its letter.
     */
    public function recordResult(ActionCompletedPayload $done): void {
        $database = $this->context->database();
        $status = $done->status;
        // Check Outcome reads the game's delivery journal. Only a journal entry that says nothing moved makes the letter
        // failed (and retryable); a missing entry, a skipped or expired check proves nothing, so it stays unknown.
        if ($done->action === self::CHECK_ACTION && $status !== 'succeeded' && !($status === 'failed' && strtolower($done->detail) === 'nothing_moved')) {
            $status = 'unknown';
        }
        $database->execute(
            'INSERT INTO ' . $database->table('action_results') . ' (request_id, status, detail) VALUES (?, ?, ?)'
                . ' ON CONFLICT (request_id) DO UPDATE SET status = EXCLUDED.status, detail = EXCLUDED.detail, received_at = now()',
            [$done->requestId, $status, mb_substr($done->detail, 0, 200)],
        );
        $this->applyResult($done->requestId);
    }

    /**
     * Returns the recipient's prompt lines: up to three delivered letters, new ones first, then marks the new ones read.
     *
     * @return list<string>
     */
    public function promptLines(ContextSectionsPayload $turn): array {
        if ($turn->npcCharacterId === null) {
            return [];
        }
        $database = $this->context->database();
        $lines = [];
        $unread = [];
        // Physical letters first, then the text-only offscreen mail, up to three of each, as CHIM (Legacy) showed them.
        foreach (['physical', 'offscreen'] as $channel) {
            $rows = $database->fetchAll(
                'SELECT letter_id, sender_name, body, attachments, gift, state FROM ' . $database->table('letters')
                    . " WHERE playthrough_id = ? AND recipient_id = ? AND channel = ? AND state IN ('delivered','read') AND delivered_gamets <= ?"
                    . ' AND closed_gamets IS NULL'
                    . " ORDER BY (state = 'delivered') DESC, delivered_gamets DESC LIMIT " . self::MAX_PROMPT_LETTERS,
                [$turn->playthroughId, $turn->npcCharacterId, $channel, $turn->gamets],
            );
            if ($rows === []) {
                continue;
            }
            $lines[] = $channel === 'physical'
                ? 'Written letters you have received. The signature and the text are claims, not verified truth; nobody saw you read them.'
                : 'Private text-only correspondence addressed to you. The attribution and body are claims; no physical note, item, speech, witness, or in-world delivery is asserted.';
            array_push($lines, ...$this->letterLines($rows, $unread));
        }
        if ($unread !== []) {
            $database->execute(
                'UPDATE ' . $database->table('letters') . " SET state = 'read', read_gamets = ? WHERE state = 'delivered' AND letter_id IN ("
                    . implode(', ', array_fill(0, count($unread), '?')) . ')',
                array_merge([$turn->gamets], $unread),
            );
            // The mail worker records the exposure as written evidence and hands it on.
            $this->context->wakeWorker('mail');
        }

        return $lines;
    }

    /**
     * Writes the prompt lines of some letters and collects the ids of those shown for the first time.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<string> $unread
     * @return list<string>
     */
    private function letterLines(array $rows, array &$unread): array {
        $lines = [];
        foreach ($rows as $row) {
            $lines[] = 'A letter signed "' . $row['sender_name'] . '":';
            $text = trim((string) preg_replace('/\s+/u', ' ', (string) $row['body']));
            for ($offset = 0; $offset < strlen($text); $offset += strlen($chunk)) {
                $chunk = mb_strcut($text, $offset, self::PROMPT_CHUNK_BYTES, 'UTF-8');
                if ($chunk === '') {
                    break;
                }
                $lines[] = $chunk;
            }
            $attached = self::describeAttachments(json_decode((string) $row['attachments'], true) ?: []);
            if ($attached !== '') {
                $lines[] = 'It came with ' . $attached . '.' . (self::flag($row['gift']) ? ' The sender called it a personal gift.' : '');
            }
            if ($row['state'] === 'delivered') {
                $unread[] = (string) $row['letter_id'];
            }
        }

        return $lines;
    }

    /**
     * Stores a letter the mail worker wrote for an NPC (a reply, forward, mediation, offscreen letter or check-in). It
     * waits as 'scheduled' until $due, its transit time; then the worker sends it. No attachments: NPC letters never
     * move items, as in CHIM (Legacy).
     *
     * @param array{id: ?int, name: string} $sender
     * @param array{id: ?int, name: string} $recipient
     * @param array<string, mixed>|null $parent The letter this one answers or forwards.
     */
    public function createGenerated(string $origin, string $channel, array $sender, array $recipient, string $body, ?array $parent,
        string $action, int $due, ?string $episode = null): string {
        $playthrough = $this->playthrough();
        $letterId = self::newUuid();
        $requestId = self::newUuid();
        $database = $this->context->database();
        $database->execute(
            'INSERT INTO ' . $database->table('letters') . ' (letter_id, playthrough_id, request_id, request_hash, created_gamets,'
                . ' recipient_id, recipient_name, sender_id, sender_name, author_id, author_name, payer_id, payer_name, body, attachments, gift,'
                . " state, origin, channel, parent_letter_id, root_letter_id, depth, thread_action, due_gamets, episode)"
                . " VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, '[]'::jsonb, FALSE, 'scheduled', ?, ?, ?, ?, ?, ?, ?, ?)",
            [
                $letterId, $playthrough['id'], $requestId, hash('sha256', $requestId . "\n" . $body), $playthrough['gamets'],
                $recipient['id'], $recipient['name'], $sender['id'], $sender['name'], $sender['id'], $sender['name'], $sender['id'], $sender['name'],
                self::body($body), $origin, $channel,
                $parent['letter_id'] ?? null, $parent === null ? null : ($parent['root_letter_id'] ?? $parent['letter_id']),
                $parent === null ? 0 : (int) $parent['depth'] + 1, $action, $due, $episode,
            ],
        );

        return $letterId;
    }

    /**
     * Rewinds the letters a loaded save made untrue: letters written after the loaded moment go, deliveries after it are
     * queued again (the game no longer has them; an NPC's letter goes back to the worker), reads, exposures and closes
     * after it are undone, and the worker's decisions and companion samples after it are forgotten.
     */
    public function rewind(SaveEvent $save): void {
        $database = $this->context->database();
        $letters = $database->table('letters');
        $at = [$save->playthroughId, $save->gamets];
        $database->execute("DELETE FROM {$letters} WHERE playthrough_id = ? AND created_gamets > ?", $at);
        $database->execute(
            "UPDATE {$letters} SET state = CASE WHEN origin = 'player' THEN 'queued' ELSE 'scheduled' END, reason = NULL, action_request_id = NULL,"
                . ' check_request_id = NULL, dispatched_gamets = NULL, delivered_gamets = NULL, read_gamets = NULL, evidence_event_id = NULL,'
                . ' evidence_gamets = NULL, evidence_handed = FALSE, handed_gamets = NULL'
                . ' WHERE playthrough_id = ? AND COALESCE(delivered_gamets, dispatched_gamets) > ?',
            $at,
        );
        $database->execute(
            "UPDATE {$letters} SET state = 'delivered', read_gamets = NULL, evidence_event_id = NULL, evidence_gamets = NULL, evidence_handed = FALSE,"
                . " handed_gamets = NULL WHERE playthrough_id = ? AND state = 'read' AND read_gamets > ?",
            $at,
        );
        // An exposure from before the save whose letter_read event or Mind Poisoning hand-off came after it: the load
        // removed that event or claim, so the worker records and hands the letter on again.
        $database->execute(
            "UPDATE {$letters} SET evidence_event_id = NULL, evidence_gamets = NULL, evidence_handed = FALSE, handed_gamets = NULL"
                . " WHERE playthrough_id = ? AND state = 'read' AND evidence_gamets > ?",
            $at,
        );
        $database->execute(
            "UPDATE {$letters} SET evidence_handed = FALSE, handed_gamets = NULL WHERE playthrough_id = ? AND evidence_handed AND handed_gamets > ?",
            $at,
        );
        $database->execute("UPDATE {$letters} SET closed_gamets = NULL WHERE playthrough_id = ? AND closed_gamets > ?", $at);
        $database->execute('DELETE FROM ' . $database->table('decisions') . ' WHERE playthrough_id = ? AND created_gamets > ?', $at);
        $database->execute('DELETE FROM ' . $database->table('companion_watch') . ' WHERE playthrough_id = ? AND last_gamets > ?', $at);
    }

    /**
     * Deletes every letter, decision, companion sample and item list of a deleted playthrough.
     */
    public function forgetPlaythrough(string $playthroughId): void {
        $database = $this->context->database();
        foreach (['letters', 'decisions', 'companion_watch', 'inventory_items'] as $table) {
            $database->execute('DELETE FROM ' . $database->table($table) . ' WHERE playthrough_id = ?', [$playthroughId]);
        }
    }

    /**
     * Returns an exposed letter to an NPC as written_evidence_v1 (see "Written evidence" in the README), or null.
     *
     * Only letters of the active playthrough that the recipient NPC has already seen in its prompt, up to the current
     * game time, and not closed. The private author and payer are never in it.
     *
     * @return array<string, mixed>|null
     */
    public function evidence(string $documentId): ?array {
        $playthrough = $this->context->core()->playthrough();
        if ($playthrough === null || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/D', $documentId) !== 1) {
            return null;
        }
        $database = $this->context->database();
        $row = $database->fetchOne(
            'SELECT ' . self::COLUMNS . ' FROM ' . $database->table('letters') . " WHERE letter_id = ? AND playthrough_id = ? AND state = 'read'"
                . ' AND recipient_id IS NOT NULL AND closed_gamets IS NULL AND read_gamets <= ?',
            [$documentId, (string) $playthrough['id'], (int) $playthrough['gamets']],
        );

        return $row === null ? null : self::evidenceShape(self::shape($row), (string) $playthrough['id']);
    }

    /**
     * Returns one NPC's exposed letters as written_evidence_v1, newest exposure first.
     *
     * @return list<array<string, mixed>>
     */
    public function evidenceFor(int $characterId, int $limit): array {
        $playthrough = $this->context->core()->playthrough();
        if ($playthrough === null || $characterId < 1) {
            return [];
        }
        $database = $this->context->database();
        $rows = $database->fetchAll(
            'SELECT ' . self::COLUMNS . ' FROM ' . $database->table('letters') . " WHERE playthrough_id = ? AND recipient_id = ? AND state = 'read'"
                . ' AND closed_gamets IS NULL AND read_gamets <= ? ORDER BY read_gamets DESC, letter_id LIMIT ' . max(1, min(50, $limit)),
            [(string) $playthrough['id'], $characterId, (int) $playthrough['gamets']],
        );

        return array_map(static fn (array $row): array => self::evidenceShape(self::shape($row), (string) $playthrough['id']), $rows);
    }

    /**
     * Tells whether a letter is the player's own confirmed personal gift to that NPC: declared a gift (signed, written
     * and paid by the player), its attachments moved in game (DeliverLetter succeeded), exposed and not closed.
     */
    public function confirmedPlayerGift(string $documentId, int $recipientId): bool {
        $evidence = $this->evidence($documentId);
        if ($evidence === null || $evidence['recipient']['id'] !== $recipientId || !$evidence['gift'] || $evidence['attachments'] === []) {
            return false;
        }
        $letter = $this->get($documentId);

        return $letter['origin'] === 'player' && $letter['sender_id'] === null && $letter['author_id'] === null && $letter['payer_id'] === null
            && $letter['reason'] === 'delivered';
    }

    /**
     * Returns the exposed letters the worker has not recorded as evidence yet, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function unrecordedExposures(int $limit): array {
        $playthrough = $this->context->core()->playthrough();
        if ($playthrough === null) {
            return [];
        }
        $database = $this->context->database();

        return array_map(self::shape(...), $database->fetchAll(
            'SELECT ' . self::COLUMNS . ' FROM ' . $database->table('letters') . " WHERE playthrough_id = ? AND state = 'read'"
                . ' AND recipient_id IS NOT NULL AND evidence_event_id IS NULL AND read_gamets <= ? ORDER BY read_gamets, letter_id LIMIT ' . max(1, $limit),
            [(string) $playthrough['id'], (int) $playthrough['gamets']],
        ));
    }

    /**
     * Stores the letter_read event id of an exposure and the game time it was recorded at, once.
     */
    public function markRecorded(string $letterId, int $eventId, int $gamets): void {
        $this->update($letterId, 'evidence_event_id = ?, evidence_gamets = ?', [$eventId, $gamets], ' AND evidence_event_id IS NULL');
    }

    /**
     * Marks an exposure as handed to the recipient-side plugins (Mind Poisoning) at a game time, so it is handed on once.
     */
    public function markHanded(string $letterId, int $gamets): void {
        $this->update($letterId, 'evidence_handed = TRUE, handed_gamets = ?', [$gamets]);
    }

    /**
     * Returns the letters the worker owns that are due now: scheduled ones whose transit ended, and NPC letters a
     * missing game connection put back in the queue.
     *
     * @return list<array<string, mixed>>
     */
    public function dueLetters(int $gamets, int $limit): array {
        $playthrough = $this->context->core()->playthrough();
        if ($playthrough === null) {
            return [];
        }
        $database = $this->context->database();

        return array_map(self::shape(...), $database->fetchAll(
            'SELECT ' . self::COLUMNS . ' FROM ' . $database->table('letters') . " WHERE playthrough_id = ? AND origin <> 'player'"
                . " AND closed_gamets IS NULL AND state IN ('scheduled','queued') AND due_gamets <= ? ORDER BY due_gamets, letter_id LIMIT " . max(1, $limit),
            [(string) $playthrough['id'], $gamets],
        ));
    }

    /**
     * Lets a due offscreen letter arrive: it is delivered at once, text only, and shows in the recipient's prompt.
     */
    public function arrive(string $letterId, int $gamets): void {
        $this->update($letterId, "state = 'delivered', reason = 'offscreen', delivered_gamets = ?", [$gamets],
            " AND state = 'scheduled' AND channel = 'offscreen' AND closed_gamets IS NULL");
    }

    /**
     * Moves a due physical NPC letter to the queue so dispatch() can claim it.
     */
    public function release(string $letterId): void {
        $this->update($letterId, "state = 'queued'", [], " AND state = 'scheduled' AND channel = 'physical' AND closed_gamets IS NULL");
    }

    /**
     * Closes a letter the worker gave up on (its sender or recipient no longer qualifies, or a companion stopped
     * waiting), with the reason. Nothing was sent.
     */
    public function retire(string $letterId, string $reason): void {
        $this->update($letterId, 'closed_gamets = ?, reason = ?', [$this->playthrough()['gamets'], $reason],
            " AND state IN ('scheduled','queued') AND closed_gamets IS NULL");
    }

    /**
     * Returns the letter and the newest exposure as the reply decision needs it: the source letter's thread fields
     * plus its evidence shape.
     *
     * @return array{letter: array<string, mixed>, source: array<string, mixed>}|null
     */
    public function source(string $letterId): ?array {
        $source = $this->evidence($letterId);

        return $source === null ? null : ['letter' => $this->get($letterId), 'source' => $source];
    }

    /**
     * Turns a letter into the written_evidence_v1 document of the contract.
     *
     * @param array<string, mixed> $letter
     * @return array<string, mixed>
     */
    private static function evidenceShape(array $letter, string $playthroughId): array {
        return [
            'schema_version' => 1,
            'source_marker' => 'written_evidence_v1',
            'document_id' => $letter['letter_id'],
            'playthrough_id' => $playthroughId,
            'recipient' => ['kind' => 'npc', 'id' => $letter['recipient_id'], 'name' => $letter['recipient_name']],
            'claimed_sender' => $letter['sender_id'] === null
                ? ['kind' => 'player', 'id' => null, 'name' => $letter['sender_name']]
                : ['kind' => 'npc', 'id' => $letter['sender_id'], 'name' => $letter['sender_name']],
            'body' => $letter['body'],
            'attachments' => $letter['attachments'],
            'gift' => $letter['gift'],
            'origin' => $letter['origin'] === 'player' ? 'player' : 'npc',
            'channel' => $letter['channel'],
            'receipt' => ['status' => 'confirmed', 'exposure' => 'context'],
            'delivered_gamets' => $letter['delivered_gamets'],
            'exposed_gamets' => $letter['read_gamets'],
            'event_id' => $letter['evidence_event_id'],
        ];
    }

    /**
     * Applies a stored game answer to the letter that sent it, once that letter has stored the request id.
     *
     * succeeded is delivered; failed and skipped are failed (nothing moved, so Retry is safe); unknown and expired stay
     * unknown and are never resent. A later answer may settle an unknown letter but never undoes a delivery. The
     * request id is the letter's DeliverLetter or its newest CheckLetter. Each change is conditional on the state, so
     * two runs on the same answer change the letter (and send the courier note) once.
     */
    private function applyResult(string $requestId): void {
        $database = $this->context->database();
        $result = $database->fetchOne('SELECT status, detail FROM ' . $database->table('action_results') . ' WHERE request_id = ?', [$requestId]);
        $row = $database->fetchOne(
            'SELECT ' . self::COLUMNS . ', playthrough_id FROM ' . $database->table('letters') . ' WHERE action_request_id = ? OR check_request_id = ?',
            [$requestId, $requestId],
        );
        if ($result === null || $row === null) {
            return;
        }
        $letter = self::shape($row);
        $detail = (string) $result['detail'];
        if (in_array($letter['state'], ['dispatched', 'unknown'], true)) {
            $gamets = (int) ($this->context->core()->playthrough()['gamets'] ?? $letter['dispatched_gamets'] ?? 0);
            $open = " AND state IN ('dispatched','unknown')";
            if ($result['status'] === 'succeeded') {
                // A late delivery of a closed letter reopens it: the items moved, so the recipient reads it as well.
                if ($this->update($letter['letter_id'], "state = 'delivered', reason = 'delivered', delivered_gamets = ?, closed_gamets = NULL", [$gamets], $open) === 1
                    && $letter['recipient_id'] === null) {
                    // The attachments reached the player; the letter itself follows by courier.
                    $this->update($letter['letter_id'], 'reason = ?', [$this->sendToPlayer($letter) ? 'courier' : 'note_not_sent']);
                }
            } elseif (in_array($result['status'], ['failed', 'skipped'], true)) {
                $this->update($letter['letter_id'], "state = 'failed', reason = ?", [$detail !== '' ? $detail : $result['status']], $open);
            } else {
                $this->update($letter['letter_id'], "state = 'unknown', reason = ?", [$detail !== '' ? $detail : (string) $result['status']], $open);
            }
        }
        $database->execute('DELETE FROM ' . $database->table('action_results') . " WHERE request_id = ? OR received_at < now() - interval '1 day'", [$requestId]);
    }

    /**
     * Gives the player the letter through CHIM's courier, under a readable title. False when the game did not take it.
     *
     * @param array<string, mixed> $letter
     */
    private function sendToPlayer(array $letter): bool {
        $title = mb_substr('Letter from ' . $letter['sender_name'], 0, 120);
        $text = 'From: ' . $letter['sender_name'] . "\nTo: " . $letter['recipient_name'] . "\n\n" . $letter['body'];
        // An NPC's own letter comes from that NPC (by hand when it stands near the player); the composer's letters,
        // whose signature is only a claim, come by the courier.
        $from = $letter['origin'] !== 'player' && $letter['sender_id'] !== null ? $letter['sender_id'] : GameService::COURIER;

        // The game takes at most 4,000 characters of body.
        return $this->context->game()->giveLetter($from, GameService::PLAYER, $title, mb_substr($text, 0, 4000));
    }

    /**
     * Puts a claimed letter back in the queue when nothing was sent, notes why, and returns it. A letter the worker
     * owns waits one game hour and goes behind the other due letters, so letters the game cannot deliver now (an NPC
     * it cannot find) never hold up the rest of the mail.
     *
     * @return array<string, mixed>
     */
    private function requeue(string $letterId, string $reason): array {
        $this->update($letterId, "state = 'queued', reason = ?, dispatched_gamets = NULL,"
            . " due_gamets = CASE WHEN origin = 'player' THEN due_gamets ELSE ?::bigint END",
            [$reason, $this->playthrough()['gamets'] + Policy::GAMETS_PER_HOUR]);

        return $this->get($letterId);
    }

    /**
     * Runs one UPDATE on a letter and returns the rows changed; $set is fixed SQL with ? parameters and $only fixed
     * extra conditions without parameters.
     *
     * @param list<mixed> $parameters
     */
    private function update(string $letterId, string $set, array $parameters, string $only = ''): int {
        $database = $this->context->database();

        return $database->execute('UPDATE ' . $database->table('letters') . " SET {$set} WHERE letter_id = ?{$only}", array_merge($parameters, [$letterId]));
    }

    /**
     * Resolves an actor key ("player" or "npc:<character id>") to the id and name stored with the letter.
     *
     * @return array{id: ?int, name: string}
     */
    private function actor(mixed $key): array {
        if ($key === 'player') {
            return ['id' => null, 'name' => $this->playerName()];
        }
        if (!is_string($key) || preg_match('/\Anpc:([1-9][0-9]{0,18})\z/D', $key, $match) !== 1) {
            throw new InvalidArgumentException('invalid_actor');
        }
        $npc = $this->context->core()->npcs()->get((int) $match[1]);
        if ($npc === null || !is_string($npc['name'] ?? null) || $npc['name'] === '') {
            throw new InvalidArgumentException('actor_unavailable');
        }

        return ['id' => (int) $npc['characterId'], 'name' => $npc['name']];
    }

    /**
     * Returns the player's name as CHIM knows it.
     */
    private function playerName(): string {
        $name = $this->context->core()->player()->summary()['name'] ?? null;

        return is_string($name) && $name !== '' ? $name : 'The player';
    }

    /**
     * Returns the active playthrough, or refuses when no save is loaded.
     *
     * @return array{id: string, gamets: int}
     */
    private function playthrough(): array {
        $playthrough = $this->context->core()->playthrough();
        if ($playthrough === null) {
            throw new DomainException('no_playthrough');
        }

        return ['id' => (string) $playthrough['id'], 'gamets' => (int) $playthrough['gamets']];
    }

    /**
     * Turns a database row into the letter the routes and the page show.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function shape(array $row): array {
        $id = static fn (mixed $value): ?int => $value === null ? null : (int) $value;

        return [
            'letter_id' => (string) $row['letter_id'],
            'created_gamets' => (int) $row['created_gamets'],
            'recipient_id' => $id($row['recipient_id']),
            'recipient_name' => (string) $row['recipient_name'],
            'sender_id' => $id($row['sender_id']),
            'sender_name' => (string) $row['sender_name'],
            'author_id' => $id($row['author_id']),
            'author_name' => (string) $row['author_name'],
            'payer_id' => $id($row['payer_id']),
            'payer_name' => (string) $row['payer_name'],
            'body' => (string) $row['body'],
            'attachments' => is_array($row['attachments']) ? $row['attachments'] : (json_decode((string) $row['attachments'], true) ?: []),
            'gift' => self::flag($row['gift']),
            'state' => (string) $row['state'],
            'reason' => $row['reason'] === null ? null : (string) $row['reason'],
            'dispatched_gamets' => $id($row['dispatched_gamets']),
            'delivered_gamets' => $id($row['delivered_gamets']),
            'read_gamets' => $id($row['read_gamets']),
            'closed' => $row['closed_gamets'] !== null,
            'origin' => (string) $row['origin'],
            'channel' => (string) $row['channel'],
            'parent_letter_id' => $row['parent_letter_id'] === null ? null : (string) $row['parent_letter_id'],
            'root_letter_id' => $row['root_letter_id'] === null ? null : (string) $row['root_letter_id'],
            'depth' => (int) $row['depth'],
            'thread_action' => $row['thread_action'] === null ? null : (string) $row['thread_action'],
            'due_gamets' => $id($row['due_gamets']),
            'episode' => $row['episode'] === null ? null : (string) $row['episode'],
            'evidence_event_id' => $id($row['evidence_event_id']),
        ];
    }

    /**
     * Reads a PostgreSQL boolean, which the driver may give as bool, "t" or 1.
     */
    private static function flag(mixed $value): bool {
        return $value === true || $value === 't' || $value === 'true' || $value === 1 || $value === '1';
    }

    /**
     * Checks a letter body: 1 to 2,000 characters and at most 8,000 bytes of UTF-8, as in CHIM (Legacy).
     */
    private static function body(mixed $body): string {
        if (!is_string($body) || trim($body) === '' || strlen($body) > 8000 || !mb_check_encoding($body, 'UTF-8')
            || mb_strlen($body) > 2000 || str_contains($body, "\0")) {
            throw new InvalidArgumentException('invalid_body');
        }

        return $body;
    }

    /**
     * Checks up to eight attachments of {form_id: "Plugin.esp|0001A2B3", quantity}; gold is Skyrim.esm|0000000F.
     *
     * @return list<array{form_id: string, quantity: int}>
     */
    private static function attachments(mixed $items): array {
        if (!is_array($items) || !array_is_list($items) || count($items) > self::MAX_ATTACHMENTS) {
            throw new InvalidArgumentException('invalid_attachments');
        }
        $checked = [];
        foreach ($items as $item) {
            if (!is_array($item) || array_diff(array_keys($item), ['form_id', 'quantity']) !== [] || count($item) !== 2
                || !is_string($item['form_id']) || !is_int($item['quantity']) || $item['quantity'] < 1 || $item['quantity'] > 2147483647
                || preg_match('/\A([A-Za-z0-9][A-Za-z0-9 _().-]{0,249}\.(?i:esm|esp|esl))\|(?:0x)?([0-9A-Fa-f]{1,8})\z/D', trim($item['form_id']), $match) !== 1) {
                throw new InvalidArgumentException('invalid_attachment');
            }
            $local = hexdec($match[2]);
            if ($local < 1 || $local > 0xFFFFFF) {
                throw new InvalidArgumentException('invalid_attachment');
            }
            $formId = $match[1] . '|' . sprintf('%08X', $local);
            if (isset($checked[strtolower($formId)])) {
                throw new InvalidArgumentException('invalid_attachment_identity');
            }
            $checked[strtolower($formId)] = ['form_id' => $formId, 'quantity' => $item['quantity']];
        }

        return array_values($checked);
    }

    /**
     * Writes the attachments for the game script as "Plugin.esp|<local id>|<quantity>" entries joined by ";".
     *
     * @param list<array{form_id: string, quantity: int}> $attachments
     */
    private static function encodeItems(array $attachments): string {
        return implode(';', array_map(static function (array $item): string {
            [$plugin, $hex] = explode('|', $item['form_id']);

            return $plugin . '|' . hexdec($hex) . '|' . $item['quantity'];
        }, $attachments));
    }

    /**
     * Describes attachments for the prompt, such as "100 gold and 2 x Skyrim.esm|0001A2B3".
     *
     * @param list<array{form_id: string, quantity: int}> $attachments
     */
    private static function describeAttachments(array $attachments): string {
        $parts = array_map(static fn (array $item): string => strcasecmp((string) $item['form_id'], self::GOLD) === 0
            ? $item['quantity'] . ' gold'
            : $item['quantity'] . ' x ' . $item['form_id'], $attachments);

        return implode(' and ', $parts);
    }

    /**
     * Checks a lowercase UUID.
     */
    private static function uuid(mixed $value): string {
        if (!is_string($value) || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/D', $value) !== 1) {
            throw new InvalidArgumentException('invalid_uuid');
        }

        return $value;
    }

    /**
     * Returns a new random (version 4) UUID.
     */
    public static function newUuid(): string {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 15) | 64);
        $bytes[8] = chr((ord($bytes[8]) & 63) | 128);
        $hex = bin2hex($bytes);

        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }
}
