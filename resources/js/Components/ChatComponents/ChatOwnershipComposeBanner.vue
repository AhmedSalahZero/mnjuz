<script setup>
/**
 * صندوق الكتابة مقفل، ومكانه هذه اللافتة:
 *   - المحادثة مع زميل («أول من يرد يستلم المحادثة»). المالك والمدير يرون
 *     «إسناد إليّ» — يأخذونها ثم يردّون. الموظف لا يأخذ محادثة زميله.
 *   - زميل يكتب ردّاً الآن («منع ردّين في الوقت نفسه»)، code = REPLY_LOCKED.
 *     تختفي حين يرسل أو يتوقّف، فلا زرّ.
 *
 * على نسق Chat24HourComposeBanner. الخادم يرفض في الحالتين أيضاً.
 */
import { computed } from 'vue'
import { REPLY_LOCKED } from '@/Composables/conversationOwnership'

const props = defineProps({
	name: { type: String, default: '' },
	code: { type: String, default: '' },
	canTakeOver: { type: Boolean, default: false },
	takingOver: { type: Boolean, default: false },
})

defineEmits(['takeOver'])

const replying = computed(() => props.code === REPLY_LOCKED)
</script>

<template>
	<div data-test="ownership-banner" :data-code="code" role="status"
		class="flex flex-wrap items-center gap-x-6 gap-y-3 bg-amber-50/80 px-4 py-4 sm:px-5">
		<div class="flex min-w-[15rem] flex-1 items-start gap-3">
			<span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-amber-100 text-amber-700"
				aria-hidden="true">
				<svg v-if="replying" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" class="h-5 w-5" fill="none"
					stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
					<path d="M12 20h9" />
					<path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4Z" />
				</svg>
				<svg v-else xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" class="h-5 w-5" fill="none"
					stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
					<rect x="5" y="11" width="14" height="10" rx="2" />
					<path d="M8 11V7a4 4 0 0 1 8 0v4" />
				</svg>
			</span>
			<div v-if="replying" class="min-w-0">
				<p class="text-sm font-semibold text-gray-900">{{ $t('{name} is replying now', { name }) }}</p>
				<p class="mt-0.5 text-sm leading-relaxed text-gray-600">
					{{ $t('Wait until they send their reply, so the customer does not get two replies.') }}
				</p>
			</div>
			<div v-else class="min-w-0">
				<p class="text-sm font-semibold text-gray-900">{{ $t('This conversation is with {name}', { name }) }}</p>
				<p class="mt-0.5 text-sm leading-relaxed text-gray-600">
					{{ canTakeOver ? $t('Only they can reply to it. To reply, assign it to yourself.') : $t('Only they can reply to it.') }}
				</p>
			</div>
		</div>
		<div v-if="canTakeOver && !replying" class="ms-auto flex shrink-0 items-center">
			<button type="button" data-test="take-over" :disabled="takingOver"
				class="rounded-md bg-[#16332E] px-4 py-2 text-sm font-medium text-white shadow-sm transition-colors hover:bg-[#122a26] disabled:opacity-70"
				@click="$emit('takeOver')">
				{{ $t('Assign to me') }}
			</button>
		</div>
	</div>
</template>
