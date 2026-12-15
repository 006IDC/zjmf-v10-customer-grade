<?php
declare(strict_types=1);

namespace server\six_native_sub_host;

/** Local, deterministic server-module fixture. Never provisions a cloud resource. */
final class SixNativeSubHost
{
    public function metaData(): array
    {
        return ['display_name' => '隔离测试父子主机', 'version' => '0.0.1'];
    }

    public function cartCalculatePrice(array $params): array
    {
        $product = $params['product'] ?? null;
        $qty = (int) ($params['qty'] ?? 0);
        $cycle = $params['custom']['cycle'] ?? null;
        if (!$product || (int) $product['id'] < 1 || $qty < 1 || $qty > 2 || $cycle !== 'monthly') {
            return ['status' => 400, 'msg' => 'isolated fixture expects monthly cycle and qty 1 or 2'];
        }
        $child = [
            'price' => '20.00', 'renew_price' => '20.00', 'base_price' => '20.00',
            'billing_cycle' => '1个月', 'duration' => 2678400,
            'description' => 'isolated child host',
            'config_options' => ['cycle' => 'monthly', 'fixture_child' => 1],
        ];
        return ['status' => 200, 'msg' => 'success', 'data' => [
            'price' => '100.00', 'renew_price' => '100.00',
            'base_price' => '100.00', 'base_renew_price' => '100.00',
            'billing_cycle' => '1个月', 'duration' => 2678400,
            'description' => 'isolated parent host', 'sub_host' => [$child],
        ]];
    }

    public function afterSettle(array $params): void
    {
        // The native CartModel/ProductModel create parent and sub-host rows.
    }
}
