<template>
    <div class="flex items-start justify-between gap-4">
        <div class="flex-grow min-w-0">
            <div class="flex items-center gap-3">
                <img :src="'/images/' + plugin.logo" :alt="plugin.name" class="w-8 h-8">
                <h3 class="text-lg font-medium text-gray-900">{{ plugin.name }}</h3>
            </div>
            <p class="mt-1 text-sm text-gray-500">{{ $t(plugin.description) }}</p>
        </div>
        <Link href="/settings/plugins/lumora" class="shrink-0 inline-flex items-center rounded-md bg-primary px-3 py-2 text-sm text-white shadow-sm hover:shadow-md">
            {{ $t('Connect and manage') }}
        </Link>
    </div>
</template>

<script setup>
import { Link } from '@inertiajs/vue3'

defineProps({ plugin: { type: Object, required: true } })
</script>
