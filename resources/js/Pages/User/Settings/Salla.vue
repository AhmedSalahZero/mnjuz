<script setup>
/** ربط متجر سلة: كود من هنا يكتبه التاجر في إعدادات تطبيق منجز داخل سلة. */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { Link, router, useForm } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import SettingLayout from './Layout.vue'
import AlertModal from '@/Components/AlertModal.vue'
import { localTime } from '@/Composables/lumora'
import { connectionStatuses } from '@/Composables/salla'

const props = defineProps({
    connection: { type: Object, default: null },
    link: { type: Object, default: null },
    installUrl: { type: String, default: null },
    modules: { type: Array, default: () => [] },
})

const POLL_MS = 8000
const disconnectText = 'Disconnecting turns off the Salla rules and cancels the messages still waiting. Nothing changes in your Salla store.'

const { locale } = useI18n()
const form = useForm({})
const copied = ref(false)
const showDisconnect = ref(false)

const status = computed(() => connectionStatuses[props.connection?.status])
const expiresAt = computed(() => localTime(props.link?.expires_at, String(locale.value).slice(0, 2)))
// الكود والتثبيت يصلان من سلة: الصفحة تتابع وحدها ما دامت تنتظر أحدهما.
const isWaiting = computed(() => (props.connection ? props.connection.status === 'waiting' : Boolean(props.link?.waiting)))

const getCode = () => form.post('/settings/plugins/salla/code', { preserveScroll: true })
const disconnect = () => router.delete('/settings/plugins/salla', { preserveScroll: true, onFinish: () => { showDisconnect.value = false } })
const copy = async () => {
    try {
        await navigator.clipboard.writeText(props.link.code)
        copied.value = true
        setTimeout(() => { copied.value = false }, 2000)
    } catch {
        copied.value = false
    }
}

let timer = null
onMounted(() => {
    timer = setInterval(() => {
        if (isWaiting.value && !document.hidden && !form.processing) {
            router.reload({ only: ['connection', 'link'] })
        }
    }, POLL_MS)
})
onBeforeUnmount(() => clearInterval(timer))
</script>

