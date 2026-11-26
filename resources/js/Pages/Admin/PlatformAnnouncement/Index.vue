<template>
    <AppLayout>
        <div class="bg-white md:bg-inherit pt-10 px-4 md:pt-8 md:p-8 rounded-[5px] text-[#000] h-full md:overflow-y-auto">
            <div class="flex flex-wrap justify-between gap-3">
                <div>
                    <h1 class="text-xl mb-1">{{ $t('Bulk messages') }}</h1>
                    <p class="mb-6 text-sm leading-6 text-gray-600">{{ $t('Send one message to the owners of many organizations, and see who received and read it.') }}</p>
                </div>
                <div>
                    <Link href="/admin/announcements/create" class="rounded-md bg-indigo-600 px-3 py-2 text-sm text-white shadow-sm hover:bg-indigo-500">{{ $t('New bulk message') }}</Link>
                </div>
            </div>

            <div v-if="!props.rows.data.length" class="rounded-[0.5rem] bg-white py-12 text-center text-sm text-slate-500" data-test="announcements-empty">
                {{ $t('No bulk messages yet.') }}
            </div>

            <Table v-else :rows="props.rows">
                <TableHeader>
                    <TableHeaderRow>
                        <TableHeaderRowItem :position="'first'">{{ $t('Title') }}</TableHeaderRowItem>
                        <TableHeaderRowItem class="hidden sm:table-cell">{{ $t('Channel') }}</TableHeaderRowItem>
                        <TableHeaderRowItem class="hidden md:table-cell">{{ $t('Audience') }}</TableHeaderRowItem>
                        <TableHeaderRowItem class="hidden sm:table-cell">{{ $t('Organizations') }}</TableHeaderRowItem>
                        <TableHeaderRowItem class="hidden sm:table-cell">{{ $t('Delivered') }}</TableHeaderRowItem>
                        <TableHeaderRowItem class="hidden md:table-cell">{{ $t('Sent by') }}</TableHeaderRowItem>
                        <TableHeaderRowItem :position="'last'">{{ $t('Date') }}</TableHeaderRowItem>
                    </TableHeaderRow>
                </TableHeader>
                <TableBody>
                    <TableBodyRow v-for="(item, index) in props.rows.data" :key="item.uuid"
                        :class="index !== props.rows.data.length - 1 ? 'border-b' : ''">
                        <TableBodyRowItem :position="'first'">
                            <Link :href="'/admin/announcements/' + item.uuid" class="text-indigo-700 hover:underline" dir="auto">{{ item.title }}</Link>
                            <span v-if="item.status !== 'sent'" class="ms-2 rounded bg-slate-100 px-1.5 text-[11px] text-slate-600">{{ announcementStatusLabel(t, item.status) }}</span>
                        </TableBodyRowItem>
                        <TableBodyRowItem class="hidden sm:table-cell">{{ channelLabel(t, item.channel) }}</TableBodyRowItem>
                        <TableBodyRowItem class="hidden md:table-cell">{{ audienceLabel(item.audience) }}</TableBodyRowItem>
                        <TableBodyRowItem class="hidden sm:table-cell">{{ item.counts?.total ?? 0 }}</TableBodyRowItem>
                        <TableBodyRowItem class="hidden sm:table-cell">
                            <span v-if="item.channel === 'in_app'">{{ $t('{read} read of {total}', { read: item.counts?.read ?? 0, total: (item.counts?.total ?? 0) - (item.counts?.skipped ?? 0) }) }}</span>
                            <span v-else>{{ $t('{sent} sent, {failed} failed', { sent: item.counts?.sent ?? 0, failed: item.counts?.failed ?? 0 }) }}</span>
                        </TableBodyRowItem>
                        <TableBodyRowItem class="hidden md:table-cell">{{ item.created_by ?? '—' }}</TableBodyRowItem>
                        <TableBodyRowItem :position="'last'">{{ formatDateTime(item.sent_at ?? item.created_at, locale) }}</TableBodyRowItem>
                    </TableBodyRow>
                </TableBody>
            </Table>
        </div>
    </AppLayout>
</template>
<script setup>
import AppLayout from './../Layout/App.vue'
import { Link, usePage } from '@inertiajs/vue3'
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import Table from '@/Components/Table.vue'
import TableHeader from '@/Components/TableHeader.vue'
import TableHeaderRow from '@/Components/TableHeaderRow.vue'
import TableHeaderRowItem from '@/Components/TableHeaderRowItem.vue'
import TableBody from '@/Components/TableBody.vue'
import TableBodyRow from '@/Components/TableBodyRow.vue'
import TableBodyRowItem from '@/Components/TableBodyRowItem.vue'
import { formatDateTime } from '@/Composables/platformAnnouncements.js'
import { announcementStatusLabel, audienceTypeLabel, channelLabel } from './labels.js'

const props = defineProps({
    allowCreate: { type: Boolean, default: true },
    title: String,
    rows: Object,
})

const { t } = useI18n()
const locale = computed(() => usePage().props.currentLanguage)

const audienceLabel = (audience) => {
    if (audience?.type === 'plans' && audience.plan_names?.length) {
        return t('Plans: {names}', { names: audience.plan_names.join('، ') })
    }
    if (audience?.type === 'custom') {
        return t('{count} chosen organizations', { count: audience.organizations_count ?? 0 })
    }

    return audienceTypeLabel(t, audience?.type)
}
</script>
