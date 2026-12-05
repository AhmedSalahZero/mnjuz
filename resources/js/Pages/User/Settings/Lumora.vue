<script setup>
import { useI18n } from 'vue-i18n'
import { localTime } from '@/Composables/lumora.js'
/** ربط لامورا. السرّ لا يأتي من الخادم أبداً: تركه فارغاً يُبقي المحفوظ. */
import { computed, ref, watch } from 'vue'
import { Link, router, useForm } from '@inertiajs/vue3'
import SettingLayout from './Layout.vue'
import AlertModal from '@/Components/AlertModal.vue'
import LumoraSetupGuide from '@/Components/Lumora/LumoraSetupGuide.vue'

const disconnectText = 'Disconnecting hides Lumora from conversations and deletes the Lumora rules here. If you connect again, the events link changes. Nothing is deleted in Lumora.'

const props = defineProps({
    connection: { type: Object, default: null },
    maxBranches: { type: Number, default: 3 },
    scopes: { type: Object, required: true },
    modules: { type: Array, default: () => [] },
    webhookEvents: { type: Array, default: () => [] },
})

const form = useForm({ client_id: props.connection?.client_id ?? '', client_secret: '' })
const branches = useForm({ branches: props.connection?.branches ?? [] })
const hook = useForm({ webhook_secret: '' })
const copied = ref(false)
const showDisconnect = ref(false)
const showGuide = ref(false)

// الربط من جديد قد يغيّر الفروع.
watch(() => props.connection?.branches, (ids) => { branches.branches = [...(ids ?? [])] })

const save = () => form.post('/settings/plugins/lumora', { preserveScroll: true, onSuccess: () => form.reset('client_secret') })
const saveBranches = () => branches.put('/settings/plugins/lumora/branches', { preserveScroll: true })
const saveHook = () => hook.put('/settings/plugins/lumora/webhook', { preserveScroll: true, onSuccess: () => hook.reset('webhook_secret') })
const copyUrl = async () => {
    try {
        await navigator.clipboard.writeText(props.connection.webhook_url)
        copied.value = true
        setTimeout(() => { copied.value = false }, 2000)
    } catch {
        copied.value = false
    }
}
const { locale: i18nLocale } = useI18n()
const when = (value) => value ? localTime(value, String(i18nLocale.value).slice(0, 2)) : null
const disconnect = () => router.delete('/settings/plugins/lumora', { onSuccess: () => { form.client_id = ''; form.client_secret = '' } })

