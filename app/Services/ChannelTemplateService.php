<?php

namespace App\Services;

use App\Models\ChannelTemplate;
use App\Services\Messaging\Channel;
use Illuminate\Http\Request;

/**
 * حفظ القوالب المحفوظة لقنوات بلا موافقة (تيليجرام، البريد).
 *
 * الويب والتطبيق يكتبان من هنا كي لا تتفرّق القواعد: الحقول تُبنى صراحةً
 * (المنشأة والقناة من المتّصل لا من الطلب)، ومتن البريد نسخة نصّية من
 * تصميمه دائماً، والمرفق القديم لا يُحذف عند استبداله — حملة مجدولة نسخت
 * رابطه. أمّا التصميم نفسه فيقرّره المتّصل: الويب يرسله دائماً، والتطبيق
 * قد يرسل نصّاً فقط (MobileChannelTemplateController).
 */
final class ChannelTemplateService
{
    public function __construct(private readonly CampaignService $campaigns)
    {
    }

    /** بالمنشأة والقناة معاً: الـ uuid وحده لا يفتح قالب منشأة أخرى ولا قناة أخرى. */
    public function find(int $organizationId, string $channel, string $uuid): ?ChannelTemplate
    {
        return ChannelTemplate::forOrganization($organizationId)
            ->forChannel($channel)
            ->where('uuid', $uuid)
            ->first();
    }

    public function create(int $organizationId, string $channel, Request $request, ?array $design, ?int $userId): ChannelTemplate
    {
        $template = ChannelTemplate::create([
            'organization_id' => $organizationId,
            'channel' => $channel,
            'name' => $request->input('name'),
            'subject' => $channel === Channel::EMAIL ? $request->input('subject') : null,
            'body' => $design !== null ? \App\Services\Email\EmailDesign::toPlainText($design) : $request->input('body'),
            'design' => $design,
            'media' => $this->uploadedMedia($request, $organizationId, $channel),
            'created_by' => $userId,
            'updated_by' => $userId,
        ]);

        ActivityLogger::log(ActivityLogger::TEMPLATE_CREATED, $template->name, 'template', null, [], $organizationId);

        return $template;
    }

    public function update(ChannelTemplate $template, int $organizationId, Request $request, ?array $design, ?int $userId): ChannelTemplate
    {
        $channel = (string) $template->channel;
        $media = $template->media;

        if ($request->hasFile('media')) {
            $media = $this->uploadedMedia($request, $organizationId, $channel);
        } elseif ($request->boolean('remove_media')) {
            $media = null;
        }

        // الملف القديم لا يُحذف: حملة مجدولة نسخت رابطه.
        $template->update([
            'name' => $request->input('name'),
            'subject' => $channel === Channel::EMAIL ? $request->input('subject') : null,
            'body' => $design !== null ? \App\Services\Email\EmailDesign::toPlainText($design) : $request->input('body'),
            'design' => $design,
            'media' => $channel === Channel::EMAIL ? null : $media,
            'updated_by' => $userId,
        ]);

        return $template;
    }

    public function delete(ChannelTemplate $template, int $organizationId): void
    {
        $template->delete();

        ActivityLogger::log(ActivityLogger::TEMPLATE_DELETED, $template->name, 'template', null, [], $organizationId);
    }

    private function uploadedMedia(Request $request, int $organizationId, string $channel): ?array
    {
        if ($channel === Channel::EMAIL || !$request->hasFile('media')) {
            return null;
        }

        return $this->campaigns->storeValidatedChannelMedia($request->file('media'), $organizationId, $channel, 'media');
    }
}
