<template>
    <AppLayout>
        <div class="bg-white md:bg-inherit pt-10 px-4 md:pt-8 md:p-8 rounded-[5px] text-[#000] h-full md:overflow-y-auto">
            <div class="flex flex-wrap justify-between gap-3">
                <div>
                    <h1 class="text-xl mb-1">{{ $t('New bulk message') }}</h1>
                    <p class="mb-6 text-sm leading-6 text-gray-600">{{ $t('The message goes to the owner of each organization in the audience, on the channel you choose.') }}</p>
                </div>
                <div>
                    <Link href="/admin/announcements" class="rounded-md bg-black px-3 py-2 text-sm text-white shadow-sm hover:bg-slate-700">{{ $t('Back') }}</Link>
                </div>
            </div>

            <form @submit.prevent="openConfirm" class="space-y-6 rounded-[0.5rem] bg-white p-5" data-test="announcement-form">
                <!-- القناة: واحدة لكل رسالة -->
                <fieldset>
                    <legend class="mb-2 text-sm font-medium text-gray-900">{{ $t('Send through') }}</legend>
                    <div class="grid gap-3 sm:grid-cols-3">
                        <label v-for="channel in CHANNELS" :key="channel"
                            class="flex cursor-pointer items-start gap-3 rounded-md border p-3 text-sm"
                            :class="[form.channel === channel ? 'border-indigo-600 bg-indigo-50' : 'border-slate-200', !props.channels[channel] ? 'cursor-not-allowed opacity-60' : '']">
                            <input type="radio" name="channel" :value="channel" v-model="form.channel" :disabled="!props.channels[channel]"
                                class="mt-1 h-4 w-4 text-indigo-600" :data-test="'channel-' + channel">
                            <span>
                                <span class="block font-medium">{{ channelLabel(t, channel) }}</span>
                                <span class="block text-xs text-slate-500">{{ channelHint(t, channel) }}</span>
                                <span v-if="!props.channels[channel]" class="mt-1 block text-xs text-amber-700">
                                    {{ channel === 'email' ? $t('Email is not set up. Turn on SMTP in the settings first.') : $t('Push notifications are not set up on the server.') }}
                                </span>
                            </span>
                        </label>
                    </div>
                    <p v-if="form.errors.channel" class="mt-1 text-xs text-[#b91c1c]">{{ form.errors.channel }}</p>
                </fieldset>

                <!-- الرسالة: عنوان ونصّ فقط -->
                <div class="space-y-4">
                    <div>
                        <label for="announcement-title" class="block text-sm leading-6 text-gray-900">{{ $t('Title') }}</label>
                        <input id="announcement-title" v-model="form.title" type="text" dir="auto" :maxlength="limits.title"
                            class="mt-1 block w-full rounded-md border-0 px-4 py-1.5 text-gray-900 shadow-sm outline-none ring-1 ring-inset sm:text-sm sm:leading-6"
                            :class="form.errors.title ? 'ring-[#b91c1c]' : 'ring-gray-300'" data-test="announcement-title">
                        <div class="mt-1 flex justify-between text-xs">
                            <span class="text-[#b91c1c]">{{ form.errors.title }}</span>
                            <span class="text-slate-400">{{ form.title.length }} / {{ limits.title }}</span>
                        </div>
                    </div>
                    <div>
                        <label for="announcement-body" class="block text-sm leading-6 text-gray-900">{{ $t('Message') }}</label>
                        <textarea id="announcement-body" v-model="form.body" rows="6" dir="auto" :maxlength="limits.body"
                            class="mt-1 block w-full rounded-md border-0 px-4 py-1.5 text-gray-900 shadow-sm outline-none ring-1 ring-inset sm:text-sm sm:leading-6"
                            :class="form.errors.body ? 'ring-[#b91c1c]' : 'ring-gray-300'" data-test="announcement-body"></textarea>
                        <div class="mt-1 flex justify-between text-xs">
                            <span class="text-[#b91c1c]">{{ form.errors.body }}</span>
                            <span class="text-slate-400">{{ form.body.length }} / {{ limits.body }}</span>
                        </div>
                    </div>
                </div>

                <!-- الجمهور -->
                <fieldset>
                    <legend class="mb-2 text-sm font-medium text-gray-900">{{ $t('Who receives it') }}</legend>
                    <div class="grid gap-2 sm:grid-cols-2">
                        <label v-for="audience in AUDIENCES" :key="audience" class="flex cursor-pointer items-center gap-2 text-sm">
                            <input type="radio" name="audience" :value="audience" v-model="form.audience" class="h-4 w-4 text-indigo-600" :data-test="'audience-' + audience">
                            <span>{{ audienceTypeLabel(t, audience) }}</span>
                        </label>
                    </div>
                    <p v-if="form.errors.audience" class="mt-1 text-xs text-[#b91c1c]">{{ form.errors.audience }}</p>

                    <div v-if="form.audience === 'plans'" class="mt-4 rounded-md border border-slate-200 p-3">
                        <p v-if="!props.plans.length" class="text-sm text-slate-500">{{ $t('No plans yet.') }}</p>
                        <div class="grid gap-2 sm:grid-cols-3">
                            <label v-for="plan in props.plans" :key="plan.uuid" class="flex items-center gap-2 text-sm">
                                <input type="checkbox" :value="plan.uuid" v-model="planUuids" class="h-4 w-4 rounded text-indigo-600" data-test="plan-checkbox">
                                <span>{{ plan.name }}</span>
                            </label>
                        </div>
                        <p v-if="form.errors.plan_uuids" class="mt-1 text-xs text-[#b91c1c]">{{ form.errors.plan_uuids }}</p>
                    </div>

                    <div v-if="form.audience === 'custom'" class="mt-4">
                        <PlatformAnnouncementOrganizationPicker v-model="organizations" :error="form.errors.organization_uuids" />
                    </div>
                </fieldset>

                <!-- العدد قبل الإرسال -->
                <div class="rounded-md bg-slate-50 p-4 text-sm" data-test="announcement-preview" aria-live="polite">
                    <p v-if="previewLoading" class="text-slate-500">{{ $t('Counting recipients…') }}</p>
                    <p v-else-if="previewFailed" class="text-[#b91c1c]">{{ $t('Could not count the recipients. Check the audience and try again.') }}</p>
                    <template v-else-if="preview">
                        <p class="font-medium">
                            {{ $t('{owners} owners will receive it ({organizations} organizations).', { owners: preview.reachable_owners, organizations: preview.reachable_organizations }) }}
                        </p>
                        <ul class="mt-1 space-y-0.5 text-slate-600">
                            <li v-for="reason in skippedReasons(form.channel)" :key="reason" v-show="(preview.skipped?.[reason] ?? 0) > 0">
                                {{ $t('Skipped — {reason}: {count}', { reason: skipReasonLabel(t, reason), count: preview.skipped?.[reason] ?? 0 }) }}
                            </li>
                        </ul>
                    </template>
                </div>

                <p v-if="form.errors.request_key" class="text-sm text-[#b91c1c]" data-test="announcement-request-key-error">{{ form.errors.request_key }}</p>

                <div class="flex justify-end">
                    <button type="submit" :disabled="!submittable"
                        class="rounded-md bg-black px-4 py-2 text-sm text-white shadow-sm hover:bg-slate-700 disabled:cursor-not-allowed disabled:opacity-50"
                        data-test="announcement-submit">
                        {{ $t('Review and send') }}
                    </button>
                </div>
            </form>
        </div>

        <!-- تأكيد داخل الصفحة: لا confirm() من المتصفّح -->
        <Modal :isOpen="confirmOpen" :label="$t('Send this message?')" @close="confirmOpen = false">
            <div class="space-y-3 text-sm">
                <p>{{ $t('Channel') }}: <strong>{{ channelLabel(t, form.channel) }}</strong></p>
                <p>{{ $t('Recipients: {count}', { count: preview?.reachable_owners ?? 0 }) }}</p>
                <p dir="auto" class="font-medium">{{ form.title }}</p>
                <p dir="auto" class="max-h-48 overflow-y-auto whitespace-pre-line break-words text-slate-600">{{ form.body }}</p>
                <p class="text-xs text-slate-500">{{ $t('A sent message cannot be recalled.') }}</p>
                <div class="flex justify-end gap-2 pt-2">
                    <button type="button" @click="confirmOpen = false" class="rounded-md bg-slate-100 px-3 py-2 text-sm">{{ $t('Cancel') }}</button>
                    <button type="button" @click="send" :disabled="form.processing"
                        class="rounded-md bg-indigo-600 px-3 py-2 text-sm text-white disabled:opacity-50" data-test="announcement-confirm">
                        {{ $t('Send now') }}
                    </button>
                </div>
            </div>
        </Modal>
    </AppLayout>
