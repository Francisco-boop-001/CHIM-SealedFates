'use strict';

// The Sealed Fates page's buttons: they call the plugin's own routes under data-api-base and reload the mailbox.
(function () {
    const root = document.querySelector('.sealed-fates[data-api-base]');
    if (!root) {
        return;
    }
    const base = root.dataset.apiBase;
    const status = root.querySelector('[data-status]');
    const messages = {
        scheduled: 'The letter is in transit. Sealed Fates sends it when its travel time ends.',
        queued: 'Letter saved. It is waiting to send: keep Skyrim running with CHIM connected, then press Dispatch.',
        dispatched: 'Letter dispatched. The game has not reported the delivery yet; refresh this page in a moment.',
        delivered: 'Letter delivered.',
        read: 'The recipient has already read this letter in conversation.',
        failed: 'Delivery failed and nothing moved. You can retry it.',
        unknown: 'The outcome is unknown. Do not send another copy; close it if you give up on it.',
    };

    // Posts JSON to one of the plugin's routes and returns {ok, body}.
    async function post(path, body) {
        const answer = await fetch(base + path, {
            method: 'POST',
            headers: {'Content-Type': 'application/json', Accept: 'application/json'},
            body: JSON.stringify(body),
        });
        let data = {};
        try {
            data = await answer.json();
        } catch (error) {
            data = {error: 'no_answer'};
        }
        return {ok: answer.ok, body: data};
    }

    // Shows the outcome, then reloads so the mailbox shows the new state.
    function report(answer) {
        if (!answer.ok) {
            status.textContent = 'Not sent: ' + String(answer.body.error || 'unknown error').replace(/_/g, ' ') + '.';
            return;
        }
        const letter = answer.body.letter || {};
        status.textContent = letter.closed ? 'Letter closed. Nothing was resent or refunded.' : (messages[letter.state] || 'Saved.');
        window.setTimeout(() => window.location.reload(), 1500);
    }

    for (const button of root.querySelectorAll('button[data-letter]')) {
        button.addEventListener('click', async () => {
            button.disabled = true;
            report(await post('letters/' + button.dataset.letter + '/' + button.dataset.verb, {}));
            button.disabled = false;
        });
    }

    const form = root.querySelector('form[data-compose]');
    if (!form) {
        return;
    }

    // The item search: the payer's items as the game last reported them, offered in every item field.
    const catalog = form.querySelector('#sealed-fates-items') || root.querySelector('#sealed-fates-items');
    const itemsStatus = root.querySelector('[data-items-status]');
    const refresh = root.querySelector('[data-items-refresh]');
    async function loadItems() {
        const owner = form.elements.payer.value;
        let data = {items: []};
        try {
            data = await (await fetch(base + 'items?owner=' + encodeURIComponent(owner), {headers: {Accept: 'application/json'}})).json();
        } catch (error) {
            data = {items: []};
        }
        catalog.replaceChildren(...(data.items || []).map(item => {
            const option = document.createElement('option');
            option.value = item.form_id;
            option.textContent = item.name + ' (' + item.quantity + ')';
            return option;
        }));
        itemsStatus.textContent = data.scanned_at
            ? (data.items || []).length + ' items, reported by the game at ' + data.scanned_at + '.'
            : 'No items reported for this payer yet. The game reports yours after each load; press Refresh for an NPC payer.';
    }
    form.elements.payer.addEventListener('change', loadItems);
    refresh.addEventListener('click', async () => {
        refresh.disabled = true;
        const answer = await post('items/scan', {owner: form.elements.payer.value});
        itemsStatus.textContent = answer.ok
            ? 'Asked the game. The list updates in a few seconds.'
            : 'Could not ask the game: ' + String(answer.body.error || 'unknown error').replace(/_/g, ' ') + '.';
        window.setTimeout(() => { loadItems(); refresh.disabled = false; }, 4000);
    });
    loadItems();

    // Narrows every name list to the names that hold the search text; the chosen names stay.
    const search = form.querySelector('[data-search]');
    const lists = Array.from(form.querySelectorAll('select')).map(select => ({select, options: Array.from(select.options)}));
    search.addEventListener('input', () => {
        const query = search.value.trim().toLowerCase();
        for (const {select, options} of lists) {
            const chosen = select.value;
            select.replaceChildren(...options.filter(option => option.value === chosen || option.textContent.toLowerCase().includes(query)));
            select.value = chosen;
        }
    });

    form.addEventListener('submit', async event => {
        event.preventDefault();
        const attachments = [];
        const gold = Number(form.elements.gold.value || 0);
        if (gold > 0) {
            attachments.push({form_id: 'Skyrim.esm|0000000F', quantity: gold});
        }
        const forms = form.querySelectorAll('[name="item_form"]');
        const quantities = form.querySelectorAll('[name="item_quantity"]');
        forms.forEach((input, index) => {
            const quantity = Number(quantities[index].value || 0);
            if (input.value.trim() !== '' && quantity > 0) {
                attachments.push({form_id: input.value.trim(), quantity});
            }
        });
        const submit = form.querySelector('button[type="submit"]');
        submit.disabled = true;
        report(await post('letters', {
            request_id: form.elements.request_id.value,
            recipient: form.elements.recipient.value,
            claimed_sender: form.elements.claimed_sender.value,
            author: form.elements.author.value,
            payer: form.elements.payer.value,
            body: form.elements.body.value,
            attachments,
            gift: form.elements.gift.checked,
        }));
        submit.disabled = false;
    });
}());
