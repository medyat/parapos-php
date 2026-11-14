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
    <label><input type="checkbox" id="pre_auth" style="width:auto"> Pre-authorisation (capture later)</label>
    <label><input type="checkbox" id="marketplace" style="width:auto"> Marketplace: split between the two sellers of DEMO_SELLERS</label>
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

    document.getElementById('shop').addEventListener('submit', async (event) => {
        event.preventDefault()
        document.getElementById('log').textContent = 'Started.'
        try {
            const number = value('number').replace(/\D/g, '')
            // 1. our server asks Parapos what the card may pay with: only the first 8 digits leave the page
            const init = await post('/demo/init', { bin: number.slice(0, 8), amount: value('amount'), pre_auth: document.getElementById('pre_auth').checked, marketplace: document.getElementById('marketplace').checked })
            log('1. init: payment ' + init.id + ', installments on offer: ' + init.installments.map((i) => i.installment + ' x (total ' + i.total_amount + ')').join(', '))
            // 2. the card goes straight to the vault with the ticket
            const card = await post(@json($vault) + '/v1/tokens', { card: { number, exp_month: Number(value('month')), exp_year: Number(value('year')), cvv: value('cvv'), holder_name: value('holder') } }, { Authorization: 'Bearer ' + init.ticket })
            log('2. vault: token ' + card.token.slice(0, 9) + '…, last 4 ' + card.last4)
            // 3. our server pays with the token
            const single = init.installments.find((i) => i.installment === 1) ?? init.installments[0]
            const pay = await post('/demo/pay', { id: init.id, token: card.token, last4: card.last4, installment: single.installment, amount: single.total_amount, marketplace: document.getElementById('marketplace').checked })
            log('3. pay: going to the bank…')
            window.location.href = pay.url
        } catch (error) {
            log('Stopped: ' + error.message)
        }
    })
</script>
</body>
</html>
