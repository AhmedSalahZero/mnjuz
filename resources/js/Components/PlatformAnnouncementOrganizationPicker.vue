<script setup>
import axios from 'axios'
import { computed, onBeforeUnmount, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { isSelected, removeOrganization, toggleOrganization } from '@/Composables/platformAnnouncements.js'

/**
 * اختيار منشآت الرسالة الجماعية يدوياً: بحث بالاسم أو ببريد المالك أو اسمه،
 * صفحة صفحة. المحظورة تظهر معطّلة: لا تصلها رسالة.
 * على نمط CampaignContactPicker (ردّ آخر طلب فقط، وانتظار قبل البحث).
 */
const props = defineProps({
    modelValue: { type: Array, default: () => [] },
    error: { type: String, default: null },
})

const emit = defineEmits(['update:modelValue'])
const { t } = useI18n()

const SEARCH_DELAY_MS = 300
const SELECTED_PREVIEW = 50

const organizations = ref([])
const page = ref(1)
const lastPage = ref(1)
const total = ref(0)
const search = ref('')
const loading = ref(false)
const failed = ref(false)
const attemptedPage = ref(1)

let latestRequest = 0
let searchTimer = null

const hasSearch = computed(() => search.value.trim() !== '')
const selectedPreview = computed(() => props.modelValue.slice(0, SELECTED_PREVIEW))
const hiddenSelected = computed(() => Math.max(0, props.modelValue.length - SELECTED_PREVIEW))

const stateLabel = (state) => ({
    active: t('Active'),
    trial: t('Trial period'),
    expired: t('Expired'),
}[state] ?? state)

const load = async (targetPage = 1) => {
    const requestId = ++latestRequest
    attemptedPage.value = targetPage
    loading.value = true
    failed.value = false

    try {
        const params = { page: targetPage }
        if (hasSearch.value) params.search = search.value.trim()
        const { data } = await axios.get('/admin/announcements/organizations', { params })
        if (requestId !== latestRequest) return

        organizations.value = data.data
        page.value = data.current_page
        lastPage.value = data.last_page
        total.value = data.total
    } catch (error) {
        if (requestId !== latestRequest) return
        failed.value = true
    } finally {
        if (requestId === latestRequest) {
            loading.value = false
        }
    }
}

const onSearchInput = () => {
    if (searchTimer !== null) clearTimeout(searchTimer)
    searchTimer = setTimeout(() => {
        searchTimer = null
        load(1)
    }, SEARCH_DELAY_MS)
}

const goToPage = (target) => {
    if (target < 1 || target > lastPage.value || loading.value) return
    load(target)
}

const toggle = (organization, event) => {
    const next = toggleOrganization(props.modelValue, organization)
    emit('update:modelValue', next)
    if (event?.target) {
        event.target.checked = isSelected(next, organization.uuid)
    }
}

const remove = (uuid) => emit('update:modelValue', removeOrganization(props.modelValue, uuid))
const clear = () => emit('update:modelValue', [])

load(1)

onBeforeUnmount(() => {
    if (searchTimer !== null) clearTimeout(searchTimer)
    latestRequest++
})
</script>
<template>
    <div class="space-y-3" data-test="organization-picker">
        <input
            v-model="search"
            @input="onSearchInput"
            type="search"
            :placeholder="$t('Search by organization name, owner name or email')"
            :aria-label="$t('Search by organization name, owner name or email')"
            class="w-full rounded-md border border-gray-300 px-3 py-2 text-sm focus:border-primary focus:outline-none"
            data-test="organization-search"
        >

        <div class="min-h-[10rem] rounded-md border border-slate-200 bg-white">
            <div v-if="failed" class="py-8 text-center text-sm text-slate-500">
                <p>{{ $t('Something went wrong') }}</p>
                <button type="button" @click="load(attemptedPage)" class="mt-3 rounded-md bg-gray-200 px-4 py-2 text-sm">{{ $t('Retry') }}</button>
            </div>
            <div v-else-if="loading && organizations.length === 0" class="py-8 text-center text-sm text-slate-500">{{ $t('Loading...') }}</div>
            <div v-else-if="organizations.length === 0" class="py-8 text-center text-sm text-slate-500">{{ $t('No matching organizations') }}</div>
            <ul v-else class="max-h-72 divide-y divide-gray-100 overflow-y-auto" :class="{ 'opacity-60': loading }">
                <li v-for="organization in organizations" :key="organization.uuid" data-test="organization-row">
                    <label class="flex items-start gap-3 px-3 py-2"
                        :class="organization.selectable === false && !isSelected(modelValue, organization.uuid) ? 'cursor-not-allowed text-slate-400' : 'cursor-pointer hover:bg-slate-50'">
                        <input type="checkbox" class="mt-1 h-4 w-4 rounded border-gray-300 text-indigo-600"
                            :checked="isSelected(modelValue, organization.uuid)"
                            :disabled="organization.selectable === false && !isSelected(modelValue, organization.uuid)"
                            @change="toggle(organization, $event)">
                        <span class="min-w-0 flex-1">
                            <span class="flex flex-wrap items-center gap-1 text-sm text-gray-900">
                                <span dir="auto">{{ organization.name }}</span>
                                <span v-if="organization.selectable === false" class="rounded bg-red-50 px-1.5 text-[11px] text-red-700">{{ $t('Banned') }}</span>
                                <span v-else class="rounded bg-slate-100 px-1.5 text-[11px] text-slate-600">{{ stateLabel(organization.subscription_state) }}</span>
                                <span v-if="organization.plan_name" class="rounded bg-[#ddebf7] px-1.5 text-[11px] text-slate-700">{{ organization.plan_name }}</span>
                            </span>
                            <span class="block text-xs text-slate-500">
                                <template v-if="organization.owner_email">{{ organization.owner_name }} · <span dir="ltr">{{ organization.owner_email }}</span></template>
                                <template v-else>{{ $t('No owner') }}</template>
                            </span>
                        </span>
                    </label>
                </li>
            </ul>
        </div>

        <div v-if="!failed && total > 0" class="flex items-center justify-end gap-2 text-sm">
            <button type="button" @click="goToPage(page - 1)" :disabled="page <= 1 || loading" class="rounded-md bg-gray-200 px-3 py-1 disabled:opacity-50">{{ $t('Previous') }}</button>
            <span class="text-slate-500">{{ page }} / {{ lastPage }} · {{ total }}</span>
            <button type="button" @click="goToPage(page + 1)" :disabled="page >= lastPage || loading" class="rounded-md bg-gray-200 px-3 py-1 disabled:opacity-50">{{ $t('Next') }}</button>
        </div>

        <div v-if="modelValue.length" class="rounded-md bg-slate-50 p-3 text-sm">
            <div class="flex items-center justify-between gap-2">
                <span class="font-medium">{{ $t('{count} selected', { count: modelValue.length }) }}</span>
                <button type="button" @click="clear" class="text-xs text-red-700 underline">{{ $t('Clear selection') }}</button>
            </div>
            <ul class="mt-2 flex max-h-32 flex-wrap gap-1.5 overflow-y-auto">
                <li v-for="organization in selectedPreview" :key="organization.uuid" class="flex items-center gap-1 rounded-full border border-slate-200 bg-white px-2 py-0.5 text-xs">
                    <span dir="auto">{{ organization.name }}</span>
                    <button type="button" @click="remove(organization.uuid)" class="text-slate-400 hover:text-red-600" :aria-label="$t('Remove')" :title="$t('Remove')">×</button>
                </li>
                <li v-if="hiddenSelected > 0" class="px-2 py-0.5 text-xs text-slate-500">{{ $t('+{count} more', { count: hiddenSelected }) }}</li>
            </ul>
        </div>

        <p v-if="error" class="text-xs text-[#b91c1c]">{{ error }}</p>
    </div>
</template>
