<?php

namespace App\Services;

use App\Http\Requests\StoreCampaign;
use App\Models\Contact;
use App\Services\Messaging\CampaignChannels;
use App\Services\Messaging\Channel;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;

/**
 * قائمة «جهات اتصال محددة» في نموذج الحملة، للويب وتطبيق الجوال معاً.
 *
 * تعرض جهات المنشأة على قناة الحملة، بحثاً بالاسم والجوال والبريد (بحث
 * جهات الاتصال الموحّد) أو باسم مجموعة تنتمي إليها الجهة.
 *
 * selectable هي قاعدة المُرسِل نفسها (CampaignAudienceService): من انسحب
 * من التسويق، أو عنوانٌ ألغى اشتراكه في البريد، يظهر ولا يُختار.
 */
class CampaignRecipientSearch
{
    public const PER_PAGE = 20;

    public const SEARCH_MAX = 100;

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            'channel' => ['nullable', Rule::in(CampaignChannels::creatable())],
            'search' => ['nullable', 'string', 'max:' . self::SEARCH_MAX],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public static function channelFrom(?string $channel): string
    {
        return CampaignChannels::normalize($channel) ?? Channel::DEFAULT;
    }

    /** صفحة من القائمة: كل جهة بما يحتاجه المنتقي، والرقم مخفيّ حين يجب. */
    public function page(int $organizationId, string $channel, ?string $search, bool $maskPhone, int $page = 1, int $perPage = self::PER_PAGE): LengthAwarePaginator
    {
        $paginator = $this->search($this->channelContacts($organizationId, $channel), $search)
            ->with('contactGroups:id,name')
            ->orderByDesc('contacts.id')
            ->paginate($perPage, ['contacts.*'], 'page', $page);

        $pageIds = collect($paginator->items())->map(fn (Contact $contact) => (int) $contact->id)->all();
        $reachable = $pageIds === []
            ? []
            : array_flip(CampaignAudienceService::query($organizationId, null, $channel, $pageIds)->pluck('id')->map(fn ($id) => (int) $id)->all());

        return $paginator->through(fn (Contact $contact) => [
            'uuid' => (string) $contact->uuid,
            'full_name' => $contact->full_name,
            'phone' => $contact->encryptPhoneNumber($maskPhone),
            'email' => $contact->email,
            'opted_out' => $contact->marketing_opted_out_at !== null,
            'selectable' => isset($reachable[(int) $contact->id]),
            'groups' => $contact->contactGroups->pluck('name')->values()->all(),
        ]);
    }

    /**
     * «تحديد كل النتائج»: كل من يصله الإرسال ويطابق البحث، حتى الحدّ.
     *
     * @return array{contacts: list<array{uuid: string, full_name: string, phone: ?string}>, total: int, truncated: bool, limit: int}
     */
    public function selectable(int $organizationId, string $channel, ?string $search, bool $maskPhone): array
    {
        $limit = StoreCampaign::maxSelectedContacts();
        $query = $this->search(CampaignAudienceService::query($organizationId, 0, $channel), $search);
        $total = (clone $query)->count();

        $contacts = $query->orderByDesc('contacts.id')
            ->limit($limit)
            ->get(['contacts.*'])
            ->map(fn (Contact $contact) => [
                'uuid' => (string) $contact->uuid,
                'full_name' => $contact->full_name,
                'phone' => $contact->encryptPhoneNumber($maskPhone),
            ])
            ->values()
            ->all();

        return [
            'contacts' => $contacts,
            'total' => $total,
            'truncated' => $total > $limit,
            'limit' => $limit,
        ];
    }

    /** جهات المنشأة على القناة — كما يقصرها المُرسِل عليها. */
    private function channelContacts(int $organizationId, string $channel): Builder
    {
        $query = Contact::where('contacts.organization_id', $organizationId);

        if ($channel === Channel::EMAIL) {
            // البريد للشخص لا للقناة، بلا زوّار المحادثة المباشرة (عناوين بلا تحقّق).
            return $query->where('contacts.channel', '!=', Channel::WEBCHAT)
                ->whereNotNull('contacts.email')
                ->where('contacts.email', 'like', '%_@_%');
        }

        return $query->where('contacts.channel', $channel);
    }

    /** الاسم والجوال والبريد (scopeSearchTerm)، أو اسم مجموعة قائمة للجهة. */
    private function search(Builder $query, ?string $search): Builder
    {
        $term = Contact::normalizeSearchTerm($search);

        if ($term === '') {
            return $query;
        }

        return $query->where(function (Builder $inner) use ($search, $term) {
            $inner->searchTerm($search)
                ->orWhereHas('contactGroups', fn (Builder $group) => $group->where('contact_groups.name', 'like', '%' . $term . '%'));
        });
    }
}
