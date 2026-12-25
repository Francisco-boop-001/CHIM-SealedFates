# Sealed Fates for CHIM

**PRE-ALPHA, optional port.** This folder is Sealed Fates for CHIM (the new CHIM 4.0.0 Beta,
[Dwemer-Dynamics/CHIM](https://github.com/Dwemer-Dynamics/CHIM)). The CHIM (Legacy) version in `server/` and `game/`
is unchanged and still installs as before. Plugin id `chim-sealed-fates`, plugin API `^1.0.0`.

The courier has changed employers. His working conditions have not improved.

## What it does

- **Compose.** The Sealed Fates page (Server Plugins > **Sealed Fates** > **Open**) writes a letter with four
  identities, as in CHIM (Legacy): the recipient, the signature (claimed sender), the actual author (private) and the
  attachment payer (private). Up to 8 attachments: gold and items. The item fields offer what the game last
  reported in the payer's inventory (see **Item search**), or take a form id (`Skyrim.esm|0001A2B3`). The same
  composer request never makes a second copy.
- **Deliver to an NPC.** CHIM runs the `DeliverLetter` action in game. `ChimSealedFatesChim.psc` checks the recipient
  and every attachment first (alive, playable, not equipped, not a quest item, enough in stock), then moves the
  attachments from the payer to the recipient and checks both counts. `failed` means nothing moved, so **Retry** is
  offered. Any doubt after a move is `unknown` and is never sent again by itself.
- **Deliver to the player.** The letter arrives as a readable note through CHIM's courier. Attachments from a paying
  NPC move first, through the same action.
- **Reading.** When the recipient NPC next speaks, its prompt holds up to three delivered letters, newest unread ones
  first, labelled as claims: the signature and the text, never the author or payer. The first time a letter is shown it
  counts as **Read In Conversation**.
- **Personal gift.** The gift box still works as before (the player signs, writes and pays; an NPC receives). The
  recipient's prompt says the sender called it a personal gift.
- **Close Without Resending.** Stops a letter from being dispatched again. A late game answer can still deliver it;
  the letter then reopens and the recipient reads it like any delivered letter, as in CHIM (Legacy).
- **Check Outcome.** For an **Outcome Unknown** letter, asks the game's delivery journal what happened, read-only, as
  CHIM (Legacy)'s Reconcile did. With JContainers, `DeliverLetter` journals each step in the co-save; **done** settles
  the letter as delivered, **nothing moved** makes it failed (so Retry is safe), anything else keeps it unknown.
  Each check asks about the original delivery, so the player can check again, and a late delivery answer still
  settles the letter. Without JContainers the check answers `journal_unavailable` and nothing changes.
- **Item search.** The game half posts the player's items on every load and after each letter the player pays for;
  **Refresh Items From Game** asks for the chosen payer's items now (the action needs an NPC the game knows: the
  paying NPC, or for the player a party member or an NPC near the player). Playable, not equipped and not quest items,
  up to 250 stacks. The list does not follow saves; the game still checks every attachment before it moves.
- **NPC replies, forwards and mediation** (setting, off by default). Two game hours after an NPC read a letter,
  the next dialogue reply or mail worker run may let it decide once: reply to the claimed sender, forward the letter
  with a cover note, ask a third NPC to mediate (the complete original travels with it), or stay silent. Limits as in
  CHIM (Legacy): one decision per game hour, six game hours per NPC, at most three NPC-written letters in a thread, one
  attempt per letter. The reply travels twelve game hours (one hour when both NPCs stand near the player), then the
  worker sends it physically: `DeliverLetter` for an NPC, a note from that NPC for the player.
- **Offscreen NPC mail** (setting, off by default). A Background Life NPC may start one private text-only letter to
  another NPC from its newest Background Life diary entry (CHIM (Legacy) used its Background Life goal). It arrives
  after the same transit time in the recipient's prompt, labelled as text-only, and that NPC may answer it in turn (at
  most three NPC-written letters in one offscreen thread: the first letter and two replies). No note or item moves.
- **Waiting-companion check-ins** (setting, off by default). The mail worker asks the game about companions it saw in
  the player's party (`ObserveCompanion`, at most four per game hour). After two observed game days of vanilla
  `WaitingForPlayer` while still a teammate, the companion may write one short letter (with CHIM (Legacy)'s claim
  guards), sent by courier after twelve game hours only while the same wait still holds with a fresh sample. Coming
  near the player cancels it.
