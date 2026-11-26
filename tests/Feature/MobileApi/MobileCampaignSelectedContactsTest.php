<?php

namespace Tests\Feature\MobileApi;

use App\Models\Campaign;
use App\Models\Contact;
use App\Models\ContactGroup;
use App\Models\Organization;
use App\Models\Template;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * «جهات اتصال محددة» من تطبيق الجوال: نفس عقد الويب (audience +
 * contact_uuids)، بغلاف التطبيق، ونقطتا بحث للشاشة.
 *
 * والطلب القديم (contacts = all أو uuid مجموعة، بلا audience) يبقى كما هو
 * لنسخ التطبيق المنشورة.
 */
class MobileCampaignSelectedContactsTest extends MobileApiTestCase
{
    private Template $template;

    protected function setUp(): void
    {
        parent::setUp();

        $this->template = Template::create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->organization->id,
            'meta_id' => '1001',
            'name' => 'welcome_offer',
            'category' => 'MARKETING',
            'language' => 'ar',
            'status' => 'APPROVED',
            'metadata' => json_encode(['name' => 'welcome_offer', 'components' => [
                ['type' => 'BODY', 'text' => 'مرحباً {{1}}', 'example' => ['body_text' => [['سارة']]]],
            ]]),
            'created_by' => $this->owner->id,
        ])->fresh();
    }

    private function contact(string $name, array $attributes = [], ?Organization $organization = null): Contact
    {
        return Contact::create(array_merge([
            'uuid' => (string) Str::uuid(),
            'organization_id' => ($organization ?? $this->organization)->id,
            'first_name' => $name,
            'phone' => '+9665' . random_int(10000000, 99999999),
            'created_by' => $this->owner->id,
        ], $attributes));
    }

    /** @param array<int, string> $uuids */
    private function payload(array $uuids, array $overrides = []): array
    {
        return array_merge([
            'name' => 'حملة مختارة',
            'template' => $this->template->uuid,
            'audience' => 'contacts',
            'contact_uuids' => $uuids,
            'skip_schedule' => true,
            'body' => ['parameters' => [['type' => 'text', 'selection' => 'dynamic', 'value' => 'first name']]],
        ], $overrides);
    }

    /** @return list<int> */
    private function selectionOf(string $campaignUuid): array
    {
        $campaignId = Campaign::where('uuid', $campaignUuid)->value('id');

        return DB::table('campaign_contacts')->where('campaign_id', $campaignId)->orderBy('contact_id')->pluck('contact_id')->map(fn ($id) => (int) $id)->all();
    }

    private function agentWithMaskedNumbers(): User
    {
        config(['chat.mobile_agent_restrictions' => true]);
        $metadata = json_decode($this->organization->fresh()->metadata, true) ?: [];
        $metadata['tickets'] = ['active' => true, 'encrypt_contacts_for_agents' => true];
        $this->organization->update(['metadata' => json_encode($metadata)]);

        $agent = $this->member('agent');
        $this->actAs($agent);

        return $agent;
    }

    // ───────────────────── الإنشاء ─────────────────────

    public function test_a_campaign_to_selected_contacts_from_json(): void
    {
        $sara = $this->contact('سارة');
        $noura = $this->contact('نورة');
        $this->contact('خالد');

        $response = $this->postJson('/api/v1/campaigns', $this->payload([(string) $sara->uuid, (string) $noura->uuid]))
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.audience.type', 'contacts')
            ->assertJsonPath('data.audience.group', null)
            ->assertJsonPath('data.audience.contacts_count', 2);

        $expected = [(int) $sara->id, (int) $noura->id];
        sort($expected);
        $this->assertSame($expected, $this->selectionOf($response->json('data.uuid')));
    }

    /** multipart (ملف ترويسة): القائمة نصّ JSON واحد، كما في الويب. */
    public function test_a_multipart_request_sends_the_list_as_a_json_string(): void
    {
        Storage::fake('local');
        $video = Template::create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->organization->id,
            'meta_id' => '1002',
            'name' => 'video_promo',
            'category' => 'MARKETING',
            'language' => 'ar',
            'status' => 'APPROVED',
            'metadata' => json_encode(['name' => 'video_promo', 'components' => [
                ['type' => 'HEADER', 'format' => 'VIDEO', 'example' => ['header_handle' => ['https://scontent.test/example.mp4']]],
                ['type' => 'BODY', 'text' => 'شاهد الجديد'],
            ]]),
            'created_by' => $this->owner->id,
        ]);
        $sara = $this->contact('سارة');

        $response = $this->post('/api/v1/campaigns', [
            'name' => 'فيديو',
            'template' => (string) $video->uuid,
            'audience' => 'contacts',
            'contact_uuids' => json_encode([(string) $sara->uuid]),
            'skip_schedule' => '1',
            'header' => ['format' => 'VIDEO', 'parameters' => [[
                'type' => 'VIDEO',
                'selection' => 'upload',
                'value' => UploadedFile::fake()->create('promo.mp4', 500, 'video/mp4'),
            ]]],
            'body' => ['parameters' => []],
        ], ['Accept' => 'application/json']);

        $this->assertSame(200, $response->status(), $response->getContent());
        $this->assertSame([(int) $sara->id], $this->selectionOf($response->json('data.uuid')));
    }

    public function test_errors_use_the_mobile_envelope_on_contact_uuids(): void
    {
        $foreign = $this->contact('غريب', [], Organization::factory()->create(['created_by' => $this->owner->id]));

        $this->postJson('/api/v1/campaigns', $this->payload([]))
            ->assertStatus(400)
            ->assertJsonPath('success', false)
            ->assertJsonStructure(['errors' => ['contact_uuids']]);

        $this->postJson('/api/v1/campaigns', $this->payload([(string) $foreign->uuid]))
            ->assertStatus(400)
            ->assertJsonPath('errors.contact_uuids.0', __('The selected contacts are no longer available.'));

        $this->assertSame(0, Campaign::count());
    }

    /** الطلب القديم بلا audience — نسخ التطبيق المنشورة. */
    public function test_the_old_group_payload_is_unchanged(): void
    {
        $sara = $this->contact('سارة');
        $group = ContactGroup::create(['uuid' => (string) Str::uuid(), 'organization_id' => $this->organization->id, 'name' => 'VIP', 'created_by' => $this->owner->id]);
        DB::table('contact_contact_group')->insert(['contact_id' => $sara->id, 'contact_group_id' => $group->id, 'created_at' => now(), 'updated_at' => now()]);

        $payload = $this->payload([]);
        unset($payload['audience'], $payload['contact_uuids']);

        $this->postJson('/api/v1/campaigns', $payload + ['contacts' => (string) $group->uuid])
            ->assertOk()
            ->assertJsonPath('data.audience.type', 'group')
            ->assertJsonPath('data.audience.group.uuid', (string) $group->uuid);

        $this->postJson('/api/v1/campaigns', $payload + ['contacts' => 'all'])
            ->assertOk()
            ->assertJsonPath('data.audience.type', 'all');
    }

    public function test_options_report_the_selection_limit(): void
    {
        config(['campaigns.max_selected_contacts' => 300]);

        $this->getJson('/api/v1/campaigns/options')->assertOk()->assertJsonPath('data.max_selected_contacts', 300);
    }

    public function test_a_web_campaign_to_selected_contacts_shows_its_audience(): void
    {
        $sara = $this->contact('سارة');
        $campaign = Campaign::create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->organization->id,
            'name' => 'من الويب',
            'template_id' => $this->template->id,
            'audience' => Campaign::AUDIENCE_CONTACTS,
            'contact_group_id' => Campaign::NO_CONTACT_GROUP,
            'metadata' => json_encode(['header' => ['format' => null, 'parameters' => []], 'body' => ['parameters' => []], 'buttons' => []]),
            'status' => 'scheduled',
            'scheduled_at' => now()->addDay(),
            'created_by' => $this->owner->id,
        ]);
        DB::table('campaign_contacts')->insert(['campaign_id' => $campaign->id, 'contact_id' => $sara->id, 'created_at' => now()]);

        $this->getJson('/api/v1/campaigns/' . $campaign->uuid)
            ->assertOk()
            ->assertJsonPath('data.audience.type', 'contacts')
            ->assertJsonPath('data.audience.contacts_count', 1);
    }

    // ───────────────────── البحث ─────────────────────

    public function test_recipients_are_searched_in_the_mobile_envelope(): void
    {
        $sara = $this->contact('سارة', ['email' => 'sara@example.com']);
        $this->contact('نورة');
        $this->contact('غريب', [], Organization::factory()->create(['created_by' => $this->owner->id]));

        $this->getJson('/api/v1/campaigns/recipients')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.pagination.total', 2)
            ->assertJsonStructure(['data' => ['items' => [['uuid', 'full_name', 'phone', 'email', 'opted_out', 'selectable', 'groups']], 'pagination' => ['page', 'per_page', 'total', 'last_page']]]);

        $this->getJson('/api/v1/campaigns/recipients?search=sara@')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.uuid', (string) $sara->uuid);
    }

    public function test_select_all_in_the_mobile_envelope(): void
    {
        config(['campaigns.max_selected_contacts' => 1]);
        $this->contact('سارة');
        $this->contact('نورة');
        $this->contact('منسحبة', ['marketing_opted_out_at' => now()]);

        $this->getJson('/api/v1/campaigns/recipients/ids')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data.contacts')
            ->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.truncated', true)
            ->assertJsonPath('data.limit', 1);
    }

    public function test_a_restricted_agent_gets_masked_numbers(): void
    {
        $this->contact('سارة', ['phone' => '+966501234567']);
        $this->agentWithMaskedNumbers();

        $phone = $this->getJson('/api/v1/campaigns/recipients')->assertOk()->json('data.items.0.phone');
        $this->assertStringContainsString('*', $phone);
        $this->assertStringNotContainsString('1234567', str_replace(' ', '', $phone));

        $bulkPhone = $this->getJson('/api/v1/campaigns/recipients/ids')->assertOk()->json('data.contacts.0.phone');
        $this->assertStringContainsString('*', $bulkPhone);
    }

    public function test_invalid_search_input_uses_the_mobile_envelope(): void
    {
        $this->getJson('/api/v1/campaigns/recipients?channel=messenger')
            ->assertStatus(400)
            ->assertJsonPath('success', false)
            ->assertJsonStructure(['errors' => ['channel']]);
    }
}
