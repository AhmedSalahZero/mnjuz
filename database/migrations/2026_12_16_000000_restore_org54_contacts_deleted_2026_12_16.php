<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * استعادة جهات اتصال حُذفت بالخطأ في منشأة «صوت المواطن» (54).
 *
 * - يوم 2026-12-16 الساعة 04:50:32 UTC حذفت موظفة 48 جهة اتصال دفعةً واحدة
 *   من شاشة جهات الاتصال.
 * - الحذف ناعم: الرسائل باقية، لكنها اختفت من صندوق الوارد ومن البحث.
 * - من راسلهم بعد الحذف صار له صفّ جديد فارغ. هذا الصفّ يُدمج في القديم
 *   كي تبقى للعميل محادثة واحدة فيها كل رسائله.
 *
 * لا يفعل شيئاً على قاعدة بلا هذه الصفوف (الاختبارات، النسخ المحلية، أو
 * تشغيل ثانٍ).
 */
return new class extends Migration
{
    private const ORGANIZATION_ID = 54;
    private const DELETED_AT = '2026-12-16 04:50:32';
    private const EXPECTED_CONTACTS = 48;

    /**
     * الجداول التي تُنقل صفوفها من الصفّ الجديد إلى القديم.
     *
     * chat_tickets ليست منها: لكل جهة تذكرة «أحدث» واحدة بقيد فريد على
     * latest_contact_id. تذكرة القديم تبقى تذكرة المحادثة، وتذكرة الجديد
     * تبقى معه وهو محذوف.
     */
    private const MOVED_TABLES = [
        'chats',
        'chat_logs',
        'chat_ticket_logs',
        'chat_notes',
        'conversation_ratings',
        'flow_user_data',
        'contact_contact_group',
        'contact_category_contact',
        'campaign_contacts',
        'campaign_logs',
        'campaign_message_attempts',
        'chat_import_contacts',
        'webchat_visitors',
        'lumora_automation_runs',
        'lumora_booking_attempts',
        'lumora_health_views',
    ];

    public function up(): void
    {
        $result = $this->restoreIncident(self::ORGANIZATION_ID, self::DELETED_AT, self::EXPECTED_CONTACTS);

        if ($result['restored'] > 0) {
            Log::info('Restored contacts deleted by mistake', $result);
        }
    }

    /**
     * الرجوع من النسخة الاحتياطية المأخوذة قبل النشر، لا من هنا.
     */
    public function down(): void
    {
    }

    /**
     * @return array{organization_id: int, restored: int, merged: array<int, array{0: int, 1: int}>, moved_rows: array<string, int>}
     */
    public function restoreIncident(int $organizationId, string $deletedAt, int $expectedContacts): array
    {
        return DB::transaction(function () use ($organizationId, $deletedAt, $expectedContacts) {
            $deleted = DB::table('contacts')
                ->where('organization_id', $organizationId)
                ->where('deleted_at', $deletedAt)
                ->lockForUpdate()
                ->get();

            $result = ['organization_id' => $organizationId, 'restored' => 0, 'merged' => [], 'moved_rows' => []];

            if ($deleted->isEmpty()) {
                return $result;
            }

            // عدد غير المتوقَّع يعني أن الشرط يطال صفوفاً ليست من الحادثة.
            if ($deleted->count() !== $expectedContacts) {
                throw new RuntimeException(sprintf(
                    'Expected %d contacts deleted at %s in organization %d, found %d.',
                    $expectedContacts,
                    $deletedAt,
                    $organizationId,
                    $deleted->count()
                ));
            }

            $tables = $this->movedTables();

            foreach ($deleted as $old) {
                $twin = $this->liveTwin($old);
                if ($twin === null) {
                    continue;
                }

                // الجديد يُحذف أولاً: القيد الفريد على الصفوف الحيّة يمنع رقمين حيّين.
                DB::table('contacts')->where('id', $twin->id)->update(['deleted_at' => now()]);

                foreach ($tables as $table) {
                    // IGNORE: صفّ ربطٍ موجود أصلاً على القديم (مجموعة مثلاً) يبقى على الجديد.
                    $moved = DB::update("UPDATE IGNORE `{$table}` SET contact_id = ? WHERE contact_id = ?", [$old->id, $twin->id]);
                    if ($moved > 0) {
                        $result['moved_rows'][$table] = ($result['moved_rows'][$table] ?? 0) + $moved;
                    }
                }

                $this->carryTicketState((int) $old->id, (int) $twin->id);

                DB::table('contacts')->where('id', $old->id)->update([
                    'latest_chat_created_at' => $this->latest($old->latest_chat_created_at, $twin->latest_chat_created_at),
                    'last_inbound_chat_created_at' => $this->latest($old->last_inbound_chat_created_at, $twin->last_inbound_chat_created_at),
                    'marketing_opted_out_at' => $old->marketing_opted_out_at ?? $twin->marketing_opted_out_at,
                    // ما علّمه الموظفون على المحادثة الجديدة (مفضّلة، محظور) يبقى.
                    'is_favorite' => (int) ((bool) $old->is_favorite || (bool) $twin->is_favorite),
                    'is_blocked' => (int) ((bool) $old->is_blocked || (bool) $twin->is_blocked),
                ]);

                $result['merged'][] = [(int) $old->id, (int) $twin->id];
            }

            $result['restored'] = DB::table('contacts')
                ->whereIn('id', $deleted->pluck('id'))
                ->update(['deleted_at' => null]);

            return $result;
        });
    }

    /**
     * الصفّ الحيّ الذي يمنع عودة القديم: الرقم نفسه، أو معرّف القناة نفسه.
     */
    private function liveTwin(object $old): ?object
    {
        return DB::table('contacts')
            ->where('organization_id', $old->organization_id)
            ->where('id', '!=', $old->id)
            ->whereNull('deleted_at')
            ->where(function ($query) use ($old) {
                if ($old->phone !== null && $old->phone !== '') {
                    $query->orWhere('phone', $old->phone);
                }
                if ($old->channel_identifier !== null && $old->channel_identifier !== '') {
                    $query->orWhere(fn ($q) => $q->where('channel', $old->channel)
                        ->where('channel_identifier', $old->channel_identifier));
                }
            })
            ->when(
                ($old->phone === null || $old->phone === '') && ($old->channel_identifier === null || $old->channel_identifier === ''),
                fn ($query) => $query->whereRaw('1 = 0')
            )
            ->lockForUpdate()
            ->first();
    }

    /**
     * آخر حالة للمحادثة تنتقل إلى تذكرة القديم.
     *
     * ما جرى على المحادثة الجديدة (استلمها موظف، أُغلقت) أحدث مما على
     * القديمة، فيُنسخ إليها. التذكرة نفسها لا تُنقل (انظر MOVED_TABLES).
     */
    private function carryTicketState(int $oldId, int $twinId): void
    {
        $oldTicket = DB::table('chat_tickets')->where('contact_id', $oldId)->where('is_latest', 1)->first();
        $twinTicket = DB::table('chat_tickets')->where('contact_id', $twinId)->where('is_latest', 1)->first();

        if ($oldTicket === null || $twinTicket === null || (string) $twinTicket->updated_at <= (string) $oldTicket->updated_at) {
            return;
        }

        DB::table('chat_tickets')->where('id', $oldTicket->id)->update([
            'assigned_to' => $twinTicket->assigned_to,
            'status' => $twinTicket->status,
            'assigned_seen' => $twinTicket->assigned_seen,
            'updated_at' => $twinTicket->updated_at,
        ]);
    }

    /** @return array<int, string> */
    private function movedTables(): array
    {
        return array_values(array_filter(
            self::MOVED_TABLES,
            fn (string $table) => Schema::hasTable($table) && Schema::hasColumn($table, 'contact_id')
        ));
    }

    private function latest(?string $a, ?string $b): ?string
    {
        if ($a === null) {
            return $b;
        }
        if ($b === null) {
            return $a;
        }

        return $a >= $b ? $a : $b;
    }
};
