<?php

/**
 * Sealed Fates for CHIM: the server half of the optional CHIM port of CHIM-SealedFates.
 *
 * It keeps letters in the plugin's own tables, shows a recipient NPC its delivered letters in a prompt section,
 * records how the game ran each action, rewinds letters when an older save loads, runs the autonomous correspondence
 * (the mail worker and the deferred dialogue.reply.completed hook), offers the written_evidence service and answers
 * the routes the Sealed Fates page (web/index.php) and the game half call.
 */
declare(strict_types=1);

namespace ChimSealedFates;

use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Managers\PluginManager\Api\Payload\ActionCompletedPayload;
use Chim\Managers\PluginManager\Api\Payload\ApiResponse;
use Chim\Managers\PluginManager\Api\Payload\ContextSectionsPayload;
use Chim\Managers\PluginManager\Api\Payload\DialogueReplyCompletedEvent;
use Chim\Managers\PluginManager\Api\Payload\PlaythroughDeletedEvent;
use Chim\Managers\PluginManager\Api\Payload\SaveEvent;
use Chim\Managers\PluginManager\Api\PluginInterface;
use Chim\Managers\PluginManager\Api\PluginRegistrar;
use Chim\Managers\PluginManager\Api\PluginRoute;
use DomainException;
use InvalidArgumentException;
use Throwable;

final class ChimSealedFatesPlugin implements PluginInterface {
    /**
     * Attaches every handler. register() runs once per PHP process and must not read the database.
     */
    public function register(PluginRegistrar $registrar): void {
        $context = $registrar->context();
        $letters = new LetterBook($context);
        $mail = new Correspondent($context, $letters);
        $companions = new Companions($context, $letters);
        $inventory = new Inventory($context);
        $evidence = new WrittenEvidence($letters);

        $registrar->promptSection('sealed_fates_letters', fn (ContextSectionsPayload $turn): array => $letters->promptLines($turn), after: 'character');
        $registrar->filter(Hooks::PLUGIN_ACTION_COMPLETED, static function (ActionCompletedPayload $done) use ($letters, $companions): ActionCompletedPayload {
            if ($done->action === LetterBook::ACTION || $done->action === LetterBook::CHECK_ACTION) {
                $letters->recordResult($done);
            } elseif ($done->action === Companions::ACTION) {
                $companions->record($done);
            }

            return $done;
        });
        // After a dialogue reply, as CHIM (Legacy) decided after native dialogue: record what the NPC just read and let
        // one NPC answer a letter it read earlier. Deferred, so the model call never holds up the game.
        $registrar->on(Hooks::DIALOGUE_REPLY_COMPLETED, static function (DialogueReplyCompletedEvent $reply) use ($mail, $context): void {
            try {
                $mail->publishEvidence();
                $mail->replyTick();
            } catch (Throwable $error) {
                $context->log(\Chim\Lib\Logger::WARN, 'Sealed Fates could not process letters after a reply: ' . $error->getMessage());
            }
        });
        $registrar->on(Hooks::SAVE_LOADED, fn (SaveEvent $save) => $letters->rewind($save));
        $registrar->on(Hooks::PLAYTHROUGH_DELETED, fn (PlaythroughDeletedEvent $deleted) => $letters->forgetPlaythrough($deleted->playthroughId));
        $registrar->worker(new MailWorker($context, $mail, $companions));
        $registrar->service('written_evidence', $evidence);

        $registrar->route('GET', 'letters', fn (PluginRoute $route): ApiResponse => self::answer(fn (): array => ['letters' => $letters->list()]));
        $registrar->route('POST', 'letters', fn (PluginRoute $route): ApiResponse => self::write($route, fn (array $body): array => ['letter' => $letters->compose($body)]));
        foreach (['dispatch', 'retry', 'close', 'check'] as $verb) {
            $registrar->route('POST', 'letters/{id}/' . $verb, fn (PluginRoute $route): ApiResponse => self::write(
                $route,
                fn (array $body): array => ['letter' => $letters->{$verb}((string) $route->parameters['id'])],
            ));
        }
        $registrar->route('GET', 'items', fn (PluginRoute $route): ApiResponse => self::answer(fn (): array => $inventory->items((string) ($route->query['owner'] ?? 'player'))));
        $registrar->route('POST', 'items/scan', fn (PluginRoute $route): ApiResponse => self::write($route, fn (array $body): array => $inventory->requestScan((string) ($body['owner'] ?? ''))));
        // Only the game half posts inventories (ChimSealedFatesChim.PostInventory).
        $registrar->route('POST', 'inventory', static function (PluginRoute $route) use ($inventory): ApiResponse {
            if (!$route->fromGame()) {
                return new ApiResponse(403, ['error' => 'game_only']);
            }

            return self::answer(fn (): array => ['stored' => $inventory->store($route->json() ?? [])]);
        });
    }

    /**
     * Runs a write route. A browser must send JSON, so another web site cannot post a letter with a plain form;
     * a call the game forwards (an in-game page or CHIM_API.CallRoute) is accepted as it is.
     */
    private static function write(PluginRoute $route, callable $work): ApiResponse {
        $type = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? ''))[0]));
        if (!$route->fromGame() && $type !== 'application/json') {
            return new ApiResponse(415, ['error' => 'json_required']);
        }
        $body = $route->body === '' ? [] : $route->json();
        if ($body === null) {
            return new ApiResponse(400, ['error' => 'invalid_json']);
        }

        return self::answer(fn (): array => $work($body));
    }

    /**
     * Turns the letter book's refusals into 400 and 409 answers with a short error code.
     */
    private static function answer(callable $work): ApiResponse {
        try {
            return new ApiResponse(200, $work());
        } catch (InvalidArgumentException $refused) {
            return new ApiResponse(400, ['error' => $refused->getMessage()]);
        } catch (DomainException $refused) {
            return new ApiResponse(409, ['error' => $refused->getMessage()]);
        }
    }
}
