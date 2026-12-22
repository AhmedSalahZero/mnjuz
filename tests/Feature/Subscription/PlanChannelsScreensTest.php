<?php

namespace Tests\Feature\Subscription;

use App\Models\Addon;
use App\Models\ChannelAccount;
use App\Models\Setting;
use App\Services\Messaging\Channel;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\ConversationCycle\ConversationCycleTestCase;
use Tests\Support\ClosesPlanChannels;

/** ما يصل الشاشات عن قنوات الباقة: الأسعار في الصفحتين ولوحة التحكم وبطاقة البريد. */
class PlanChannelsScreensTest extends ConversationCycleTestCase
{
    use ClosesPlanChannels;

    protected function setUp(): void
    {
        parent::setUp();

        Setting::updateOrCreate(['key' => 'is_tax_inclusive'], ['value' => '1']);
        Setting::updateOrCreate(['key' => 'date_format'], ['value' => 'd-M-y']);
        Setting::updateOrCreate(['key' => 'time_format'], ['value' => 'H:i']);
        Addon::updateOrCreate(['name' => 'Web Chat'], Addon::factory()->make(['name' => 'Web Chat', 'status' => 1, 'is_active' => 1])->getAttributes());
    }

    /** @param array<int, array{channel: string, available: bool}> $rows */
    private function available(iterable $rows): array
    {
        return collect($rows)->pluck('available', 'channel')->all();
    }

    public function test_the_billing_page_lists_the_channels_of_each_plan(): void
    {
        $this->closeChannels(Channel::TELEGRAM);
        $this->openChannels(Channel::WEBCHAT);

        $this->asOwner()->get('/subscription')->assertOk()->assertInertia(function (Assert $page) {
            $rows = $this->available($page->toArray()['props']['plans']['data'][0]['channels']);

            $this->assertFalse($rows['telegram']);
            $this->assertTrue($rows['whatsapp']);
            $this->assertTrue($rows['webchat']);
            $this->assertCount(7, $rows);
        });
    }

    public function test_the_landing_page_lists_the_channels_of_each_plan(): void
    {
        Setting::updateOrCreate(['key' => 'display_frontend'], ['value' => '1']);
        Setting::updateOrCreate(['key' => 'currency'], ['value' => 'SAR']);
        $this->closeChannels(Channel::MESSENGER);

        $this->get('/')->assertOk()->assertInertia(function (Assert $page) {
            $page->component('Frontend/Index');
            $rows = $this->available($page->toArray()['props']['plans'][0]['channels']);

            $this->assertFalse($rows['messenger']);
            $this->assertTrue($rows['instagram']);
        });
    }

    public function test_the_dashboard_stops_offering_whatsapp(): void
    {
        $this->asOwner()->get('/dashboard')->assertInertia(fn (Assert $page) => $page->where('whatsappAvailable', true));

        $this->closeChannels(Channel::WHATSAPP);
        $this->asOwner()->get('/dashboard')->assertInertia(fn (Assert $page) => $page->where('whatsappAvailable', false));
    }

    /** زر الفصل في بطاقة البريد يحتاج معرّف الحساب. */
    public function test_the_email_card_can_disconnect_the_account(): void
    {
        $email = ChannelAccount::create([
            'organization_id' => $this->organization->id, 'channel' => Channel::EMAIL, 'external_id' => 'smtp', 'username' => 'shop@example.com', 'status' => 'active',
        ]);
        $this->closeChannels(Channel::EMAIL);

        $this->asOwner()->get('/settings/channels')->assertInertia(fn (Assert $page) => $page->where('emailChannel.uuid', (string) $email->uuid));
        $this->asOwner()->delete('/settings/channels/' . $email->uuid)->assertSessionHas('status.type', 'success');
        $this->assertSame(0, ChannelAccount::where('channel', Channel::EMAIL)->count());
    }

    public function test_the_screens_logic_passes_in_node(): void
    {
        exec('node --version 2>/dev/null', $output, $status);
        if ($status !== 0 || !is_dir(base_path('node_modules/@vue/compiler-sfc'))) {
            $this->markTestSkipped('node أو @vue/compiler-sfc غير متاح في هذه البيئة');
        }

        exec('node ' . escapeshellarg(base_path('tests/js/plan-channels.mjs')) . ' 2>&1', $result, $status);
        $this->assertSame(0, $status, implode("\n", $result));
    }
}
