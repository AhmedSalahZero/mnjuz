<script setup>
import axios from 'axios'
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { addContacts, isSelected, removeContact, toggleContact } from '@/Composables/campaignRecipients.js'

/**
 * «إرسال إلى جهات اتصال محددة»: جهات المنشأة على قناة الحملة، بحثاً بالاسم
 * والجوال والبريد واسم المجموعة، صفحة صفحة (أكبر منشأة فيها 18 ألف جهة).
 *
 * من لا تصله الحملة (انسحب من التسويق…) يظهر معطّلاً — القاعدة من الخادم
 * (selectable)، وهي قاعدة المُرسِل نفسها. وتغيير القناة يمسح الاختيار: جهة
 * واتساب لا تصلها حملة تيليجرام.
 */
const props = defineProps({
    modelValue: { type: Array, default: () => [] },
    channel: { type: String, required: true },
    limit: { type: Number, default: 5000 },
    error: { type: String, default: null },
})

const emit = defineEmits(['update:modelValue'])

const SEARCH_DELAY_MS = 300
// القائمة المختارة قد تبلغ الآلاف؛ تُعرض أوّلها والباقي عدداً.
const SELECTED_PREVIEW = 50

const contacts = ref([])
const page = ref(1)
const lastPage = ref(1)
const total = ref(0)
const search = ref('')
const loading = ref(false)
const failed = ref(false)
const attemptedPage = ref(1)
const bulkLoading = ref(false)
const limitNotice = ref(false)

// لا يُعرض إلا ردّ آخر طلب: ردّ بحث قديم قد يصل بعد الأحدث.
let latestRequest = 0
let latestBulk = 0
let searchTimer = null

const hasSearch = computed(() => search.value.trim() !== '')
const selectedPreview = computed(() => props.modelValue.slice(0, SELECTED_PREVIEW))
const hiddenSelected = computed(() => Math.max(0, props.modelValue.length - SELECTED_PREVIEW))

const searchParams = () => {
    const params = { channel: props.channel }
    if (hasSearch.value) {
        params.search = search.value.trim()
    }

    return params
}

