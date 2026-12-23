<?php
// Tests for response signature, 3ds_url, payment_data and SHA phrase handling.
// Uses the real Gateway, Cc and func.php code with CS-Cart doubles; no network or database.
// Run: php tests/security/response_signature_3ds_url.php (APS_ADDON_DIR selects another add-on dir).

namespace Tygh {
    class Registry { public static function get($key) { return null; } }
}

namespace {
    error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE & ~E_WARNING);
    define('BOOTSTRAP', true);
    define('DIR_ROOT', sys_get_temp_dir() . '/aps-3ds-url-tests');
    define('PRODUCT_NAME', 'CS-Cart'); define('PRODUCT_VERSION', 'test'); define('PRODUCT_EDITION', 'test');
    define('CART_PRIMARY_CURRENCY', 'AED'); define('CART_SECONDARY_CURRENCY', 'AED');
    define('DESCR_SL', 'en'); define('AREA', 'C');

    const RETURN_URL = 'https://shop.example.invalid/index.php?dispatch=payment_notification.aps_return';
    const EVIL = 'https://evil.example/fake-3ds';
    const PROD_3DS = 'https://checkout.payfort.com/FortAPI/redirectionResponse/threeDs2RedirectURL?token=abc';
    const SB_3DS = 'https://sbcheckout.payfort.com/authentication/index?token=abc';

    $assertions = 0;
    $notifications = [];
    $payments = [];
    function check($ok, $message) { $GLOBALS['assertions']++; if (!$ok) { throw new RuntimeException($message); } }
    function __($key, $params = []) { return $key; }
    function fn_url($url, ...$args) { return $url === 'payment_notification.aps_return' ? RETURN_URL : 'https://shop.example.invalid/index.php?dispatch=' . $url; }
    function fn_set_notification($type, $title, $message) { $GLOBALS['notifications'][] = [$type, $message]; }
    function db_get_row($sql, ...$args) { return $GLOBALS['payments'][(int)$args[0]] ?? []; }
    function db_get_field($sql, ...$args) { return false; }
    function db_get_array($sql, ...$args) { return []; }

    $addon = getenv('APS_ADDON_DIR') ?: __DIR__ . '/../../app/addons/amazon_payment_services';
    require $addon . '/AmazonPaymentServices/Logger.php';
    require $addon . '/AmazonPaymentServices/Gateways/Gateway.php';
    require $addon . '/AmazonPaymentServices/Gateways/Cc.php';
    require $addon . '/func.php';

    function gateway($integration = 'hosted_checkout', $sandbox = false, $response_phrase = 'response-test') {
        $g = new AmazonPaymentServices\Gateways\Cc('Card', [
            'enabled' => 'Y', 'integration_type' => $integration, 'debug_mode' => 'N', 'sandbox_mode' => $sandbox ? 'Y' : 'N',
            'merchant_identifier' => 'MERCHANT', 'access_code' => 'ACCESS', 'request_sha_phrase' => 'request-test',
            'response_sha_phrase' => $response_phrase, 'sha_type' => 'sha256', 'command' => 'PURCHASE', 'enable_tokenization' => 'N',
            'currency' => 'B',
        ]);
        $g->setOrderId(42); $g->setUserId(1); $g->setMode('return'); $g->setReference('ORDER42');
        $g->setAmount(10); $g->setCurrency('AED');
        $g->setOrderDetails(['order_id' => 42, 'user_id' => 1, 'aps_reference' => 'ORDER42', 'products' => []]);
        $g->setCustomerInfo(['customer_ip' => '127.0.0.1', 'customer_email' => 'test@example.invalid', 'customer_name' => 'Test']);
        return $g;
    }

    // A 20064 "3-D Secure check requested" reply. $signature: true = valid, false = omit, string = use as-is.
    function reply($g, $url, $signature = true) {
        $p = ['response_code' => '20064', 'response_type' => 'REDIRECT', 'status' => '20', 'response_message' => '3-D Secure check requested',
            'merchant_reference' => 'ORDER42', 'merchant_extra1' => '42', 'merchant_extra3' => 'cc', '3ds_url' => $url];
        if ($signature === true) { $p['signature'] = $g->generateSignature($p, true); }
        elseif (is_string($signature)) { $p['signature'] = $signature; }
        return $p;
    }

    // ---- Child process: run processResponse once. The redirect branch ends in exit, so the
    // parent reads stdout: "RETURNED ..." means the reply was refused, "EXITED" means it redirected.
    if (($argv[1] ?? '') === 'child') {
        [$integration, $sandbox, $phrase, $url, $sig] = json_decode(base64_decode($argv[2]), true);
        $g = gateway($integration, $sandbox, $phrase);
        $post = reply($g, $url, $sig);
        $returned = false;
        register_shutdown_function(function () use (&$returned) { if (!$returned) { echo "\nEXITED\n"; } });
        $r = $g->processResponse($post);
        $returned = true;
        echo "\nRETURNED success=" . (empty($r['success']) ? '0' : '1') . "\n";
        exit(0);
    }

    // Child process: run the order-placement hook once with a flag and a redirect target.
    if (($argv[1] ?? '') === 'hookchild') {
        [$flag, $target] = json_decode(base64_decode($argv[2]), true);
        if ($flag) { $_REQUEST['aps_iframe_redirect'] = true; }
        register_shutdown_function(function () { echo "\nEXITED\n"; });
        fn_amazon_payment_services_order_placement_routines(42, [], [], false, $target, false);
        echo "\nRETURNED\n";
        exit(0);
    }

    function run_child($integration, $sandbox, $phrase, $url, $sig = true) {
        $arg = base64_encode(json_encode([$integration, $sandbox, $phrase, $url, $sig]));
        return (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' child ' . escapeshellarg($arg) . ' 2>&1');
    }
    function refused($out) { return strpos($out, 'RETURNED success=0') !== false && strpos($out, 'EXITED') === false; }
    function redirected($out) { return strpos($out, 'EXITED') !== false && strpos($out, 'RETURNED') === false; }

    // 1. Signature fail-closed
    $out = run_child('hosted_checkout', true, 'response-test', EVIL, false);
    check(refused($out), 'reply without a signature was not refused');
    $out = run_child('hosted_checkout', true, 'response-test', EVIL, str_repeat('0', 64));
    check(refused($out), 'reply with a wrong signature was not refused');
    $out = run_child('hosted_checkout', true, '', EVIL, '##INVALID_EMPTY_SHA_PHRASE##');
    check(refused($out), 'empty response phrase: the public constant was accepted as a signature');
    $g = gateway('hosted_checkout', true, '');
    $p = reply($g, EVIL, false);
    $s1 = $g->generateSignature($p, true); $s2 = $g->generateSignature($p, true);
    check($s1 !== '##INVALID_EMPTY_SHA_PHRASE##' && $s1 !== $s2, 'empty response phrase produces a predictable signature');
    echo "PASS signature: missing, wrong and empty-phrase replies refused; empty phrase is not predictable\n";

    // 2. 3ds_url allowlist (unit level)
    $prod = gateway('hosted_checkout', false); $sb = gateway('hosted_checkout', true);
    foreach ([PROD_3DS, 'HTTPS://CHECKOUT.PAYFORT.COM/authentication/index'] as $u) {
        check($prod->isAllowed3dsUrl($u), 'prod: legitimate 3ds_url rejected: ' . $u);
    }
    check($sb->isAllowed3dsUrl(SB_3DS), 'sandbox: legitimate 3ds_url rejected');
    $bad = [EVIL, 'http://checkout.payfort.com/x', 'javascript:alert(document.domain)', 'data:text/html,hi',
        'https://checkout.payfort.com.evil.example/x', 'https://evilcheckout.payfort.com/x', 'https://user@checkout.payfort.com/x',
        'https://user:pass@checkout.payfort.com/x', '//checkout.payfort.com/x', '', '   ', SB_3DS];
    foreach ($bad as $u) { check(!$prod->isAllowed3dsUrl($u), 'prod: accepted bad 3ds_url: ' . $u); }
    check(!$sb->isAllowed3dsUrl(PROD_3DS), 'sandbox: accepted the production host');
    echo "PASS allowlist: APS checkout host per mode accepted; other hosts, schemes, credentials and look-alikes rejected (" . (count($bad) + 4) . ")\n";

    // 3. processResponse with a VALID signature: only the allowlist decides
    foreach (['hosted_checkout', 'standard_checkout'] as $integration) {
        check(refused(run_child($integration, true, 'response-test', EVIL)), "$integration: signed reply with foreign 3ds_url redirected");
        check(refused(run_child($integration, true, 'response-test', 'javascript:alert(document.domain)')), "$integration: signed javascript: 3ds_url redirected");
        check(redirected(run_child($integration, true, 'response-test', SB_3DS)), "$integration: signed legitimate 3ds_url did not redirect");
    }
    echo "PASS redirect: signed foreign/javascript: 3ds_url refused, legitimate one redirects (header and script branches)\n";

    // 4. Inline-script branch encodes the URL
    $payload = 'https://sbcheckout.payfort.com/x?a=";alert(1)//</script><script>alert(2)</script>';
    $out = run_child('standard_checkout', true, 'response-test', $payload);
    check(redirected($out), 'script branch did not redirect for an allowed host');
    check(strpos($out, '";alert(1)') === false && strpos($out, '</script><script>') === false, 'script branch emitted raw quote or tag from 3ds_url');
    check(strpos($out, '\u0022') !== false && strpos($out, '\u003C') !== false, 'script branch did not escape quote/tag characters');
    echo "PASS encoding: quotes and tags in 3ds_url are escaped in the inline script\n";

    // 5. payment_data allowlist: checkout input cannot override server-set request fields
    foreach (['hosted_checkout', 'standard_checkout', 'redirection'] as $integration) {
        $g = gateway($integration, true);
        $g->setPaymentData(['card_holder_name' => 'Test Shopper', 'card_number' => '4000000000001000', 'expiry_month' => '01', 'expiry_year' => '39',
            'card_security_code' => '123', 'return_url' => 'https://evil.example/return', 'access_code' => 'EVIL', 'merchant_identifier' => 'EVIL',
            'merchant_reference' => 'EVIL', 'command' => 'AUTHORIZATION', 'amount' => '1', 'currency' => 'USD', 'unknown_field' => 'x']);
        $r = $g->processRequest();
        $params = $r['params'] ?? [];
        check(($params['return_url'] ?? null) === RETURN_URL, "$integration: return_url taken from checkout input");
        check(($params['access_code'] ?? null) === 'ACCESS' && ($params['merchant_identifier'] ?? null) === 'MERCHANT', "$integration: credentials taken from checkout input");
        check(($params['merchant_reference'] ?? null) === 'ORDER42', "$integration: merchant_reference taken from checkout input");
        check(($params['command'] ?? '') !== 'AUTHORIZATION' && ($params['amount'] ?? '') !== '1' && ($params['currency'] ?? '') !== 'USD', "$integration: command/amount/currency taken from checkout input");
        check(!array_key_exists('unknown_field', $params), "$integration: unknown checkout field copied into request");
        if ($integration !== 'redirection') {
            check(!empty($params['card_holder_name']), "$integration: allowed card field dropped");
        }
    }
    echo "PASS payment_data: return_url, credentials, reference, command, amount, currency and unknown keys ignored; card fields kept\n";

    // 6. SHA-phrase guard (func.php hooks)
    $notifications = [];
    $pd = ['processor_params' => ['request_sha_phrase' => 'request-test', 'response_sha_phrase' => '']];
    fn_amazon_payment_services_update_payment_pre($pd, 12, 'en', [], sys_get_temp_dir() . '/', true);
    check(($pd['status'] ?? '') === 'D' && count($notifications) === 1, 'save with blank phrase (no status posted) not disabled');
    $pd = ['status' => 'A', 'processor_params' => ['request_sha_phrase' => '', 'response_sha_phrase' => 'response-test']];
    fn_amazon_payment_services_update_payment_pre($pd, 12, 'en', [], sys_get_temp_dir() . '/', true);
    check($pd['status'] === 'D', 'save as Active with blank request phrase not disabled');
    $notifications = [];
    $pd = ['status' => 'A', 'processor_params' => ['request_sha_phrase' => 'request-test', 'response_sha_phrase' => 'response-test']];
    fn_amazon_payment_services_update_payment_pre($pd, 12, 'en', [], sys_get_temp_dir() . '/', true);
    check($pd['status'] === 'A' && $notifications === [], 'save with both phrases was changed or warned');
    $pd = ['status' => 'A', 'processor_params' => ['some_other_processor' => 'x']];
    fn_amazon_payment_services_update_payment_pre($pd, 12, 'en', [], sys_get_temp_dir() . '/', true);
    check($pd['status'] === 'A', 'non-APS payment method was changed');

    $payments = [
        12 => ['processor_script' => 'aps.php', 'processor_params' => serialize(['request_sha_phrase' => 'request-test', 'response_sha_phrase' => ''])],
        13 => ['processor_script' => 'aps.php', 'processor_params' => serialize(['request_sha_phrase' => 'request-test', 'response_sha_phrase' => 'response-test'])],
        14 => ['processor_script' => 'paypal.php', 'processor_params' => serialize([])],
    ];
    foreach ([[12, 'D', 'D'], [12, 'A', 'D'], [13, 'D', 'A'], [14, 'D', 'A']] as [$id, $old, $expected]) {
        $params = ['table' => 'payments', 'id' => $id, 'id_name' => 'payment_id', 'status' => 'A'];
        $status = ['status' => 'A']; $cond = ['payment_id' => $id];
        fn_amazon_payment_services_tools_update_status_before_query($params, $old, $status, $cond);
        check($status['status'] === $expected, "status toggle payment $id from $old: expected $expected, got {$status['status']}");
    }
    $params = ['table' => 'products', 'id' => 12, 'id_name' => 'product_id', 'status' => 'A'];
    $status = ['status' => 'A']; $old = 'D'; $cond = [];
    fn_amazon_payment_services_tools_update_status_before_query($params, $old, $status, $cond);
    check($status['status'] === 'A', 'status toggle on a non-payment table was changed');
    check(strpos(fn_amazon_payment_services_sha_phrases_required_message(), 'aps_sha_phrases_required') === false, 'guard message shows the raw language key');
    echo "PASS guard: blank SHA phrase keeps APS disabled on save and on the list toggle; other methods untouched\n";

    // 7. Order-placement redirect (func.php hook) encodes its target
    $run = function ($flag, $target) {
        $arg = base64_encode(json_encode([$flag, $target]));
        return (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' hookchild ' . escapeshellarg($arg) . ' 2>&1');
    };
    $out = $run(false, 'checkout.complete?order_id=7');
    check(strpos($out, 'RETURNED') !== false && strpos($out, '<script>') === false, 'hook printed a redirect without the iframe flag');
    $out = $run(true, 'checkout.complete?order_id=7');
    check(strpos($out, 'EXITED') !== false && strpos($out, 'window.top.location.href = "https://shop.example.invalid/index.php?dispatch=checkout.complete?order_id=7"') !== false, 'hook did not redirect a normal target');
    $out = $run(true, 'checkout.complete?order_id=7";alert(1)//</script><script>alert(2)</script>');
    check(strpos($out, '";alert(1)') === false && strpos($out, '</script><script>') === false, 'hook emitted a raw quote or tag from the redirect target');
    check(strpos($out, '\u0022') !== false && strpos($out, '\u003C') !== false, 'hook did not escape quote/tag characters');
    echo "PASS order redirect: only runs with the iframe flag; quotes and tags in the target are escaped\n";

    echo "OK $assertions assertions\n";
}
