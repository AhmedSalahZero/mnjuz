<script setup>
/** خطوات ربط لامورا للتاجر، بأسماء الأزرار والأقسام كما تظهر في لامورا وفي هذه الصفحة. */
import { computed } from 'vue'
import Modal from '@/Components/Modal.vue'
import { guideEventLabels, guideTable } from '@/Composables/lumoraGuide'
import { useRtl } from '@/Composables/useRtl'

const props = defineProps({
    isOpen: { type: Boolean, default: false },
    scopes: { type: Object, required: true },
    events: { type: Array, default: () => [] },
    maxBranches: { type: Number, default: 3 },
})

const emit = defineEmits(['close'])
const { isRtl } = useRtl()

const groupLabels = {
    needed: 'Required',
    optional: 'Optional',
}

const rows = computed(() => guideTable(props.scopes))

const eventLabels = computed(() => props.events.map((event) => guideEventLabels[event] ?? event))
</script>

<template>
    <Modal :isOpen="isOpen" :label="$t('How to connect Lumora')" :closeBtn="true" maxWidth="max-w-2xl" @close="emit('close')">
        <div class="pt-4 text-start text-sm text-slate-700 space-y-6" :dir="isRtl ? 'rtl' : 'ltr'">
            <section class="space-y-3">
                <h4 class="text-[15px] font-medium text-slate-900">{{ $t('Part 1: Connect your Lumora account') }}</h4>
                <ol class="list-decimal ps-5 space-y-3">
                    <li>{{ $t('Sign in to the Lumora panel with the business owner account.') }}</li>
                    <li>{{ $t('From the side menu, open “Integrations and add-ons”, then “Lumora integration”, then “API keys: Integration apps”.') }}</li>
                    <li>{{ $t('Press “Create app” and type a name you will recognize, such as “Mnjz”.') }}</li>
                    <li>{{ $t('Under “Branches”, choose the branches whose bookings you want to see in conversations.') }}</li>
                    <li>
                        <p>{{ $t('Under “Permissions”, open each section and tick these boxes:') }}</p>
                        <div class="mt-2 border border-slate-200 rounded-lg overflow-hidden">
                            <div v-for="row in rows" :key="row.group" class="border-b border-slate-100 last:border-b-0 px-3 py-2">
                                <p class="text-xs text-slate-500 mb-1">{{ $t(groupLabels[row.group]) }}</p>
                                <ul class="space-y-0.5">
                                    <li v-for="item in row.items" :key="item.section">
                                        <span class="font-medium">{{ $t(item.section) }}</span>:
                                        {{ item.boxes.map((box) => $t(box)).join(isRtl ? '، ' : ', ') }}
                                    </li>
                                </ul>
                            </div>
                        </div>
                        <p class="mt-2 text-xs text-slate-500">{{ $t('Do not tick “Delete” in any section. Mnjz does not need it.') }}</p>
                    </li>
                    <li>{{ $t('Press “Save”, then copy the Client ID and the Client Secret and keep them somewhere safe.') }}</li>
                    <li>{{ $t('Come back to this page, paste them in the two boxes, and press “Connect”. “Connected” appears at the top of this page.') }}</li>
                    <li>{{ $t('In the “Branches” section on this page, choose up to {count} branches and press “Save”.', { count: maxBranches }) }}</li>
                </ol>
            </section>

            <section class="space-y-3">
                <h4 class="text-[15px] font-medium text-slate-900">{{ $t('Part 2: Get booking updates right away') }}</h4>
                <p class="text-slate-500">{{ $t('This step makes every new or changed booking in Lumora show in Mnjz at once.') }}</p>
                <ol class="list-decimal ps-5 space-y-3" start="9">
                    <li>{{ $t('In the “Lumora events” section on this page, press “Copy” next to the link.') }}</li>
                    <li>{{ $t('In Lumora, open “Integrations and add-ons”, then “Lumora integration”, then “Webhooks”, and press “Add destination”. Type “Mnjz” as the name and paste the link in “Destination link”.') }}</li>
                    <li>
                        <p>{{ $t('Under “Branches”, choose the branches you picked in step 8. Under “Events”, tick these:') }}</p>
                        <ul class="mt-1 list-disc ps-5 space-y-0.5">
                            <li v-for="label in eventLabels" :key="label">{{ $t(label) }}</li>
                        </ul>
                    </li>
                    <li>{{ $t('Press “Save”, then copy the signing secret. Lumora shows it only once.') }}</li>
                    <li>{{ $t('Paste it here in the “Signing secret” box and press “Save”.') }}</li>
                    <li>{{ $t('To check, create a test booking under your own name in Lumora, then refresh this page. A time appears next to “Last event”. You can delete the test booking afterwards.') }}</li>
                </ol>
            </section>

            <section class="space-y-2 border-t border-slate-100 pt-4">
                <h4 class="text-[15px] font-medium text-slate-900">{{ $t('If you run into a problem') }}</h4>
                <ul class="list-disc ps-5 space-y-2">
                    <li>{{ $t('“Needs a new connection” appears: enter the Client Secret again and press “Connect”.') }}</li>
                    <li>{{ $t('The booking button does not show in the chat: some booking permissions are missing. Add them to the app in Lumora, then press “Connect” here again.') }}</li>
                    <li>{{ $t('“Last event” still says “None yet”: check that the signing secret is pasted here and saved, that the whole link was copied, and that the events are ticked.') }}</li>
                </ul>
            </section>

            <div class="flex justify-end">
                <button type="button" class="bg-primary text-white px-4 py-2 rounded-lg" @click="emit('close')">{{ $t('Close') }}</button>
            </div>
        </div>
    </Modal>
</template>
