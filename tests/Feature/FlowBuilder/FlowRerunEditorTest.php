<?php

namespace Tests\Feature\FlowBuilder;

use Tests\TestCase;

/**
 * «إعادة تشغيل المسار لجهة الاتصال» في عقدة البداية.
 *
 * الواجهة تعرض المدّة بالساعات، والمحفوظ fields.timeout بالدقائق كما كان،
 * فلا ترحيل ولا تغيير على FlowService. التحويل في
 * vue-flow/flowRerun.js وفحصه في tests/js/flow-rerun.mjs، والعقدة نفسها في
 * Chrome في tests/js/flow-editor-browser.mjs.
 */
class FlowRerunEditorTest extends TestCase
{
    public function test_the_hours_and_minutes_conversion(): void
    {
        exec('node --version 2>/dev/null', $output, $status);
        if ($status !== 0) {
            $this->markTestSkipped('node غير متاح في هذه البيئة');
        }

        exec('node ' . escapeshellarg(base_path('tests/js/flow-rerun.mjs')) . ' 2>&1', $result, $status);

        $this->assertSame(0, $status, implode("\n", $result));
        $this->assertStringContainsString('OK', implode("\n", $result));
    }

    public function test_the_start_node_offers_the_rerun_option_in_hours(): void
    {
        $node = file_get_contents(base_path('modules/FlowBuilder/Pages/User/Components/vue-flow/nodes/Start-node.vue'));

        $this->assertStringContainsString("\$t('Re-run the flow for the contact')", $node);
        $this->assertStringContainsString("trans('Hours')", $node);
        $this->assertStringNotContainsString("\$t('Timeout (minutes)')", $node, 'الحقل القديم بالدقائق استُبدل');
        // المحفوظ دقائق: الواجهة تحوّل ولا تغيّر العقد مع FlowService.
        $this->assertStringContainsString('timeout: supportsTimeout.value ? rerunMinutes() : null', $node);
    }
}
