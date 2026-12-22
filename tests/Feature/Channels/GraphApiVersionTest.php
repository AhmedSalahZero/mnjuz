<?php

namespace Tests\Feature\Channels;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Modules\EmbeddedSignup\Services\MetaService;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * إصدار Graph واحد لكل نداءات ميتا، يُقرأ من config/graph.php.
 *
 * ميتا تحوّل النداء على إصدار منتهٍ إلى أقدم إصدار متاح، فإصدار مكتوب في
 * الكود يتغيّر سلوكه دون أن يلاحظه أحد. لذلك لا رقم إصدار في الكود.
 */
class GraphApiVersionTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_default_version_is_v26(): void
    {
        $this->assertSame('v26.0', config('graph.api_version'));
    }

    public function test_no_graph_version_is_written_in_the_code(): void
    {
        $found = [];

        $files = Finder::create()->files()->name('*.php')
            ->in([base_path('app'), base_path('modules')]);

        foreach ($files as $file) {
            foreach (file($file->getRealPath()) as $number => $line) {
                if ($this->writesAVersion($line)) {
                    $found[] = $file->getRelativePathname() . ':' . ($number + 1) . ' ' . trim($line);
                }
            }
        }

        $this->assertSame([], $found, "Graph version written in the code:\n" . implode("\n", $found));
    }

    /** تحديث إعدادات واتساب لمنشأة ربطت بالـ Embedded Signup. */
    public function test_the_embedded_signup_callback_override_uses_the_configured_version(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['success' => true], 200)]);

        $owner = User::factory()->create(['role' => 'user']);
        $organization = Organization::factory()->create([
            'created_by' => $owner->id,
            'metadata' => json_encode(['whatsapp' => ['access_token' => 'waba-token', 'waba_id' => '555']]),
        ]);

        $result = (new MetaService())->overrideWabaCallbackUrl($organization->id);

        $this->assertTrue($result->success);
        Http::assertSent(fn ($request) => $request->url() === 'https://graph.facebook.com/v26.0/555/subscribed_apps');
    }

    public function test_the_scan_sees_the_login_link_and_the_instagram_host_too(): void
    {
        $this->assertTrue($this->writesAVersion("'https://graph.facebook.com/v20.0/x'"));
        $this->assertTrue($this->writesAVersion("'v20.0'"));
        $this->assertTrue($this->writesAVersion("'https://www.facebook.com/v20.0/dialog/oauth?'"));
        $this->assertTrue($this->writesAVersion('"https://graph.instagram.com/v20.0/me"'));
        $this->assertFalse($this->writesAVersion('"https://www.facebook.com/{$this->apiVersion()}/dialog/oauth?"'));
    }

    private function writesAVersion(string $line): bool
    {
        return (bool) preg_match('#(facebook|instagram)\.com/v\d|[\'"]v\d{2}\.0[\'"]#', $line);
    }
}
