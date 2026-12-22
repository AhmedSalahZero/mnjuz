<?php

namespace Tests\Feature\Channels;

use App\Models\Setting;
use App\Services\Messaging\Contracts\DownloadedMedia;
use App\Services\Messaging\Support\MediaStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** ملف لم يُحفظ لا نُرجع رابطه: مهمّة التنزيل تعيد المحاولة حين ترى null. */
class MediaStorageTest extends TestCase
{
    use RefreshDatabase;

    /** @dataProvider systems */
    public function test_a_failed_write_returns_null(string $setting, string $disk): void
    {
        $this->useDisk($setting, $disk, false);

        $this->assertNull(MediaStorage::store(new DownloadedMedia('bytes', 'image/png'), 7));
    }

    /** @dataProvider systems */
    public function test_a_saved_file_returns_its_link(string $setting, string $disk, string $location): void
    {
        $this->useDisk($setting, $disk, true);

        $stored = MediaStorage::store(new DownloadedMedia('bytes', 'image/png'), 7);

        $this->assertNotEmpty($stored['path']);
        $this->assertSame($location, $stored['location']);
    }

    public static function systems(): array
    {
        return [
            'local' => ['local', 'local', 'local'],
            's3' => ['aws', 's3', 'amazon'],
        ];
    }

    private function useDisk(string $setting, string $disk, bool $saved): void
    {
        Setting::updateOrCreate(['key' => 'storage_system'], ['value' => $setting]);
        $fake = \Mockery::mock(Storage::fake($disk))->makePartial();
        $fake->shouldReceive('put')->andReturn($saved);
        Storage::set($disk, $fake);
    }
}
