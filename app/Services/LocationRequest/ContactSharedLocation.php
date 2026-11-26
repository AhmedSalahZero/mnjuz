<?php

namespace App\Services\LocationRequest;

use App\Models\Contact;
use App\Services\WhatsappService;
use App\Support\JsonText;
use Carbon\Carbon;

/**
 * آخر موقع شاركه العميل على واتساب، محفوظاً على جهة الاتصال (contacts.location).
 *
 * {latitude, longitude, name, address, shared_at, chat_id}. name وaddress
 * تصلان حين يشارك العميل مكاناً مسمّى لا نقطةً خاماً. وshared_at وقت Meta
 * للرسالة، به يغلب الأحدث: وظائف الرسائل الواردة لا تصل بترتيبها دائماً.
 */
final class ContactSharedLocation
{
    /** @return array{latitude: float, longitude: float, name: ?string, address: ?string, shared_at: string, chat_id: ?int}|null */
    public static function fromInbound(array $message, ?int $chatId = null): ?array
    {
        $location = $message['location'] ?? null;

        if (($message['type'] ?? null) !== 'location' || !WhatsappService::isUsableLocation($location)) {
            return null;
        }

        $timestamp = $message['timestamp'] ?? null;
        $sharedAt = is_numeric($timestamp) ? Carbon::createFromTimestampUTC((int) $timestamp) : Carbon::now('UTC');

        return [
            'latitude' => (float) $location['latitude'],
            'longitude' => (float) $location['longitude'],
            'name' => self::text($location['name'] ?? null, WhatsappService::LOCATION_NAME_MAX),
            'address' => self::text($location['address'] ?? null, WhatsappService::LOCATION_ADDRESS_MAX),
            'shared_at' => $sharedAt->utc()->format('Y-m-d\TH:i:s\Z'),
            'chat_id' => $chatId,
        ];
    }

    /** هل يكتب $candidate فوق $stored؟ ما لا يُقرأ وقته يُكتب فوقه. */
    public static function isNewer(array $candidate, ?array $stored): bool
    {
        $storedAt = self::time($stored['shared_at'] ?? null);

        if ($storedAt === null) {
            return true;
        }

        $candidateAt = self::time($candidate['shared_at'] ?? null);

        return $candidateAt !== null && $candidateAt >= $storedAt;
    }

    /**
     * يكتب الموقع إن كان أحدث من المحفوظ. بالاستعلام لا بالموديل: لا يمرّ
     * بأحداث Contact ولا يلمس updated_at ولا أيّ عمود آخر.
     */
    public static function record(int $contactId, array $location): bool
    {
        // toBase: النصّ الخام، فـ value() على الموديل يُطبّق cast المصفوفة.
        $stored = json_decode((string) Contact::whereKey($contactId)->toBase()->value('location'), true);

        if (!self::isNewer($location, is_array($stored) ? $stored : null)) {
            return false;
        }

        return Contact::whereKey($contactId)->toBase()->update(['location' => JsonText::encode($location)]) > 0;
    }

    private static function text(mixed $value, int $max): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    private static function time(mixed $value): ?int
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->getTimestamp();
        } catch (\Throwable) {
            return null;
        }
    }
}
