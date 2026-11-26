<?php

namespace Tests\Feature\LocationRequest;

use App\Models\AutoReply;
use Illuminate\Support\Str;
use Tests\Feature\MobileApi\MobileApiTestCase;

/**
 * ردّ آلي من نوع «طلب الموقع» من تطبيق الجوال.
 *
 * الويب يعرفه منذ أُضيف طلب الموقع، والتطبيق كان يقبل النصّ وحده. المخزَّن
 * بشكل الويب نفسه {type: location_request, data: {text}}، فيرسله
 * AutoReplyService::sendReply كما يرسل ما أنشأه الويب.
 */
class MobileLocationRequestReplyTest extends MobileApiTestCase
{
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'الموقع',
            'trigger' => 'موقع',
            'match_criteria' => 'contains',
            'response_type' => 'location_request',
            'response' => 'شاركنا موقعك يا {first_name}',
        ], $overrides);
    }

    public function test_a_location_request_reply_is_created_in_the_web_shape(): void
    {
        $this->postJson('/api/v1/automation/basic', $this->payload())
            ->assertOk()
            ->assertJsonPath('data.response_type', 'location_request')
            ->assertJsonPath('data.response', 'شاركنا موقعك يا {first_name}');

        $row = AutoReply::where('organization_id', $this->organization->id)->firstOrFail();
        $this->assertSame(
            ['type' => 'location_request', 'data' => ['text' => 'شاركنا موقعك يا {first_name}']],
            json_decode($row->metadata, true)
        );
    }

    public function test_a_reply_can_be_switched_to_a_location_request_and_back(): void
    {
        $this->postJson('/api/v1/automation/basic', $this->payload(['response_type' => 'text', 'response' => 'أهلاً']))->assertOk();
        $row = AutoReply::where('organization_id', $this->organization->id)->firstOrFail();

        $this->putJson('/api/v1/automation/basic/' . $row->uuid, $this->payload())->assertOk();
        $this->assertSame('location_request', json_decode($row->fresh()->metadata, true)['type']);

        $this->getJson('/api/v1/automation/basic/' . $row->uuid)
            ->assertOk()
            ->assertJsonPath('data.response_type', 'location_request');

        $this->putJson('/api/v1/automation/basic/' . $row->uuid, $this->payload(['response_type' => 'text', 'response' => 'أهلاً']))->assertOk();
        $this->assertSame('text', json_decode($row->fresh()->metadata, true)['type']);
    }

    public function test_the_request_text_follows_whatsapps_limit(): void
    {
        $this->postJson('/api/v1/automation/basic', $this->payload(['response' => str_repeat('م', 1025)]))
            ->assertStatus(400)
            ->assertJsonStructure(['errors' => ['response']]);

        $this->postJson('/api/v1/automation/basic', $this->payload(['response' => str_repeat('م', 1024)]))->assertOk();
    }

    public function test_a_text_reply_still_allows_4096_characters(): void
    {
        $this->postJson('/api/v1/automation/basic', $this->payload(['response_type' => 'text', 'response' => str_repeat('م', 4096)]))->assertOk();
        $this->postJson('/api/v1/automation/basic', $this->payload(['response_type' => 'text', 'response' => str_repeat('م', 4097)]))->assertStatus(400);
    }

    public function test_images_are_still_refused(): void
    {
        $this->postJson('/api/v1/automation/basic', $this->payload(['response_type' => 'image']))->assertStatus(400);
    }
}