const load = async (targetPage = 1) => {
    const requestId = ++latestRequest
    attemptedPage.value = targetPage
    loading.value = true
    failed.value = false

    try {
        const { data } = await axios.get('/campaigns/recipients', { params: { ...searchParams(), page: targetPage } })
        if (requestId !== latestRequest) return

        contacts.value = data.data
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

const clearSearchTimer = () => {
    if (searchTimer !== null) {
        clearTimeout(searchTimer)
        searchTimer = null
    }
}

const onSearchInput = () => {
    clearSearchTimer()
    searchTimer = setTimeout(() => {
        searchTimer = null
        load(1)
    }, SEARCH_DELAY_MS)
}

const goToPage = (target) => {
    if (target < 1 || target > lastPage.value || loading.value) return
    load(target)
}

const update = (selected) => emit('update:modelValue', selected)

const toggle = (contact, event) => {
    const result = toggleContact(props.modelValue, contact, props.limit)
    limitNotice.value = result.limitReached
    update(result.selected)

    // رُفضت الإضافة (الحدّ): المربّع يعود كما كان، فالقيمة المربوطة لم تتغيّر.
    if (event?.target) {
        event.target.checked = isSelected(result.selected, contact.uuid)
    }
}

const selectAllResults = async () => {
    const requestId = ++latestBulk
    bulkLoading.value = true

    try {
        const { data } = await axios.get('/campaigns/recipients/ids', { params: searchParams() })
        if (requestId !== latestBulk) return

        const result = addContacts(props.modelValue, data.contacts ?? [], props.limit)
        limitNotice.value = result.limitReached || Boolean(data.truncated)
        update(result.selected)
    } catch (error) {
        if (requestId !== latestBulk) return
        failed.value = true
    } finally {
        if (requestId === latestBulk) {
            bulkLoading.value = false
        }
    }
}

const remove = (uuid) => {
    limitNotice.value = false
    update(removeContact(props.modelValue, uuid))
}

const clear = () => {
    limitNotice.value = false
    update([])
}

const labelOf = (contact) => contact.full_name || contact.phone || contact.email || '—'

watch(() => props.channel, () => {
    clearSearchTimer()
    latestBulk++
    bulkLoading.value = false
    limitNotice.value = false
    if (props.modelValue.length) {
        update([])
    }
    load(1)
})

load(1)

onBeforeUnmount(() => {
    clearSearchTimer()
    latestRequest++
    latestBulk++
})
</script>
<template>
    <div class="space-y-3" data-test="recipient-picker">
        <input
            v-model="search"
            @input="onSearchInput"
            type="search"
            :placeholder="$t('Search by name, phone, email or group')"
            :aria-label="$t('Search by name, phone, email or group')"
            class="w-full rounded-md border border-gray-300 px-3 py-2 text-sm focus:border-primary focus:outline-none"
            data-test="recipient-search"
        >

        <div class="min-h-[10rem] rounded-md border border-slate-200 bg-white">
            <div v-if="failed" class="py-8 text-center text-sm text-slate-500" data-test="recipient-failed">
                <p>{{ $t('Something went wrong') }}</p>
                <button type="button" @click="load(attemptedPage)" class="mt-3 rounded-md bg-gray-200 px-4 py-2 text-sm" data-test="recipient-retry">
                    {{ $t('Retry') }}
                </button>
            </div>

            <div v-else-if="loading && contacts.length === 0" class="py-8 text-center text-sm text-slate-500" data-test="recipient-loading">
                {{ $t('Loading...') }}
            </div>

            <div v-else-if="contacts.length === 0" class="py-8 text-center text-sm text-slate-500" data-test="recipient-empty">
                {{ hasSearch ? $t('No matching contacts') : $t('No contacts on this channel yet') }}
            </div>

            <ul v-else class="max-h-72 divide-y divide-gray-100 overflow-y-auto" :class="{ 'opacity-60': loading }">
                <li v-for="contact in contacts" :key="contact.uuid" :data-uuid="contact.uuid" data-test="recipient-row">
                    <label class="flex items-start gap-3 px-3 py-2"
                        :class="contact.selectable === false && !isSelected(modelValue, contact.uuid) ? 'cursor-not-allowed text-slate-400' : 'cursor-pointer hover:bg-slate-50'">
                        <input
                            type="checkbox"
                            class="mt-1 h-4 w-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-600"
                            :checked="isSelected(modelValue, contact.uuid)"
                            :disabled="contact.selectable === false && !isSelected(modelValue, contact.uuid)"
                            @change="toggle(contact, $event)"
                            data-test="recipient-checkbox"
                        >
                        <span class="min-w-0 flex-1">
                            <span class="flex flex-wrap items-center gap-1 text-sm text-gray-900">
                                <span>{{ contact.full_name || '—' }}</span>
                                <span v-if="contact.opted_out" class="rounded bg-amber-50 px-1.5 text-[11px] text-amber-700" data-test="recipient-opted-out">{{ $t('Opted out of marketing') }}</span>
                                <span v-else-if="contact.selectable === false" class="rounded bg-slate-100 px-1.5 text-[11px] text-slate-600" data-test="recipient-unreachable">{{ $t('Cannot receive this campaign') }}</span>
                            </span>
                            <span class="block text-xs text-slate-500"><span dir="ltr">{{ contact.phone || contact.email || '—' }}</span></span>
                            <span v-if="contact.groups && contact.groups.length" class="mt-0.5 block truncate text-[11px] text-slate-400" data-test="recipient-groups">{{ contact.groups.join(' · ') }}</span>
                        </span>
                    </label>
                </li>
            </ul>
        </div>

        <div v-if="!failed && total > 0" class="flex flex-wrap items-center justify-between gap-2 text-sm">
            <button type="button" @click="selectAllResults" :disabled="bulkLoading"
                class="rounded-md border border-slate-300 bg-white px-3 py-1 hover:bg-slate-50 disabled:opacity-50" data-test="recipient-select-all">
                {{ $t('Select all results ({count})', { count: total }) }}
            </button>
            <div class="flex items-center gap-2">
                <button type="button" @click="goToPage(page - 1)" :disabled="page <= 1 || loading"
                    class="rounded-md bg-gray-200 px-3 py-1 disabled:cursor-not-allowed disabled:opacity-50" data-test="recipient-previous">
                    {{ $t('Previous') }}
                </button>
                <span class="text-slate-500" data-test="recipient-summary">{{ page }} / {{ lastPage }} · {{ total }}</span>
                <button type="button" @click="goToPage(page + 1)" :disabled="page >= lastPage || loading"
                    class="rounded-md bg-gray-200 px-3 py-1 disabled:cursor-not-allowed disabled:opacity-50" data-test="recipient-next">
                    {{ $t('Next') }}
                </button>
            </div>
        </div>

        <p v-if="limitNotice" class="text-xs text-amber-700" data-test="recipient-limit-notice">
            {{ $t('You can select up to {max} contacts. Send to a group for a larger audience.', { max: limit }) }}
        </p>

        <div v-if="modelValue.length" class="rounded-md bg-slate-50 p-3 text-sm">
            <div class="flex items-center justify-between gap-2">
                <span class="font-medium" data-test="recipient-selected-count">{{ $t('{count} selected', { count: modelValue.length }) }}</span>
                <button type="button" @click="clear" class="text-xs text-red-700 underline" data-test="recipient-clear">{{ $t('Clear selection') }}</button>
            </div>
            <ul class="mt-2 flex max-h-32 flex-wrap gap-1.5 overflow-y-auto">
                <li v-for="contact in selectedPreview" :key="contact.uuid"
                    class="flex items-center gap-1 rounded-full border border-slate-200 bg-white px-2 py-0.5 text-xs" data-test="recipient-selected-item">
                    <span>{{ labelOf(contact) }}</span>
                    <button type="button" @click="remove(contact.uuid)" class="text-slate-400 hover:text-red-600"
                        :aria-label="$t('Remove')" :title="$t('Remove')" data-test="recipient-remove">×</button>
                </li>
                <li v-if="hiddenSelected > 0" class="px-2 py-0.5 text-xs text-slate-500" data-test="recipient-selected-more">
                    {{ $t('+{count} more', { count: hiddenSelected }) }}
                </li>
            </ul>
        </div>

        <p v-if="error" class="text-xs text-[#b91c1c]" data-test="recipient-error">{{ error }}</p>
    </div>
</template>
