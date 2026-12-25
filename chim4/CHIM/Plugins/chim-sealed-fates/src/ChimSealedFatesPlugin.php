<?php

/**
 * Sealed Fates for CHIM: the server half of the optional CHIM port of CHIM-SealedFates.
 *
 * It keeps letters in the plugin's own tables, shows a recipient NPC its delivered letters in a prompt section,
 * records how the game ran each DeliverLetter action, rewinds letters when an older save loads, and answers the routes
 * the Sealed Fates page (web/index.php) calls.
 */
declare(strict_types=1);

namespace ChimSealedFates;

use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Managers\PluginManager\Api\Payload\ActionCompletedPayload;
use Chim\Managers\PluginManager\Api\Payload\ApiResponse;
use Chim\Managers\PluginManager\Api\Payload\ContextSectionsPayload;
use Chim\Managers\PluginManager\Api\Payload\PlaythroughDeletedEvent;
use Chim\Managers\PluginManager\Api\Payload\SaveEvent;
use Chim\Managers\PluginManager\Api\PluginInterface;
use Chim\Managers\PluginManager\Api\PluginRegistrar;
use Chim\Managers\PluginManager\Api\PluginRoute;
use DomainException;
use InvalidArgumentException;

final class ChimSealedFatesPlugin implements PluginInterface {
    /**
     * Attaches every handler. register() runs once per PHP process and must not read the database.
     */
    public function register(PluginRegistrar $registrar): void {
        $letters = new LetterBook($registrar->context());

        $registrar->promptSection('sealed_fates_letters', fn (ContextSectionsPayload $turn): array => $letters->promptLines($turn), after: 'character');
        $registrar->filter(Hooks::PLUGIN_ACTION_COMPLETED, static function (ActionCompletedPayload $done) use ($letters): ActionCompletedPayload {
            if ($done->action === LetterBook::ACTION) {
                $letters->recordResult($done);
            }

            return $done;
        });
        $registrar->on(Hooks::SAVE_LOADED, fn (SaveEvent $save) => $letters->rewind($save));
        $registrar->on(Hooks::PLAYTHROUGH_DELETED, fn (PlaythroughDeletedEvent $deleted) => $letters->forgetPlaythrough($deleted->playthroughId));

        $registrar->route('GET', 'letters', fn (PluginRoute $route): ApiResponse => self::answer(fn (): array => ['letters' => $letters->list()]));
        $registrar->route('POST', 'letters', fn (PluginRoute $route): ApiResponse => self::write($route, fn (array $body): array => ['letter' => $letters->compose($body)]));
        foreach (['dispatch', 'retry', 'close'] as $verb) {
            $registrar->route('POST', 'letters/{id}/' . $verb, fn (PluginRoute $route): ApiResponse => self::write(
                $route,
                fn (array $body): array => ['letter' => $letters->{$verb}((string) $route->parameters['id'])],
            ));
        }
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
