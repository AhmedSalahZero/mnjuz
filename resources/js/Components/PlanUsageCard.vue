<template>
    <section class="bg-white border border-slate-200 rounded-lg p-4 text-sm">
        <div class="flex flex-wrap items-start justify-between gap-2">
            <div>
                <h4 class="text-[16px]">{{ $t('Plan usage') }}</h4>
                <p v-if="usage?.plan?.name" class="text-slate-500 mt-1">{{ usage.plan.name }}</p>
            </div>
            <p v-if="usage?.cycle" class="text-slate-500 text-[13px]">
                {{ $t('This month: {start} to {end}', { start: when(usage.cycle.start), end: when(usage.cycle.end) }) }}
            </p>
        </div>

        <p v-if="usage && !usage.plan?.is_active" class="mt-3 rounded-md bg-amber-50 p-3 text-amber-800" role="status">
            {{ $t('The subscription is not active, so nothing can be used until it is renewed.') }}
        </p>

        <ul class="mt-4 space-y-4">
            <li v-for="item in usage?.limits ?? []" :key="item.key">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <span class="font-medium">
                        {{ $t(LABELS[item.key] ?? item.key) }}
                        <span class="ms-1 rounded bg-slate-100 px-1.5 py-0.5 text-[11px] text-slate-600">
                            {{ item.period === 'monthly' ? $t('Monthly') : $t('Total') }}
                        </span>
                    </span>
                    <span dir="ltr" class="text-slate-700">
                        <template v-if="item.limit === null">{{ number(item.used) }} · {{ $t('Unlimited') }}</template>
                        <template v-else>{{ number(item.used) }} / {{ number(item.limit) }}</template>
                    </span>
                </div>
                <div v-if="item.limit !== null" class="mt-1.5 h-2.5 w-full overflow-hidden rounded-full bg-slate-100" role="progressbar" :aria-valuenow="percent(item)" aria-valuemin="0" aria-valuemax="100" :aria-label="$t(LABELS[item.key] ?? item.key)">
                    <div class="h-full rounded-full" :class="barColor(item)" :style="{ width: percent(item) + '%' }"></div>
                </div>
                <p class="mt-1 text-[12px] text-slate-500">
                    <template v-if="item.limit !== null">{{ $t('Remaining: {count}', { count: number(item.remaining) }) }}</template>
                    <template v-if="item.limit !== null && item.resets_at"> · </template>
                    <template v-if="item.resets_at">{{ $t('Resets on {date}', { date: when(item.resets_at) }) }}</template>
                </p>
            </li>
        </ul>
    </section>
</template>

<script setup>
/**
 * استهلاك الباقة (PlanUsage::summary): الرسائل والحملات في شهر الاشتراك
 * الحالي، والباقي إجمالاً. التواريخ تصل بتوقيت المنشأة فتُعرض كما هي.
 */
defineProps({
    usage: { type: Object, default: null },
})

const LABELS = {
    messages: 'Messages',
    campaigns: 'Campaigns',
    contacts: 'Contacts',
    users: 'Team members',
    automated_replies: 'Automated replies',
}

const number = (value) => Number(value ?? 0).toLocaleString('en')

/** ISO بتوقيت المنشأة → «2026-12-15 10:30» بلا تحويل في المتصفّح. */
const when = (iso) => (iso ? `${iso.slice(0, 10)} ${iso.slice(11, 16)}` : '')

const percent = (item) => {
    if (!item.limit) {
        return 100
    }

    return Math.min(100, Math.round((item.used / item.limit) * 100))
}

const barColor = (item) => {
    const value = percent(item)

    if (value >= 100) {
        return 'bg-red-500'
    }

    return value >= 80 ? 'bg-amber-500' : 'bg-primary'
}
</script>
