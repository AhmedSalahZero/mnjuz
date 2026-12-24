<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Services\Salla\SallaClient;
use App\Services\Salla\SallaContactGate;
use App\Services\Salla\SallaException;
use App\Services\Salla\SallaOrder;
use App\Services\Salla\SallaPhone;
use Illuminate\Http\JsonResponse;
use Illuminate\Session\NullSessionHandler;

/**
 * طلبات العميل من سلة داخل محادثته، تُقرأ وقت فتحها ولا تُحفظ عندنا.
 *
 * كل رد فيه state: الواجهة تعامل أي رد بدونه على أنه «غير متاح».
 */
class SallaOrderController extends Controller
{
    private const SHOWN = 10;
    /** حسابات بالرقم نفسه في المتجر. */
    private const MAX_CUSTOMERS = 3;

    public function index(string $uuid): JsonResponse
    {
        return $this->answer($uuid, function (SallaClient $client, string $phone) {
            $customers = collect($client->searchCustomers(ltrim($phone, '+')))
                ->filter(fn (array $customer) => SallaPhone::ofCustomer($customer) === $phone)
                ->take(self::MAX_CUSTOMERS);
            if ($customers->isEmpty()) {
                return ['state' => 'not_found'];
            }

            return ['state' => 'ok', 'orders' => $customers
                ->flatMap(fn (array $customer) => $client->customerOrders((int) $customer['id'], self::SHOWN))
                ->sortByDesc(fn (array $order) => (new SallaOrder($order))->placedAt()?->timestamp ?? 0)
                ->take(self::SHOWN)
                ->map(fn (array $order) => $this->view($order))
                ->values()->all()];
        });
    }

    /** الشحنات عند فتح الطلب: طلب إضافي من سلة لكل واحد. */
    public function show(string $uuid, int $order): JsonResponse
    {
        return $this->answer($uuid, function (SallaClient $client, string $phone) use ($order) {
            // رقم الطلب من المتصفح: يجب أن يكون لصاحب المحادثة.
            if ((new SallaOrder($client->order($order)))->phone() !== $phone) {
                return ['state' => 'not_found'];
            }

            return ['state' => 'ok', 'shipments' => array_map(fn (array $shipment) => [
                'id' => (int) ($shipment['id'] ?? 0),
                'courier' => $shipment['courier_name'] ?? null,
                'number' => filled($shipment['tracking_number'] ?? null) ? (string) $shipment['tracking_number'] : null,
                'url' => SallaOrder::link($shipment['tracking_link'] ?? null),
            ], $client->shipments($order))];
        });
    }

    private function view(array $data): array
    {
        $order = new SallaOrder($data);
        $total = $order->total();

        return [
            'id' => $order->id(),
            'reference' => $order->reference(),
            'status' => $order->statusName(),
            'slug' => $order->slug(),
            'date' => $order->placedAt()?->toIso8601String(),
            'total' => ['amount' => $total['amount'] ?? null, 'currency' => $total['currency'] ?? null],
            'items' => array_map(fn (array $item) => ['name' => (string) ($item['name'] ?? ''), 'quantity' => (int) ($item['quantity'] ?? 1)], array_values((array) ($data['items'] ?? []))),
            'url' => $order->url('admin'),
        ];
    }

    private function answer(string $uuid, callable $work): JsonResponse
    {
        $gate = SallaContactGate::open($uuid, auth()->user());

        // طلب بطيء بدأ قبل تبديل المنشأة كان سيعيد حفظ الجلسة القديمة بعده.
        session()->setHandler(new NullSessionHandler());

        if ($gate->refusal !== null) {
            $payload = ['state' => $gate->refusal];
        } else {
            try {
                $payload = $work(new SallaClient($gate->connection), $gate->phone);
            } catch (SallaException $e) {
                $payload = ['state' => $e->state];
            }
        }

        return response()->json($payload)->header('Cache-Control', 'no-store, private');
    }
}
