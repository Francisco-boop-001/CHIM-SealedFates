Scriptname ChimSealedFatesChim Hidden
{Game half of the optional CHIM port of Sealed Fates. chim.dll calls OnChimAction for the DeliverLetter action
(plugin.json actions.DeliverLetter.game.script). Every function is global, so it needs no ESP or quest.
The CHIM (Legacy) bridge CHIMCorrespondenceBridge stays as it was; this script does not use it.}

; Delivers one letter: checks the recipient and every attachment, then moves the attachments from the payer to the
; recipient. "failed" means nothing moved, so the server lets the player retry; any doubt after a move is "unknown",
; which the server never retries. argsJson: {"recipient": "npc"|"player", "payer": "player"|"npc"|"none",
; "items": "Plugin.esp|<local id>|<quantity>;..."}. akActor is the recipient NPC, or the paying NPC when the player
; receives the attachments; akTarget is the paying NPC when an NPC pays an NPC.
Function OnChimAction(String requestId, String asAction, Actor akActor, ObjectReference akTarget, Float value, String argsJson) Global
    If asAction != "DeliverLetter"
        CHIM_API.CompleteRequest(requestId, "skipped", "unknown_action")
        Return
    EndIf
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
        CHIM_API.CompleteRequest(requestId, "failed", reason)
        Return
    EndIf
    If items == ""
        CHIM_API.CompleteRequest(requestId, "succeeded", "delivered")
        Return
    EndIf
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
                CHIM_API.CompleteRequest(requestId, "failed", "inventory_changed")
            Else
                CHIM_API.CompleteRequest(requestId, "unknown", "inventory_changed")
            EndIf
            Return
        EndIf
        payer.RemoveItem(item, requested, true, recipient)
        If beforeSource - payer.GetItemCount(item) != requested || recipient.GetItemCount(item) - beforeRecipient != requested
            CHIM_API.CompleteRequest(requestId, "unknown", "transfer_mismatch")
            Return
        EndIf
        i += 1
    EndWhile
    CHIM_API.CompleteRequest(requestId, "succeeded", "delivered")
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
