<?php

namespace App\Services\Salla;

use App\Models\SallaAutomation;
use Carbon\CarbonImmutable;

/** طلب من سلة، من حدث أو من الـ API: الشكلان يختلفان في رقم العميل والمنتجات. */
final class SallaOrder
{
    /** «بانتظار الدفع» و«بانتظار المراجعة»: لم يبدأ المتجر في تجهيزه. */
    public const WAITING = ['payment_pending', 'under_review'];
    private const VOID = ['canceled', 'deleted'];
    /** شحنة وصلت أو أُلغيت أو تعود: رابطها لا يفيد العميل. */
    private const SHIPMENT_DONE = ['delivered', 'cancelled', 'canceled', 'deleted', 'returned', 'returning', 'return_to_origin', 'return_in_progress', 'restoring', 'restored'];

    public function __construct(private readonly array $data)
    {
    }

    public function id(): int
    {
        return (int) ($this->data['id'] ?? 0);
    }

    public function reference(): string
    {
        return (string) ($this->data['reference_id'] ?? $this->id());
    }

    public function slug(): string
    {
        return (string) ($this->data['status']['slug'] ?? '');
    }

    /** الاسم الذي سمّاه التاجر للحالة، ثم اسم سلة. */
    public function statusName(): string
    {
        return (string) ($this->data['status']['customized']['name'] ?? $this->data['status']['name'] ?? '');
    }

    /**
     * متى بدأت الحال الحالية، من سجل الطلب (الأحدث أولاً).
     *
     * الملاحظة تكتب صفاً بالحال نفسها، فالبداية هي أقدم صف متصل بها. حال سمّاها
     * التاجر («جاري الخياطة») اسمها في السجل غير اسمها في الطلب، وslug واحد. null = السجل لا يطابق الطلب.
     */
    public function statusSince(array $history): ?CarbonImmutable
    {
        $since = null;
        foreach ($history as $row) {
            $same = isset($row['customized']['slug']) ? $row['customized']['slug'] === $this->slug() : ($row['status'] ?? null) === ($this->data['status']['name'] ?? '');
            if (!$same) {
                break;
            }
            $since = self::time($row['created_at'] ?? null) ?? $since;
        }

        return $since;
    }

    public function isCod(): bool
    {
        return ($this->data['payment_method'] ?? null) === 'cod';
    }

    public function isWaiting(): bool
    {
        return in_array($this->slug(), self::WAITING, true);
    }

    public function phone(): ?string
    {
        return SallaPhone::ofCustomer((array) ($this->data['customer'] ?? []));
    }

    public function customerName(): ?string
    {
        $customer = (array) ($this->data['customer'] ?? []);

        return trim((string) ($customer['first_name'] ?? '')) ?: (trim((string) ($customer['full_name'] ?? '')) ?: null);
    }

    public function total(): array
    {
        return (array) ($this->data['amounts']['total'] ?? $this->data['total'] ?? []);
    }

    public function placedAt(): ?CarbonImmutable
    {
        return self::time($this->data['date'] ?? null);
    }

    public static function time(mixed $date): ?CarbonImmutable
    {
        return is_array($date) && filled($date['date'] ?? null)
            ? CarbonImmutable::parse($date['date'], $date['timezone'] ?? 'Asia/Riyadh')->setTimezone(config('app.timezone'))
            : null;
    }

    public function url(string $kind): ?string
    {
        return self::link($this->data['urls'][$kind] ?? null);
    }

    /** سلة ترسل "0" أو null أو رقماً مكان رابط لم يصدر بعد. */
    public static function link(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return preg_match('#^https?://\S+$#i', $value) === 1 ? $value : null;
    }

    /** رابط تتبع شحنة إلى العميل: شحنة الإرجاع رابطها للمتجر. */
    public static function tracking(array $shipment): ?string
    {
        return ($shipment['type'] ?? null) === 'return' ? null : self::link($shipment['tracking_link'] ?? null);
    }

    public static function shipmentDone(array $shipment): bool
    {
        return in_array($shipment['status'] ?? null, self::SHIPMENT_DONE, true);
    }

    /** @return array<int, string> رقم الشحنة ← رابط تتبعها، لما صدر رابطه. */
    public function trackingLinks(): array
    {
        $links = [];
        foreach ((array) ($this->data['shipments'] ?? []) as $shipment) {
            $link = self::tracking($shipment);
            if ($link !== null && !empty($shipment['id'])) {
                $links[(int) $shipment['id']] = $link;
            }
        }

        return $links;
    }

    /** هل ما زال الطلب على الحال التي من أجلها الرسالة؟ */
    public function fits(string $event): bool
    {
        return match ($event) {
            SallaAutomation::COD => $this->isCod() && $this->isWaiting(),
            SallaAutomation::PAYMENT => !$this->isCod() && $this->slug() === 'payment_pending',
            SallaAutomation::RATING => in_array($this->slug(), ['delivered', 'completed'], true),
            SallaAutomation::NEW_ORDER, SallaAutomation::TRACKING => $this->slug() !== '' && !in_array($this->slug(), self::VOID, true),
            default => $this->slug() === $event,
        };
    }
}
