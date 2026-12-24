<?php

namespace App\Services\Salla;

use App\Models\SallaConnection;
use App\Models\SallaWebhookEvent;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** يقبل أحداث سلة ويحفظها، ثم يوزعها على الربط والقواعد. */
class SallaEvents
{
    public const MAX_BYTES = 512 * 1024;

    private const APP_EVENTS = ['app.store.authorize', 'app.settings.updated', 'app.uninstalled'];
    /** ترتيبها غير مضمون، ونحكم بحال الطلب نفسه لا باسم الحدث. */
    private const ORDER_EVENTS = ['order.created', 'order.updated', 'order.status.updated', 'order.payment.updated', 'order.cancelled'];
    private const SHIPMENT_EVENTS = ['shipment.creating', 'shipment.created', 'shipment.updated', 'order.shipment.creating', 'order.shipment.created'];
    private const CART_EVENTS = ['abandoned.cart', 'abandoned.cart.purchased'];

    /** المفتاح السري كما هو في هيدر Authorization، بلا Bearer. */
    public static function authentic(Request $request): bool
    {
        $secret = (string) config('services.salla.webhook_secret');

        return $secret !== '' && hash_equals($secret, (string) $request->header('Authorization'));
    }

    /**
     * يحفظ حدثاً نستخدمه. أحداث التطبيق تُحفظ دائماً، وأحداث المتجر حين يكون
     * مربوطاً بمنشأة والإضافة مفتوحة لها.
     *
     * @return int|null null = مكرر أو لا نستخدمه.
     */
    public static function store(array $event, string $raw): ?int
    {
        $name = (string) $event['event'];
        $merchantId = (int) $event['merchant'];

        if (!in_array($name, self::APP_EVENTS, true)) {
            if (!in_array($name, [...self::ORDER_EVENTS, ...self::SHIPMENT_EVENTS, ...self::CART_EVENTS], true)) {
                return null;
            }
            $organizationId = (int) SallaConnection::where('merchant_id', $merchantId)->value('organization_id');
            if ($organizationId === 0 || !SallaConnector::moduleEnabled($organizationId)) {
                return null;
            }
        }

        $hash = hash('sha256', $raw);
        $fresh = new SallaWebhookEvent(['payload' => (array) ($event['data'] ?? [])]);
        $inserted = DB::table('salla_webhook_events')->insertOrIgnore([
            'merchant_id' => $merchantId,
            'body_hash' => $hash,
            'event' => $name,
            'occurred_at' => self::time($event['created_at'] ?? null),
            'payload' => $fresh->getAttributes()['payload'],
            'status' => SallaWebhookEvent::PENDING,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $inserted ? (int) SallaWebhookEvent::where('merchant_id', $merchantId)->where('body_hash', $hash)->value('id') : null;
    }

    /**
     * «2026-12-23 21:01:00» بتوقيت الرياض لأحداث التطبيق، و
     * «Wed Dec 23 2026 21:44:21 GMT+0300» لأحداث المتجر.
     */
    public static function time(mixed $value): CarbonImmutable
    {
        try {
            $time = is_string($value) && $value !== '' ? CarbonImmutable::parse($value, 'Asia/Riyadh')->setTimezone(config('app.timezone')) : null;
        } catch (\Throwable) {
            $time = null;
        }

        // تاريخ في المستقبل كان سيجعل كل ما بعده «أقدم» منه.
        return $time !== null && $time->isPast() ? $time : CarbonImmutable::now();
    }

    public function process(SallaWebhookEvent $event): void
    {
        $data = (array) $event->payload;
        $connector = app(SallaConnector::class);

        if ($event->event === 'app.store.authorize') {
            if (filled($data['access_token'] ?? null)) {
                $connector->install($event->merchant_id, $data, $event->occurred_at);
            }

            return;
        }
        if ($event->event === 'app.uninstalled') {
            $connector->uninstall($event->merchant_id, $event->occurred_at);

            return;
        }
        if ($event->event === 'app.settings.updated') {
            $code = $data['settings']['link_code'] ?? null;
            if (is_string($code) && trim($code) !== '') {
                $connector->link($event->merchant_id, $code);
            }

            return;
        }

        $connection = SallaConnection::where('merchant_id', $event->merchant_id)->whereNotNull('organization_id')->first();
        if ($connection === null) {
            return;
        }

        $rules = app(SallaAutomations::class);
        match (true) {
            in_array($event->event, self::ORDER_EVENTS, true) => $rules->fromOrder($connection, new SallaOrder((array) ($data['order'] ?? $data)), $event),
            // «order.shipment.*» يحمل الطلب كله.
            in_array($event->event, self::SHIPMENT_EVENTS, true) => isset($data['order_id'])
                ? $rules->fromShipment($connection, $data, $event)
                : $rules->fromOrder($connection, new SallaOrder($data), $event),
            $event->event === 'abandoned.cart' => $rules->fromCart($connection, $data, $event),
            $event->event === 'abandoned.cart.purchased' => SallaReport::purchased($connection, $data, $event),
            default => null,
        };
    }
}
