<?php

namespace App\Services\Lumora;

use App\Models\LumoraConnection;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * ملف العميل كما تعرضه الواجهة: قائمة حقول مسموحة، وما عداها لا يخرج.
 *
 * الملف يُحفظ مشفّراً دقيقتين. إخفاء الأرقام بعد القراءة منه، لأن المدير
 * والموظف يقرآن النسخة نفسها. «غير موجود» والأخطاء لا تُحفظ.
 */
class LumoraCustomerFile
{
    private const SECONDS = 120;
    private const LIST_SECONDS = 600;
    /** 4 صفحات × 25: مئة حجز قادم، في ميزانية قراءة واحدة. */
    private const FUTURE_PAGES = 4;

    private LumoraClient $client;

    /** @param  LumoraClient|null  $client  للخلفية (LumoraClient::background)، وإلا عميل المحادثة. */
    public function __construct(private LumoraConnection $connection, private string $phone, ?LumoraClient $client = null)
    {
        $this->client = $client ?? new LumoraClient($connection);
    }

    public function client(): LumoraClient
    {
        return $this->client;
    }

    /** @return array{branch: array, id: string, customer: array, bookings: array}|array{state: string} */
    public function open(?string $branchId, bool $refresh): array
    {
        $unavailable = false;

        foreach ($branchId !== null ? [$this->connection->branch($branchId)] : $this->connection->branches as $branch) {
            try {
                $file = $this->inBranch($branch, $refresh);
            } catch (LumoraException $e) {
                if ($e->state !== LumoraException::BRANCH) {
                    throw $e;
                }
                $unavailable = true;

                continue;
            }

            if ($file !== null) {
                return $file;
            }
        }

        return ['state' => $unavailable ? LumoraException::BRANCH : 'not_found'];
    }

    private function inBranch(array $branch, bool $refresh): ?array
    {
        if (!$refresh && is_string($stored = Cache::get($this->key($branch['id'])))) {
            return decrypt($stored);
        }

        $id = $this->customerId($branch['id']);
        if ($id === null) {
            return null;
        }
        if ($id === '') {
            return ['state' => 'ambiguous'];
        }

        $file = [
            'branch' => $branch,
            'id' => $id,
            'customer' => $this->customer($branch['id'], $this->client->get("/clients/{$id}", ['branch_id' => $branch['id']])['data'] ?? []),
            'bookings' => $this->bookings($branch['id'], $id),
        ];
        Cache::put($this->key($branch['id']), encrypt($file), self::SECONDS);

        return $file;
    }

    public function forget(string $branchId): void
    {
        Cache::forget($this->key($branchId));
    }

    /** null = غير موجود، '' = أكثر من عميل بالرقم نفسه. يُقرأ من لامورا دائماً. */
    public function customerId(string $branchId): ?string
    {
        $rows = $this->client->get('/clients', ['branch_id' => $branchId, 'phone' => $this->phone, 'per_page' => 100])['data'] ?? [];
        $same = array_values(array_filter($rows, fn ($row) => $this->samePhone($row['phone'] ?? null, $row['phone_country_code'] ?? null)));

        return match (count($same)) {
            0 => null,
            1 => (string) $same[0]['id'],
            default => '',
        };
    }

    /**
     * لامورا تُرجع الرقم محلياً («0551234567» ومعه «+966») أو دولياً.
     * لا نعرض ملفاً قبل أن نتأكد أنه لهذا الرقم بعينه.
     */
    private function samePhone(?string $phone, ?string $countryCode): bool
    {
        $wanted = preg_replace('/\D/', '', $this->phone);
        $digits = preg_replace('/\D/', '', (string) $phone);
        $code = preg_replace('/\D/', '', (string) $countryCode);

        return $digits === $wanted
            || $digits === '00' . $wanted
            || ($code !== '' && $code . preg_replace('/^0/', '', $digits) === $wanted);
    }

    public function bookings(string $branchId, string $customerId, ?string $cursor = null): array
    {
        $json = $this->client->get('/bookings', array_filter([
            'branch_id' => $branchId,
            'customer_id' => $customerId,
            'sort' => '-start_at',
            'per_page' => 25,
            'cursor' => $cursor,
        ]));

        return [
            'items' => array_map([self::class, 'booking'], $json['data'] ?? []),
            'next_cursor' => $json['meta']['next_cursor'] ?? null,
        ];
    }

    /**
     * الحجوزات التي لم يأتِ موعدها. لامورا ترتّب الأبعد أولاً، فنقرأ الصفحات
     * حتى أول حجز فات موعده: عميل له حجوزات متكررة كثيرة لا تضيع أقربها.
     *
     * @return list<array>
     */
    public function futureBookings(string $branchId, string $customerId): array
    {
        $items = [];
        $cursor = null;
        for ($page = 0; $page < self::FUTURE_PAGES; $page++) {
            $read = $this->bookings($branchId, $customerId, $cursor);
            foreach ($read['items'] as $row) {
                if (!$row['start_at']) {
                    continue;
                }
                if (!CarbonImmutable::parse($row['start_at'])->isFuture()) {
                    return $items;
                }
                $items[] = $row;
            }
            if (!($cursor = $read['next_cursor'])) {
                break;
            }
        }

        return $items;
    }

