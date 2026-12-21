<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class FlashMessageFrontendTest extends TestCase
{
    /** رسالة النظام تظهر بعد تحميل كامل للصفحة، ومرّة واحدة. */
    public function test_a_flash_message_is_shown_once_after_a_full_page_load(): void
    {
        $result = Process::run(['node', base_path('tests/js/flash-toast.mjs')]);

        $this->assertTrue($result->successful(), $result->output() . $result->errorOutput());
    }
}
