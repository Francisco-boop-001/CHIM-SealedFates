Scriptname ChimSealedFatesChim Hidden
{Game half of the optional CHIM port of Sealed Fates. chim.dll calls OnChimAction for the plugin's actions
(plugin.json actions.*.game.script) and OnChimGameLoaded after each load (plugin.json load_script). Every function
is global, so it needs no ESP or quest. The CHIM (Legacy) bridge CHIMCorrespondenceBridge stays as it was; this
script does not use it. JContainers is optional: with it, DeliverLetter keeps a delivery journal that CheckLetter
reads (Check Outcome).}


; Runs one action: DeliverLetter, CheckLetter, ObserveCompanion or ScanInventory.
Function OnChimAction(String requestId, String asAction, Actor akActor, ObjectReference akTarget, Float value, String argsJson) Global
    If asAction == "DeliverLetter"
        Deliver(requestId, akActor, akTarget, argsJson)
    ElseIf asAction == "CheckLetter"
        CheckJournal(requestId, CHIM_API.GetArgString(argsJson, "request"))
    ElseIf asAction == "ObserveCompanion"
        CHIM_API.CompleteRequest(requestId, "succeeded", CompanionState(akActor))
    ElseIf asAction == "ScanInventory"
        String owner = CHIM_API.GetArgString(argsJson, "owner")
        Actor who = akActor
        If owner == "player"
            who = Game.GetPlayer()
        EndIf
        If who && PostInventory(who, owner, "scan-" + requestId)
            CHIM_API.CompleteRequest(requestId, "succeeded", "posted")
        Else
            CHIM_API.CompleteRequest(requestId, "failed", "not_posted")
        EndIf
    Else
        CHIM_API.CompleteRequest(requestId, "skipped", "unknown_action")
    EndIf
EndFunction

; After each load, tells the server what the player carries, for the composer's item search.
Function OnChimGameLoaded() Global
    PostInventory(Game.GetPlayer(), "player", "load")
EndFunction

; Delivers one letter: checks the recipient and every attachment, then moves the attachments from the payer to the
; recipient. "failed" means nothing moved, so the server lets the player retry; any doubt after a move is "unknown",
; which the server never retries. argsJson: {"recipient": "npc"|"player", "payer": "player"|"npc"|"none",
; "items": "Plugin.esp|<local id>|<quantity>;..."}. akActor is the recipient NPC, or the paying NPC when the player
; receives the attachments; akTarget is the paying NPC when an NPC pays an NPC.
Function Deliver(String requestId, Actor akActor, ObjectReference akTarget, String argsJson) Global
    Actor player = Game.GetPlayer()
    String payerKind = CHIM_API.GetArgString(argsJson, "payer")
    Actor recipient = akActor
    Actor payer = None
    If CHIM_API.GetArgString(argsJson, "recipient") == "player"
        recipient = player
        payer = akActor
    ElseIf payerKind == "player"
        payer = player
    ElseIf payerKind == "npc"
        payer = akTarget as Actor
    EndIf
    String items = CHIM_API.GetArgString(argsJson, "items")
    String reason = Preflight(recipient, payer, items)
    If reason != ""
        Journal(requestId, "none")
        CHIM_API.CompleteRequest(requestId, "failed", reason)
        Return
    EndIf
    If items == ""
        Journal(requestId, "done")
        CHIM_API.CompleteRequest(requestId, "succeeded", "delivered")
        Return
    EndIf
    Journal(requestId, "started")
    String[] entries = StringUtil.Split(items, ";")
    Int i = 0
    While i < entries.Length
        String[] parts = StringUtil.Split(entries[i], "|")
        Form item = Game.GetFormFromFile(parts[1] as Int, parts[0])
        Int requested = parts[2] as Int
        Int beforeSource = payer.GetItemCount(item)
        Int beforeRecipient = recipient.GetItemCount(item)
        ; Checked again before each move: an earlier move may have taken time, and the inventories may have changed.
        If !item || beforeSource < requested || payer.IsEquipped(item) || recipient.IsDead() || payer.IsDead()
            If i == 0
                Journal(requestId, "none")
                CHIM_API.CompleteRequest(requestId, "failed", "inventory_changed")
            Else
                CHIM_API.CompleteRequest(requestId, "unknown", "inventory_changed")
            EndIf
            Return
        EndIf
        payer.RemoveItem(item, requested, true, recipient)
        Journal(requestId, "moved_" + (i + 1))
        If beforeSource - payer.GetItemCount(item) != requested || recipient.GetItemCount(item) - beforeRecipient != requested
            CHIM_API.CompleteRequest(requestId, "unknown", "transfer_mismatch")
            Return
        EndIf
        i += 1
    EndWhile
    Journal(requestId, "done")
    CHIM_API.CompleteRequest(requestId, "succeeded", "delivered")
    If payer == player
        PostInventory(player, "player", "paid-" + requestId)
    EndIf
