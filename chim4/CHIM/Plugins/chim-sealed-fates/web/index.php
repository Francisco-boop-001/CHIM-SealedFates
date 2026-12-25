<?php

/**
 * The Sealed Fates page at /ui/plugin/chim-sealed-fates/web/: the mailbox of the active playthrough and the composer.
 *
 * chim runs this file with $web (PluginWebRequest) and $context (the plugin's context), and puts what it prints inside
 * its page shell. The buttons call the plugin's own routes through web/app.js; opening a letter here is not an NPC
 * reading it.
 */
declare(strict_types=1);

use Chim\Managers\PluginManager\Api\PluginContext;
use Chim\Managers\PluginManager\Api\PluginWebRequest;
use ChimSealedFates\LetterBook;

/** @var PluginWebRequest $web */
/** @var PluginContext $context */

$book = new LetterBook($context);
$playthrough = $context->core()->playthrough();
$letters = $book->list();
$actors = $playthrough === null ? [] : $book->actors();
$h = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$states = [
    'scheduled' => 'In Transit',
    'queued' => 'Waiting To Send',
    'dispatched' => 'With The Courier',
    'delivered' => 'Delivered',
    'read' => 'Read In Conversation',
    'failed' => 'Failed, Nothing Moved',
    'unknown' => 'Outcome Unknown',
];
$origins = [
    'player' => '',
    'autonomy' => 'NPC Reply',
    'offscreen' => 'Offscreen NPC Mail',
    'companion' => 'Companion Check-In',
];
$actions = ['reply' => 'Reply', 'forward' => 'Forward', 'mediate' => 'Mediation Request', 'letter' => 'Letter', 'checkin' => 'Check-In'];
$options = '';
foreach ($actors as $actor) {
    $options .= '<option value="' . $h($actor['key']) . '">' . $h($actor['name']) . ($actor['key'] === 'player' ? ' (you)' : '') . '</option>';
}
?>
<link rel="stylesheet" href="<?= $h($web->baseUrl) ?>style.css">
<section class="sealed-fates" data-api-base="<?= $h($web->apiBase) ?>">
    <p class="sealed-fates__lede">Write a letter under any signature. The actual author and the attachment payer stay private;
        the signature is a claim. Attachments come from the payer's real inventory and are checked in game before they move.</p>
    <p class="sealed-fates__status" role="status" data-status></p>

    <?php if ($playthrough === null): ?>
        <p class="sealed-fates__empty">Load a save in Skyrim first. Letters belong to the playthrough that wrote them.</p>
    <?php else: ?>
    <h2>Inbox And Outbox</h2>
    <div class="sealed-fates__table" tabindex="0" role="region" aria-label="Letters">
        <table>
            <thead><tr><th scope="col">Signed By</th><th scope="col">Recipient</th><th scope="col">Status</th><th scope="col">Actions</th></tr></thead>
            <tbody>
            <?php foreach ($letters as $letter): ?>
                <tr>
                    <td><?= $h($letter['sender_name']) ?>
                        <?php if (($origins[$letter['origin']] ?? '') !== ''): ?>
                            <br><small><?= $h($origins[$letter['origin']]) ?><?= $letter['thread_action'] !== null && $letter['origin'] === 'autonomy' ? ' (' . $h($actions[$letter['thread_action']] ?? $letter['thread_action']) . ')' : '' ?></small>
                        <?php endif; ?>
                    </td>
                    <td><?= $h($letter['recipient_name']) ?></td>
                    <td><?= $h($states[$letter['state']] ?? $letter['state']) ?>
                        <?php if ($letter['reason'] !== null && !in_array($letter['reason'], ['delivered', 'courier'], true)): ?>
                            <small>(<?= $h(str_replace('_', ' ', $letter['reason'])) ?>)</small>
                        <?php endif; ?>
                        <?php if ($letter['closed']): ?><small>Closed; nothing was resent or refunded.</small><?php endif; ?>
                    </td>
                    <td>
                        <details>
                            <summary>Open Letter</summary>
                            <p class="sealed-fates__body"><?= $h($letter['body']) ?></p>
                            <p><small>Written by <?= $h($letter['author_name']) ?>; attachments paid by <?= $h($letter['payer_name']) ?>.</small></p>
                            <?php if ($letter['attachments'] !== []): ?>
                                <ul>
                                <?php foreach ($letter['attachments'] as $item): ?>
                                    <li><?= $h((string) $item['quantity']) ?> × <?= $h(strcasecmp((string) $item['form_id'], LetterBook::GOLD) === 0 ? 'Gold' : (string) $item['form_id']) ?></li>
                                <?php endforeach; ?>
                                </ul>
                                <?php if ($letter['gift']): ?><p><small>Marked as a personal gift.</small></p><?php endif; ?>
                            <?php endif; ?>
                        </details>
                        <?php if (!$letter['closed']): ?>
                            <?php if ($letter['state'] === 'unknown' && $letter['channel'] === 'physical'): ?>
                                <button type="button" data-letter="<?= $h($letter['letter_id']) ?>" data-verb="check">Check Outcome</button>
                            <?php endif; ?>
                            <?php if ($letter['origin'] !== 'player'): ?>
                                <?php if (in_array($letter['state'], ['scheduled', 'queued'], true)): ?>
                                    <button type="button" data-letter="<?= $h($letter['letter_id']) ?>" data-verb="close">Close Without Sending</button>
                                <?php endif; ?>
                            <?php elseif ($letter['state'] === 'queued'): ?>
                                <button type="button" data-letter="<?= $h($letter['letter_id']) ?>" data-verb="dispatch">Dispatch</button>
                            <?php elseif ($letter['state'] === 'failed'): ?>
                                <button type="button" data-letter="<?= $h($letter['letter_id']) ?>" data-verb="retry">Retry</button>
                            <?php endif; ?>
                            <?php if ($letter['origin'] === 'player' && in_array($letter['state'], ['queued', 'dispatched', 'unknown', 'failed'], true)): ?>
                                <button type="button" data-letter="<?= $h($letter['letter_id']) ?>" data-verb="close">Close Without Resending</button>
                            <?php endif; ?>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if ($letters === []): ?>
                <tr><td colspan="4" class="sealed-fates__empty">No letters yet.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>

    <h2>Compose A Letter</h2>
    <form class="sealed-fates__compose" data-compose>
        <input type="hidden" name="request_id" value="<?= $h(LetterBook::newUuid()) ?>">
        <label>Search Names <input type="search" autocomplete="off" data-search></label>
        <div class="sealed-fates__identities">
            <label>Recipient <select name="recipient" required><?= $options ?></select></label>
            <label>Signature (Claimed Sender) <select name="claimed_sender" required><?= $options ?></select></label>
            <label>Actual Author (Private) <select name="author" required><?= $options ?></select></label>
            <label>Attachment Payer (Private) <select name="payer" required><?= $options ?></select></label>
        </div>
        <label>Letter Text <textarea name="body" maxlength="2000" rows="8" required></textarea></label>
        <small>Up to 2,000 characters. The recipient NPC sees the signature and this text, never the author or payer.</small>
        <fieldset>
            <legend>Optional Attachments</legend>
            <label>Gold <input type="number" name="gold" min="0" max="2147483647" value="0"></label>
            <p><small>Pick from what the game last reported in the payer's inventory, or type a form id, such as
                <code>Skyrim.esm|0001A2B3</code> (the game file and the local form id).</small></p>
            <p class="sealed-fates__catalog">
                <button type="button" data-items-refresh>Refresh Items From Game</button>
                <small data-items-status></small>
            </p>
            <datalist id="sealed-fates-items"></datalist>
            <div class="sealed-fates__items">
                <?php for ($i = 1; $i <= 7; $i++): ?>
                    <label>Item <?= $i ?> <input name="item_form" placeholder="Plugin.esp|00000000" autocomplete="off" list="sealed-fates-items"></label>
                    <label>Quantity <input type="number" name="item_quantity" min="0" max="2147483647" value="0"></label>
                <?php endfor; ?>
            </div>
            <label class="sealed-fates__gift"><input type="checkbox" name="gift"> These attachments are a personal gift (you sign, write and pay; an NPC receives).</label>
        </fieldset>
        <button type="submit">Send Letter</button>
    </form>
    <p><small>Delivery, reading and anything an NPC makes of the letter are separate outcomes. An unknown outcome is never sent again by itself.</small></p>
    <?php endif; ?>
</section>
<script src="<?= $h($web->baseUrl) ?>app.js" defer></script>
