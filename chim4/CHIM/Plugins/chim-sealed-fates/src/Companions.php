<?php

/**
 * Waiting-companion check-ins for CHIM, ported from CHIM (Legacy)'s companion observer.
 *
 * The mail worker asks the game about each companion it saw in the player's party with the ObserveCompanion action
 * (ChimSealedFatesChim.psc), at most four NPCs per game hour, waiting episodes first. The game answers waiting, nearby,
 * other, unknown or dead. Two observed game days of explicit waiting (vanilla WaitingForPlayer while still a teammate)
 * allow one model attempt per episode for one short, attachment-free letter to the player, which travels twelve game
 * hours and goes only while the same wait still holds with a fresh sample. Nearby cancels the episode and its
 * undelivered letter; any other answer ends the episode. A sample gap over three game hours starts a new episode.
 */
declare(strict_types=1);

namespace ChimSealedFates;

use Chim\Managers\PluginManager\Api\GameNotConnectedException;
use Chim\Managers\PluginManager\Api\Payload\ActionCompletedPayload;
use Chim\Managers\PluginManager\Api\PluginContext;
use DomainException;
use InvalidArgumentException;
use LogicException;
use Throwable;

final class Companions {
    public const ACTION = 'ObserveCompanion';
    private const STATES = ['waiting', 'nearby', 'other', 'unknown', 'dead'];
    private const ASKS_PER_HOUR = 4;
    private const WAIT_DAYS_HOURS = 48;
    private const MAX_GAP_HOURS = 3;
    private const TRANSIT_HOURS = 12;

    public function __construct(private readonly PluginContext $context, private readonly LetterBook $letters) {
    }

    /**
     * Asks the game about the companions due for a sample. Returns how many asks went out.
     */
    public function observe(int $now): int {
        if ($this->context->setting('companion_checkins') !== true) {
            return 0;
        }
        $database = $this->context->database();
        $watch = $database->table('companion_watch');
        $playthroughId = (string) $this->context->core()->playthrough()['id'];
        foreach ($this->context->core()->party() as $member) {
            $database->execute(
                "INSERT INTO {$watch} (playthrough_id, character_id, state, last_gamets) VALUES (?, ?, 'unknown', 0) ON CONFLICT DO NOTHING",
                [$playthroughId, (int) $member['characterId']],
            );
        }
        $hourAgo = $now - Policy::GAMETS_PER_HOUR;
        $asked = (int) ($database->fetchOne("SELECT COUNT(*) AS asked FROM {$watch} WHERE playthrough_id = ? AND asked_gamets > ? AND asked_gamets <= ?",
            [$playthroughId, $hourAgo, $now])['asked'] ?? 0);
        $rows = $database->fetchAll(
            "SELECT character_id FROM {$watch} WHERE playthrough_id = ? AND state <> 'dead' AND (asked_gamets IS NULL OR asked_gamets <= ? OR asked_gamets > ?)"
                . " ORDER BY (state = 'waiting') DESC, last_gamets, character_id LIMIT " . max(0, self::ASKS_PER_HOUR - $asked),
            [$playthroughId, $hourAgo, $now],
        );
        $sent = 0;
        foreach ($rows as $row) {
            $id = (int) $row['character_id'];
            try {
                $requestId = $this->context->game()->runAction($id, self::ACTION);
            } catch (GameNotConnectedException | InvalidArgumentException) {
                // No sample, so the wait continuity is not extended. CHIM also reports a connected game that cannot find
                // the NPC as not connected, so the companion counts as asked and the others are still sampled.
                $requestId = null;
            }
            $database->execute("UPDATE {$watch} SET asked_gamets = ?, request_id = ? WHERE playthrough_id = ? AND character_id = ?",
                [$now, $requestId, $playthroughId, $id]);
            $sent += $requestId === null ? 0 : 1;
        }

        return $sent;
    }

    /**
     * Applies the game's answer to one ObserveCompanion action. Runs in plugin.action.completed, so it stays small.
     */
    public function record(ActionCompletedPayload $done): void {
        $database = $this->context->database();
        $watch = $database->table('companion_watch');
        $row = $database->fetchOne("SELECT playthrough_id, character_id, state, episode, last_gamets FROM {$watch} WHERE request_id = ?", [$done->requestId]);
        $playthrough = $this->context->core()->playthrough();
        if ($row === null || $playthrough === null || $row['playthrough_id'] !== (string) $playthrough['id']) {
            return;
        }
        $now = (int) $playthrough['gamets'];
        // A Papyrus literal can arrive in the case another script used first ("Waiting"), so case does not count.
        $detail = strtolower($done->detail);
        $state = $done->status === 'succeeded' && in_array($detail, self::STATES, true) ? $detail : 'unknown';
        $key = [$row['playthrough_id'], (int) $row['character_id']];
        if ($state === 'waiting') {
            $continues = $row['state'] === 'waiting' && $row['episode'] !== null && $now - (int) $row['last_gamets'] <= Policy::hours(self::MAX_GAP_HOURS);
            $database->execute(
                "UPDATE {$watch} SET state = 'waiting', last_gamets = ?, request_id = NULL,"
                    . ' episode = CASE WHEN ?::boolean THEN episode ELSE ?::uuid END, first_gamets = CASE WHEN ?::boolean THEN first_gamets ELSE ? END'
                    . ' WHERE playthrough_id = ? AND character_id = ?',
                array_merge([$now, $continues ? 't' : 'f', LetterBook::newUuid(), $continues ? 't' : 'f', $now], $key),
            );
            if (!$continues && $row['episode'] !== null) {
                $this->retireCheckins($key[1], (string) $row['episode'], 'wait_ended');
            }

            return;
        }
        $database->execute("UPDATE {$watch} SET state = ?, last_gamets = ?, request_id = NULL, episode = NULL, first_gamets = NULL WHERE playthrough_id = ? AND character_id = ?",
            array_merge([$state, $now], $key));
        if ($row['episode'] !== null) {
            $this->retireCheckins($key[1], (string) $row['episode'], $state === 'nearby' ? 'reunited' : 'wait_ended');
        }
    }

