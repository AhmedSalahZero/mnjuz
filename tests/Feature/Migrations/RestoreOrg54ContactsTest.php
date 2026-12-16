<?php

namespace Tests\Feature\Migrations;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * يوم 2026-12-16 حذفت موظفة في المنشأة 54 ثمانياً وأربعين جهة اتصال دفعةً
 * واحدة. الترحيل يُعيدها. والعميل الذي راسلهم بعد الحذف صار له صفّ جديد،
 * فيُدمج في القديم كي تبقى للعميل محادثة واحدة.
 */
class RestoreOrg54ContactsTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_16_000000_restore_org54_contacts_deleted_2026_12_16.php';
    private const ORG = 54;
    private const OTHER_ORG = 55;
    private const DELETED_AT = '2026-12-16 04:50:32';

    /**
     * الإنتاج بلا contacts_org_phone_unique: القيد الفريد هناك على الصفوف
     * الحيّة وحدها (contacts_org_phone_active_unique). قاعدة الاختبار تبنيه
     * من ترحيل 2026_05_31_000001، فيمنع صفّاً محذوفاً وحيّاً بالرقم نفسه —
     * وهي حالة الحادثة بالضبط. نُسقطه هنا ونعيده في tearDown.
     * DDL يُنهي معاملة الاختبار ضمناً، فالصفوف تُحذف يدوياً.
     */
    private bool $droppedLegacyUnique = false;

    protected function setUp(): void
    {
        parent::setUp();

        if ($this->hasLegacyUnique()) {
            DB::statement('ALTER TABLE contacts DROP INDEX contacts_org_phone_unique');
            $this->droppedLegacyUnique = true;

            // معاملة حقيقية بدل التي أنهاها DDL، كي يجد DB::transaction في
            // الترحيل نقطة حفظ يرجع إليها عند الفشل.
            if (!DB::getPdo()->inTransaction()) {
                DB::getPdo()->beginTransaction();
            }
        }
    }

    protected function tearDown(): void
    {
        $contactIds = DB::table('contacts')->whereIn('organization_id', [self::ORG, self::OTHER_ORG])->pluck('id');
        DB::table('chat_logs')->whereIn('contact_id', $contactIds)->delete();
        DB::table('chat_ticket_logs')->whereIn('contact_id', $contactIds)->delete();
        DB::table('chat_tickets')->whereIn('contact_id', $contactIds)->delete();
        DB::table('chats')->whereIn('organization_id', [self::ORG, self::OTHER_ORG])->delete();
        DB::table('contacts')->whereIn('id', $contactIds)->delete();

        if ($this->droppedLegacyUnique) {
            DB::statement('ALTER TABLE contacts ADD UNIQUE INDEX contacts_org_phone_unique (organization_id, phone)');
        }

        parent::tearDown();
    }

    private function hasLegacyUnique(): bool
    {
        return DB::table('information_schema.STATISTICS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'contacts')
            ->where('INDEX_NAME', 'contacts_org_phone_unique')
            ->exists();
    }

    public function test_every_contact_deleted_in_the_incident_comes_back_with_its_messages(): void
    {
        $a = $this->contact('+966500000001', self::DELETED_AT);
        $b = $this->contact('+966500000002', self::DELETED_AT);
        $this->chat($a, 'inbound', '2026-12-10 09:00:00');
        $this->chat($b, 'outbound', '2026-12-11 09:00:00');

        $this->migration()->restoreIncident(self::ORG, self::DELETED_AT, 2);

        $this->assertNull(DB::table('contacts')->where('id', $a)->value('deleted_at'));
        $this->assertNull(DB::table('contacts')->where('id', $b)->value('deleted_at'));
        $this->assertSame(1, DB::table('chats')->where('contact_id', $a)->count());
        $this->assertSame(1, DB::table('chats')->where('contact_id', $b)->count());
    }

    public function test_a_customer_who_wrote_again_is_merged_into_the_old_contact(): void
    {
        $old = $this->contact('+966500993653', self::DELETED_AT, [
            'latest_chat_created_at' => '2026-12-15 12:03:21',
            'last_inbound_chat_created_at' => '2026-12-15 11:56:54',
        ]);
        $this->chat($old, 'inbound', '2026-12-15 11:56:54');
        $this->chat($old, 'outbound', '2026-12-15 12:03:21');
        $oldTicket = $this->ticket($old, '2026-03-11 00:12:15');

        $new = $this->contact('+966500993653', null, [
            'created_at' => '2026-12-16 06:35:44',
            'latest_chat_created_at' => '2026-12-16 09:01:07',
            'last_inbound_chat_created_at' => '2026-12-16 08:37:32',
            'marketing_opted_out_at' => '2026-12-16 07:00:00',
            // علامات وضعها الموظفون على المحادثة الجديدة قبل النشر.
            'is_favorite' => 1,
            'is_blocked' => 1,
        ]);
        $todayIn = $this->chat($new, 'inbound', '2026-12-16 08:37:32');
        $todayOut = $this->chat($new, 'outbound', '2026-12-16 09:01:07');
        $newTicket = $this->ticket($new, '2026-12-16 06:35:44');
        // موظفة استلمت المحادثة الجديدة وأغلقتها قبل النشر.
        DB::table('chat_tickets')->where('id', $newTicket)->update([
            'assigned_to' => 97,
            'status' => 'closed',
            'updated_at' => '2026-12-16 09:30:00',
        ]);
        DB::table('chat_ticket_logs')->insert([
            'contact_id' => $new,
            'description' => 'Conversation was opened',
            'created_at' => '2026-12-16 06:35:44',
            'updated_at' => '2026-12-16 06:35:44',
        ]);

        $result = $this->migration()->restoreIncident(self::ORG, self::DELETED_AT, 1);

        // القديمة عادت حيّةً وعليها رسائل اليوم
        $this->assertNull(DB::table('contacts')->where('id', $old)->value('deleted_at'));
        $this->assertSame(4, DB::table('chats')->where('contact_id', $old)->count());
        $this->assertSame($old, (int) DB::table('chats')->where('id', $todayIn)->value('contact_id'));
        $this->assertSame($old, (int) DB::table('chats')->where('id', $todayOut)->value('contact_id'));
        $this->assertSame(4, DB::table('chat_logs')->where('contact_id', $old)->count());
        $this->assertSame(1, DB::table('chat_ticket_logs')->where('contact_id', $old)->count());

        // الصفّ الجديد خرج من صندوق الوارد: صفّ حيّ واحد للرقم
        $this->assertNotNull(DB::table('contacts')->where('id', $new)->value('deleted_at'));
        $this->assertSame(0, DB::table('chats')->where('contact_id', $new)->count());
        $this->assertSame(1, DB::table('contacts')
            ->where('organization_id', self::ORG)
            ->where('phone', '+966500993653')
            ->whereNull('deleted_at')
            ->count());

        // التذكرة القديمة تبقى تذكرة المحادثة
        $this->assertSame($old, (int) DB::table('chat_tickets')->where('id', $oldTicket)->value('contact_id'));
        $this->assertSame($new, (int) DB::table('chat_tickets')->where('id', $newTicket)->value('contact_id'));
        // ومعها آخر حالة للمحادثة: من استلمها وهل أُغلقت.
        $ticket = DB::table('chat_tickets')->where('id', $oldTicket)->first();
        $this->assertSame(97, (int) $ticket->assigned_to);
        $this->assertSame('closed', $ticket->status);

        // ترتيب صندوق الوارد على أحدث رسالة، والانسحاب من التسويق ينتقل
        $row = DB::table('contacts')->where('id', $old)->first();
        $this->assertSame('2026-12-16 09:01:07', (string) $row->latest_chat_created_at);
        $this->assertSame('2026-12-16 08:37:32', (string) $row->last_inbound_chat_created_at);
        $this->assertSame('2026-12-16 07:00:00', (string) $row->marketing_opted_out_at);
        $this->assertSame(1, (int) $row->is_favorite);
        $this->assertSame(1, (int) $row->is_blocked);

        $this->assertSame([[$old, $new]], $result['merged']);
        $this->assertSame(1, $result['restored']);
    }

    public function test_contacts_outside_the_incident_are_left_alone(): void
    {
        $incident = $this->contact('+966500000010', self::DELETED_AT);
        $otherTime = $this->contact('+966500000011', '2026-12-16 04:50:33');
        $otherOrg = $this->contact('+966500000012', self::DELETED_AT, ['organization_id' => self::OTHER_ORG]);

        $this->migration()->restoreIncident(self::ORG, self::DELETED_AT, 1);

        $this->assertNull(DB::table('contacts')->where('id', $incident)->value('deleted_at'));
        $this->assertNotNull(DB::table('contacts')->where('id', $otherTime)->value('deleted_at'));
        $this->assertNotNull(DB::table('contacts')->where('id', $otherOrg)->value('deleted_at'));
    }

    public function test_an_unexpected_count_stops_without_changing_anything(): void
    {
        $a = $this->contact('+966500000020', self::DELETED_AT);
        $this->contact('+966500000021', self::DELETED_AT);

        try {
            $this->migration()->restoreIncident(self::ORG, self::DELETED_AT, 48);
            $this->fail('Expected the count guard to stop the restore.');
        } catch (RuntimeException) {
        }

        $this->assertNotNull(DB::table('contacts')->where('id', $a)->value('deleted_at'));
    }

    public function test_running_twice_changes_nothing_the_second_time(): void
    {
        $a = $this->contact('+966500000030', self::DELETED_AT);

        $this->migration()->restoreIncident(self::ORG, self::DELETED_AT, 1);
        $second = $this->migration()->restoreIncident(self::ORG, self::DELETED_AT, 1);

        $this->assertNull(DB::table('contacts')->where('id', $a)->value('deleted_at'));
        $this->assertSame(0, $second['restored']);
    }

    public function test_up_does_nothing_on_a_database_without_the_incident(): void
    {
        $live = $this->contact('+966500000040', null);

        $this->migration()->up();

        $this->assertSame(1, DB::table('contacts')->where('id', $live)->whereNull('deleted_at')->count());
    }

    private function migration(): object
    {
        return require base_path(self::MIGRATION);
    }

    private function contact(string $phone, ?string $deletedAt, array $extra = []): int
    {
        return (int) DB::table('contacts')->insertGetId(array_merge([
            'uuid' => (string) Str::uuid(),
            'organization_id' => self::ORG,
            'first_name' => 'Customer',
            'created_by' => 0,
            'phone' => $phone,
            'channel' => 'whatsapp',
            'created_at' => '2026-12-01 10:00:00',
            'updated_at' => '2026-12-01 10:00:00',
            'deleted_at' => $deletedAt,
        ], $extra));
    }

    private function chat(int $contactId, string $type, string $at): int
    {
        $chatId = (int) DB::table('chats')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'organization_id' => self::ORG,
            'wam_id' => 'wamid.' . Str::random(20),
            'contact_id' => $contactId,
            'type' => $type,
            'metadata' => '{"type":"text","text":{"body":"hi"}}',
            'status' => 'delivered',
            'created_at' => $at,
        ]);

        DB::table('chat_logs')->insert([
            'contact_id' => $contactId,
            'entity_type' => 'chat',
            'entity_id' => $chatId,
            'created_at' => $at,
        ]);

        return $chatId;
    }

    private function ticket(int $contactId, string $at): int
    {
        return (int) DB::table('chat_tickets')->insertGetId([
            'contact_id' => $contactId,
            'is_latest' => 1,
            'status' => 'open',
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    }
}
