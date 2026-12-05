<?php

namespace App\Services\Lumora;

use App\Http\Requests\StoreCampaign;
use App\Models\Contact;
use App\Models\LumoraConnection;
use App\Models\LumoraSyncedBooking;
use App\Models\LumoraSyncedClient;
use App\Models\LumoraSyncState;
use App\Models\Organization;
use App\Services\ChatImport\ChatImportException;
use App\Services\ChatImport\ContactResolver;
use App\Services\Messaging\Channel;
use App\Services\Subscription\PlanUsage;
use App\Services\SubscriptionService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * جمهور حملة من عملاء لامورا، من النسخة المحلية.
 *
 * يُحسب وقت الحفظ: من يطابق، ومن له جهة اتصال واتساب، ومن تُنشأ له ضمن حد
 * الباقة. الحملة تُحفظ «جهات محددة»، فالإرسال وكل ما يقرؤها لا يتغيّر.
 */
class LumoraAudience
{
    public const STATUSES = ['pending', 'confirmed', 'completed', 'cancelled', 'no_show'];
    private const NAMES_SECONDS = 600;

    /** الربط الذي تُبنى منه الحملة، أو null إن لم تُتح لامورا للمنشأة. */
    public static function connection(int $organizationId): ?LumoraConnection
    {
        if (!LumoraContactGate::moduleEnabled($organizationId)) {
            return null;
        }

        return LumoraConnection::where('organization_id', $organizationId)->where('status', 'active')->first();
    }

    /** @throws ValidationException */
    public static function filters(LumoraConnection $connection, mixed $input): array
    {
        $input = is_string($input) ? json_decode($input, true) : $input;
        $branchIds = array_column($connection->branches, 'id');

        $validator = Validator::make(['f' => is_array($input) ? $input : null], [
            'f' => ['required', 'array'],
            'f.branch_ids' => ['nullable', 'array'],
            'f.branch_ids.*' => ['string', Rule::in($branchIds)],
            'f.tag_ids' => ['nullable', 'array', 'max:20'],
            'f.tag_ids.*' => ['string', 'max:64'],
            'f.group_ids' => ['nullable', 'array', 'max:20'],
            'f.group_ids.*' => ['string', 'max:64'],
            'f.segment_ids' => ['nullable', 'array', 'max:20'],
            'f.segment_ids.*' => ['string', 'max:64'],
            'f.last_visit_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'f.booking_status' => ['nullable', Rule::in(self::STATUSES)],
            'f.booking_from' => ['nullable', 'required_with:f.booking_status', 'date_format:Y-m-d'],
            'f.booking_to' => ['nullable', 'required_with:f.booking_status', 'date_format:Y-m-d', 'after_or_equal:f.booking_from'],
        ]);
        if ($validator->fails()) {
            throw ValidationException::withMessages(['lumora_audience' => __('Check the Lumora filters.')]);
        }

        $f = $validator->validated()['f'];
        $filters = array_filter([
            'branch_ids' => array_values(array_unique($f['branch_ids'] ?? [])),
            'tag_ids' => array_values(array_unique($f['tag_ids'] ?? [])),
            'group_ids' => array_values(array_unique($f['group_ids'] ?? [])),
            'segment_ids' => array_values(array_unique($f['segment_ids'] ?? [])),
            'last_visit_days' => isset($f['last_visit_days']) ? (int) $f['last_visit_days'] : null,
            'booking_status' => $f['booking_status'] ?? null,
            'booking_from' => !empty($f['booking_status']) ? $f['booking_from'] : null,
            'booking_to' => !empty($f['booking_status']) ? $f['booking_to'] : null,
        ], fn ($value) => $value !== null && $value !== []);

        // بلا مرشّح واحد على الأقل تصير الحملة «كل عملاء لامورا».
        if (array_diff(array_keys($filters), ['branch_ids']) === []) {
            throw ValidationException::withMessages(['lumora_audience' => __('Choose at least one Lumora filter.')]);
        }

        return $filters;
    }

