<script setup>
import axios from 'axios'
import { usePage } from '@inertiajs/vue3'
import { ref, watch } from 'vue'
import { toast } from 'vue3-toastify'
import { useI18n } from 'vue-i18n'

/**
 * رسالة الأدمن الجماعية عند مالك المنشأة: أقدم ما لم يقرأه (prop مشترك من
 * HandleInertiaRequests). كل طرق الإغلاق تعلّمها مقروءة، فلا تعود في كل صفحة،
 * وتظهر بعدها التالية إن وُجدت.
 *
 * العنوان والنصّ يكتبهما الأدمن: يُعرضان نصّاً ({{ }})، لا HTML ولا عبر $t.
 */
const { t } = useI18n()

const announcement = ref(usePage().props.platformAnnouncement ?? null)
const closing = ref(false)
// ما أُغلق في هذه الصفحة لا يعود إن حمل الطلب التالي نسخة قديمة منه.
const dismissed = new Set()

// كل زيارة يعيد الخادم أقدم غير مقروءة: null تعني أنها قُرئت (في تبويب آخر).
watch(() => usePage().props.platformAnnouncement, (value) => {
    if (closing.value) return
    announcement.value = value && !dismissed.has(value.uuid) ? value : null
})

const close = async () => {
    if (!announcement.value || closing.value) return
    closing.value = true
    const uuid = announcement.value.uuid

    try {
        const { data } = await axios.post(`/platform-announcements/${uuid}/read`)
        dismissed.add(uuid)
        announcement.value = data?.next ?? null
    } catch (error) {
        // 404: ليست له أصلاً (أو حُذفت): لا تبقى عالقة أمامه.
        if (error?.response?.status === 404 || error?.response?.status === 403) {
            dismissed.add(uuid)
            announcement.value = null
        } else {
            toast(t('Something went wrong'), { autoClose: 3000 })
        }
    } finally {
        closing.value = false
    }
}
</script>
<template>
    <div v-if="announcement" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" data-test="platform-announcement">
        <div role="dialog" aria-modal="true" :aria-labelledby="'platform-announcement-title'" class="w-full max-w-lg rounded-lg bg-white shadow-xl">
            <div class="flex items-start justify-between gap-3 border-b px-5 py-4">
                <h2 id="platform-announcement-title" dir="auto" class="min-w-0 break-words text-lg font-medium text-gray-900">{{ announcement.title }}</h2>
                <button type="button" @click="close" :disabled="closing" class="shrink-0 text-slate-400 hover:text-slate-700"
                    :aria-label="$t('Close')" :title="$t('Close')" data-test="platform-announcement-close">
                    <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24"><path fill="none" stroke="currentColor" stroke-linecap="round" stroke-width="2" d="M6 6l12 12M18 6L6 18"/></svg>
                </button>
            </div>
            <div class="max-h-[60vh] overflow-y-auto px-5 py-4">
                <p dir="auto" class="whitespace-pre-line break-words text-sm leading-relaxed text-slate-700" data-test="platform-announcement-body">{{ announcement.body }}</p>
            </div>
            <div class="flex justify-end border-t px-5 py-3">
                <button type="button" @click="close" :disabled="closing"
                    class="rounded-md bg-primary px-4 py-2 text-sm text-white disabled:opacity-50" data-test="platform-announcement-ok">
                    {{ $t('OK') }}
                </button>
            </div>
        </div>
    </div>
</template>
