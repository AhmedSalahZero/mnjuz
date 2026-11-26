<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\ContactGroup;
use App\Models\Organization;
use App\Models\User;
use App\Services\ChatImport\ContactResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\FlowBuilder\Services\ActionExecutionService;
use Tests\Feature\FlowBuilder\FlowBuilderTestCase;

/**
 * الانسحاب من التسويق قرارُ الشخص لا قرارُ صفٍّ واحد في جدول جهات الاتصال.
 *
 * ثغرتان كانتا تُعيدان الحملات إلى من طلب إيقافها:
 *
 * 1. صفوف قديمة للرقم نفسه. القيد الفريد يقارن النصّ، فـ «966…» و«+966…»
 *    و«+966 5…» صفوف شتّى للمشترك نفسه (221 حالة على الإنتاج قبل تطبيع
 *    الأرقام في ContactObserver). يضغط العميل «إيقاف» فيُعلَّم الصفّ الذي
 *    وصلت منه رسالته، ويبقى توأمه في مجموعاته فتصله الحملة.
 *
 * 2. الحذف ثم العودة. جهة الاتصال تُحذف حذفاً ناعماً، ورسالةٌ جديدة من الرقم
 *    (أو إضافة يدوية) تُنشئ صفّاً جديداً بلا علامة — فيعود إلى «الكل».
 */
class MarketingOptOutSamePersonTest extends FlowBuilderTestCase
{
    private const NUMBER = '+966500000077';

    /** صفّ بصيغة رقم قديمة: بلا المراقب الذي يطبّع الرقم اليوم. */
    private function legacyRow(string $phone, array $attributes = [], ?Organization $organization = null): Contact
    {
        return Contact::withoutEvents(fn () => Contact::create(array_merge([
            'uuid' => (string) Str::uuid(),
            'organization_id' => ($organization ?? $this->organization)->id,
            'first_name' => 'توأم',
            'phone' => $phone,
            'created_by' => $this->owner->id,
        ], $attributes)));
    }

    private function customer(string $phone = self::NUMBER, array $attributes = [], ?Organization $organization = null): Contact
    {
        return Contact::create(array_merge([
            'uuid' => (string) Str::uuid(),
            'organization_id' => ($organization ?? $this->organization)->id,
            'first_name' => 'سارة',
            'phone' => $phone,
            'created_by' => $this->owner->id,
        ], $attributes));
    }

