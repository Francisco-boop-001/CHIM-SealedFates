<?php

/**
 * The service other plugins read Sealed Fates' letters through, registered as "written_evidence".
 *
 * It replaces CHIM (Legacy)'s written_evidence_v1 eventlog rows and correspondenceConfirmedPlayerGiftInTransaction().
 * The contract is "Written evidence" in the plugin README: methods read the active
 * playthrough only, up to its current game time, and never throw for a missing letter. Keep these methods stable.
 */
declare(strict_types=1);

namespace ChimSealedFates;

use Throwable;

final class WrittenEvidence {
    public function __construct(private readonly LetterBook $letters) {
    }

    /**
     * The service version, 1.
     */
    public function version(): int {
        return 1;
    }

    /**
     * What this producer offers, as CHIM (Legacy)'s capability check expected it.
     *
     * @return array<string, mixed>
     */
    public function capability(): array {
        return [
            'version' => 1,
            'input_type' => 'written_evidence',
            'source_marker' => 'written_evidence_v1',
            'recipient_only' => true,
            'max_body_codepoints' => 2000,
            'event_type' => 'plugin.chim-sealed-fates.letter_read',
        ];
    }

    /**
     * One exposed letter as written_evidence_v1, or null.
     *
     * @return array<string, mixed>|null
     */
    public function document(string $documentId): ?array {
        try {
            return $this->letters->evidence($documentId);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * An NPC's exposed letters, newest exposure first, at most 50.
     *
     * @return list<array<string, mixed>>
     */
    public function forRecipient(int $characterId, int $limit = 10): array {
        try {
            return $this->letters->evidenceFor($characterId, $limit);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * True only for the player's own confirmed personal gift to that NPC (see LetterBook::confirmedPlayerGift()).
     */
    public function confirmedPlayerGift(string $documentId, int $recipientCharacterId): bool {
        try {
            return $this->letters->confirmedPlayerGift($documentId, $recipientCharacterId);
        } catch (Throwable) {
            return false;
        }
    }
}
