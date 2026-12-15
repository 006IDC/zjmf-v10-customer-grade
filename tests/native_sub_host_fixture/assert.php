<?php
declare(strict_types=1);
require __DIR__.'/common.php';

try {
    $productId = filter_var(getenv('V10_TEST_SUB_PRODUCT_ID'), FILTER_VALIDATE_INT);
    $serverId = filter_var(getenv('V10_TEST_SUB_SERVER_ID'), FILTER_VALIDATE_INT);
    if (!$productId || !$serverId || $productId < 1 || $serverId < 1) {
        throw new RuntimeException('Explicit prepared synthetic product/server IDs required');
    }
    $q = $pdo->prepare('SELECT p.type,p.rel_id,p.auto_setup,p.hidden,s.module,s.status FROM `'.$prefix.'product` p JOIN `'.$prefix.'server` s ON s.id=p.rel_id WHERE p.id=?');
    $q->execute([$productId]); $setup = $q->fetch(PDO::FETCH_ASSOC);
    if (!$setup || $setup['type'] !== 'server' || (int) $setup['rel_id'] !== $serverId
        || (int) $setup['auto_setup'] !== 0 || (int) $setup['hidden'] !== 0
        || $setup['module'] !== 'six_native_sub_host' || (int) $setup['status'] !== 1) {
        throw new RuntimeException('Prepared local-only module product differs');
    }
    $options = ['cycle' => 'monthly'];
    $quote = $ok($request('POST', '/console/v1/product/'.$productId.'/config_option', $client,
        ['qty' => 2, 'config_options' => $options]), 'native sub-host grade quote');
    if ($cents($quote['price'] ?? '') !== 20000
        || $cents($quote['price_client_level_discount'] ?? '') !== 2000
        || $cents($quote['price_total'] ?? '') !== 18000) {
        throw new RuntimeException('Native parent quote/grade scope differs');
    }
    $cart = $ok($request('GET', '/console/v1/cart', $client), 'empty synthetic cart');
    if (!empty($cart['list'])) throw new RuntimeException('Synthetic client cart must start empty');
    $program = (int) ($ok($request('POST', '/hgeihssx/v1/six_voucher_basic/programs', $admin,
        ['title' => 'native-subhost-'.bin2hex(random_bytes(5)), 'amount' => '1.00',
            'start_at' => time()-60, 'end_at' => time()+86400, 'product_ids' => [$productId]]),
        'native scoped voucher create')['id'] ?? 0);
    $grant = (int) ($ok($request('POST', '/hgeihssx/v1/six_voucher_basic/programs/'.$program.'/issue', $admin,
        ['client_id' => 1]), 'native scoped voucher issue')['id'] ?? 0);
    if ($program < 1 || $grant < 1) throw new RuntimeException('Synthetic voucher IDs missing');
    $ok($request('POST', '/console/v1/cart', $client,
        ['product_id' => $productId, 'qty' => 2, 'config_options' => $options, 'customfield' => []]),
        'native add parent with sub-host');
    $available = $ok($request('GET', '/console/v1/six_voucher_basic/available', $client),
        'native voucher cart snapshot');
    $positions = [];
    foreach (($available['cart'] ?? []) as $item) if ((int) ($item['product_id'] ?? 0) === $productId) {
        if ((int) ($item['qty'] ?? 0) !== 2) throw new RuntimeException('Sub-host cart qty differs');
        $positions[] = (int) $item['position'];
    }
    if (count($positions) !== 1 || !is_string($available['cart_version'] ?? null)) {
        throw new RuntimeException('Native cart position/version differs');
    }
    $order = $ok($request('POST', '/console/v1/six_voucher_basic/checkout', $client,
        ['grant_id' => $grant, 'positions' => $positions, 'cart_version' => $available['cart_version']]),
        'native grade/sub-host/voucher checkout');
    $orderId = (int) ($order['order_id'] ?? 0);
    if ($orderId < 1) throw new RuntimeException('Native checkout order missing');
    $q = $pdo->prepare('SELECT oi.id,oi.host_id,oi.amount,h.is_sub,h.first_payment_amount FROM `'.$prefix.'order_item` oi JOIN `'.$prefix.'host` h ON h.id=oi.host_id WHERE oi.order_id=? AND oi.type=? ORDER BY oi.id');
    $q->execute([$orderId, 'host']); $hosts = $q->fetchAll(PDO::FETCH_ASSOC);
    $parents = array_values(array_filter($hosts, static function ($h) { return (int) $h['is_sub'] === 0; }));
    $children = array_values(array_filter($hosts, static function ($h) { return (int) $h['is_sub'] === 1; }));
    $hostGross = array_sum(array_map(static function ($h) use ($cents) { return $cents($h['amount']); }, $hosts));
    if (count($parents) !== 2 || count($children) !== 2 || $hostGross !== 24000) {
        throw new RuntimeException('Native parent/sub-host rows or gross amount differ');
    }
    foreach ($parents as $row) if ($cents($row['first_payment_amount']) !== 10000) {
        throw new RuntimeException('Native parent host price changed before grade adjustment');
    }
    foreach ($children as $row) if ($cents($row['first_payment_amount']) !== 2000) {
        throw new RuntimeException('Native child host price differs');
    }
    $q = $pdo->prepare('SELECT order_item_id,discount_amount FROM `'.$prefix.'addon_six_customer_grade_application` WHERE order_id=? ORDER BY order_item_id');
    $q->execute([$orderId]); $gradeApps = $q->fetchAll(PDO::FETCH_ASSOC);
    $parentItemIds = array_map('intval', array_column($parents, 'id'));
    if (count($gradeApps) !== 2 || array_map('intval', array_column($gradeApps, 'order_item_id')) !== $parentItemIds
        || array_sum(array_map(static function ($a) use ($cents) { return $cents($a['discount_amount']); }, $gradeApps)) !== 2000) {
        throw new RuntimeException('Grade was not assigned to exactly two parent order items');
    }
    $q = $pdo->prepare('SELECT u.status,u.discount_cents,oi.host_id,oi.amount AS adjustment_amount FROM `'.$prefix.'addon_six_voucher_basic_use` u JOIN `'.$prefix.'order_item` oi ON oi.id=u.item_id WHERE u.order_id=?');
    $q->execute([$orderId]); $use = $q->fetch(PDO::FETCH_ASSOC);
    $q = $pdo->prepare('SELECT amount,amount_unpaid,status,client_id FROM `'.$prefix.'order` WHERE id=?');
    $q->execute([$orderId]); $nativeOrder = $q->fetch(PDO::FETCH_ASSOC);
    if (!$use || $use['status'] !== 'reserved' || (int) $use['discount_cents'] !== 100
        || !in_array((int) $use['host_id'], array_map('intval', array_column($parents, 'host_id')), true)
        || (string) $use['adjustment_amount'] !== '-1.00'
        || !$nativeOrder || (int) $nativeOrder['client_id'] !== 1 || $nativeOrder['status'] !== 'Unpaid'
        || $cents($nativeOrder['amount']) !== 21900 || $cents($nativeOrder['amount_unpaid']) !== 21900) {
        throw new RuntimeException('Native voucher or order payable amount differs from parent+child-grade-voucher conservation');
    }
    echo json_encode(['result' => 'pass', 'order_id' => $orderId, 'product_id' => $productId,
        'parent_hosts' => count($parents), 'sub_hosts' => count($children),
        'gross_cents' => $hostGross, 'grade_cents' => 2000,
        'voucher_cents' => 100, 'payable_cents' => 21900,
        'grant_id' => $grant], JSON_THROW_ON_ERROR), "\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Sub-host native check failed: '.$e->getMessage()."\n"); exit(1);
}