EndFunction

; Returns "" when the letter can be delivered, or the reason it cannot. Nothing moves here.
String Function Preflight(Actor recipient, Actor payer, String items) Global
    If !recipient || recipient.IsDead() || recipient.IsDisabled() || recipient.IsDeleted()
        Return "actor_unavailable"
    EndIf
    If items == ""
        Return ""
    EndIf
    If !payer || payer == recipient
        Return "invalid_actor"
    EndIf
    If payer.IsDead() || payer.IsDisabled() || payer.IsDeleted()
        Return "actor_unavailable"
    EndIf
    ; Quest items stay with the payer. The check needs powerofthree's Papyrus Extender, as in CHIM (Legacy).
    Int[] extenderVersion = PO3_SKSEFunctions.GetPapyrusExtenderVersion()
    If extenderVersion.Length < 3
        Return "papyrus_extender_unavailable"
    EndIf
    Form[] questItems = PO3_SKSEFunctions.GetQuestItems(payer)
    String[] entries = StringUtil.Split(items, ";")
    If entries.Length > 8
        Return "invalid_item"
    EndIf
    Int i = 0
    While i < entries.Length
        String[] parts = StringUtil.Split(entries[i], "|")
        If parts.Length != 3 || (parts[1] as Int) < 1 || (parts[2] as Int) < 1
            Return "invalid_item"
        EndIf
        Form item = Game.GetFormFromFile(parts[1] as Int, parts[0])
        If !item || !item.IsPlayable()
            Return "invalid_item"
        EndIf
        If payer.IsEquipped(item) || questItems.Find(item) >= 0
            Return "protected_item"
        EndIf
        Int requested = parts[2] as Int
        If payer.GetItemCount(item) < requested
            Return "insufficient_inventory"
        EndIf
        If recipient.GetItemCount(item) > 2147483647 - requested
            Return "inventory_overflow"
        EndIf
        i += 1
    EndWhile
    Return ""
EndFunction

; Writes one step of a delivery to the JContainers journal (saved in the co-save, so it follows saves). Without
; JContainers nothing is written and Check Outcome answers journal_unavailable.
Function Journal(String requestId, String stepName) Global
    If !JContainers.isInstalled()
        Return
    EndIf
    Int entries = JDB.solveObj(".chimSealedFates")
    If entries == 0
        entries = JMap.object()
        JDB.setObj("chimSealedFates", entries)
    EndIf
    JMap.setStr(entries, requestId, stepName)
EndFunction

; Check Outcome: reports what the journal says the original delivery did. Read-only; nothing moves. "done" is
; succeeded, "none" is failed with nothing_moved, anything else stays unknown.
Function CheckJournal(String requestId, String original) Global
    If !JContainers.isInstalled()
        CHIM_API.CompleteRequest(requestId, "unknown", "journal_unavailable")
        Return
    EndIf
    Int entries = JDB.solveObj(".chimSealedFates")
    String stepName = ""
    If entries != 0 && original != ""
        stepName = JMap.getStr(entries, original)
    EndIf
    If stepName == "done"
        CHIM_API.CompleteRequest(requestId, "succeeded", "delivered")
    ElseIf stepName == "none"
        CHIM_API.CompleteRequest(requestId, "failed", "nothing_moved")
    ElseIf stepName == ""
        CHIM_API.CompleteRequest(requestId, "unknown", "no_journal_entry")
    Else
        CHIM_API.CompleteRequest(requestId, "unknown", "partial_" + stepName)
    EndIf
