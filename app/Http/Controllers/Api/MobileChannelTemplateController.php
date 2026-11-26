<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\MobileApi;
use App\Http\Controllers\Controller;
use App\Http\Requests\MobileStoreChannelTemplate;
use App\Models\ChannelTemplate;
use App\Services\CampaignService;
use App\Services\ChannelTemplateService;
use App\Services\Email\EmailDesign;
use App\Services\Messaging\CampaignChannels;
use App\Services\Messaging\Channel;
use App\Services\SubscriptionService;
use App\Support\OrganizationTimezone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * القوالب المحفوظة لتيليجرام والبريد من تطبيق الجوال.
 *
 * الصلاحية كالويب: كل أعضاء المنشأة (الموظّف مسموح له بالقوالب). القراءة
 * مفتوحة، والكتابة تحتاج اشتراكاً فعّالاً كما في بقية كتابة التطبيق.
 * الحفظ في ChannelTemplateService نفسها التي يستعملها الويب.
 */
class MobileChannelTemplateController extends Controller
{
    use MobileApi;

    /** حدّ صورة عنصر البريد: كالويب (ChannelTemplateController). */
    private const IMAGE_MAX_KB = 5120;

    public function __construct(private readonly ChannelTemplateService $templates)
    {
    }

    public function index(Request $request, string $channel): JsonResponse
    {
        $organizationId = $this->organizationId($request);
        $timezone = OrganizationTimezone::for($organizationId);

        $templates = ChannelTemplate::forOrganization($organizationId)
            ->forChannel($channel)
            ->orderBy('name')
            ->get()
            ->map(fn (ChannelTemplate $template) => $this->present($template, $timezone))
            ->values();

        return $this->ok([
            'channel' => $channel,
            'rules' => $this->rules($channel),
            'templates' => $templates,
        ]);
    }

    public function show(Request $request, string $channel, string $uuid): JsonResponse
    {
        $organizationId = $this->organizationId($request);
        $template = $this->templates->find($organizationId, $channel, $uuid);

        if (!$template) {
            return $this->fail(404, __('Data not found'));
        }

        $data = $this->present($template, OrganizationTimezone::for($organizationId));
        // قالب بريد قديم (قبل الـ builder) يُفتح عنصر نصّ واحداً، كما في الويب.
        $data['design'] = $channel === Channel::EMAIL
            ? ($data['has_design'] ? EmailDesign::normalize($template->design) : EmailDesign::fromPlainText((string) $template->body))
            : null;

        return $this->ok($data);
    }

    public function store(MobileStoreChannelTemplate $request, string $channel): JsonResponse
    {
        $organizationId = $this->organizationId($request);

        if ($refusal = $this->inactiveSubscription($organizationId)) {
            return $refusal;
        }

        // حجم المرفق ونوعه يُفحصان عند الحفظ (CampaignService)، فرفضهما يصل
        // بشكل ردود التطبيق كبقية أخطاء الحقول.
        try {
            $template = $this->templates->create(
                $organizationId,
                $channel,
                $request,
                $this->design($request, $channel, null),
                (int) $request->user()->id
            );
        } catch (ValidationException $e) {
            return $this->fail(400, __('The provided data is invalid.'), $e->errors());
        }

        return $this->ok(
            $this->present($template->fresh(), OrganizationTimezone::for($organizationId)),
            __('Template saved. It is ready to use in campaigns.')
        );
    }

    public function update(MobileStoreChannelTemplate $request, string $channel, string $uuid): JsonResponse
    {
        $organizationId = $this->organizationId($request);
        $template = $this->templates->find($organizationId, $channel, $uuid);

        if (!$template) {
            return $this->fail(404, __('Data not found'));
        }

        if ($refusal = $this->inactiveSubscription($organizationId)) {
            return $refusal;
        }

        try {
            $this->templates->update(
                $template,
                $organizationId,
                $request,
                $this->design($request, $channel, $template),
                (int) $request->user()->id
            );
        } catch (ValidationException $e) {
            return $this->fail(400, __('The provided data is invalid.'), $e->errors());
        }

        return $this->ok(
            $this->present($template->fresh(), OrganizationTimezone::for($organizationId)),
            __('Template saved. It is ready to use in campaigns.')
        );
    }

