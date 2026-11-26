<script setup>
/**
 * حالة الاشتراك في العروض لجهة الاتصال المعروضة، وزرّ تغييرها.
 *
 * الانسحاب يكتبه المسار حين يضغط العميل «إيقاف» (إزالة من جميع المجموعات)،
 * ولم يكن يراه التاجر إلا في نافذة أعضاء المجموعة — فلا يعرف لماذا لا تصل
 * الحملة لعميل، ولا يستطيع أن يسجّل طلباً وصله بالهاتف أو يُعيد من طلب العودة.
 *
 * الزرّ يغيّر العلامة وحدها (PUT /contacts/{uuid}/marketing): المجموعات تبقى.
 */
import { router } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { optOutDate } from '@/Composables/marketingOptOut'

const props = defineProps({
  contact: { type: Object, required: true },
})

const { t, locale } = useI18n()
const processing = ref(false)

const optedOut = computed(() => Boolean(props.contact?.marketing_opted_out_at))
const since = computed(() => optOutDate(props.contact?.marketing_opted_out_at, locale.value))

const toggle = () => {
  if (processing.value) {
    return
  }

  const question = optedOut.value
    ? t('Send campaigns to this contact again? Do this only if the customer asked for it.')
    : t('Stop sending campaigns to this contact? Their groups stay as they are.')

  if (!window.confirm(question)) {
    return
  }

  processing.value = true
  router.put(`/contacts/${props.contact.uuid}/marketing`, { opted_out: !optedOut.value }, {
    preserveScroll: true,
    onFinish: () => {
      processing.value = false
    },
  })
}
</script>

<template>
  <div class="flex h-20 items-end px-20" data-test="contact-marketing-status">
    <div class="flex w-full flex-wrap items-center justify-end gap-3 pb-3 text-sm">
      <span
        v-if="optedOut"
        class="rounded bg-amber-50 px-2 py-1 text-amber-700"
        data-test="contact-opted-out">
        {{ $t('Opted out of marketing') }}<template v-if="since"> · {{ since }}</template>
      </span>
      <button
        type="button"
        class="rounded-md border px-3 py-1.5 text-xs hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-60"
        :class="optedOut ? 'border-primary text-primary' : 'border-slate-300 text-slate-600'"
        :disabled="processing"
        :aria-busy="processing"
        data-test="contact-marketing-toggle"
        @click="toggle">
        {{ optedOut ? $t('Resubscribe to marketing') : $t('Opt out of marketing') }}
      </button>
    </div>
  </div>
</template>
