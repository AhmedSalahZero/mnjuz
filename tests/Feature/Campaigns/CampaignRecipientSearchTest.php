<?php

namespace Tests\Feature\Campaigns;

use App\Models\Contact;
use App\Models\ContactGroup;
use App\Models\Team;
use App\Models\User;
use App\Support\OrganizationRole;
use Illuminate\Support\Facades\DB;

/**
 * قائمة «جهات اتصال محددة» في نموذج الحملة: جهات المنشأة على قناة الحملة،
 * بحثاً بالاسم والجوال والبريد واسم المجموعة.
 *
 * selectable هي قاعدة المُرسِل نفسها (CampaignAudienceService): من انسحب من
 * التسويق يظهر ولا يُختار، فلا تقبل الشاشة جهةً سيتخطّاها الإرسال.
 */
class CampaignRecipientSearchTest extends CampaignTestCase
{
    private function asOwner(): static
    {
        return $this->actingAs($this->owner)->withSession(['current_organization' => $this->organization->id]);
    }

    private function search(array $query = []): \Illuminate\Testing\TestResponse
    {
        return $this->asOwner()->getJson('/campaigns/recipients?' . http_build_query($query + ['channel' => 'whatsapp']));
    }

    /** @return list<string> */
    private function uuids(\Illuminate\Testing\TestResponse $response): array
    {
        return array_column($response->json('data'), 'uuid');
    }

    private function telegramCustomer(string $name, string $chatId): Contact
    {
        return $this->customer('', $name, ['channel' => 'telegram', 'channel_identifier' => $chatId, 'phone' => null]);
    }

    public function test_it_lists_the_organizations_contacts_on_the_campaign_channel_newest_first(): void
    {
        $sara = $this->customer('+966511000001', 'سارة');
        $noura = $this->customer('+966511000002', 'نورة');
        $telegram = $this->telegramCustomer('سالم', '5551');
        $this->customer('', 'زائر', ['channel' => 'webchat', 'phone' => null]);
        $deleted = $this->customer('+966511000003', 'محذوفة');
        $deleted->forceFill(['deleted_at' => now()])->save();
        $this->customer('+966599000001', 'غريب', [], $this->makeOrganization(User::factory()->create(['role' => 'user'])));

        $response = $this->search()->assertOk()
            ->assertJsonStructure(['data' => [['uuid', 'full_name', 'phone', 'email', 'opted_out', 'selectable', 'groups']], 'current_page', 'last_page', 'per_page', 'total']);

        $this->assertSame([(string) $noura->uuid, (string) $sara->uuid, (string) $this->contact->uuid], $this->uuids($response));

        $this->assertSame([(string) $telegram->uuid], $this->uuids($this->search(['channel' => 'telegram'])->assertOk()));
    }

    public function test_the_email_channel_lists_contacts_with_an_address_except_web_chat_visitors(): void
    {
        $withEmail = $this->customer('+966511000001', 'سارة', ['email' => 'sara@example.com']);
        $this->customer('+966511000002', 'نورة');
        $this->customer('', 'زائر', ['channel' => 'webchat', 'phone' => null, 'email' => 'visitor@example.com']);

        $this->assertSame([(string) $withEmail->uuid], $this->uuids($this->search(['channel' => 'email'])->assertOk()));
    }

    public function test_it_searches_by_name_phone_email_and_group_name(): void
    {
        $sara = $this->customer('+966511111111', 'سارة', ['last_name' => 'علي']);
        $noura = $this->customer('+966522222222', 'نورة', ['email' => 'noura@shop.example']);
        $khaled = $this->customer('+966533333333', 'خالد');
        $this->group([$khaled], 'عملاء VIP');

        $this->assertSame([(string) $sara->uuid], $this->uuids($this->search(['search' => 'سارة علي'])));
        $this->assertSame([(string) $noura->uuid], $this->uuids($this->search(['search' => '0522222222'])));
        // أرقام عربية كما يكتبها التاجر.
        $this->assertSame([(string) $noura->uuid], $this->uuids($this->search(['search' => '٠٥٢٢٢٢٢٢٢٢'])));
        $this->assertSame([(string) $noura->uuid], $this->uuids($this->search(['search' => 'noura@shop'])));
        $this->assertSame([(string) $khaled->uuid], $this->uuids($this->search(['search' => 'VIP'])));
    }

    public function test_a_deleted_group_name_does_not_match(): void
    {
        $khaled = $this->customer('+966533333333', 'خالد');
        $group = $this->group([$khaled], 'مجموعة قديمة');
        $group->delete();

        $this->assertSame([], $this->uuids($this->search(['search' => 'مجموعة قديمة'])->assertOk()));
    }

    public function test_each_row_carries_its_group_names(): void
    {
        $sara = $this->customer('+966511111111', 'سارة');
        $this->group([$sara], 'VIP');
        $this->group([$sara], 'العيد');

        $row = collect($this->search(['search' => 'سارة'])->json('data'))->firstWhere('uuid', (string) $sara->uuid);

        $this->assertEqualsCanonicalizing(['VIP', 'العيد'], $row['groups']);
    }