    /** أرقام من يطابق، مرتبة. @return list<string> */
    public function phones(LumoraConnection $connection, array $filters): array
    {
        return $this->query($connection, $filters)->distinct()->orderBy('phone_e164')->pluck('phone_e164')->all();
    }

    /**
     * @return array{matched: int, existing: int, to_create: int, over_limit: int, blocked: int, capped: int, synced_at: ?string, sync_running: bool}
     */
    public function preview(LumoraConnection $connection, array $filters): array
    {
        $plan = $this->split((int) $connection->organization_id, $this->phones($connection, $filters));

        return [
            'matched' => $plan['matched'],
            'existing' => count($plan['existing']),
            'to_create' => count($plan['create']),
            'over_limit' => $plan['over_limit'],
            'blocked' => $plan['blocked'],
            'capped' => $plan['capped'],
        ] + self::syncStatus($connection);
    }

    /**
     * من يصله ومن يُنشأ له، دون إنشاء شيء (فحص الحفظ).
     *
     * @return array{matched: int, existing: array<string, int>, create: list<string>, over_limit: int, blocked: int, capped: int}
     */
    public function plan(LumoraConnection $connection, array $filters): array
    {
        return $this->split((int) $connection->organization_id, $this->phones($connection, $filters));
    }

    /**
     * معرّفات جهات الاتصال، وتُنشأ الناقصة. يُستدعى داخل معاملة حفظ الحملة:
     * فشل الحفظ لا يترك جهات جديدة.
     *
     * @return list<int>
     */
    public function contactIds(LumoraConnection $connection, array $filters): array
    {
        $organizationId = (int) $connection->organization_id;
        // حملتان معاً لا تتجاوزان حد جهات الاتصال معاً.
        Organization::whereKey($organizationId)->lockForUpdate()->first();

        $plan = $this->split($organizationId, $this->phones($connection, $filters));
        $ids = array_values($plan['existing']);

        if ($plan['create'] !== []) {
            $names = LumoraSyncedClient::where('connection_id', $connection->id)->whereIn('phone_e164', $plan['create'])
                ->orderBy('id')->get(['phone_e164', 'name'])->unique('phone_e164')->pluck('name', 'phone_e164');

            // بالجملة كاستيراد المحادثات: findOrCreateByPhone يمسح جهات المنشأة
            // كلها لكل رقم جديد، وآلاف الأرقام داخل طلب واحد تتجاوز مهلته.
            try {
                $created = (new ContactResolver($organizationId))->resolveOrCreate(
                    array_combine($plan['create'], array_map(fn ($phone) => isset($names[$phone]) ? mb_substr((string) $names[$phone], 0, 128) : null, $plan['create'])),
                    (int) (auth()->id() ?? 0)
                );
            } catch (ChatImportException) {
                // رقم أنشأته رسالة واردة أثناء الحفظ ولا تراه هذه المعاملة بعد.
                // الحفظ يُلغى كله، والمحاولة التالية تجده.
                throw ValidationException::withMessages(['lumora_audience' => __('The Lumora customers changed while saving. Try again.')]);
            }
            foreach ($created as $row) {
                $ids[] = $row['id'];
            }
        }

        sort($ids);

        return array_values(array_unique($ids));
    }

