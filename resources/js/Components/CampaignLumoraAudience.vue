<script setup>
import { useI18n } from 'vue-i18n'
import { localTime } from '@/Composables/lumora.js'
/** مرشّحات «عملاء لامورا» ومعاينة العدد. الجمهور يُحسب عند حفظ الحملة. */
import axios from 'axios'
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { choicesFor, cleanFilters, hasFilter, statusLabels } from '@/Composables/lumoraAudience.js'

const filters = defineModel({ type: Object, required: true })
defineProps({ error: { type: String, default: '' } })

const options = ref(null)
const loadFailed = ref(false)
const preview = ref(null)
const previewing = ref(false)
const previewFailed = ref('')
let timer = null
let sequence = 0

const branches = computed(() => options.value?.branches ?? [])
const lists = computed(() => [
    ['tag_ids', 'Tags', choicesFor(branches.value, filters.value.branch_ids, 'tags')],
    ['group_ids', 'Groups', choicesFor(branches.value, filters.value.branch_ids, 'groups')],
    ['segment_ids', 'Segments', choicesFor(branches.value, filters.value.branch_ids, 'segments')],
].filter(([, , items]) => items.length))

onMounted(async () => {
    try {
        options.value = (await axios.get('/campaigns/lumora/options')).data
    } catch {
        loadFailed.value = true
    }
})
onBeforeUnmount(() => clearTimeout(timer))

// خطأ مرشّح (422) يُعرض نصّه من الخادم، وكثرة الطلبات (429) لها نصّها.
const previewError = (error) => {
    const status = error?.response?.status
    if (status === 422 && error.response.data?.message) return error.response.data.message
    if (status === 429) return trans('Too many requests. Wait a minute and try again.')
    return trans('The count could not be loaded. Try again.')
}

const runPreview = async () => {
    const mine = ++sequence
    previewFailed.value = ''
    if (!hasFilter(filters.value)) {
        preview.value = null
        return
    }
    previewing.value = true
    try {
        const { data } = await axios.post('/campaigns/lumora/preview', { lumora_audience: cleanFilters(filters.value) })
        if (mine === sequence) preview.value = data
    } catch (error) {
        if (mine === sequence) {
            preview.value = null
            previewFailed.value = previewError(error)
        }
    } finally {
        if (mine === sequence) previewing.value = false
    }
}

watch(filters, () => {
    clearTimeout(timer)
    timer = setTimeout(runPreview, 500)
}, { deep: true })

const { locale: i18nLocale, t: trans } = useI18n()
const when = (value) => value ? localTime(value, String(i18nLocale.value).slice(0, 2)) : ''
</script>

<template>
    <div class="space-y-3 rounded-lg border border-slate-200 p-3 text-sm" data-test="campaign-lumora">
        <p v-if="loadFailed" class="text-xs text-amber-700" role="alert">{{ $t('The Lumora lists could not be loaded. You can still filter by last visit and bookings.') }}</p>

        <fieldset v-if="branches.length > 1" class="space-y-1">
            <legend class="text-xs text-slate-600 mb-1">{{ $t('Branches (none chosen = all)') }}</legend>
            <div class="flex flex-wrap gap-x-4 gap-y-1">
                <label v-for="branch in branches" :key="branch.id" class="flex items-center gap-2">
                    <input v-model="filters.branch_ids" type="checkbox" :value="branch.id" />
                    <span>{{ branch.name }}</span>
                </label>
            </div>
        </fieldset>

        <fieldset v-for="[key, label, items] in lists" :key="key" class="space-y-1">
            <legend class="text-xs text-slate-600 mb-1">{{ $t(label) }} <span class="text-slate-400">({{ $t('any of them') }})</span></legend>
            <div class="flex flex-wrap gap-2">
                <label v-for="item in items" :key="item.id"
                    class="flex cursor-pointer items-center gap-1.5 rounded-full border px-3 py-1 text-xs focus-within:ring-2 focus-within:ring-slate-400"
                    :class="filters[key].includes(item.id) ? 'bg-slate-800 text-white border-slate-800' : 'bg-white text-slate-700 border-slate-200'">
                    <input v-model="filters[key]" type="checkbox" :value="item.id" class="sr-only" />
                    <span class="max-w-[12rem] truncate">{{ item.name }}</span>
                </label>
            </div>
        </fieldset>

        <label class="flex items-center gap-2 flex-wrap">
            <span class="text-slate-600">{{ $t('Last visit more than') }}</span>
            <input v-model.number="filters.last_visit_days" type="number" min="1" max="3650" class="w-24 border border-slate-200 rounded-lg px-3 py-1.5" />
            <span class="text-slate-600">{{ $t('days ago') }}</span>
        </label>

        <div class="flex items-center gap-2 flex-wrap">
            <label class="flex items-center gap-2">
                <span class="text-slate-600">{{ $t('Booking status') }}</span>
                <select v-model="filters.booking_status" class="border border-slate-200 rounded-lg px-3 py-1.5">
                    <option value="">{{ $t('Any') }}</option>
                    <option v-for="status in options?.statuses ?? Object.keys(statusLabels)" :key="status" :value="status">{{ $t(statusLabels[status] ?? status) }}</option>
                </select>
            </label>
            <template v-if="filters.booking_status">
                <label class="flex items-center gap-2"><span class="text-slate-600">{{ $t('from') }}</span><input v-model="filters.booking_from" type="date" class="border border-slate-200 rounded-lg px-3 py-1.5" /></label>
                <label class="flex items-center gap-2"><span class="text-slate-600">{{ $t('to') }}</span><input v-model="filters.booking_to" type="date" class="border border-slate-200 rounded-lg px-3 py-1.5" /></label>
            </template>
        </div>

        <div class="rounded-md bg-slate-50 px-3 py-2 text-xs text-slate-700 space-y-1" aria-live="polite">
            <p v-if="!hasFilter(filters)">{{ $t('Choose at least one filter to see who receives the campaign.') }}</p>
            <p v-else-if="previewing">{{ $t('Counting…') }}</p>
            <p v-else-if="previewFailed" class="text-amber-700">{{ previewFailed }}</p>
            <template v-else-if="preview">
                <p class="font-medium">{{ $t('{count} customers match.', { count: preview.matched }) }}</p>
                <p>{{ $t('{existing} have a contact and {new} will be added as contacts.', { existing: preview.existing, new: preview.to_create }) }}</p>
                <p v-if="preview.over_limit" class="text-amber-700">{{ $t('{count} are over the plan contacts limit and will not receive it.', { count: preview.over_limit }) }}</p>
                <p v-if="preview.blocked" class="text-slate-500">{{ $t('{count} were deleted or belong to a contact on another channel and will not receive it.', { count: preview.blocked }) }}</p>
                <p v-if="preview.capped" class="text-amber-700">{{ $t('{count} are over the campaign limit and will not receive it.', { count: preview.capped }) }}</p>
            </template>
            <p class="text-slate-500">
                {{ options?.sync_running || preview?.sync_running ? $t('The first Lumora sync is still running, so the count may grow.') : $t('From the copy synced at {time}.', { time: when(preview?.synced_at ?? options?.synced_at) }) }}
                {{ $t('The list is taken when you save, even for a scheduled campaign.') }}
            </p>
        </div>
        <p v-if="error" class="text-xs text-red-600" role="alert">{{ error }}</p>
    </div>
</template>
