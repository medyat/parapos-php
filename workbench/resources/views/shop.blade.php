<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Parapos demo shop</title>
    <style>
        body { font: 16px/1.5 system-ui, sans-serif; max-width: 34rem; margin: 2rem auto; padding: 0 1rem; }
        label { display: block; margin: .6rem 0 .2rem; } input, select { font: inherit; padding: .4rem; width: 100%; box-sizing: border-box; }
        .row { display: flex; gap: .6rem; } button { font: inherit; padding: .5rem 1rem; margin-top: 1rem; }
        pre { background: #f4f4f4; padding: .8rem; overflow: auto; white-space: pre-wrap; }
    </style>
</head>
<body>
<h1>Parapos demo shop</h1>
<p>Test card only. The card goes from this page to the vault; this shop's server sees a token.</p>
<form id="shop">
    <label for="amount">Amount</label><input id="amount" value="10.00">
    <label for="number">Card number</label><input id="number" value="5127 5411 2222 3332" autocomplete="off">
    <div class="row">
        <div><label for="month">Month</label><input id="month" value="12"></div>
        <div><label for="year">Year</label><input id="year" value="2030"></div>
        <div><label for="cvv">CVV</label><input id="cvv" value="000" autocomplete="off"></div>
    </div>
    <label for="holder">Name on card</label><input id="holder" value="Test Customer">
    <label for="installment">Installments</label><select id="installment"><option value="">Type the first 8 digits of the card</option></select>
    <label><input type="checkbox" id="pre_auth" style="width:auto"> Pre-authorisation (capture later)</label>
    <label><input type="checkbox" id="marketplace" style="width:auto"> Marketplace: split between the two sellers of DEMO_SELLERS</label>
    <label><input type="checkbox" id="non_secure" style="width:auto"> Without 3D Secure (the account must allow it)</label>
    <label><input type="checkbox" id="save_card" style="width:auto"> Keep the card: a pre-authorisation with 3D Secure (<code>?do=provision</code> then names its <code>card_…</code> token)</label>
    <label for="saved">Pay with a kept card: its <code>card_…</code> token (the number above is then used for its BIN and last 4 only)</label><input id="saved" autocomplete="off">
    <button>Pay</button>
</form>
<pre id="log" aria-live="polite">Nothing sent yet.</pre>
<script>
    const log = (line) => { document.getElementById('log').textContent += '\n' + line }
    const value = (id) => document.getElementById(id).value.trim()
    const post = async (url, body, headers = {}) => {
        const response = await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', ...headers }, body: JSON.stringify(body) })
        const json = await response.json().catch(() => ({}))
        if (!response.ok) throw new Error(url + ' answered ' + response.status + ': ' + JSON.stringify(json))
        return json
    }

    const checked = (id) => document.getElementById(id).checked
    const digits = () => value('number').replace(/\D/g, '')

    // 1. our server asks Parapos what the card may pay with, as soon as 8 digits are typed: only those leave the page.
    // Asked once per BIN, amount and kind of payment; each ask opens a payment at Parapos, which expires if it is not paid
    let asked = { key: '', init: null }
    const offers = () => {
        const key = [digits().slice(0, 8), value('amount'), checked('pre_auth'), checked('marketplace')].join('|')
        if (digits().length < 8) return null
        if (asked.key !== key) {
            const init = post('/demo/init', { bin: digits().slice(0, 8), amount: value('amount'), pre_auth: checked('pre_auth'), marketplace: checked('marketplace') })
            asked = { key, init }
            init.then((answer) => {
                if (asked.init !== init) return
                document.getElementById('installment').replaceChildren(...answer.installments.map((i) => new Option(i.installment + (i.plus_installment ? ' + ' + i.plus_installment : '') + ' x ' + i.monthly_amount + ' = ' + i.total_amount + ' (rate ' + i.ratio + ')', i.installment)))
            }).catch((error) => {
                if (asked.init === init) asked = { key: '', init: null }
                log('Stopped: ' + error.message)
            })
        }
        return asked.init
    }
    let waiting
    for (const id of ['number', 'amount', 'pre_auth', 'marketplace']) {
        document.getElementById(id).addEventListener('input', () => { clearTimeout(waiting); waiting = setTimeout(offers, 400) })
    }
    // a card is kept only by a pre-authorisation with 3D Secure (card_save_needs_pre_auth otherwise): the boxes follow each other
    const box = (id) => document.getElementById(id)
    box('save_card').addEventListener('change', () => { if (box('save_card').checked) { box('pre_auth').checked = true; box('non_secure').checked = false; offers() } })
    for (const id of ['pre_auth', 'non_secure']) box(id).addEventListener('change', () => { if (!box('pre_auth').checked || box('non_secure').checked) box('save_card').checked = false })
    offers()

    document.getElementById('shop').addEventListener('submit', async (event) => {
        event.preventDefault()
        clearTimeout(waiting)
        document.getElementById('log').textContent = 'Started.'
        try {
            const number = digits()
            const init = await offers()
            if (!init) throw new Error('the card number needs at least 8 digits')
            asked = { key: '', init: null } // a payment is paid once: the next try asks again
            log('1. init: payment ' + init.id + ', installments on offer: ' + init.installments.map((i) => i.installment + ' x (total ' + i.total_amount + ')').join(', '))
            // 2. the card goes straight to the vault with the ticket; a kept card is already there
            const card = value('saved') ? { token: value('saved'), last4: number.slice(-4) } : await post(init.vault_url + '/v1/tokens', { card: { number, exp_month: Number(value('month')), exp_year: Number(value('year')), cvv: value('cvv'), holder_name: value('holder') } }, { Authorization: 'Bearer ' + init.ticket })
            log('2. vault: token ' + card.token.slice(0, 9) + '…, last 4 ' + card.last4)
            // 3. our server pays with the token and the chosen installment
            const chosen = init.installments.find((i) => String(i.installment) === value('installment')) ?? init.installments[0]
            const pay = await post('/demo/pay', { id: init.id, token: card.token, last4: card.last4, installment: chosen.installment, amount: chosen.total_amount, marketplace: checked('marketplace'), non_secure: checked('non_secure'), save_card: checked('save_card') })
            // without 3D Secure there is no bank page: the answer is the result
            if (!pay.url) return log('3. pay: ' + pay.payment_status + ', payment ' + init.id + (pay.card_token ? ', card token ' + pay.card_token : ''))
            log('3. pay: ' + chosen.installment + ' x, total ' + chosen.total_amount + ', going to the bank…')
            window.location.href = pay.url
        } catch (error) {
            log('Stopped: ' + error.message)
        }
    })
</script>
</body>
</html>