    /**
     * من له جهة اتصال، ومن تُنشأ له، ومن لا يصله شيء.
     *
     * @param  list<string>  $phones
     * @return array{matched: int, existing: array<string, int>, create: list<string>, over_limit: int, blocked: int, capped: int}
     */
    private function split(int $organizationId, array $phones): array
    {
        $existing = [];
        $blocked = [];
        foreach (array_chunk($phones, 1000) as $chunk) {
            Contact::withTrashed()->where('organization_id', $organizationId)->whereIn('phone', $chunk)
                ->orderBy('id')->get(['id', 'phone', 'channel', 'deleted_at'])
                ->each(function (Contact $contact) use (&$existing, &$blocked) {
                    $whatsapp = $contact->channel === null || $contact->channel === Channel::WHATSAPP;
                    if ($contact->deleted_at === null && $whatsapp) {
                        $existing[$contact->phone] ??= (int) $contact->id;
                    } else {
                        // حذفها الموظف، أو الرقم لجهة على قناة أخرى.
                        $blocked[$contact->phone] = true;
                    }
                });
        }
        $blocked = array_diff_key($blocked, $existing);

        // أرقام محفوظة بصيغة قديمة (بلا «+» أو بفواصل).
        $unknown = array_values(array_filter($phones, fn ($p) => !isset($existing[$p]) && !isset($blocked[$p])));
        if ($unknown !== []) {
            $existing += (new ContactResolver($organizationId))->lookup($unknown);
            $blocked += $this->deletedOldFormat($organizationId, array_values(array_diff($unknown, array_keys($existing))));
        }

        $missing = array_values(array_filter($phones, fn ($p) => !isset($existing[$p]) && !isset($blocked[$p])));
        $room = $this->room($organizationId);
        $create = $room === null ? $missing : array_slice($missing, 0, $room);
        $overLimit = count($missing) - count($create);

        // حد «جهات محددة» في الحملة الواحدة.
        $max = StoreCampaign::maxSelectedContacts();
        $capped = max(0, count($existing) + count($create) - $max);
        if ($capped > 0) {
            $existing = array_slice($existing, 0, $max, true);
            $create = array_slice($create, 0, max(0, $max - count($existing)));
        }

        return ['matched' => count($phones), 'existing' => $existing, 'create' => $create, 'over_limit' => $overLimit, 'blocked' => count($blocked), 'capped' => $capped];
    }

    /**
     * جهات حذفها الموظف وأرقامها بصيغة قديمة: لا تُنشأ لها جهة جديدة.
     *
     * @param  list<string>  $phones
     * @return array<string, true>
     */
    private function deletedOldFormat(int $organizationId, array $phones): array
    {
        if ($phones === []) {
            return [];
        }

        $wanted = array_fill_keys(array_map(fn ($p) => ltrim($p, '+'), $phones), true);
        $deleted = [];
        Contact::onlyTrashed()->where('organization_id', $organizationId)->whereNotNull('phone')
            ->where('phone', 'not regexp', '^\\+[0-9]+$')
            ->select(['id', 'phone'])->cursor()
            ->each(function (Contact $contact) use ($wanted, &$deleted) {
                $digits = (string) preg_replace('/\D/', '', (string) $contact->getRawOriginal('phone'));
                if (str_starts_with($digits, '00')) {
                    $digits = substr($digits, 2);
                }
                if (isset($wanted[$digits])) {
                    $deleted['+' . $digits] = true;
                }
            });

        return $deleted;
    }

    /** جهات اتصال يتسع لها حد الباقة، أو null = بلا حد. */
    private function room(int $organizationId): ?int
    {
        $limit = SubscriptionService::featureLimit($organizationId, 'contacts_limit');

        return $limit === null ? null : max(0, $limit - PlanUsage::used($organizationId, 'contacts_limit', null, true));
    }

