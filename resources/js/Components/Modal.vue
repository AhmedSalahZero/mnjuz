<script setup>
    import { onBeforeUnmount, onMounted } from 'vue';
    import { TransitionRoot, TransitionChild, Dialog, DialogPanel, DialogTitle } from '@headlessui/vue';

    const props = defineProps({
        label: String,
        isOpen: Boolean,
        closeBtn: Boolean,
        showHeader: {
            type: Boolean,
            default: true
        },
        // عرض النافذة: الافتراضي كما كان، والنوافذ الواسعة (معرض القوالب، مكتبة الصور) تمرّر غيره.
        maxWidth: {
            type: String,
            default: 'max-w-md'
        }
    })

    const emit = defineEmits(['close']);

    function closeModal() {
        emit('close', true);
    }

    // headlessui ترسل close عند Esc وعند الضغط خارج النافذة. نغلق عند Esc فقط،
    // حتى لا يضيع ما كتبه المستخدم بضغطة خارج النافذة. وheadlessui تختار النافذة العليا.
    let escapePressed = false;

    function rememberEscape(event) {
        if (event.key !== 'Escape') return;
        escapePressed = true;
        setTimeout(() => { escapePressed = false; });
    }

    function onDialogClose() {
        if (!escapePressed) return;
        escapePressed = false;
        closeModal();
    }

    onMounted(() => window.addEventListener('keydown', rememberEscape, true));
    onBeforeUnmount(() => window.removeEventListener('keydown', rememberEscape, true));
</script>
<template>
    <TransitionRoot appear :show="props.isOpen" as="template">
        <Dialog as="div" class="relative z-10" @close="onDialogClose">
            <TransitionChild
                as="template"
                enter="duration-300 ease-out"
                enter-from="opacity-0"
                enter-to="opacity-100"
                leave="duration-200 ease-in"
                leave-from="opacity-100"
                leave-to="opacity-0"
            >
                <div class="fixed inset-0 bg-black bg-opacity-25" />
            </TransitionChild>

            <div class="fixed inset-0 overflow-y-auto">
                <div
                class="flex min-h-full items-center justify-center p-4 text-center"
                >
                <TransitionChild
                    as="template"
                    enter="duration-300 ease-out"
                    enter-from="opacity-0 scale-95"
                    enter-to="opacity-100 scale-100"
                    leave="duration-200 ease-in"
                    leave-from="opacity-100 scale-100"
                    leave-to="opacity-0 scale-95"
                >
                    <DialogPanel
                    class="w-full transform overflow-hidden rounded-2xl bg-white text-left align-middle shadow-xl transition-all"
                    :class="props.maxWidth"
                    >
                    <div v-if="props.showHeader != false" class="flex justify-between items-center bg-gray-50 px-4 py-3">
                        <DialogTitle as="h3" class="text-lg font-medium leading-6 text-gray-900">
                            {{ props.label }}
                        </DialogTitle>

                        <button type="button" @click="closeModal" v-if="closeBtn === true" :aria-label="$t('Close')" class="bg-slate-100 rounded-full p-1 hover:shadow cursor-pointer">
                            <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24"><path fill="none" stroke="black" stroke-linecap="round" stroke-linejoin="round" d="M17 7L7 17M7 7l10 10"/></svg>
                        </button>
                    </div>
                    <div class="px-4 pb-4">
                        <slot />
                    </div>
                    </DialogPanel>
                </TransitionChild>
                </div>
            </div>
        </Dialog>
    </TransitionRoot>
</template>