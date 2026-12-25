<?php

/**
 * The composer's item search for CHIM: what the game last reported in the player's or an NPC's inventory.
 *
 * CHIM stores no player inventory, so the game half reports it: ChimSealedFatesChim posts the player's items to the
 * plugin's "inventory" route on every load and after each letter the player pays for, and the ScanInventory action
 * (started from the page) posts one payer's items on request. Only the game may post them. The list does not follow
 * saves; each report replaces the owner's rows. The game still checks every attachment before it moves.
 */
declare(strict_types=1);

namespace ChimSealedFates;

use Chim\Managers\PluginManager\Api\GameNotConnectedException;
use Chim\Managers\PluginManager\Api\PluginContext;
use DomainException;
use InvalidArgumentException;

final class Inventory {
    public const ACTION = 'ScanInventory';
    private const MAX_ITEMS = 300;

    public function __construct(private readonly PluginContext $context) {
    }

    /**
     * Returns the owner's last reported items, gold first, then by name.
     *
     * @return array{owner: string, items: list<array{form_id: string, name: string, quantity: int}>, scanned_at: ?string}
     */
    public function items(string $owner): array {
        $owner = self::owner($owner);
        $playthrough = $this->context->core()->playthrough();
        if ($playthrough === null) {
            return ['owner' => $owner, 'items' => [], 'scanned_at' => null];
        }
        $database = $this->context->database();
        $rows = $database->fetchAll(
            'SELECT form_id, name, quantity, scanned_at FROM ' . $database->table('inventory_items') . ' WHERE playthrough_id = ? AND owner = ?'
                . ' ORDER BY (form_id = ?) DESC, lower(name), form_id',
            [(string) $playthrough['id'], $owner, LetterBook::GOLD],
        );

        return [
            'owner' => $owner,
            'items' => array_map(static fn (array $row): array => ['form_id' => (string) $row['form_id'], 'name' => (string) $row['name'], 'quantity' => (int) $row['quantity']], $rows),
            'scanned_at' => $rows === [] ? null : (string) $rows[0]['scanned_at'],
        ];
    }

    /**
     * Asks the game to report one owner's items. The action needs an NPC the game knows to act: the paying NPC itself,
     * or for the player an NPC of the party or one near the player.
     *
     * @return array{requested: bool, request_id?: string}
     */
    public function requestScan(string $owner): array {
        $owner = self::owner($owner);
        $actors = $owner === 'player' ? $this->helpers() : [(int) substr($owner, 4)];
        foreach ($actors as $actorId) {
            try {
                return ['requested' => true, 'request_id' => $this->context->game()->runAction($actorId, self::ACTION, null, 0.0, ['owner' => $owner])];
            } catch (GameNotConnectedException) {
                throw new DomainException('game_unavailable');
            } catch (InvalidArgumentException) {
                continue;
            }
        }
        throw new DomainException($owner === 'player' ? 'no_npc_near_player' : 'actor_unknown_to_game');
    }

    /**
     * Stores a report the game posted: {"owner": "player"|"npc:<id>", "items": [{"form_id", "name", "count"}]}.
     *
     * @param array<string, mixed> $report
     */
    public function store(array $report): int {
        $owner = self::owner($report['owner'] ?? null);
        $items = $report['items'] ?? null;
        if (!is_array($items) || !array_is_list($items) || count($items) > self::MAX_ITEMS) {
            throw new InvalidArgumentException('invalid_items');
        }
        $checked = [];
        foreach ($items as $item) {
            $formId = is_array($item) ? self::formId($item['form_id'] ?? null) : null;
            $name = is_array($item) && is_string($item['name'] ?? null) ? trim($item['name']) : '';
            $count = is_array($item) ? ($item['count'] ?? null) : null;
            if ($formId === null || !is_int($count) || $count < 1) {
                continue;
            }
            $checked[strtolower($formId)] = [$formId, mb_substr($name === '' ? $formId : $name, 0, 128), $count];
        }
        $playthroughId = (string) $this->context->core()->requirePlaythrough()['id'];
        $database = $this->context->database();
        $table = $database->table('inventory_items');
        $database->transactional(static function () use ($database, $table, $playthroughId, $owner, $checked): void {
            $database->execute("DELETE FROM {$table} WHERE playthrough_id = ? AND owner = ?", [$playthroughId, $owner]);
            foreach ($checked as [$formId, $name, $count]) {
                $database->execute("INSERT INTO {$table} (playthrough_id, owner, form_id, name, quantity) VALUES (?, ?, ?, ?, ?)",
                    [$playthroughId, $owner, $formId, $name, $count]);
            }
        });

        return count($checked);
    }

    /**
     * NPCs that can act for a scan of the player's items: the party first, then the NPCs last seen near the player.
     *
     * @return list<int>
     */
    private function helpers(): array {
        $core = $this->context->core();
        $ids = array_column($core->party(), 'characterId');
        foreach ($core->world()->nearbyActors()['actors'] ?? [] as $actor) {
            $ids[] = $actor['characterId'];
        }

        return array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
    }

    /**
     * Checks an owner key: "player" or "npc:<character id>". Case does not count, because a Papyrus literal can reach
     * the route in the case another script used first ("Player").
     */
    private static function owner(mixed $owner): string {
        $owner = is_string($owner) ? strtolower($owner) : null;
        if ($owner === 'player' || ($owner !== null && preg_match('/\Anpc:[1-9][0-9]{0,18}\z/D', $owner) === 1)) {
            return $owner;
        }
        throw new InvalidArgumentException('invalid_owner');
    }

    /**
     * Normalizes "Plugin.esp|<hex local id>" as the composer writes it, or returns null.
     */
    private static function formId(mixed $value): ?string {
        if (!is_string($value) || preg_match('/\A([A-Za-z0-9][A-Za-z0-9 _().-]{0,249}\.(?i:esm|esp|esl))\|(?:0x)?([0-9A-Fa-f]{1,8})\z/D', trim($value), $match) !== 1) {
            return null;
        }
        $local = hexdec($match[2]);

        return $local < 1 || $local > 0xFFFFFF ? null : $match[1] . '|' . sprintf('%08X', $local);
    }
}