    private function group(string $name, ?Organization $organization = null): ContactGroup
    {
        return ContactGroup::create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => ($organization ?? $this->organization)->id,
            'name' => $name,
            'created_by' => $this->owner->id,
        ]);
    }

    private function action(string $type, Contact $contact): bool
    {
        return (bool) (new ActionExecutionService($contact->organization_id))->executeAction($type, [], $contact);
    }

    private function groupIds(Contact $contact): array
    {
        return DB::table('contact_contact_group')->where('contact_id', $contact->id)->pluck('contact_group_id')->all();
    }

    // ------------------------------------------- صفوف الرقم الواحد

    public function test_the_flow_opt_out_flags_and_ungroups_every_row_of_the_number(): void
    {
        $sara = $this->customer();
        $plain = $this->legacyRow('966500000077');
        $spaced = $this->legacyRow('+966 50 000 0077');
        $vip = $this->group('VIP');
        $eid = $this->group('العيد');
        $plain->contactGroups()->attach([$vip->id, $eid->id]);
        $spaced->contactGroups()->attach($eid->id);

        $this->assertTrue($this->action('remove_from_group', $sara));

        foreach ([$sara, $plain, $spaced] as $row) {
            $this->assertNotNull($row->fresh()->marketing_opted_out_at, "row {$row->phone} still receives campaigns");
            $this->assertSame([], $this->groupIds($row), "row {$row->phone} is still in a group");
        }
    }

    /** الشخص انسحب يوم ضغط أوّل مرّة: التاريخ الأقدم يُعمَّم ولا يُعاد ضبطه. */
    public function test_twins_get_the_earliest_opt_out_date(): void
    {
        $earlier = now()->subDays(3)->startOfSecond();
        $plain = $this->legacyRow('966500000077', ['marketing_opted_out_at' => $earlier]);
        $sara = $this->customer();

        $this->action('remove_from_group', $sara);

        $this->assertEquals($earlier, $plain->fresh()->marketing_opted_out_at);
        $this->assertEquals($earlier, $sara->fresh()->marketing_opted_out_at);
    }

    /** إعادة الاشتراك تشمل الصفوف كلّها، والمحذوف منها كي لا تعود العلامة عند إنشائه ثانيةً. */
    public function test_resubscribe_clears_live_and_deleted_twins(): void
    {
        $sara = $this->customer();
        $plain = $this->legacyRow('966500000077');
        $this->action('remove_from_group', $sara);
        $plain->fresh()->delete();

        $this->assertTrue($this->action('resubscribe_marketing', $sara->fresh()));

        $this->assertNull($sara->fresh()->marketing_opted_out_at);
        $this->assertNull(Contact::withTrashed()->find($plain->id)->marketing_opted_out_at);
    }

    // ------------------------------------------- الحذف ثم العودة

    /**
     * الصفّ المحذوف هنا بصيغته القديمة (بلا «+»)، وهي حال أغلب صفوف الإنتاج
     * القديمة. وبالصيغة نفسها لا يُعاد إنشاؤه أصلاً في قاعدة الاختبار: فيها
     * قيدٌ فريد على (organization_id, phone) يشمل المحذوف
     * (contacts_org_phone_unique)، أمّا الإنتاج فقيده على phone_active_key
     * وحده، فيُنشئ الصفّ الجديد بالصيغة ذاتها. المطابقة بالأرقام تغطّي الحالين.
     */
    public function test_a_recreated_contact_stays_opted_out(): void
    {
        $old = $this->legacyRow('966500000077');
        $this->action('remove_from_group', $old);
        $optedOutAt = $old->fresh()->marketing_opted_out_at;
        $old->fresh()->delete();

        // رسالة جديدة من الرقم: ProcessIncomingMessageJob يبحث بالرقم ويُنشئ.
        $again = Contact::firstOrCreate(
            ['organization_id' => $this->organization->id, 'phone' => self::NUMBER],
            ['uuid' => (string) Str::uuid(), 'first_name' => 'سارة', 'created_by' => $this->owner->id]
        );

        $this->assertNotSame($old->id, $again->id);
        $this->assertEquals($optedOutAt, $again->fresh()->marketing_opted_out_at);
        $this->assertEquals($optedOutAt, $again->marketing_opted_out_at, 'the returned model is stale');
    }

    /** توأمٌ حيّ منسحب يورّث الصفّ الجديد كذلك (استيراد، إضافة يدوية). */
    public function test_a_new_row_inherits_from_a_live_opted_out_twin(): void
    {
        $since = now()->subDay()->startOfSecond();
        $this->legacyRow('00966500000077', ['marketing_opted_out_at' => $since]);

        $this->assertEquals($since, $this->customer()->fresh()->marketing_opted_out_at);
    }

    public function test_restoring_a_deleted_twin_inherits(): void
    {
        $plain = $this->legacyRow('966500000077');
        $plain->delete();
        $sara = $this->customer();
        $this->action('remove_from_group', $sara);

        Contact::withTrashed()->find($plain->id)->restore();

        $this->assertNotNull($plain->fresh()->marketing_opted_out_at);
    }

    /** استيراد المحادثات يُدرج بالجملة دون المراقب: يُورّث العلامة بنفسه. */
    public function test_chat_import_creates_opted_out_numbers_as_opted_out(): void
    {
        $old = $this->legacyRow('966500000077');
        $this->action('remove_from_group', $old);
        $old->fresh()->delete();

        $resolved = (new ContactResolver($this->organization->id))
            ->resolveOrCreate([self::NUMBER => 'سارة', '+966500000078' => 'نورة'], $this->owner->id);

        $this->assertNotNull(Contact::find($resolved[self::NUMBER]['id'])->marketing_opted_out_at);
        $this->assertNull(Contact::find($resolved['+966500000078']['id'])->marketing_opted_out_at);
    }

    // ------------------------------------------- ما يجب ألّا يتغيّر

    public function test_other_numbers_orgs_and_phoneless_rows_are_untouched(): void
    {
        $other = $this->makeOrganization(User::factory()->create(['role' => 'user']));
        $sara = $this->customer();
        $neighbour = $this->customer('+966500000079');
        $sameNumberElsewhere = $this->customer(self::NUMBER, [], $other);
        $telegram = $this->customer('', ['phone' => null, 'channel' => 'telegram', 'channel_identifier' => '5551']);
        $theirGroup = $this->group('عندهم', $other);
        $sameNumberElsewhere->contactGroups()->attach($theirGroup->id);

        $this->action('remove_from_group', $sara);

        $this->assertNull($neighbour->fresh()->marketing_opted_out_at);
        $this->assertNull($sameNumberElsewhere->fresh()->marketing_opted_out_at);
        $this->assertSame([$theirGroup->id], $this->groupIds($sameNumberElsewhere));
        $this->assertNull($telegram->fresh()->marketing_opted_out_at);
    }

    /** جهة بلا رقم تنسحب وحدها: لا «توائم» لها. */
    public function test_a_phoneless_contact_opts_out_alone(): void
    {
        $telegram = $this->customer('', ['phone' => null, 'channel' => 'telegram', 'channel_identifier' => '5551']);
        $alsoPhoneless = $this->customer('', ['phone' => null, 'channel' => 'telegram', 'channel_identifier' => '5552']);

        $this->action('remove_from_group', $telegram);

        $this->assertNotNull($telegram->fresh()->marketing_opted_out_at);
        $this->assertNull($alsoPhoneless->fresh()->marketing_opted_out_at);
    }

    /** إنشاء جهة اتصال يزيد استعلاماً واحداً على فهرس الانسحاب — الاستيراد بالآلاف. */
    public function test_creating_a_contact_adds_one_lookup(): void
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->customer('+966500000080');
        $queries = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        $this->assertCount(1, $queries->filter(fn ($sql) => str_contains($sql, 'marketing_opted_out_at')));
    }
}
