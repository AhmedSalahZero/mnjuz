<template>
    <SettingLayout :modules="props.modules">
        <div class="md:h-[90vh]">
            <div class="flex justify-center">
                <div class="w-full md:w-[60em] mb-20 space-y-4">
                    <PlanUsageCard :usage="props.usage" />
                    <p class="text-[13px] text-slate-500 px-1">
                        {{ $t('Messages and campaigns start again every month from the payment date. Contacts, team members and automated replies are totals.') }}
                        {{ $t('Paying before a paid subscription ends starts a new month, and what you used beyond the days already passed carries into it.') }}
                    </p>
                </div>
            </div>
        </div>
    </SettingLayout>
</template>

<script setup>
import SettingLayout from './Layout.vue'
import PlanUsageCard from '@/Components/PlanUsageCard.vue'

const props = defineProps({
    title: String,
    usage: Object,
    modules: Array,
})
</script>