    private function query(LumoraConnection $connection, array $filters): Builder
    {
        $branches = $filters['branch_ids'] ?? array_column($connection->branches, 'id');

        $query = LumoraSyncedClient::where('connection_id', $connection->id)
            ->whereIn('branch_id', $branches)
            ->whereNotNull('phone_e164');

        foreach (['tag_ids', 'group_ids', 'segment_ids'] as $column) {
            if (!empty($filters[$column])) {
                $query->where(function ($q) use ($column, $filters) {
                    foreach ($filters[$column] as $id) {
                        $q->orWhereJsonContains($column, $id);
                    }
                });
            }
        }

        if (!empty($filters['last_visit_days'])) {
            $query->where('last_visit_at', '<', now()->subDays($filters['last_visit_days']));
        }

        if (!empty($filters['booking_status'])) {
            $bookings = (new LumoraSyncedBooking())->getTable();
            $clients = (new LumoraSyncedClient())->getTable();

            $query->whereExists(fn ($q) => $q->from($bookings)
                ->whereColumn("{$bookings}.connection_id", "{$clients}.connection_id")
                ->whereColumn("{$bookings}.client_id", "{$clients}.client_id")
                ->whereColumn("{$bookings}.branch_id", "{$clients}.branch_id")
                ->where("{$bookings}.status", $filters['booking_status'])
                ->whereNull("{$bookings}.deleted_at")
                // أيام الفترة بتوقيت فرع الحجز.
                ->where(function ($dates) use ($connection, $branches, $filters, $bookings) {
                    foreach ($connection->branches as $branch) {
                        if (!in_array($branch['id'], $branches, true)) {
                            continue;
                        }
                        $zone = $branch['timezone'] ?? 'Asia/Riyadh';
                        $dates->orWhere(fn ($one) => $one->where("{$bookings}.branch_id", $branch['id'])->whereBetween("{$bookings}.start_at", [
                            CarbonImmutable::parse($filters['booking_from'], $zone)->startOfDay()->utc(),
                            CarbonImmutable::parse($filters['booking_to'], $zone)->endOfDay()->utc(),
                        ]));
                    }
                }));
        }

        return $query;
    }

    /** @return array{synced_at: ?string, sync_running: bool} */
    public static function syncStatus(LumoraConnection $connection): array
    {
        $branchIds = array_column($connection->branches, 'id');
        $states = LumoraSyncState::where('connection_id', $connection->id)->whereIn('branch_id', $branchIds)->get();
        $expected = count($branchIds) * count(LumoraSync::KINDS);
        $complete = $states->whereNotNull('completed_at');

        return [
            'synced_at' => $complete->count() === $expected && $expected > 0 ? $complete->min('completed_at')?->toIso8601String() : null,
            // المزامنة الأولى وحدها: جولة لاحقة على صفحات لا تُظهر «الأولى ما زالت جارية».
            'sync_running' => $complete->count() < $expected,
        ];
    }

    /**
     * الفروع وأسماء الوسوم والمجموعات والشرائح لكل فرع. فشل القراءة يترك
     * القائمة فارغة: المعاينة تعمل من النسخة المحلية.
     */
    public function options(LumoraConnection $connection): array
    {
        $lists = ['tags' => ['/client-tags', 'client_tags:read'], 'groups' => ['/client-groups', 'client_groups:read'], 'segments' => ['/client-segments', 'client_segments:read']];

        $branches = [];
        foreach ($connection->branches as $branch) {
            $row = ['id' => $branch['id'], 'name' => $branch['name']];
            foreach ($lists as $key => [$path, $scope]) {
                $row[$key] = $connection->hasScopes([$scope]) ? $this->names($connection, $path, $branch['id'], $key) : [];
            }
            $branches[] = $row;
        }

        return ['branches' => $branches, 'statuses' => self::STATUSES] + self::syncStatus($connection);
    }

    /** الفشل لا يُحفظ: الفتح التالي يحاول من جديد. */
    private function names(LumoraConnection $connection, string $path, string $branchId, string $key): array
    {
        $cacheKey = "lumora_names_{$connection->id}_{$connection->version}_{$branchId}_{$key}";
        if (($cached = Cache::get($cacheKey)) !== null) {
            return $cached;
        }

        // ميزانية قراءة لكل قائمة: فروع كثيرة في طلب واحد لا تستنفدها فتُحفظ
        // لامورا «متوقفة» ويتوقف ملف العميل في المحادثات.
        try {
            $names = array_map(fn ($r) => ['id' => (string) $r['id'], 'name' => (string) ($r['name'] ?? '')], (new LumoraClient($connection))->all($path, ['branch_id' => $branchId])[0]);
        } catch (LumoraException) {
            return [];
        }
        Cache::put($cacheKey, $names, self::NAMES_SECONDS);

        return $names;
    }
}
