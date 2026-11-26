<?php

namespace Tests\Unit\LocationRequest;

use App\Services\LocationRequest\ContactSharedLocation;
use PHPUnit\Framework\TestCase;

/**
 * الموقع الذي يحفظه النظام على جهة الاتصال من رسالة موقع واردة.
 */
class ContactSharedLocationTest extends TestCase
{
    private function message(array $location, ?string $timestamp = '1795000000'): array
    {
        return ['type' => 'location', 'timestamp' => $timestamp, 'location' => $location];
    }

    public function test_a_named_place_keeps_its_name_and_address(): void
    {
        $record = ContactSharedLocation::fromInbound($this->message([
            'latitude' => '24.7136', 'longitude' => 46.6753, 'name' => ' المكتب ', 'address' => 'الرياض',
        ]), 42);

        $this->assertSame([
            'latitude' => 24.7136,
            'longitude' => 46.6753,
            'name' => 'المكتب',
            'address' => 'الرياض',
            'shared_at' => '2026-11-18T11:06:40Z',
            'chat_id' => 42,
        ], $record);
    }

    public function test_a_raw_point_has_no_name_or_address(): void
    {
        $record = ContactSharedLocation::fromInbound($this->message(['latitude' => 21.5, 'longitude' => 39.2]));

        $this->assertNull($record['name']);
        $this->assertNull($record['address']);
        $this->assertNull($record['chat_id']);
    }

    public function test_unusable_points_are_ignored(): void
    {
        foreach ([
            ['latitude' => 0, 'longitude' => 0],
            ['latitude' => 91, 'longitude' => 10],
            ['latitude' => 'x', 'longitude' => 10],
            ['longitude' => 10],
        ] as $location) {
            $this->assertNull(ContactSharedLocation::fromInbound($this->message($location)), json_encode($location));
        }

        $this->assertNull(ContactSharedLocation::fromInbound(['type' => 'text', 'text' => ['body' => 'x']]));
    }

    public function test_long_names_are_cut_in_characters(): void
    {
        $record = ContactSharedLocation::fromInbound($this->message([
            'latitude' => 24.7, 'longitude' => 46.6, 'name' => str_repeat('م', 1200), 'address' => str_repeat('ع', 1200),
        ]));

        $this->assertSame(1000, mb_strlen($record['name']));
        $this->assertSame(1000, mb_strlen($record['address']));
    }

    public function test_a_missing_timestamp_is_not_fatal(): void
    {
        $record = ContactSharedLocation::fromInbound($this->message(['latitude' => 24.7, 'longitude' => 46.6], null));

        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $record['shared_at']);
    }

    public function test_only_a_newer_share_replaces_the_stored_one(): void
    {
        $stored = ['shared_at' => '2026-11-18T11:06:40Z'];

        $this->assertTrue(ContactSharedLocation::isNewer(['shared_at' => '2026-11-18T11:06:41Z'], $stored));
        $this->assertTrue(ContactSharedLocation::isNewer(['shared_at' => '2026-11-18T11:06:40Z'], $stored), 'التساوي يكتب: الرسالة نفسها مُعادة');
        $this->assertFalse(ContactSharedLocation::isNewer(['shared_at' => '2026-11-18T11:06:39Z'], $stored));
        $this->assertTrue(ContactSharedLocation::isNewer(['shared_at' => '2026-11-18T11:06:39Z'], null));
        $this->assertTrue(ContactSharedLocation::isNewer(['shared_at' => '2026-11-18T11:06:39Z'], ['shared_at' => 'garbage']));
    }
}
