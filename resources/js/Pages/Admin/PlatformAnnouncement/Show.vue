<template>
    <AppLayout>
        <div class="bg-white md:bg-inherit pt-10 px-4 md:pt-8 md:p-8 rounded-[5px] text-[#000] h-full md:overflow-y-auto">
            <div class="flex flex-wrap justify-between gap-3">
                <div class="min-w-0">
                    <h1 class="text-xl mb-1 break-words" dir="auto">{{ props.announcement.title }}</h1>
                    <p class="text-sm text-gray-600">
                        {{ channelLabel(t, props.announcement.channel) }} · {{ audienceText }}
                        <template v-if="props.announcement.created_by"> · {{ props.announcement.created_by }}</template>
                        · {{ formatDateTime(props.announcement.sent_at ?? props.announcement.created_at, locale) }}
                    </p>
                    <p v-if="props.announcement.status !== 'sent'" class="mt-1 text-sm" :class="props.announcement.status === 'failed' ? 'text-[#b91c1c]' : 'text-slate-500'">
                        {{ announcementStatusLabel(t, props.announcement.status) }}
                        <span v-if="props.announcement.status === 'failed' && props.announcement.last_error" class="block break-words text-xs" data-test="announcement-error">{{ props.announcement.last_error }}</span>
                    </p>
                </div>
                <div>
                    <Link href="/admin/announcements" class="rounded-md bg-black px-3 py-2 text-sm text-white shadow-sm hover:bg-slate-700">{{ $t('Back') }}</Link>
                </div>
            </div>

            <div class="mt-4 rounded-[0.5rem] bg-white p-4">
                <p class="whitespace-pre-line break-words text-sm text-slate-700" dir="auto">{{ props.announcement.body }}</p>
            </div>

            <!-- العدّادات: لكل قناة ما يخصّها -->
            <div class="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-5" data-test="announcement-counts">
                <div class="rounded-md bg-white p-3">
                    <p class="text-xs text-slate-500">{{ $t('Organizations') }}</p>
                    <p class="text-lg">{{ props.counts.total }}</p>
                </div>
                <template v-if="isInApp">
                    <div class="rounded-md bg-white p-3">
                        <p class="text-xs text-slate-500">{{ $t('Read') }}</p>
                        <p class="text-lg">{{ props.counts.read }}</p>
                    </div>
                    <div class="rounded-md bg-white p-3">
                        <p class="text-xs text-slate-500">{{ $t('Unread') }}</p>
                        <p class="text-lg">{{ props.counts.sent }}</p>
                    </div>
                </template>
                <template v-else>
                    <div class="rounded-md bg-white p-3">
                        <p class="text-xs text-slate-500">{{ $t('Sent') }}</p>
                        <p class="text-lg">{{ props.counts.sent }}</p>
                    </div>
                    <div class="rounded-md bg-white p-3">
                        <p class="text-xs text-slate-500">{{ $t('Waiting to send') }}</p>
                        <p class="text-lg">{{ props.counts.pending }}</p>
                    </div>
                    <div class="rounded-md bg-white p-3">
                        <p class="text-xs text-slate-500">{{ $t('Failed') }}</p>
                        <p class="text-lg">{{ props.counts.failed }}</p>
                    </div>
                </template>
                <div class="rounded-md bg-white p-3">
                    <p class="text-xs text-slate-500">{{ $t('Skipped') }}</p>
                    <p class="text-lg">{{ props.counts.skipped }}</p>
                </div>
            </div>

            <!-- بحث وفلتر -->
            <div class="mt-6 flex flex-wrap items-center gap-3">
                <input v-model="params.search" @input="search" type="search"
                    :placeholder="$t('Search by organization name, owner name or email')"
                    :aria-label="$t('Search by organization name, owner name or email')"
                    class="h-10 w-full rounded-md border border-gray-300 px-3 text-sm md:w-80">
                <select v-model="params.status" @change="runSearch" class="h-10 rounded-md border border-gray-300 px-3 text-sm" :aria-label="$t('Status')">
                    <option value="">{{ $t('All statuses') }}</option>
                    <option v-for="filter in props.statusFilters" :key="filter" :value="filter">{{ filterLabel(t, filter) }}</option>
                </select>
            </div>

            <div class="mt-3">
                <div v-if="!props.rows.data.length" class="rounded-[0.5rem] bg-white py-10 text-center text-sm text-slate-500">{{ $t('No matching organizations') }}</div>
                <Table v-else :rows="props.rows">
                    <TableHeader>
                        <TableHeaderRow>
                            <TableHeaderRowItem :position="'first'">{{ $t('Organization') }}</TableHeaderRowItem>
                            <TableHeaderRowItem class="hidden sm:table-cell">{{ $t('Owner') }}</TableHeaderRowItem>
                            <TableHeaderRowItem v-if="columns.includes('email')" class="hidden md:table-cell">{{ $t('Email') }}</TableHeaderRowItem>
                            <TableHeaderRowItem>{{ $t('Status') }}</TableHeaderRowItem>
                            <TableHeaderRowItem v-if="columns.includes('reason')" class="hidden md:table-cell">{{ $t('Reason') }}</TableHeaderRowItem>
                            <TableHeaderRowItem :position="'last'">{{ isInApp ? $t('Read at') : $t('Sent at') }}</TableHeaderRowItem>
                        </TableHeaderRow>
                    </TableHeader>
                    <TableBody>
                        <TableBodyRow v-for="(row, index) in props.rows.data" :key="row.id" :class="index !== props.rows.data.length - 1 ? 'border-b' : ''">
                            <TableBodyRowItem :position="'first'"><span dir="auto">{{ row.organization?.name ?? '—' }}</span></TableBodyRowItem>
                            <TableBodyRowItem class="hidden sm:table-cell">{{ row.owner?.name ?? $t('No owner') }}</TableBodyRowItem>
                            <TableBodyRowItem v-if="columns.includes('email')" class="hidden md:table-cell"><span dir="ltr">{{ row.owner?.email || '—' }}</span></TableBodyRowItem>
                            <TableBodyRowItem>
                                <span class="rounded px-2 py-0.5 text-xs" :class="statusClass(row.status)">{{ rowStatus(row) }}</span>
                            </TableBodyRowItem>
                            <TableBodyRowItem v-if="columns.includes('reason')" class="hidden md:table-cell">
                                <span class="break-words text-xs text-slate-500">{{ row.skip_reason ? skipReasonLabel(t, row.skip_reason) : (row.error ? errorLabel(t, row.error) : '') }}</span>
                            </TableBodyRowItem>
                            <TableBodyRowItem :position="'last'">{{ formatDateTime(isInApp ? row.read_at : row.sent_at, locale) || '—' }}</TableBodyRowItem>
                        </TableBodyRow>
                    </TableBody>
                </Table>
            </div>
        </div>
    </AppLayout>
