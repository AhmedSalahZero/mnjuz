<?php

namespace Tests\Feature\Salla;

use Tests\TestCase;

/** منطق الواجهة: الفحص في tests/js/salla.mjs. */
class SallaFrontendTest extends TestCase
{
    public function test_the_frontend_logic(): void
    {
        exec('node --version 2>/dev/null', $output, $status);
        if ($status !== 0) {
            $this->markTestSkipped('node غير متاح');
        }

        exec('node ' . escapeshellarg(base_path('tests/js/salla.mjs')) . ' 2>&1', $result, $status);
        $this->assertSame(0, $status, implode("\n", $result));
    }

    /** النصوص التي تُرجعها PHP مترجمة كذلك، ومنها ما يصل العميل. */
    public function test_the_server_messages_are_translated(): void
    {
        $arabic = json_decode(file_get_contents(base_path('lang/ar.json')), true);
        $files = array_merge(
            glob(app_path('Services/Salla/*.php')),
            glob(app_path('Http/Controllers/User/Salla*.php')),
            [app_path('Jobs/HandleSallaButtonTap.php')],
        );

        $count = 0;
        foreach ($files as $file) {
            preg_match_all("/__\('([^']+)'|=> '([A-Z][^']+ [^']+)'/", file_get_contents($file), $matches);
            foreach (array_filter([...$matches[1], ...$matches[2]]) as $key) {
                $this->assertArrayHasKey($key, $arabic, basename($file));
                $count++;
            }
        }
        $this->assertGreaterThan(12, $count);
    }
}
