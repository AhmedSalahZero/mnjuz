<?php

namespace App\Services\Lumora;

use App\Services\ActivityLogger;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * إضافة جهة الاتصال إلى عملاء لامورا.
 *
 * - الرقم من قاعدة البيانات دائماً، لا مما يرسله المتصفح.
 * - عميل واحد لكل رقم في الفرع: بحث قبل الإرسال، وقفل على الرقم، ومفتاح
 *   ثابت للرقم. موظفة ثانية سبقتها الأولى تفتح ملف العميل نفسه.
 */
class LumoraClientCreator
{
    private const LOCK_SECONDS = 60;

    private LumoraCustomerFile $file;

    public function __construct(private LumoraBookingContext $context, private ?LumoraClient $client = null)
    {
        $this->file = new LumoraCustomerFile($context->connection, $context->phone, $client);
    }

    /** @return array{state: string, id?: string, code?: ?string} */
    public function create(string $branchId, string $name, ?string $gender, ?string $language): array
    {
        if ($found = $this->found($branchId)) {
            return $found;
        }

        $lock = Cache::lock($this->key($branchId, 'lock'), self::LOCK_SECONDS);

        try {
            return $lock->block(10, function () use ($branchId, $name, $gender, $language) {
                // مهلة القراءة بدأت قبل الانتظار على القفل: قارئ جديد.
                $this->file = new LumoraCustomerFile($this->context->connection, $this->context->phone, $this->client);
                if ($found = $this->found($branchId)) {
                    return $found;
                }

                return $this->send($branchId, array_filter([
                    'name' => $name,
                    'phone' => $this->context->phone,
                    'gender' => $gender,
                    'preferred_language' => $language,
                ], fn ($value) => $value !== null && $value !== ''));
            });
        } catch (LockTimeoutException) {
            return ['state' => LumoraException::BUSY];
        } finally {
            $this->file->forget($branchId);
        }
    }

    private function send(string $branchId, array $body, bool $again = false): array
    {
        ignore_user_abort(true);
        // المفتاح الثابت حُجز برد سابق ولا عميل: بيانات جديدة بعد رفض. مفتاح
        // يتبع البيانات، والقفل والبحث قبله يمنعان عميلاً ثانياً.
        $key = $again ? $this->key($branchId, 'key') . '-' . substr(hash('sha256', json_encode($body)), 0, 12) : $this->key($branchId, 'key');

        try {
            $response = $this->file->client()->write('POST', '/clients', ['branch_id' => $branchId], $body, ['Idempotency-Key' => $key]);
        } catch (LumoraException $e) {
            return $e->state === LumoraException::DOWN ? ($this->found($branchId, true) ?? ['state' => 'unknown']) : ['state' => $e->state, 'code' => $e->apiCode];
        }

        if ($response->successful() && !empty($response->json('data.id'))) {
            ActivityLogger::log(ActivityLogger::LUMORA_CLIENT_CREATED, $this->context->label(), 'contact', $this->context->contact->id, [], $this->context->organizationId());

            return ['state' => 'created', 'id' => (string) $response->json('data.id')];
        }

        $error = LumoraClient::failure($response);

        // المفتاح استُعمل لهذا الرقم قبلنا (موظفة أخرى، أو محاولة سابقة):
        // العميل موجود غالباً، فنبحث عنه.
        if ($error->apiCode === 'idempotency_key_reused' || $error->state === LumoraException::DOWN) {
            return $this->found($branchId, true)
                ?? ($error->apiCode === 'idempotency_key_reused' && !$again ? $this->send($branchId, $body, true) : null)
                ?? ['state' => $error->state === LumoraException::DOWN ? 'unknown' : LumoraException::REFUSED, 'code' => $error->apiCode];
        }

        return ['state' => $error->state, 'code' => $error->apiCode];
    }

    /** العميل بالرقم في الفرع، إن وُجد. */
    private function found(string $branchId, bool $fresh = false): ?array
    {
        $file = $fresh ? new LumoraCustomerFile($this->context->connection, $this->context->phone) : $this->file;

        try {
            $id = $file->customerId($branchId);
        } catch (LumoraException $e) {
            if ($fresh) {
                return null;
            }
            throw $e;
        }

        return match ($id) {
            null => null,
            '' => ['state' => 'ambiguous'],
            default => ['state' => 'created', 'id' => $id],
        };
    }

    private function key(string $branchId, string $kind): string
    {
        $hash = substr(hash('sha256', "{$this->context->organizationId()}:{$branchId}:{$this->context->phone}"), 0, 48);

        return $kind === 'lock' ? "lumora_new_client_{$hash}" : "mnjz-client-{$hash}";
    }
}
