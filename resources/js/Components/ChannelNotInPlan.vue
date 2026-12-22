<script setup>
/**
 * القناة ليست في باقة المنشأة: السبب ورابط الترقية.
 * الفصل يبقى في صفحة القناة نفسها، فهو مسموح دائماً.
 */
import { Link } from '@inertiajs/vue3'

defineProps({
    // القناة مربوطة: نقول ما الذي توقّف وما الذي يبقى.
    connected: { type: Boolean, default: false },
    connectedText: { type: String, default: null },
})
</script>

<template>
    <section class="bg-amber-50 border border-amber-200 rounded-lg p-4 text-sm flex items-center gap-3 flex-wrap">
        <div class="min-w-0 flex-1 basis-60">
            <h3 class="font-medium text-amber-900">{{ $t('This channel is not available in your plan') }}</h3>
            <p class="text-xs text-amber-800 mt-1">
                {{ connected
                    ? (connectedText ?? $t('Customer messages keep arriving, and you can reply again after you upgrade.'))
                    : $t('Upgrade your plan to connect it.') }}
            </p>
        </div>
        <Link href="/subscription" class="bg-primary text-white text-sm px-4 py-2 rounded-lg shrink-0">
            {{ $t('Upgrade plan') }}
        </Link>
    </section>
</template>
