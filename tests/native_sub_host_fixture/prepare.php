<?php
declare(strict_types=1);
require __DIR__.'/common.php';

try {
    $module = $root.'/public/plugins/server/six_native_sub_host/SixNativeSubHost.php';
    if (!is_file($module) || hash_file('sha256', $module) !== hash_file('sha256', __DIR__.'/six_native_sub_host/SixNativeSubHost.php')) {
        throw new RuntimeException('Exact isolated test module must be copied into native server module directory');
    }
    $parent = $pdo->query('SELECT id,hidden,product_id FROM `'.$prefix.'product` WHERE id=3')->fetch(PDO::FETCH_ASSOC);
    if (!$parent || (int) $parent['hidden'] !== 0 || (int) $parent['product_id'] !== 0) {
        throw new RuntimeException('Local source product 3 is unavailable');
    }
    $grade = $ok($request('GET', '/hgeihssx/v1/customer_grade/client/1', $admin), 'native grade read');
    $gradeId = (int) ($grade['grade_id'] ?? 0);
    if ($gradeId < 1) throw new RuntimeException('Synthetic client 1 must already have a grade');
    $grades = $ok($request('GET', '/hgeihssx/v1/customer_grade/grade', $admin), 'native grade list');
    $gradeRow = null;
    foreach (($grades['list'] ?? []) as $row) if ((int) $row['id'] === $gradeId) $gradeRow = $row;
    if (!$gradeRow || (int) $gradeRow['status'] !== 1) throw new RuntimeException('Active synthetic grade missing');
    $last = (int) $pdo->query('SELECT COALESCE(MAX(id),0) FROM `'.$prefix.'product`')->fetchColumn();
    // Core's copyProduct invokes its real transactional common-module copy hook.
    $ok($request('POST', '/hgeihssx/v1/product/3/copy', $admin, []), 'native product copy');
    $q = $pdo->prepare('SELECT id FROM `'.$prefix.'product` WHERE id>? AND product_id=0 ORDER BY id');
    $q->execute([$last]); $new = $q->fetchAll(PDO::FETCH_COLUMN);
    if (count($new) !== 1) throw new RuntimeException('Native copy produced ambiguous parent product IDs');
    $productId = (int) $new[0];
    $name = 'isolated-native-sub-host-'.bin2hex(random_bytes(4));
    // Only synthetic local server configuration is inserted directly. Core ProductModel is never mocked.
    // Native createServer performs a separate first-server license call, unsuitable for this offline fixture.
    $q = $pdo->prepare('INSERT INTO `'.$prefix.'server` (`name`,`module`,`url`,`username`,`password`,`hash`,`status`,`create_time`,`upstream_use`,`dcim_type`) VALUES (?,?,?,?,?,?,?,?,?,?)');
    $q->execute([$name, 'six_native_sub_host', '', '', '', '', 1, time(), 0, 'dcim']);
    $serverId = (int) $pdo->lastInsertId();
    $response = $request('PUT', '/hgeihssx/v1/product/'.$productId.'/server', $admin,
        ['auto_setup' => 0, 'type' => 'server', 'rel_id' => $serverId, 'show' => 0]);
    $q = $pdo->prepare('SELECT type,rel_id,auto_setup,hidden FROM `'.$prefix.'product` WHERE id=?');
    $q->execute([$productId]); $bound = $q->fetch(PDO::FETCH_ASSOC);
    if (!$bound || $bound['type'] !== 'server' || (int) $bound['rel_id'] !== $serverId
        || (int) $bound['auto_setup'] !== 0 || (int) $bound['hidden'] !== 0) {
        $ok($response, 'native product module binding');
        throw new RuntimeException('Native product module binding did not persist');
    }
    $products = $gradeRow['products'] ?? [];
    if (!is_array($products)) throw new RuntimeException('Grade product scope malformed');
    foreach ($products as $row) if ((int) ($row['product_id'] ?? 0) === $productId) throw new RuntimeException('New product already in grade');
    $products[] = ['product_id' => $productId, 'discount_percent' => '10.00'];
    $ok($request('PUT', '/hgeihssx/v1/customer_grade/grade/'.$gradeId, $admin,
        ['name' => $gradeRow['name'], 'status' => 1, 'products' => $products]), 'native grade product update');
    echo json_encode(['result' => 'prepared', 'module' => 'six_native_sub_host',
        'product_id' => $productId, 'server_id' => $serverId, 'grade_id' => $gradeId,
        'config_options' => ['cycle' => 'monthly']], JSON_THROW_ON_ERROR), "\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Sub-host prepare failed: '.$e->getMessage()."\n"); exit(1);
}
