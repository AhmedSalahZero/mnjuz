<?php

use App\Models\Addon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Str;

/**
 * إضافة «Lumora» في صفحة الإضافات، مقيّدة بالباقة.
 *
 * is_active = 0: أي إضافة مفعّلة تراها منشآت فترة التجربة فوراً، فتبقى مقفولة
 * حتى يفعّلها مدير النظام من صفحة الإضافات.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Addon::where('name', 'Lumora')->exists()) {
            return;
        }

        Addon::create([
            'uuid' => (string) Str::uuid(),
            'category' => 'plugins',
            'name' => 'Lumora',
            'logo' => 'lumora.png',
            'description' => 'See the customer file from Lumora and book appointments inside the conversation.',
            'metadata' => null,
            'status' => 1,
            'is_active' => 0,
            'is_plan_restricted' => 1,
            'version' => '1.0',
        ]);
    }

    public function down(): void
    {
        Addon::where('name', 'Lumora')->delete();
    }
};