EndFunction

; A companion's sampled state: dead, other (no longer a teammate, or a teammate not waiting), nearby (loaded in the
; player's cell within 1,024 units), waiting (vanilla WaitingForPlayer) or unknown.
String Function CompanionState(Actor npc) Global
    If !npc
        Return "unknown"
    EndIf
    If npc.IsDead()
        Return "dead"
    EndIf
    If !npc.IsPlayerTeammate()
        Return "other"
    EndIf
    Actor player = Game.GetPlayer()
    If npc.Is3DLoaded() && npc.GetParentCell() == player.GetParentCell() && npc.GetDistance(player) <= 1024.0
        Return "nearby"
    EndIf
    If npc.GetActorValue("WaitingForPlayer") > 0.0
        Return "waiting"
    EndIf
    Return "other"
EndFunction

; Posts up to 250 sendable stacks of one inventory to the plugin's "inventory" route: playable, not equipped and not
; quest items. owner is "player" or "npc:<character id>". True when the call went out.
Bool Function PostInventory(Actor who, String owner, String token) Global
    If !who || owner == ""
        Return False
    EndIf
    Form[] questItems
    Int[] extenderVersion = PO3_SKSEFunctions.GetPapyrusExtenderVersion()
    If extenderVersion.Length >= 3
        questItems = PO3_SKSEFunctions.GetQuestItems(who)
    EndIf
    String items = ""
    Int listed = 0
    Int total = who.GetNumItems()
    Int i = 0
    While i < total && listed < 250
        Form item = who.GetNthForm(i)
        If item && item.IsPlayable() && !who.IsEquipped(item) && (!questItems || questItems.Find(item) < 0)
            Int count = who.GetItemCount(item)
            String itemKey = FormKey(item)
            If count > 0 && itemKey != ""
                If listed > 0
                    items += ","
                EndIf
                items += "{\"form_id\":\"" + itemKey + "\",\"name\":\"" + Escape(item.GetName()) + "\",\"count\":" + count + "}"
                listed += 1
            EndIf
        EndIf
        i += 1
    EndWhile
    Return CHIM_API.CallRoute("chim-sealed-fates", "POST", "inventory", "", "{\"owner\":\"" + owner + "\",\"items\":[" + items + "]}", token)
EndFunction

; "Plugin.esp|0001A2B3" for a form from a game file, or "" for a form made at run time.
String Function FormKey(Form item) Global
    Int id = item.GetFormID()
    Int index = Math.LogicalAnd(Math.RightShift(id, 24), 255)
    If index == 255
        Return ""
    EndIf
    String fileName
    Int localId
    If index == 254
        fileName = Game.GetLightModName(Math.LogicalAnd(Math.RightShift(id, 12), 4095))
        localId = Math.LogicalAnd(id, 4095)
    Else
        fileName = Game.GetModName(index)
        localId = Math.LogicalAnd(id, 16777215)
    EndIf
    If fileName == ""
        Return ""
    EndIf
    Return fileName + "|" + Hex8(localId)
EndFunction

; Eight upper-case hex digits.
String Function Hex8(Int number) Global
    String digits = "0123456789ABCDEF"
    String text = ""
    Int shift = 28
    While shift >= 0
        text += StringUtil.GetNthChar(digits, Math.LogicalAnd(Math.RightShift(number, shift), 15))
        shift -= 4
    EndWhile
    Return text
EndFunction

; Escapes a name for a JSON string: quotes and backslashes, and drops control characters.
String Function Escape(String text) Global
    String escaped = ""
    Int textLength = StringUtil.GetLength(text)
    Int i = 0
    While i < textLength
        String char = StringUtil.GetNthChar(text, i)
        If char == "\"" || char == "\\"
            escaped += "\\" + char
        ElseIf StringUtil.AsOrd(char) >= 32
            escaped += char
        EndIf
        i += 1
    EndWhile
    Return escaped
EndFunction
