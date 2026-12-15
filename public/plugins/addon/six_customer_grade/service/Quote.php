<?php
namespace addon\six_customer_grade\service;

use app\common\model\ProductModel;

final class Quote
{
    public static function calculate(array $param): array
    {
        $result = (new ProductModel())->productCalculatePrice($param);
        return self::adjust($param, $result);
    }

    public static function adjust(array $param, array $result): array
    {
        $productId = (int)($param['product_id'] ?? 0);
        $rawQty = $param['qty'] ?? 1;
        $qty = ctype_digit((string)$rawQty) ? (int)$rawQty : 0;
        $options = $param['config_options'] ?? [];
        $data = $result['data'] ?? null;
        if ($productId <= 0 || $qty <= 1
            || (int)($result['status'] ?? 0) !== 200 || !is_array($data)
            || !is_array($options) || !isset($options['promo_code'])
            || !is_string($options['promo_code']) || $options['promo_code'] === ''
            || !self::positiveMoney($data['price_promo_code_discount'] ?? null)
            || !self::zeroMoney($data['price_client_level_discount'] ?? 0)
            || !self::zeroMoney($data['discount'] ?? 0)
            || !self::positiveMoney($data['price'] ?? null)
            || !self::positiveMoney($data['price_total'] ?? null)) {
            return $result;
        }

        $clientId = (int)get_client_id();
        if ($clientId <= 0) return $result;

        // Match the native hook's per-unit price, period, product and code.
        $couponParam = [
            'host_id'=>0, 'price'=>bcdiv((string)$data['price'], (string)$qty, 2),
            'scene'=>'new', 'qty'=>1, 'duration'=>$data['duration'] ?? 0,
            'product_id'=>$productId, 'promo_code'=>$options['promo_code'],
        ];
        $single = self::oneSuccessfulCoupon(hook('apply_promo_code', $couponParam));
        if ($single === null || !self::positiveMoney($single['discount'] ?? null)
            || (int)($single['id'] ?? 0) <= 0
            || (int)($single['exclude_with_client_level'] ?? 0) !== 1
            || bccomp((string)$single['discount'], (string)$data['price_promo_code_discount'], 2) !== 0) {
            return $result;
        }
        $couponParam['qty'] = $qty;
        $multiple = self::oneSuccessfulCoupon(hook('apply_promo_code', $couponParam));
        if ($multiple === null || !self::positiveMoney($multiple['discount'] ?? null)
            || (int)($multiple['id'] ?? 0) !== (int)$single['id']
            || (int)($multiple['exclude_with_client_level'] ?? 0) !== 1
            || bccomp((string)$multiple['discount'], (string)$single['discount'], 2) !== 0
            || bccomp((string)$multiple['discount'], (string)$data['price_promo_code_discount'], 2) !== 0) {
            return $result;
        }

        $plainParam = $param;
        unset($plainParam['config_options']['promo_code']);
        if (isset($plainParam['config_options']['customfield'])
            && is_array($plainParam['config_options']['customfield'])) {
            unset($plainParam['config_options']['customfield']['promo_code']);
        }
        if (isset($plainParam['customfield']) && is_array($plainParam['customfield'])) {
            unset($plainParam['customfield']['promo_code']);
        }
        $captured = Grades::captureNativeQuote($plainParam);
        $plain = $captured['quote'] ?? null;
        $plainData = is_array($plain) ? ($plain['data'] ?? null) : null;
        if (!is_array($plain) || (int)($plain['status'] ?? 0) !== 200 || !is_array($plainData)
            || !self::sameBase($data, $plainData)) {
            return $result;
        }

        $own = [];
        foreach (($captured['own_quotes'] ?? []) as $quote) {
            if (is_array($quote) && (int)($quote['client_id'] ?? 0) === $clientId
                && (int)($quote['product_id'] ?? 0) === $productId) {
                $own[] = $quote;
            }
        }
        if (count($own) !== 1 || !self::positiveMoney($own[0]['discount'] ?? null)
            || !self::positiveMoney($plainData['discount'] ?? null)
            || bccomp((string)$own[0]['discount'], (string)$plainData['discount'], 2) !== 0) {
            return $result;
        }

        $gradeTotal = bcmul((string)$own[0]['discount'], (string)($qty - 1), 2);
        $remaining = bcsub((string)$data['price_total'], $gradeTotal, 2);
        if (bccomp($remaining, '0', 2) < 0) return $result;
        Grades::adoptNativeQuote($own[0]);
        $result['data']['discount'] = (string)$own[0]['discount'];
        $result['data']['price_client_level_discount'] = $gradeTotal;
        $result['data']['price_total'] = $remaining;
        return $result;
    }

    private static function oneSuccessfulCoupon($results): ?array
    {
        if (!is_array($results)) return null;
        $successful = [];
        foreach ($results as $entry) {
            if (is_array($entry) && (int)($entry['status'] ?? 0) === 200) {
                if (!isset($entry['data']) || !is_array($entry['data'])) return null;
                $successful[] = $entry['data'];
            }
        }
        return count($successful) === 1 ? $successful[0] : null;
    }

    private static function positiveMoney($value): bool
    {
        return is_scalar($value) && is_numeric($value) && bccomp((string)$value, '0', 2) > 0;
    }

    private static function zeroMoney($value): bool
    {
        return is_scalar($value) && is_numeric($value) && bccomp((string)$value, '0', 2) === 0;
    }

    private static function sameBase(array $original, array $plain): bool
    {
        if (!self::positiveMoney($plain['price'] ?? null)
            || bccomp((string)$original['price'], (string)$plain['price'], 2) !== 0) return false;
        foreach (['discount_order_price', 'duration', 'sub_host'] as $field) {
            if (array_key_exists($field, $original) !== array_key_exists($field, $plain)) return false;
            if (!array_key_exists($field, $original)) continue;
            if ($field === 'discount_order_price') {
                if (!is_scalar($original[$field]) || !is_numeric($original[$field])
                    || !is_scalar($plain[$field]) || !is_numeric($plain[$field])
                    || bccomp((string)$original[$field], (string)$plain[$field], 2) !== 0) return false;
            } elseif ($original[$field] !== $plain[$field]) return false;
        }
        return true;
    }
}