</template>
<script setup>
import AppLayout from './../Layout/App.vue'
import axios from 'axios'
import { Link, useForm } from '@inertiajs/vue3'
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import Modal from '@/Components/Modal.vue'
import PlatformAnnouncementOrganizationPicker from '@/Components/PlatformAnnouncementOrganizationPicker.vue'
import { AUDIENCES, CHANNELS, audienceRequestFields, canSubmit, limitsFor, newRequestKey, skippedReasons } from '@/Composables/platformAnnouncements.js'
import { audienceTypeLabel, channelHint, channelLabel, skipReasonLabel } from './labels.js'

const props = defineProps({
    title: String,
    plans: { type: Array, default: () => [] },
    channels: { type: Object, required: true },
})

const { t } = useI18n()

const PREVIEW_DELAY_MS = 400

const form = useForm({
    channel: CHANNELS.find((channel) => props.channels[channel]) ?? 'in_app',
    title: '',
    body: '',
    audience: 'all',
    plan_uuids: [],
    organization_uuids: [],
    request_key: newRequestKey(),
})
const planUuids = ref([])
const organizations = ref([])
const limits = computed(() => limitsFor(form.channel))

const preview = ref(null)
const previewLoading = ref(false)
const previewFailed = ref(false)
const confirmOpen = ref(false)
// لا يُعرض إلا ردّ آخر طلب: عدّ جمهور قديم قد يصل بعد الأحدث.
let latestPreview = 0
let previewTimer = null

