<?php

namespace App\Jobs;

use App\Helpers\MessagingWindowHelper;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\Setting;
use App\Services\Messaging\Channel;
use App\Services\Subscription\PlanChannels;
use App\Services\VideoTranscodeService;
use App\Services\WhatsappService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class SendMediaJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 300;

    public function __construct(
        public int $organizationId,
        public string $uuid,
        public string $fileType,
        public string $fileName,
        public string $tempFilePath,
        public ?int $userId,
        public ?string $tempMessageId,
        public ?string $messageUUID,
        public ?string $caption = null,
        /**
         * هل يمضي ما بعد هذا الملف إن رفضته واتساب؟
         *
         * الدفعة تُرسَل سلسلةً كي تصل بترتيب اختيار العميل، وسلسلة الوظائف
         * في Laravel تتوقّف عند أول فشل. فملفٌ واحد ترفضه واتساب (صيغة غير
         * مقبولة مثلاً) كان سيبتلع بقيّة ملفات الدفعة بلا أثر يراه أحد.
         * فنُسجّل الرفض ونمضي: الملف الواحد يسقط، لا الدفعة كلّها.
         */
        public bool $continueBatchOnFailure = false,
    ) {}

    public function handle(): void
    {
        $tempFullPath = Storage::disk('local')->path($this->tempFilePath);
        if (!is_readable($tempFullPath)) {
            return;
        }

        // أقفلت الباقة واتساب والملف في الطابور: إعادة المحاولة لن تفتحها.
        if (!PlanChannels::allows($this->organizationId, Channel::WHATSAPP)) {
            Log::info('WhatsApp media send skipped: channel is not in the plan', [
                'organization_id' => $this->organizationId,
                'contact_uuid' => $this->uuid,
            ]);
            $this->cleanupTempFiles(null);

            return;
        }

        // Proactively normalize video to a standard WhatsApp-compatible MP4 (remux + faststart)
        // so Meta accepts it on the first send and never returns error 131053 to the customer.
        $sendPath = $tempFullPath;
        $transcodedPath = null;
        $fileName = $this->fileName;

        if ($this->fileType === 'video') {
            $transcoder = new VideoTranscodeService();
            if ($transcoder->isAvailable()) {
                $normalized = $transcoder->transcodeForWhatsapp($tempFullPath);
                if ($normalized !== null) {
                    $sendPath = $normalized;
                    $transcodedPath = $normalized;
                    $fileName = pathinfo($this->fileName, PATHINFO_FILENAME) . '.mp4';
                }
            }
        }

        $fileContent = file_get_contents($sendPath);

        $storage = Setting::where('key', 'storage_system')->first()->value;
        $safeFileName = sanitize_filename_for_storage($fileName);

        if ($storage === 'local') {
            $location = 'local';
            $relativePath = 'public/' . uniqid() . '_' . $safeFileName;
            Storage::disk('local')->put($relativePath, $fileContent);
            $mediaFilePath = $relativePath;
            $mediaUrl = rtrim(config('app.url'), '/') . '/media/' . ltrim($mediaFilePath, '/');
        } elseif ($storage === 'aws') {
            $location = 'amazon';
            $s3Path = 'uploads/media/sent/' . $this->organizationId . '/' . uniqid() . '_' . $safeFileName;
            $contentType = $this->fileType === 'video' && $transcodedPath !== null
                ? 'video/mp4'
                : whatsapp_media_content_type($this->fileType, $fileName);
            Storage::disk('s3')->put($s3Path, $fileContent, ['ContentType' => $contentType]);
            $mediaFilePath = Storage::disk('s3')->url($s3Path);
            $mediaUrl = $mediaFilePath;
        } else {
            $this->cleanupTempFiles($transcodedPath);

            return;
        }

        // الملف المؤقّت يبقى حتى ينجح الإرسال.
        //
        // كان يُمسح هنا — قبل الإرسال — فإذا رفضت واتساب الرسالة رمت الوظيفة
        // وأُعيدت المحاولة، فتجد الملف غير موجود فتنصرف صامتةً عند أول سطر:
        // تُعدّ ناجحة ولم تُرسل شيئاً. أي فشل عابر كان يبتلع الرسالة نهائياً
        // ويُخفي أثره، والرمي المقصود ليظهر الفشل يصير بلا فائدة.
        $organization = Organization::find($this->organizationId);
        if (!$organization) {
            $this->cleanupTempFiles($transcodedPath);

            return;
        }

        $contact = Contact::where('uuid', $this->uuid)
            ->where('organization_id', $this->organizationId)
            ->whereNull('deleted_at')
            ->first();

        if (!$contact) {
            $this->cleanupTempFiles($transcodedPath);

            return;
        }

        // جهة اتصال بلا رقم: نقف هنا بدل أن نرمي.
        //
        // الرمي يُعيد المحاولة ثلاث مرّات على شيء لن يتغيّر — الرقم ناقص في
        // قاعدة البيانات، لا في الشبكة — فيمتلئ failed_jobs بلا فائدة. وقبل
        // هذا الفحص كان الطلب يصل Meta بـ to=null فترّد
        // «The parameter to is required».
        if (!WhatsappService::isSendableNumber($contact)) {
            Log::error('WhatsApp media send skipped: contact has no phone number', [
                'organization_id' => $this->organizationId,
                'contact_uuid' => $this->uuid,
                'file_name' => $this->fileName,
                'file_type' => $this->fileType,
            ]);

            $this->cleanupTempFiles($transcodedPath);

            return;
        }

        if (!MessagingWindowHelper::isMessagingWindowOpen($contact)) {
            $this->cleanupTempFiles($transcodedPath);

            return;
        }

        $config = $organization->metadata ? json_decode($organization->metadata, true) : [];
        $accessToken = $config['whatsapp']['access_token'] ?? null;
        $apiVersion = config('graph.api_version');
        $appId = $config['whatsapp']['app_id'] ?? null;
        $phoneNumberId = $config['whatsapp']['phone_number_id'] ?? null;
        $wabaId = $config['whatsapp']['waba_id'] ?? null;

        $whatsappService = new WhatsappService(
            $accessToken,
            $apiVersion,
            $appId,
            $phoneNumberId,
            $wabaId,
            $this->organizationId
        );

        $caption = $this->fileType === 'audio' ? null : $this->caption;

        $response = $whatsappService->sendMedia(
            $this->uuid,
            $this->fileType,
            $fileName,
            $mediaFilePath,
            $mediaUrl,
            $location,
            $caption,
            null,
            $this->userId,
            $this->tempMessageId,
            $this->messageUUID
        );

        // النتيجة كانت تُهمَل تماماً: يفشل الإرسال فلا صفّ يُنشأ ولا وظيفة
        // تُعلَن فاشلة — يرى الموظّف «فشل» بلا سبب، ولا نجد نحن أثراً.
        // الرمي هنا يُسجّل الوظيفة في failed_jobs بسببها كاملاً وبإعادة محاولة.
        if (($response->success ?? false) !== true) {
            $error = WhatsappService::describeSendError($response);

            if ($this->continueBatchOnFailure) {
                $this->cleanupTempFiles($transcodedPath);

                Log::error('WhatsApp media send failed inside a batch; continuing with the rest', [
                    'organization_id' => $this->organizationId,
                    'contact_uuid' => $this->uuid,
                    'file_name' => $this->fileName,
                    'file_type' => $this->fileType,
                    'error' => $error,
                ]);

                return;
            }

            // بلا مسح: المحاولة التالية تحتاج الملف نفسه.
            throw new \RuntimeException(
                'WhatsApp media send failed: ' . json_encode($error, JSON_UNESCAPED_UNICODE)
            );
        }

        $this->cleanupTempFiles($transcodedPath);
    }

    /**
     * آخر محاولة فشلت: لم يعد للملف المؤقّت مستهلك، فيُمسح كي لا يتراكم على
     * القرص. الوظيفة نفسها محفوظة في failed_jobs بسببها.
     */
    public function failed(Throwable $exception): void
    {
        $this->cleanupTempFiles(null);
    }

    private function cleanupTempFiles(?string $transcodedPath): void
    {
        Storage::disk('local')->delete($this->tempFilePath);

        if ($transcodedPath !== null && is_file($transcodedPath)) {
            @unlink($transcodedPath);
        }
    }
}