    public static function booking(array $row): array
    {
        $services = collect($row['services'] ?? []);

        return [
            'id' => (string) ($row['id'] ?? ''),
            'branch_id' => $row['branch_id'] ?? null,
            'reference' => $row['reference'] ?? null,
            'status' => $row['status'] ?? null,
            'start_at' => $row['start_at'] ?? null,
            'end_at' => $row['end_at'] ?? null,
            'is_stay' => (bool) ($row['is_stay'] ?? false),
            'services' => $services->pluck('service_name')->filter()->values()->all(),
            'employees' => $services->pluck('employee_name')->filter()->unique()->values()->all(),
            'service_ids' => $services->pluck('service_id')->filter()->unique()->values()->all(),
            'employee_id' => $services->pluck('employee_id')->filter()->first(),
            'total' => $row['total'] ?? null,
            'changeable' => LumoraBookingChange::changeable($row),
            'movable' => LumoraBookingChange::movable($row),
        ];
    }

    private function customer(string $branchId, array $row): array
    {
        $addresses = collect($row['addresses'] ?? []);

        return [
            'name' => $row['name'] ?? null,
            'phone' => $this->phone,
            'email' => $row['email'] ?? null,
            'avatar_url' => $row['avatar_url'] ?? null,
            'gender' => $row['gender'] ?? null,
            'date_of_birth' => $row['date_of_birth'] ?? null,
            'preferred_language' => $row['preferred_language'] ?? null,
            'notes' => $row['notes'] ?? null,
            'referral_code' => $row['referral_code'] ?? null,
            'country' => ($addresses->firstWhere('is_default', true) ?? $addresses->first())['country'] ?? null,
            'last_visit_at' => $row['last_visit_at'] ?? null,
            'total_bookings' => $row['total_bookings'] ?? null,
            'total_spent' => $row['total_spent'] ?? null,
            'favorite_branch' => $row['favorite_branch']['name'] ?? null,
            'tags' => $this->names('/client-tags', 'client_tags:read', $branchId, $row['tag_ids'] ?? []),
            'groups' => $this->names('/client-groups', 'client_groups:read', $branchId, $row['group_ids'] ?? []),
            'addresses' => $addresses->map(fn ($a) => array_intersect_key($a, array_flip([
                'label', 'type', 'address_line', 'apartment', 'building', 'district', 'street', 'city', 'region', 'postal_code', 'country', 'additional_info', 'is_default',
            ])))->values()->all(),
            'emergency_contacts' => collect($row['emergency_contacts'] ?? [])->map(fn ($c) => [
                'name' => $c['name'] ?? null,
                'relation' => $c['relation'] ?? null,
                'phone' => trim(($c['phone_country_code'] ?? '') . ' ' . ($c['phone'] ?? '')),
            ])->values()->all(),
        ];
    }

    /** أسماء الوسوم أو المجموعات. فشلها لا يُخفي الملف. */
    private function names(string $path, string $scope, string $branchId, array $ids): array
    {
        if ($ids === [] || !$this->connection->hasScopes([$scope])) {
            return [];
        }

        try {
            $rows = Cache::remember(
                "lumora_list_{$this->connection->id}_{$this->connection->version}_{$branchId}_{$path}",
                self::LIST_SECONDS,
                fn () => array_map(
                    fn ($row) => ['id' => $row['id'], 'name' => $row['name'] ?? '', 'color' => $row['color'] ?? null],
                    $this->client->all($path, ['branch_id' => $branchId])[0]
                )
            );
        } catch (LumoraException $e) {
            if ($e->state === LumoraException::SCOPE) {
                return [];
            }
            throw $e;
        }

        return array_values(array_map(
            fn ($row) => ['name' => $row['name'], 'color' => $row['color']],
            array_filter($rows, fn ($row) => in_array($row['id'], $ids, true))
        ));
    }

    /** إخفاء الأرقام للموظف، كما تُخفى في بقية المحادثات. */
    public static function maskNumbers(array $customer): array
    {
        $customer['phone'] = Str::mask($customer['phone'], '*', 4);
        $customer['emergency_contacts'] = array_map(
            fn ($c) => ['phone' => Str::mask($c['phone'], '*', 4)] + $c,
            $customer['emergency_contacts']
        );

        return $customer;
    }

    /** الملف الصحي: برمز مستقل، ولا يُحفظ. */
    public function health(string $branchId, string $customerId): array
    {
        $row = $this->client->get("/clients/{$customerId}", ['branch_id' => $branchId], 'health')['data'] ?? [];

        return array_intersect_key((array) ($row['health_profile'] ?? []), array_flip([
            'allergies', 'is_pregnant', 'pregnancy_month', 'has_surgeries', 'surgery_notes', 'is_smoker',
            'has_private_doctor', 'doctor_name', 'doctor_phone', 'hospital_name',
        ]));
    }

    private function key(string $branchId): string
    {
        // file2: ملف خزّنته النسخة السابقة بلا أزرار التغيير لا يُقرأ.
        return "lumora_file2_{$this->connection->id}_{$this->connection->version}_{$branchId}_" . sha1($this->phone);
    }
}