</template>
<script setup>
import AppLayout from './../Layout/App.vue'
import debounce from 'lodash/debounce'
import { Link, router, usePage } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import Table from '@/Components/Table.vue'
import TableHeader from '@/Components/TableHeader.vue'
import TableHeaderRow from '@/Components/TableHeaderRow.vue'
import TableHeaderRowItem from '@/Components/TableHeaderRowItem.vue'
import TableBody from '@/Components/TableBody.vue'
import TableBodyRow from '@/Components/TableBodyRow.vue'
import TableBodyRowItem from '@/Components/TableBodyRowItem.vue'
import { columnsFor, formatDateTime } from '@/Composables/platformAnnouncements.js'
import { announcementStatusLabel, audienceTypeLabel, channelLabel, errorLabel, filterLabel, recipientStatusLabel, skipReasonLabel } from './labels.js'

const props = defineProps({
    title: String,
    announcement: { type: Object, required: true },
    counts: { type: Object, required: true },
    statusFilters: { type: Array, default: () => [] },
    filters: { type: Object, default: () => ({}) },
    rows: { type: Object, required: true },
})

const { t } = useI18n()
const locale = computed(() => usePage().props.currentLanguage)
const isInApp = computed(() => props.announcement.channel === 'in_app')
const columns = computed(() => columnsFor(props.announcement.channel))

const audienceText = computed(() => {
    const audience = props.announcement.audience ?? {}
    if (audience.type === 'plans' && audience.plan_names?.length) {
        return t('Plans: {names}', { names: audience.plan_names.join('، ') })
    }
    if (audience.type === 'custom') {
        return t('{count} chosen organizations', { count: audience.organizations_count ?? 0 })
    }

    return audienceTypeLabel(t, audience.type)
})

/** في النافذة: «لم تُقرأ» بدل «أُرسلت»، فالوصول فوري والمهمّ القراءة. */
const rowStatus = (row) => (isInApp.value && row.status === 'sent' ? t('Unread') : recipientStatusLabel(t, row.status))

const statusClass = (status) => ({
    read: 'bg-green-50 text-green-700',
    sent: isInApp.value ? 'bg-slate-100 text-slate-700' : 'bg-green-50 text-green-700',
    failed: 'bg-red-50 text-red-700',
    skipped: 'bg-amber-50 text-amber-700',
}[status] ?? 'bg-slate-100 text-slate-700')

const params = ref({
    search: props.filters.search ?? '',
    status: props.filters.status ?? '',
})

const runSearch = () => {
    router.visit(window.location.pathname, {
        method: 'get',
        data: Object.fromEntries(Object.entries(params.value).filter(([, value]) => value !== '' && value !== null)),
        preserveState: true,
        preserveScroll: true,
    })
}

const search = debounce(runSearch, 500)
</script>