    /**
     * Makes at most one check-in decision for a companion that has waited two observed game days. Returns what it did.
     */
    public function checkinTick(Correspondent $mail, int $now): string {
        if ($this->context->setting('companion_checkins') !== true) {
            return 'disabled';
        }
        $database = $this->context->database();
        $rows = $database->fetchAll(
            'SELECT character_id, episode FROM ' . $database->table('companion_watch') . " WHERE playthrough_id = ? AND state = 'waiting'"
                . ' AND episode IS NOT NULL AND first_gamets <= ? AND last_gamets >= ? ORDER BY first_gamets LIMIT 4',
            [(string) $this->context->core()->playthrough()['id'], $now - Policy::hours(self::WAIT_DAYS_HOURS), $now - Policy::hours(self::MAX_GAP_HOURS)],
        );
        foreach ($rows as $row) {
            $id = (int) $row['character_id'];
            $npc = $this->context->core()->npcs()->get($id);
            if ($npc === null || $mail->eligible($id) !== true) {
                continue;
            }
            $decisionId = $mail->claim('checkin', $id, null, (string) $row['episode'], $now);
            if ($decisionId === null) {
                continue;
            }
            $player = (string) ($this->context->core()->player()->summary()['name'] ?? 'The player');
            try {
                $raw = $mail->chat(Policy::checkinMessages((string) $npc['name'], $player, mb_substr((string) ($npc['personality'] ?? ''), 0, 2000)));
            } catch (LogicException) {
                $mail->forget($decisionId);

                return 'model_unavailable_here';
            } catch (Throwable) {
                $mail->finish($decisionId, 'failed', null, null, 'model_error');

                return 'model_error';
            }
            try {
                $decision = Policy::checkinDecision($raw);
                if ($decision['action'] === 'none') {
                    $mail->finish($decisionId, 'silent', 'none', null, 'silence');

                    return 'silence';
                }
                $childId = $this->letters->createGenerated('companion', 'physical', ['id' => $id, 'name' => (string) $npc['name']],
                    ['id' => null, 'name' => $player], $decision['body'], null, 'checkin', $now + Policy::hours(self::TRANSIT_HOURS), (string) $row['episode']);
                $mail->finish($decisionId, 'sent', 'letter', $childId, 'checkin');

                return 'checkin';
            } catch (InvalidArgumentException | DomainException $refused) {
                $mail->finish($decisionId, 'failed', null, null, 'invalid_decision:' . $refused->getMessage());

                return 'invalid_decision';
            }
        }

        return 'no_episode';
    }

    /**
     * Tells whether a due check-in may go: "yes" with a fresh sample of the same wait, "later" while that sample is
     * missing, "no" when the wait ended or changed.
     *
     * @param array<string, mixed> $letter
     */
    public function stillWaiting(array $letter, int $now): string {
        $database = $this->context->database();
        $row = $database->fetchOne('SELECT state, episode, last_gamets FROM ' . $database->table('companion_watch') . ' WHERE playthrough_id = ? AND character_id = ?',
            [(string) $this->context->core()->playthrough()['id'], (int) $letter['sender_id']]);
        if ($row === null || $row['state'] !== 'waiting' || $row['episode'] !== $letter['episode']) {
            return 'no';
        }

        return $now - (int) $row['last_gamets'] <= Policy::hours(self::MAX_GAP_HOURS) ? 'yes' : 'later';
    }

    /**
     * Closes the undelivered check-ins of one ended episode.
     */
    private function retireCheckins(int $characterId, string $episode, string $reason): void {
        $database = $this->context->database();
        foreach ($database->fetchAll('SELECT letter_id FROM ' . $database->table('letters') . " WHERE origin = 'companion' AND sender_id = ? AND episode = ?"
            . " AND state IN ('scheduled','queued') AND closed_gamets IS NULL", [$characterId, $episode]) as $letter) {
            $this->letters->retire((string) $letter['letter_id'], $reason);
        }
    }
}
