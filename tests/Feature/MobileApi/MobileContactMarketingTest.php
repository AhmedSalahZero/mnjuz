<?php

namespace Tests\Feature\MobileApi;

use App\Models\Contact;
use App\Models\Organization;
use App\Models\Subscription;
use Illuminate\Support\Str;

/**
 * تطبيق الجوال: حالة الاشتراك في العروض لجهة الاتصال، وتغييرها.
 *
 *   PUT /api/v1/contacts/{uuid|id}/marketing   {"opted_out": true|false}
 *
 * وحقلان إضافيان في القائمة والتفاصيل: marketing_opted_out و
 * marketing_opted_out_at_iso. المفاتيح القديمة كما هي.
 */
class MobileContactMarketingTest extends MobileApiTestCase
{
    private function contact(string $phone = '+966500000031', array $attributes = [], ?Organization $organization = null): Contact
    {
        return Contact::create(array_merge([
            'uuid' => (string) Str::uuid(),
            'organization_id' => ($organization ?? $this->organization)->id,
            'first_name' => 'سارة',
            'phone' => $phone,
            'created_by' => $this->owner->id,
        ], $attributes));
    }

    public function test_opting_out_returns_the_new_state(): void
    {
        $sara = $this->contact();

        $response = $this->putJson("/api/v1/contacts/{$sara->uuid}/marketing", ['opted_out' => true]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('statusCode', 200)
            ->assertJsonPath('data.uuid', (string) $sara->uuid)
            ->assertJsonPath('data.marketing_opted_out', true)
            ->assertJsonPath('data.affected_contacts', 1);
        $this->assertNotNull($response->json('data.marketing_opted_out_at_iso'));
        $this->assertNotNull($sara->fresh()->marketing_opted_out_at);
    }

    public function test_resubscribing_clears_it(): void
    {
        $sara = $this->contact('+966500000031', ['marketing_opted_out_at' => now()->subDay()]);

        $this->putJson("/api/v1/contacts/{$sara->uuid}/marketing", ['opted_out' => false])
            ->assertOk()
            ->assertJsonPath('data.marketing_opted_out', false)
            ->assertJsonPath('data.marketing_opted_out_at_iso', null);

        $this->assertNull($sara->fresh()->marketing_opted_out_at);
    }

    /** التطبيق يستعمل المعرّف الرقمي في بعض الشاشات، كما في getContactDetail. */
    public function test_a_numeric_id_works_too(): void
    {
        $sara = $this->contact();

        $this->putJson("/api/v1/contacts/{$sara->id}/marketing", ['opted_out' => true])->assertOk();

        $this->assertNotNull($sara->fresh()->marketing_opted_out_at);
    }

    public function test_another_organizations_contact_is_404(): void
    {
        $other = Organization::factory()->create(['created_by' => $this->owner->id]);
        $theirs = $this->contact('+966500000032', [], $other);

        $this->putJson("/api/v1/contacts/{$theirs->uuid}/marketing", ['opted_out' => true])
            ->assertNotFound()
            ->assertJsonPath('success', false);

        $this->assertNull($theirs->fresh()->marketing_opted_out_at);
    }

    public function test_invalid_input_is_422(): void
    {
        $sara = $this->contact();

        $this->putJson("/api/v1/contacts/{$sara->uuid}/marketing", ['opted_out' => 'maybe'])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonStructure(['errors' => ['opted_out']]);
        $this->putJson("/api/v1/contacts/{$sara->uuid}/marketing", [])->assertStatus(422);
    }

    /** نفس حارس تعديل جهة الاتصال في التطبيق: اشتراكٌ منتهٍ لا يكتب. */
    public function test_an_expired_subscription_is_403(): void
    {
        $sara = $this->contact();
        Subscription::where('organization_id', $this->organization->id)->update(['valid_until' => now()->subDay()]);

        $this->putJson("/api/v1/contacts/{$sara->uuid}/marketing", ['opted_out' => true])->assertForbidden();

        $this->assertNull($sara->fresh()->marketing_opted_out_at);
    }

    public function test_a_guest_is_401(): void
    {
        $sara = $this->contact();
        $this->app['auth']->forgetGuards();

        $this->putJson("/api/v1/contacts/{$sara->uuid}/marketing", ['opted_out' => true])->assertUnauthorized();
    }

    public function test_list_and_detail_expose_the_opt_out(): void
    {
        $sara = $this->contact('+966500000031', ['marketing_opted_out_at' => '2026-11-20 21:30:00']);

        $listed = collect($this->getJson('/api/v1/contacts')->assertOk()->json('data'))->firstWhere('uuid', (string) $sara->uuid);
        $this->assertTrue($listed['marketing_opted_out']);
        $this->assertSame('2026-11-20T21:30:00+00:00', $listed['marketing_opted_out_at_iso']);

        $detail = $this->getJson("/api/v1/contacts/{$sara->uuid}")->assertOk()->json('data');
        $this->assertTrue($detail['marketing_opted_out']);
        $this->assertSame('2026-11-20T21:30:00+00:00', $detail['marketing_opted_out_at_iso']);
    }

    public function test_a_subscribed_contact_reads_false(): void
    {
        $sara = $this->contact();

        $listed = collect($this->getJson('/api/v1/contacts')->assertOk()->json('data'))->firstWhere('uuid', (string) $sara->uuid);
        $this->assertFalse($listed['marketing_opted_out']);
        $this->assertNull($listed['marketing_opted_out_at_iso']);
    }
}
