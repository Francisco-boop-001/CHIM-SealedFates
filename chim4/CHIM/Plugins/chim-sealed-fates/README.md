# Sealed Fates for CHIM

**PRE-ALPHA, optional port.** This folder is Sealed Fates for CHIM (the new CHIM 4.0.0 Beta,
[Dwemer-Dynamics/CHIM](https://github.com/Dwemer-Dynamics/CHIM)). The CHIM (Legacy) version in `server/` and `game/`
is unchanged and still installs as before. Plugin id `chim-sealed-fates`, plugin API `^1.0.0`.

The courier has changed employers. His working conditions have not improved.

## What it does

- **Compose.** The Sealed Fates page (Server Plugins > **Sealed Fates** > **Open**) writes a letter with four
  identities, as in CHIM (Legacy): the recipient, the signature (claimed sender), the actual author (private) and the
  attachment payer (private). Up to 8 attachments: gold and items by form id (`Skyrim.esm|0001A2B3`). The same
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
- **Close Without Resending.** Stops a letter from being dispatched again. A late game answer can still deliver it.
- **Saves rewind.** Loading an older save removes letters written after it, puts deliveries after it back to
  **Waiting To Send**, and undoes later reads and closes. Deleting a playthrough deletes its letters.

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

Routes, under `/api/v1/plugin/chim-sealed-fates/`: `GET letters`, `POST letters`, and `POST letters/{id}/dispatch`,
`retry` and `close`. A browser must send `Content-Type: application/json`, so another web site cannot post a letter
with a plain form.

## Not ported yet

- **Autonomous NPC correspondence:** replies, forwards and mediation that NPCs decide on after dialogue, with their
  waits, cooldowns and thread limits.
- **Offscreen NPC mail:** the text-only mail service and its worker.
- **Waiting-companion check-ins** and the `CHIMCorrespondenceCompanion` observer.
- **A readable note in an NPC's inventory.** CHIM has no plugin call that gives an NPC a readable note, so an NPC
  receives the attachments and reads the letter in its prompt. Letters to the player are real notes.
- **Mind Poisoning and Sworn & Scorned hand-off** (`written_evidence_v1` records) and gift affinity. Those are
  CHIM (Legacy) integrations; this port offers no service for them yet.
- **Check Outcome (Reconcile) and the JContainers journal.** CHIM reports each action's result itself, and a late
  result within 10 minutes settles an unknown letter.
- **Item search.** CHIM has no reader for the player's inventory, so items are typed as form ids. The name lists
  hold the player and up to 500 NPCs CHIM knows.
- **The artwork** on the page, and the optional Department interface.

## Install

1. Compile `chim4/Scripts/Source/ChimSealedFatesChim.psc` with the Papyrus Compiler. Imports: the folder of the
   script, CHIM's `CHIM_API.psc`, powerofthree's Papyrus Extender sources and the vanilla and SKSE sources. Do not ship
   `CHIM_API.pex`.
2. Make one MO2 mod with `CHIM/Plugins/chim-sealed-fates/` and `Scripts/ChimSealedFatesChim.pex`.
3. Start Skyrim. CHIM uploads and enables the plugin when it connects. Open **Sealed Fates** from
   **Settings > Tools > Server Plugins**.

Requirements: CHIM, SKSE, and powerofthree's Papyrus Extender for letters with attachments. No ESP, no JContainers.
The CHIM (Legacy) Sealed Fates mod is not needed for CHIM, and the two versions keep separate data.

## Testing status

Checked: `pack` with no warnings, a Papyrus compile with 0 errors, and a local CHIM server (routes, page, the prompt
section, action results and save rewind run through the plugin host). Not checked in game: no physical delivery,
item or gold transfer, courier note or NPC reading has been played.