    public function destroy(Request $request, string $channel, string $uuid): JsonResponse
    {
        $organizationId = $this->organizationId($request);
        $template = $this->templates->find($organizationId, $channel, $uuid);

        if (!$template) {
            return $this->fail(404, __('Data not found'));
        }

        if ($refusal = $this->inactiveSubscription($organizationId)) {
            return $refusal;
        }

        $this->templates->delete($template, $organizationId);

        return $this->ok(null, __('Row deleted successfully!'));
    }

    /** صورة لعناصر قالب البريد، تُضاف إلى مكتبة صور المنشأة كما في الويب. */
    public function uploadImage(Request $request, CampaignService $campaigns): JsonResponse
    {
        $organizationId = $this->organizationId($request);

        // كبقيّة الكتابة هنا: الحقول أولاً (400)، ثم الاشتراك (403).
        $validator = Validator::make($request->all(), [
            'image' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png', 'mimetypes:image/jpeg,image/png', 'max:' . self::IMAGE_MAX_KB],
        ], [
            'image.mimes' => __('Upload a JPG or PNG image.'),
            'image.mimetypes' => __('Upload a JPG or PNG image.'),
            'image.image' => __('Upload a JPG or PNG image.'),
            'image.max' => __('The image may not be larger than :max MB.', ['max' => self::IMAGE_MAX_KB / 1024]),
        ]);

        if ($validator->fails()) {
            return $this->fail(400, __('The provided data is invalid.'), $validator->errors()->toArray());
        }

        if ($refusal = $this->inactiveSubscription($organizationId)) {
            return $refusal;
        }

        return $this->ok($campaigns->storeLibraryImage($request->file('image'), $organizationId, (int) $request->user()->id));
    }

    /**
     * تصميم البريد المحفوظ. الويب يرسله دائماً؛ التطبيق قد يرسل نصّاً فقط:
     * - تصميم مُرسَل: يُطبَّع كما في الويب.
     * - نصّ لقالب تصميمه عنصر نصّ واحد: يتغيّر نصّ العنصر وتبقى ألوانه.
     * - نصّ لقالب جديد أو قديم بلا تصميم: عنصر نصّ واحد كما في الويب.
     * (قالب بعناصر أخرى بلا تصميم مُرسَل يُرفض قبل هنا: MobileStoreChannelTemplate.)
     */
    private function design(MobileStoreChannelTemplate $request, string $channel, ?ChannelTemplate $current): ?array
    {
        if ($channel !== Channel::EMAIL) {
            return null;
        }

        if (is_array($request->input('design'))) {
            return EmailDesign::normalize($request->input('design'));
        }

        $body = (string) $request->input('body');
        $stored = $current?->design;

        if (is_array($stored) && MobileStoreChannelTemplate::isSingleTextBlock($stored['blocks'] ?? [])) {
            $stored['blocks'][0]['props']['text'] = $body;

            return EmailDesign::normalize($stored);
        }

        return EmailDesign::fromPlainText($body);
    }

    /** @return array<string, mixed> */
    private function rules(string $channel): array
    {
        $rules = CampaignChannels::rules($channel);
        // البريد بلا مرفقات: كائن فارغ لا مصفوفة، كي لا يتعثّر مفكّك JSON في التطبيق.
        $rules['media_limits'] = (object) ($rules['media_limits'] ?? []);

        return $rules;
    }

    /** @return array<string, mixed> */
    private function present(ChannelTemplate $template, string $timezone): array
    {
        $media = is_array($template->media) && !empty($template->media['url'])
            ? Arr::except($template->media, ['location'])
            : null;

        return [
            'uuid' => (string) $template->uuid,
            'channel' => (string) $template->channel,
            'name' => $template->name,
            'subject' => $template->subject,
            'body' => (string) $template->body,
            'media' => $media,
            'has_design' => is_array($template->design) && !empty($template->design['blocks']),
            'updated_at' => OrganizationTimezone::iso($template->getRawOriginal('updated_at'), $timezone),
        ];
    }

    private function inactiveSubscription(int $organizationId): ?JsonResponse
    {
        return SubscriptionService::isSubscriptionActive((string) $organizationId)
            ? null
            : $this->fail(403, __('Your subscription is not active. Renew it to continue.'));
    }
}