<template>
    <SettingLayout :modules="props.modules">
        <div class="md:min-h-[90vh]">
            <div class="flex justify-center items-start">
                <div class="md:w-[60em] w-full space-y-4 mb-8 text-sm">
                    <Link href="/settings/plugins" class="inline-flex items-center gap-1 text-slate-500 hover:text-slate-700">
                        <span aria-hidden="true">‹</span><span>{{ $t('Plugins') }}</span>
                    </Link>

                    <section class="bg-white border border-slate-200 rounded-lg p-4">
                        <div class="flex items-center gap-3 flex-wrap">
                            <img :src="'/images/salla.png'" alt="" class="w-8 h-8" />
                            <div class="min-w-0 flex-1">
                                <h4 class="text-[16px]">{{ $t('Salla') }}</h4>
                                <p class="text-slate-500 mt-0.5">{{ connection?.store_name ?? $t('Message your Salla customers about their orders and see their orders inside the conversation.') }}</p>
                            </div>
                            <span v-if="status" class="text-xs px-2 py-1 rounded-full shrink-0" :class="status[1]">{{ $t(status[0]) }}</span>
                        </div>
                        <p v-if="status?.[2]" class="mt-3 text-xs bg-amber-50 text-amber-800 border border-amber-200 rounded-md px-3 py-2" role="alert">{{ $t(status[2]) }}</p>
                    </section>

                    <section v-if="!connection" class="bg-white border border-slate-200 rounded-lg p-4 space-y-4">
                        <h4 class="text-[15px]">{{ $t('Connect your store') }}</h4>
                        <p v-if="link?.error === 'store_linked_elsewhere'" class="text-xs bg-red-50 text-red-700 border border-red-200 rounded-md px-3 py-2" role="alert">
                            {{ $t('This Salla store is connected to another organization. Disconnect it there, then save the code in Salla again.') }}
                        </p>
                        <ol class="space-y-4">
                            <li class="flex gap-3">
                                <span class="w-6 h-6 rounded-full bg-slate-100 text-slate-600 text-xs flex items-center justify-center shrink-0">1</span>
                                <div class="min-w-0 flex-1 space-y-2">
                                    <p>{{ $t('Get a link code. It works once, for one hour.') }}</p>
                                    <div v-if="link?.code" class="flex items-center gap-2 flex-wrap">
                                        <code class="text-base tracking-wider bg-slate-50 border border-slate-200 rounded-lg px-3 py-2" dir="ltr">{{ link.code }}</code>
                                        <button type="button" class="text-xs px-3 py-2 rounded-lg border border-slate-200 hover:bg-slate-50" @click="copy">{{ copied ? $t('Copied') : $t('Copy') }}</button>
                                        <span class="text-xs text-slate-500 basis-full">{{ $t('Valid until {time}', { time: expiresAt }) }}</span>
                                    </div>
                                    <p v-else-if="link" class="text-xs text-amber-700">{{ $t('The last code expired. Get a new one.') }}</p>
                                    <button type="button" :disabled="form.processing" class="px-4 py-2 rounded-lg disabled:opacity-50" :class="link?.code ? 'border border-slate-200 hover:bg-slate-50 text-xs' : 'bg-primary text-white'" @click="getCode">{{ link?.code ? $t('Get another code') : $t('Get a link code') }}</button>
                                </div>
                            </li>
                            <li class="flex gap-3">
                                <span class="w-6 h-6 rounded-full bg-slate-100 text-slate-600 text-xs flex items-center justify-center shrink-0">2</span>
                                <div class="min-w-0 flex-1 space-y-2">
                                    <p>{{ $t('Install the Mnjz app in your Salla store.') }}</p>
                                    <a v-if="installUrl" :href="installUrl" target="_blank" rel="noopener noreferrer" class="inline-block text-xs px-3 py-2 rounded-lg border border-slate-200 hover:bg-slate-50">{{ $t('Open the app page in Salla') }}</a>
                                </div>
                            </li>
                            <li class="flex gap-3">
                                <span class="w-6 h-6 rounded-full bg-slate-100 text-slate-600 text-xs flex items-center justify-center shrink-0">3</span>
                                <p class="min-w-0 flex-1">{{ $t('Open the app settings in Salla, paste the code in the link code field, and save.') }}</p>
                            </li>
                        </ol>
                        <p v-if="link?.waiting" class="text-xs text-slate-500 border-t border-slate-100 pt-3" role="status">{{ $t('Waiting for the code from Salla. This page updates by itself. If it takes more than two minutes, check the code in Salla and save it again.') }}</p>
                    </section>

                    <template v-else>
                        <section class="bg-white border border-slate-200 rounded-lg p-4 flex items-center gap-3 flex-wrap">
                            <div class="min-w-0 flex-1">
                                <h4 class="text-[15px]">{{ $t('Salla rules') }}</h4>
                                <p class="text-slate-500 mt-0.5">{{ $t('Choose which WhatsApp messages your customers get about their orders.') }}</p>
                            </div>
                            <Link href="/settings/plugins/salla/automations" class="text-xs px-3 py-1.5 rounded-lg border border-slate-200 hover:bg-slate-50 shrink-0">{{ $t('Manage rules') }}</Link>
                        </section>

                        <section class="bg-white border border-red-100 rounded-lg p-4 flex items-center gap-3 flex-wrap">
                            <p class="min-w-0 flex-1">{{ $t(disconnectText) }}</p>
                            <button type="button" class="text-xs px-3 py-1.5 rounded-lg border border-red-200 text-red-600 hover:bg-red-50 shrink-0" @click="showDisconnect = true">{{ $t('Disconnect') }}</button>
                        </section>
                    </template>
                </div>
            </div>
        </div>

        <AlertModal v-model="showDisconnect" :label="$t('Disconnect')" :description="$t(disconnectText)" @confirm="disconnect" />
    </SettingLayout>
</template>
