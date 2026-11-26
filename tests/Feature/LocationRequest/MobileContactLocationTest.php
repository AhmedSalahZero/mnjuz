<?php

namespace Tests\Feature\LocationRequest;

use App\Models\Contact;
use Illuminate\Support\Str;
use Tests\Feature\MobileApi\MobileApiTestCase;

/** تطبيق الجوال يقرأ آخر موقع شاركه العميل — مفتاحٌ إضافيّ. */
class MobileContactLocationTest extends MobileApiTestCase
{
    public function test_the_contact_detail_carries_the_location(): void
    {
        $contact = Contact::create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->organization->id,
            'first_name' => 'سارة',
            'phone' => '+966500000009',
            'created_by' => $this->owner->id,
        ]);
        Contact::whereKey($contact->id)->update(['location' => json_encode(['latitude' => 24.1, 'longitude' => 46.1, 'name' => null, 'address' => null, 'shared_at' => '2026-11-18T08:26:40Z', 'chat_id' => null])]);

        $this->getJson('/api/v1/contacts/' . $contact->uuid)
            ->assertOk()
            ->assertJsonPath('data.location.latitude', 24.1)
            ->assertJsonPath('data.location.shared_at', '2026-11-18T08:26:40Z');
    }

    public function test_a_contact_without_a_location_returns_null(): void
    {
        $contact = Contact::create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->organization->id,
            'first_name' => 'سارة',
            'phone' => '+966500000009',
            'created_by' => $this->owner->id,
        ]);

        $this->getJson('/api/v1/contacts/' . $contact->uuid)
            ->assertOk()
            ->assertJsonPath('data.location', null);
    }
}