const status = computed(() => ({
    active: ['Connected', 'bg-green-50 text-green-700'],
    reconnect_required: ['Needs a new connection', 'bg-amber-50 text-amber-700'],
    unavailable: ['Paused: the Lumora plan', 'bg-amber-50 text-amber-700'],
}[props.connection?.status]))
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
                            <img :src="'/images/lumora.png'" alt="" class="w-8 h-8" />
                            <div class="min-w-0 flex-1">
                                <div class="flex items-center gap-2">
                                    <h4 class="text-[16px]">Lumora</h4>
                                    <button type="button" class="w-5 h-5 rounded-full border border-slate-300 text-slate-500 hover:text-primary hover:border-primary text-xs font-semibold leading-none flex items-center justify-center shrink-0"
                                        @click="showGuide = true" :aria-label="$t('How to connect, step by step')" :title="$t('How to connect, step by step')">!</button>
                                </div>
                                <p class="text-slate-500 mt-0.5">{{ $t('See the customer file from Lumora and book appointments inside the conversation.') }}</p>
                            </div>
                            <span v-if="status" class="text-xs px-2 py-1 rounded-full shrink-0" :class="status[1]">{{ $t(status[0]) }}</span>
                        </div>
                        <p v-if="connection?.status === 'reconnect_required'" class="mt-3 text-xs bg-amber-50 text-amber-800 border border-amber-200 rounded-md px-3 py-2" role="alert">
                            {{ $t('Lumora no longer accepts the saved connection. Enter the Client Secret again below.') }}
                        </p>
                    </section>

                    <form class="bg-white border border-slate-200 rounded-lg p-4 space-y-4" @submit.prevent="save">
                        <h4 class="text-[15px]">{{ $t('Lumora app') }}</h4>
                        <p class="text-slate-500">{{ $t('In the Lumora panel, open API keys, create an app, choose its branches and these permissions, then copy the Client ID and the Client Secret here.') }}</p>
                        <ul class="text-xs text-slate-600 space-y-1 list-disc ps-5">
                            <li>{{ $t('Required') }}: <span dir="ltr">{{ scopes.basic.join(', ') }}</span></li>
                            <li>{{ $t('For booking') }}: <span dir="ltr">{{ scopes.booking.join(', ') }}</span></li>
                            <li>{{ $t('Optional') }}: <span dir="ltr">{{ scopes.optional.join(', ') }}</span></li>
                            <li>{{ $t('To change, cancel and add customers') }}: <span dir="ltr">{{ scopes.write.join(', ') }}</span></li>
                        </ul>
                        <p class="text-xs text-slate-500">{{ $t('The health file is shown to the owner and managers only, and every opening is recorded.') }}</p>
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <label class="block">
                                <span class="block text-xs text-slate-600 mb-1">Client ID</span>
                                <input v-model="form.client_id" type="text" dir="ltr" autocomplete="off" class="w-full border border-slate-200 rounded-lg px-3 py-2" />
                                <span v-if="form.errors.client_id" class="text-xs text-red-600 mt-1 block" role="alert">{{ form.errors.client_id }}</span>
                            </label>
                            <label class="block">
                                <span class="block text-xs text-slate-600 mb-1">Client Secret</span>
                                <input v-model="form.client_secret" type="password" dir="ltr" autocomplete="new-password" class="w-full border border-slate-200 rounded-lg px-3 py-2" />
                                <span v-if="connection?.has_secret" class="text-xs text-slate-400 mt-1 block">{{ $t('Leave empty to keep the saved secret.') }}</span>
                                <span v-if="form.errors.client_secret" class="text-xs text-red-600 mt-1 block" role="alert">{{ form.errors.client_secret }}</span>
                            </label>
                        </div>
                        <button type="submit" :disabled="form.processing" class="bg-primary text-white px-4 py-2 rounded-lg disabled:opacity-50">
                            {{ form.processing ? $t('Connecting…') : $t('Connect') }}
                        </button>
                    </form>

                    <template v-if="connection">
                        <section v-if="!connection.can_book || connection.missing_optional_scopes.length || connection.missing_write_scopes.length" class="bg-white border border-slate-200 rounded-lg p-4 space-y-2">
                            <p v-if="!connection.can_book">{{ $t('Booking is off because these permissions are missing') }}: <span dir="ltr">{{ connection.missing_booking_scopes.join(', ') }}</span></p>
                            <p v-if="connection.missing_write_scopes.length">{{ $t('These buttons are hidden until you grant') }}: <span dir="ltr">{{ connection.missing_write_scopes.join(', ') }}</span></p>
                            <p v-if="connection.missing_optional_scopes.length">{{ $t('Not granted (optional)') }}: <span dir="ltr">{{ connection.missing_optional_scopes.join(', ') }}</span></p>
                            <p class="text-xs text-slate-500">{{ $t('After you change the permissions in Lumora, press Connect again.') }}</p>
                        </section>

                        <form class="bg-white border border-slate-200 rounded-lg p-4 space-y-3" @submit.prevent="saveBranches">
                            <h4 class="text-[15px]">{{ $t('Branches') }}</h4>
                            <p class="text-slate-500">{{ $t('Choose up to {count} branches.', { count: maxBranches }) }}</p>
                            <label v-for="branch in connection.available_branches" :key="branch.id" class="flex items-center gap-2">
                                <input v-model="branches.branches" type="checkbox" :value="branch.id"
                                    :disabled="!branches.branches.includes(branch.id) && branches.branches.length >= maxBranches" />
                                <span>{{ branch.name }}</span>
                            </label>
                            <p v-if="branches.errors.branches" class="text-xs text-red-600" role="alert">{{ branches.errors.branches }}</p>
                            <button type="submit" :disabled="branches.processing || branches.branches.length === 0" class="bg-primary text-white px-4 py-2 rounded-lg disabled:opacity-50">{{ $t('Save') }}</button>
                        </form>

                        <form class="bg-white border border-slate-200 rounded-lg p-4 space-y-3" @submit.prevent="saveHook">
                            <h4 class="text-[15px]">{{ $t('Lumora events') }}</h4>
                            <p class="text-slate-500">{{ $t('In the Lumora panel, open Webhooks, add this link, choose these events, then paste the signing secret here.') }}</p>
                            <div class="flex items-center gap-2 min-w-0">
                                <input :value="connection.webhook_url" type="text" dir="ltr" readonly :aria-label="$t('Webhook link')" class="min-w-0 flex-1 border border-slate-200 rounded-lg px-3 py-2 bg-slate-50 text-xs" />
                                <button type="button" class="text-xs px-3 py-2 rounded-lg border border-slate-200 hover:bg-slate-50 shrink-0" @click="copyUrl">{{ copied ? $t('Copied') : $t('Copy') }}</button>
                            </div>
                            <p class="text-xs text-slate-600"><span dir="ltr">{{ webhookEvents.join(', ') }}</span></p>
                            <label class="block">
                                <span class="block text-xs text-slate-600 mb-1">{{ $t('Signing secret') }}</span>
                                <input v-model="hook.webhook_secret" type="password" dir="ltr" autocomplete="new-password" class="w-full border border-slate-200 rounded-lg px-3 py-2" />
                                <span v-if="connection.has_webhook_secret" class="text-xs text-slate-400 mt-1 block">{{ $t('A secret is saved. Enter a new one only if you changed it in Lumora.') }}</span>
                                <span v-if="hook.errors.webhook_secret" class="text-xs text-red-600 mt-1 block" role="alert">{{ hook.errors.webhook_secret }}</span>
                            </label>
                            <button type="submit" :disabled="hook.processing || !hook.webhook_secret" class="bg-primary text-white px-4 py-2 rounded-lg disabled:opacity-50">{{ $t('Save') }}</button>
                            <dl class="text-xs text-slate-600 space-y-1 border-t border-slate-100 pt-3">
                                <div class="flex gap-2"><dt>{{ $t('Last event') }}:</dt><dd>{{ when(connection.webhook_received_at) ?? $t('None yet') }}</dd></div>
                                <div class="flex gap-2">
                                    <dt>{{ $t('Last full sync') }}:</dt>
                                    <dd>{{ connection.synced_at ? when(connection.synced_at) : $t('The first sync is still running.') }}</dd>
                                </div>
                                <p v-if="connection.sync_error" class="text-amber-700">{{ $t('The last sync stopped midway. It continues in the next round.') }}</p>
                                <p v-if="connection.failed_events" class="text-amber-700">{{ $t('{count} events could not be read from Lumora.', { count: connection.failed_events }) }}</p>
                            </dl>
                        </form>

                        <section class="bg-white border border-slate-200 rounded-lg p-4 flex items-center gap-3 flex-wrap">
                            <div class="min-w-0 flex-1">
                                <h4 class="text-[15px]">{{ $t('Lumora rules') }}</h4>
                                <p class="text-slate-500 mt-0.5">{{ $t('Send a WhatsApp template when a booking changes, like a review request after the visit.') }}</p>
                            </div>
                            <Link href="/settings/plugins/lumora/automations" class="text-xs px-3 py-1.5 rounded-lg border border-slate-200 hover:bg-slate-50 shrink-0">{{ $t('Open') }}</Link>
                        </section>

                        <section class="bg-white border border-red-100 rounded-lg p-4 flex items-center gap-3 flex-wrap">
                            <p class="min-w-0 flex-1">{{ $t(disconnectText) }}</p>
                            <button type="button" class="text-xs px-3 py-1.5 rounded-lg border border-red-200 text-red-600 hover:bg-red-50 shrink-0" @click="showDisconnect = true">{{ $t('Disconnect') }}</button>
                        </section>
                    </template>
                </div>
            </div>
        </div>

        <LumoraSetupGuide :isOpen="showGuide" :scopes="scopes" :events="webhookEvents" :maxBranches="maxBranches" @close="showGuide = false" />
        <AlertModal v-model="showDisconnect" :label="$t('Disconnect')" :description="$t(disconnectText)" @confirm="disconnect" />
    </SettingLayout>
</template>
