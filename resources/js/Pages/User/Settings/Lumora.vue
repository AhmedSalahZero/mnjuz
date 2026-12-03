<script setup>
/** ربط لامورا. السرّ لا يأتي من الخادم أبداً: تركه فارغاً يُبقي المحفوظ. */
import { computed, ref, watch } from 'vue'
import { Link, router, useForm } from '@inertiajs/vue3'
import SettingLayout from './Layout.vue'
import AlertModal from '@/Components/AlertModal.vue'

const props = defineProps({
    connection: { type: Object, default: null },
    maxBranches: { type: Number, default: 3 },
    scopes: { type: Object, required: true },
    modules: { type: Array, default: () => [] },
})

const form = useForm({ client_id: props.connection?.client_id ?? '', client_secret: '' })
const branches = useForm({ branches: props.connection?.branches ?? [] })
const showDisconnect = ref(false)

// الربط من جديد قد يغيّر الفروع.
watch(() => props.connection?.branches, (ids) => { branches.branches = [...(ids ?? [])] })

const save = () => form.post('/settings/plugins/lumora', { preserveScroll: true, onSuccess: () => form.reset('client_secret') })
const saveBranches = () => branches.put('/settings/plugins/lumora/branches', { preserveScroll: true })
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
                                <h4 class="text-[16px]">Lumora</h4>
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
                        <section v-if="!connection.can_book || connection.missing_optional_scopes.length" class="bg-white border border-slate-200 rounded-lg p-4 space-y-2">
                            <p v-if="!connection.can_book">{{ $t('Booking is off because these permissions are missing') }}: <span dir="ltr">{{ connection.missing_booking_scopes.join(', ') }}</span></p>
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

                        <section class="bg-white border border-red-100 rounded-lg p-4 flex items-center gap-3 flex-wrap">
                            <p class="min-w-0 flex-1">{{ $t('Disconnecting hides Lumora from conversations. Nothing is deleted in Lumora.') }}</p>
                            <button type="button" class="text-xs px-3 py-1.5 rounded-lg border border-red-200 text-red-600 hover:bg-red-50 shrink-0" @click="showDisconnect = true">{{ $t('Disconnect') }}</button>
                        </section>
                    </template>
                </div>
            </div>
        </div>

        <AlertModal v-model="showDisconnect" :label="$t('Disconnect')" :description="$t('Disconnecting hides Lumora from conversations. Nothing is deleted in Lumora.')" @confirm="disconnect" />
    </SettingLayout>
</template>
