<?php

namespace App\Services\Salla;

use App\Models\SallaAutomation;

/** قيم متغيرات القالب من الطلب أو السلة. */
final class SallaMessage
{
    private const ITEMS_LENGTH = 200;
    private const THREE_DECIMALS = ['KWD', 'BHD', 'OMR', 'JOD'];

    /** علامة رسائل سلة الآلية في metadata المحادثة: ليست رد موظف. */
    public const METADATA_MARKER = 'salla_auto';
    /** رد آلي أجاب العميل، فلا ينتظر الموظف (تقرير سرعة الرد). */
    public const ANSWERED_MARKER = 'salla_answered';

    public function __construct(
        private readonly ?SallaOrder $order,
        private readonly array $cart,
        private readonly ?string $tracking,
        /** @var callable(): list<array> منتجات الطلب، تُقرأ عند الحاجة. */
        private $items,
        private readonly string $locale,
    ) {
    }

    /** @return list<string> ما يصلح لقالب هذه القاعدة. سلة لا ترسل أسماء منتجات السلة المتروكة. */
    public static function fields(string $event): array
    {
        $order = ['customer', 'reference', 'total', 'status', 'order_url', 'items'];

        return match ($event) {
            SallaAutomation::CART => ['customer', 'total', 'cart_url'],
            SallaAutomation::TRACKING => [...$order, 'tracking_url'],
            SallaAutomation::RATING => [...$order, 'rating_url'],
            default => $order,
        };
    }

    public static function isLink(string $field): bool
    {
        return str_ends_with($field, '_url');
    }

    public function value(string $field): ?string
    {
        return match ($field) {
            'customer' => $this->order ? $this->order->customerName() : ($this->cart['customer']['name'] ?? null),
            'reference' => $this->order?->reference(),
            'status' => $this->order?->statusName(),
            'total' => $this->money($this->order ? $this->order->total() : (array) ($this->cart['total'] ?? [])),
            'items' => $this->itemNames(),
            'order_url' => $this->order?->url('customer'),
            'rating_url' => $this->order?->url('rating'),
            'cart_url' => SallaOrder::link($this->cart['checkout_url'] ?? null),
            'tracking_url' => $this->tracking,
            default => null,
        };
    }

    private function money(array $total): ?string
    {
        if (!is_numeric($total['amount'] ?? null)) {
            return null;
        }
        $currency = (string) ($total['currency'] ?? '');
        $decimals = in_array($currency, self::THREE_DECIMALS, true) ? 3 : 2;
        $amount = rtrim(rtrim(number_format((float) $total['amount'], $decimals, '.', ''), '0'), '.');

        return trim($amount . ' ' . ($currency === 'SAR' && $this->locale === 'ar' ? 'ريال' : $currency));
    }

    private function itemNames(): string
    {
        $names = [];
        foreach (($this->items)() as $item) {
            $name = trim((string) ($item['name'] ?? ''));
            $quantity = (int) ($item['quantity'] ?? 1);
            if ($name !== '') {
                $names[] = $quantity > 1 ? "{$name} × {$quantity}" : $name;
            }
        }
        $text = implode($this->locale === 'ar' ? '، ' : ', ', $names);

        return mb_strlen($text) > self::ITEMS_LENGTH ? rtrim(mb_substr($text, 0, self::ITEMS_LENGTH - 1)) . '…' : $text;
    }
}
