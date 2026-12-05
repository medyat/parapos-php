<?php
header('Cache-Control: no-cache');

/*
 * The bank's 3D page may land here inside an iframe, inside a mobile app's WebView (or an iframe within it), or as
 * the whole tab (an ACS page that posts to `_top`). The message is the same everywhere; only where it goes differs.
 * Values are JSON-encoded with HTML characters escaped, so a bank's message cannot close the script.
 */
$message = [
    'type' => 'paymentResponse',
    'id' => (string) ($id ?? ''),
    'hash' => (string) ($hash ?? ''),
    'result_message' => (string) ($result_message ?? ''),
    'result_code' => (string) ($result_code ?? 'FAIL'),
    // the PaymentStatus number: FAIL with 7 (timeout) is "not known yet, do not charge again", not a refusal
    'status' => (int) ($status ?? 0),
    // on a failure, who failed it and its code ("PROVIDER:51", "PARAPOS:timeout_error"); empty when not known
    'response_code' => (string) ($response_code ?? ''),
];
$flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
$returnUrl = isset($return_url) && is_string($return_url) && $return_url !== '' ? $return_url : null;
?><!DOCTYPE html>
<html lang=tr>
<head>
    <meta charset=utf-8>
    <meta http-equiv=X-UA-Compatible content="IE=edge">
    <meta name=mobile-web-app-capable content=yes>
    <meta name=apple-mobile-web-app-capable content=yes>
    <meta name=viewport content="width=device-width,user-scalable=yes,initial-scale=1,maximum-scale=5,minimum-scale=1">
    <meta name=author content="Medya-T Yazılım Ltd. Şti.">
    <meta name=languages content=tr>
    <title>Parapos Response</title>
</head>
<body>
<div>Parapos Response</div>
<?php if ($returnUrl !== null) { ?>
<noscript><a href="<?php echo e($returnUrl); ?>"><?php echo e($returnUrl); ?></a></noscript>
<?php } ?>
<script>
    var message = <?php echo json_encode($message, $flags); ?>;
    var returnUrl = <?php echo json_encode($returnUrl, $flags); ?>;

    window.addEventListener('load', function () {
        var told = false;

        // In an iframe: the page that opened the 3D step shows the result.
        if (window.parent && window.parent !== window && typeof window.parent.postMessage === 'function') {
            window.parent.postMessage(message, '*');
            told = true;
        }

        // In a mobile app's WebView: the app reads the result from its bridge.
        if (typeof window.ReactNativeWebView === 'object' && typeof window.ReactNativeWebView.postMessage === 'function') {
            window.ReactNativeWebView.postMessage(JSON.stringify(message));
            told = true;
        }

        // The whole tab of a browser: no page is left to tell, so it goes to the host app's result page.
        if (!told && returnUrl) window.location.replace(returnUrl);
    });
</script>
</body>
</html>