- **Who takes part.** Only NPCs you choose: an NPC writes, answers or is offered as a contact only while alive, on the
  Background Life roster (its own **Background Life** setting on, off by default) and with its **Send Letters** setting
  not turned off, the same two flags CHIM (Legacy) needed. A letter whose reader cannot answer it then (not on the
  roster, self-signed, no one to write to) uses up its one decision without a model call. Letters the worker writes
  are its own: the page can close them, never dispatch or retry them. One the game cannot deliver now (no game, or an
  NPC the game cannot find) waits a game hour behind the other due letters, so it never holds up the rest.
- **Written evidence.** When an NPC first sees a letter in its prompt, the worker records the context event
  `plugin.chim-sealed-fates.letter_read` (hidden from NPC prompts) and offers the letter through the
  `written_evidence` service: `capability()`, `document()`, `forRecipient()` and `confirmedPlayerGift()` (gift
  affinity). With Mind Poisoning enabled, each exposure is also handed to its `written_evidence` service once. While
  Mind Poisoning is paused, exposures wait and are handed on when it runs again.
- **Saves rewind.** Loading an older save removes letters written after it, puts deliveries after it back to
  **Waiting To Send** (an NPC's letter back to its transit), undoes later reads, exposures and closes (and records
  and hands on again an earlier exposure whose event or Mind Poisoning hand-off came after the save), and forgets
  later decisions and companion samples. Deleting a playthrough deletes its letters.

## How CHIM (Legacy) maps to CHIM

| CHIM (Legacy) | CHIM |
|---|---|
| `server/migrations/001_initial.sql` documents and operations (`plugins.correspondence_*`) | `migrations/0001_create_letters.sql`: `letters` and `action_results` in the plugin's own schema |
| `server/index.php` web dashboard | `web/index.php` page in CHIM's page shell, with `web/app.js` calling the plugin's routes |
| `context_pre.php` `character_bottom` prompt injection | `promptSection('sealed_fates_letters', after: 'character')` |
| `ExtCmdCHIMCorrespondenceBridge_Deliver` through the response log | `game()->runAction()` of `DeliverLetter`, run by `ChimSealedFatesChim.OnChimAction` |
| `correspondence_receipt` intake in `preprocessing.php` | `plugin.action.completed`, matched by the action's request id |
| Restore epochs and native timestamp floors | `save.loaded` rewind of the plugin's own rows |
| Note for the player through AIAgent.esp | `game()->giveLetter()` through CHIM's courier |
| `autonomy_*` (decisions on native dialogue postrequests) | `Correspondent::replyTick()` in the deferred `dialogue.reply.completed` hook and the `mail` worker, with `llm()->chat()` |
| `offscreen-service.php` and `offscreen-worker.php` | The `mail` worker (`workers.mail`, every 60 seconds) |
| `CHIMCorrespondenceCompanion` observer through the Narrator command | The `ObserveCompanion` action, run by the worker |
| `written_evidence_v1` eventlog rows and consumer calls | The `letter_read` event, the `written_evidence` service and Mind Poisoning's `submit()` |
| `correspondenceConfirmedPlayerGiftInTransaction()` | `written_evidence` service `confirmedPlayerGift()` |
| Reconcile and the JContainers journal | The `CheckLetter` action reading a JContainers journal |
| `compose-search.js` item search | The `ScanInventory` action, the load hook and the `inventory` and `items` routes |

Routes, under `/api/v1/plugin/chim-sealed-fates/`: `GET letters`, `POST letters`, `POST letters/{id}/dispatch`,
`retry`, `close` and `check`, `GET items?owner=player|npc:<id>`, `POST items/scan`, and `POST inventory` (the game
only). A browser must send `Content-Type: application/json`, so another web site cannot post a letter
with a plain form.

## Written evidence

