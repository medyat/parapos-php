<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Parapos demo shop: result</title>
<style>body { font: 16px/1.5 system-ui, sans-serif; max-width: 34rem; margin: 2rem auto; padding: 0 1rem; } a { display: block; margin: .3rem 0; }</style></head>
<body>
<h1>{{ $result_code === 'OK' ? 'Paid' : 'Not paid' }}</h1>
<p>Payment {{ $id }}: <strong>{{ $result_code }}</strong> {{ $result_message }}</p>
<a href="/demo/payment/{{ $id }}">Show the saved payment</a>
<a href="/demo/payment/{{ $id }}?do=check">Ask Parapos where it stands</a>
<a href="/demo/payment/{{ $id }}?do=post-auth">Capture (a pre-authorisation)</a>
<a href="/demo/payment/{{ $id }}?do=cancel">Cancel (today)</a>
<a href="/demo/payment/{{ $id }}?do=refund">Refund (from tomorrow)</a>
<a href="/demo/payment/{{ $id }}?do=reverse">Reverse (void or refund)</a>
<a href="/demo">Another payment</a>
</body>
</html>