    public function test_an_opted_out_contact_is_shown_but_cannot_be_selected(): void
    {
        $optedOut = $this->customer('+966511000001', 'منسحبة', ['marketing_opted_out_at' => now()]);
        $sara = $this->customer('+966511000002', 'سارة');

        $rows = collect($this->search()->assertOk()->json('data'))->keyBy('uuid');

        $this->assertTrue($rows[(string) $optedOut->uuid]['opted_out']);
        $this->assertFalse($rows[(string) $optedOut->uuid]['selectable']);
        $this->assertFalse($rows[(string) $sara->uuid]['opted_out']);
        $this->assertTrue($rows[(string) $sara->uuid]['selectable']);
    }

    public function test_it_paginates_twenty_per_page(): void
    {
        foreach (range(1, 24) as $i) {
            $this->customer('+9665110001' . str_pad((string) $i, 2, '0', STR_PAD_LEFT), "عميل {$i}");
        }

        // 24 + Maitha من FlowBuilderTestCase.
        $this->search()->assertOk()->assertJsonCount(20, 'data')->assertJsonPath('total', 25)->assertJsonPath('last_page', 2);
        $this->search(['page' => 2])->assertOk()->assertJsonCount(5, 'data')->assertJsonPath('current_page', 2);
    }

    public function test_a_masked_agent_sees_masked_numbers_and_the_owner_full_ones(): void
    {
        $this->customer('+966501234567', 'سارة');
        $metadata = json_decode($this->organization->fresh()->metadata, true) ?: [];
        $metadata['tickets'] = ['active' => true, 'encrypt_contacts_for_agents' => true];
        $this->organization->update(['metadata' => json_encode($metadata)]);

        $ownerPhone = collect($this->search(['search' => 'سارة'])->json('data'))->first()['phone'];
        $this->assertSame('+966501234567', str_replace(' ', '', $ownerPhone));

        $agent = User::factory()->create(['role' => 'user']);
        Team::create([
            'user_id' => $agent->id,
            'organization_id' => $this->organization->id,
            'role' => OrganizationRole::AGENT,
            'status' => 'active',
            'created_by' => $this->owner->id,
        ]);

        $agentPhone = $this->actingAs($agent)
            ->withSession(['current_organization' => $this->organization->id])
            ->getJson('/campaigns/recipients?channel=whatsapp&search=' . urlencode('سارة'))
            ->assertOk()
            ->json('data.0.phone');

        $this->assertStringContainsString('*', $agentPhone);
        $this->assertStringNotContainsString('1234567', str_replace(' ', '', $agentPhone));
    }

    public function test_invalid_input_is_rejected(): void
    {
        $this->search(['channel' => 'messenger'])->assertStatus(422)->assertJsonValidationErrors(['channel']);
        $this->search(['search' => str_repeat('a', 101)])->assertStatus(422)->assertJsonValidationErrors(['search']);
        $this->search(['page' => 0])->assertStatus(422)->assertJsonValidationErrors(['page']);
    }

    public function test_a_guest_cannot_search(): void
    {
        $this->getJson('/campaigns/recipients?channel=whatsapp')->assertUnauthorized();
        $this->getJson('/campaigns/recipients/ids?channel=whatsapp')->assertUnauthorized();
    }

    // ───────────────────── تحديد كل النتائج ─────────────────────

    public function test_select_all_returns_only_the_contacts_that_can_receive(): void
    {
        $sara = $this->customer('+966511000001', 'سارة', ['last_name' => 'VIP']);
        $this->customer('+966511000002', 'منسحبة', ['last_name' => 'VIP', 'marketing_opted_out_at' => now()]);
        $this->telegramCustomer('سالم VIP', '5551');
        $noura = $this->customer('+966511000003', 'نورة');
        $this->group([$noura], 'VIP');

        $response = $this->asOwner()->getJson('/campaigns/recipients/ids?channel=whatsapp&search=VIP')
            ->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('truncated', false)
            ->assertJsonStructure(['contacts' => [['uuid', 'full_name', 'phone']], 'total', 'truncated', 'limit']);

        $this->assertEqualsCanonicalizing([(string) $sara->uuid, (string) $noura->uuid], array_column($response->json('contacts'), 'uuid'));
    }

    public function test_select_all_stops_at_the_limit_and_says_so(): void
    {
        config(['campaigns.max_selected_contacts' => 2]);
        foreach (range(1, 3) as $i) {
            $this->customer('+96651100000' . $i, "عميل {$i}");
        }

        $this->asOwner()->getJson('/campaigns/recipients/ids?channel=whatsapp')
            ->assertOk()
            ->assertJsonCount(2, 'contacts')
            ->assertJsonPath('total', 4)
            ->assertJsonPath('truncated', true)
            ->assertJsonPath('limit', 2);
    }

    /** الموظف يدخل الحملات كالويب، فيبحث ويُنشئ — بأرقام مخفيّة إن أخفاها المالك. */
    public function test_an_agent_can_use_the_picker(): void
    {
        $agent = User::factory()->create(['role' => 'user']);
        Team::create([
            'user_id' => $agent->id,
            'organization_id' => $this->organization->id,
            'role' => OrganizationRole::AGENT,
            'status' => 'active',
            'created_by' => $this->owner->id,
        ]);

        $this->actingAs($agent)
            ->withSession(['current_organization' => $this->organization->id])
            ->getJson('/campaigns/recipients?channel=whatsapp')
            ->assertOk();
    }
}