const audienceFields = () => audienceRequestFields(form.audience, planUuids.value, organizations.value)

const audienceIncomplete = () => (form.audience === 'plans' && !planUuids.value.length)
    || (form.audience === 'custom' && !organizations.value.length)

const loadPreview = async () => {
    const requestId = ++latestPreview
    if (audienceIncomplete()) {
        preview.value = null
        previewLoading.value = false
        previewFailed.value = false
        return
    }

    previewLoading.value = true
    previewFailed.value = false
    try {
        const { data } = await axios.post('/admin/announcements/preview', { channel: form.channel, ...audienceFields() })
        if (requestId !== latestPreview) return
        preview.value = data
    } catch (error) {
        if (requestId !== latestPreview) return
        preview.value = null
        previewFailed.value = true
    } finally {
        if (requestId === latestPreview) {
            previewLoading.value = false
        }
    }
}

const schedulePreview = () => {
    if (previewTimer !== null) clearTimeout(previewTimer)
    previewTimer = setTimeout(() => {
        previewTimer = null
        loadPreview()
    }, PREVIEW_DELAY_MS)
}

watch(() => [form.channel, form.audience, planUuids.value.slice(), organizations.value.map((organization) => organization.uuid)], schedulePreview, { immediate: true })

const submittable = computed(() => canSubmit({
    channel: form.channel,
    channelReady: Boolean(props.channels[form.channel]),
    title: form.title,
    body: form.body,
    audience: form.audience,
    planUuids: planUuids.value,
    organizations: organizations.value,
    preview: previewLoading.value ? null : preview.value,
    processing: form.processing,
}))

const openConfirm = () => {
    if (submittable.value) {
        confirmOpen.value = true
    }
}

const send = () => {
    if (form.processing) return
    const fields = audienceFields()
    form.plan_uuids = fields.plan_uuids
    form.organization_uuids = fields.organization_uuids
    form.post('/admin/announcements', {
        onError: () => {
            confirmOpen.value = false
        },
    })
}

onBeforeUnmount(() => {
    if (previewTimer !== null) clearTimeout(previewTimer)
    latestPreview++
})
</script>