For other plugins, such as Mind Poisoning and Sworn & Scorned. A letter becomes evidence when its recipient NPC first
sees it in its prompt (CHIM (Legacy)'s exposure), once per letter. Letters to the player never are.

- **Event.** `plugin.chim-sealed-fates.letter_read`, role `recipient`, fields `document_id` and `claimed_sender`,
  hidden from NPC prompts. Listen with `game.event.recorded`; it needs no `suggests`.
- **Service.** List `"suggests": {"chim-sealed-fates": "^0.1.0-dev"}`, then
  `$context->service('chim-sealed-fates', 'written_evidence')` (null when absent or off):

  | Method | Returns |
  |---|---|
  | `capability()` | `{version: 1, input_type: "written_evidence", source_marker: "written_evidence_v1", recipient_only: true, max_body_codepoints: 2000, event_type}` |
  | `document($documentId)` | One exposed letter, or null (unknown, not exposed, rewound, closed, another playthrough) |
  | `forRecipient($characterId, $limit = 10)` | The NPC's exposed letters, newest first, at most 50 |
  | `confirmedPlayerGift($documentId, $recipientId)` | True only for the player's own declared gift whose attachments really moved |

  A document has `schema_version` 1, `source_marker`, `document_id`, `playthrough_id`, `recipient` and
  `claimed_sender` (`{kind, id, name}`, `id` null for the player), `body`, `attachments` (`{form_id, quantity}`),
  `gift`, `origin` (`player` or `npc`), `channel` (`physical` or `offscreen`), `receipt`, `delivered_gamets`,
  `exposed_gamets` and `event_id`. The real author and payer are never in it. Every method reads the active
  playthrough up to its current game time and never throws for a missing letter.

## Not ported yet / differences

- **A readable note in an NPC's inventory.** The plugin has no ESP, and CHIM's letter notes (`giveLetter()`) go to
  the player only: CHIM shows a note's text from a file it writes for the note's title, which a plugin cannot write.
  A stock note given to an NPC would show the wrong text, so an NPC gets the attachments and reads the letter in its
  prompt. Letters to the player are real notes.
- **Relationship affinity in NPC decisions.** CHIM has no core affinity, so the decision prompts use the NPC's
  personality only. Mind Poisoning's `opinions` service could fill this later.
- **Sworn & Scorned push.** Sworn & Scorned reads letters itself (the `letter_read` event and the service); Sealed
  Fates pushes letters only to Mind Poisoning.
- **CHIM's own wait package** is not read as waiting; only vanilla `WaitingForPlayer` is. Follower frameworks without
  it stay unknown.
- **The artwork** on the page, an in-game page and the optional Department interface.

## Install

No release ZIP has the CHIM build yet, so install it from the `chim4/` folder of this repo (a clone or the source
download). Until a release ships the CHIM build, CHIM's Server Plugins page may offer the latest CHIM (Legacy) release
as an update for Sealed Fates; that ZIP is the CHIM (Legacy) version, so keep using `chim4/`.

1. Compile `chim4/Scripts/Source/ChimSealedFatesChim.psc` with the Papyrus Compiler. Imports: the folder of the
   script, CHIM's `CHIM_API.psc`, powerofthree's Papyrus Extender sources, JContainers sources and the vanilla and
   SKSE sources. Do not ship `CHIM_API.pex`.
2. Make one MO2 mod with `CHIM/Plugins/chim-sealed-fates/` and `Scripts/ChimSealedFatesChim.pex`.
3. Start Skyrim. CHIM uploads and enables the plugin when it connects. Open **Sealed Fates** from
   **Settings > Tools > Server Plugins**.
4. Optional: turn on the autonomous features in the plugin's settings, and put each NPC that may write on the
   Background Life roster (its own **Background Life** setting).

Requirements: CHIM, SKSE, and powerofthree's Papyrus Extender for letters with attachments. No ESP. JContainers is
optional (Check Outcome). The NPC letter features use the **Letter Model** setting (Global: the dialogue connector).
The CHIM (Legacy) Sealed Fates mod is not needed for CHIM, and the two versions keep separate data.

## Testing status

Checked: `pack` with no warnings, a Papyrus compile with 0 errors, and 59 probes on a local CHIM server through the
plugin host (routes, page, prompt sections, evidence event and service, decision parsing, cooldowns, transit, thread
depth, offscreen arrival, Check Outcome results, companion episodes, item catalog, the worker, save rewind), plus 23
probes for the review fixes (repeat Check Outcome, one courier note per answer, Mind Poisoning answers, the evidence
lock, rewind of late events and hand-offs), plus 19 probes for the PR review (owner and action-detail case, the
roster opt-in, the reply window moving past letters that get no decision, undeliverable NPC letters waiting behind
the others, companion sampling past an NPC the game cannot find, and a closed letter reopened by a late delivery).
Not checked: anything in game, any model call (decisions were checked with fixed answers), and a reply decision by an
NPC on the Background Life roster (the test server had none).
