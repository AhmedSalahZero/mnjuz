<?php

namespace Tests\Feature\Lumora;

use Tests\TestCase;

/** منطق الواجهة: الفحص في tests/js/lumora.mjs. */
class LumoraFrontendTest extends TestCase
{
    public function test_the_frontend_logic(): void
    {
        exec('node --version 2>/dev/null', $output, $status);
        if ($status !== 0) {
            $this->markTestSkipped('node غير متاح');
        }

        exec('node ' . escapeshellarg(base_path('tests/js/lumora.mjs')) . ' 2>&1', $result, $status);
        $this->assertSame(0, $status, implode("\n", $result));
    }

    /** الخدمات التي تُرجعها PHP بـ __() مترجمة كذلك. */
    public function test_the_server_messages_are_translated(): void
    {
        $arabic = json_decode(file_get_contents(base_path('lang/ar.json')), true);
        $files = array_merge(glob(app_path('Services/Lumora/*.php')), [app_path('Http/Controllers/User/LumoraSettingsController.php')]);

        foreach ($files as $file) {
            preg_match_all("/__\('([^']+)'/", file_get_contents($file), $matches);
            foreach ($matches[1] as $key) {
                $this->assertArrayHasKey($key, $arabic, basename($file));
            }
        }
    }
}
