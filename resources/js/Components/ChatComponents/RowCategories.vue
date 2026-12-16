<script setup>
import { nextTick, onMounted, onUnmounted, ref, watch } from 'vue'

/*
 * تصنيفات صفّ المحادثة في سطر واحد.
 * الصفّ طوله ثابت (72px)، فلو نزل تصنيف لسطر ثانٍ انقصّت المعاينة من أسفل.
 * لذلك يظهر من التصنيفات ما يتّسع له السطر، والباقي في شارة «+N»
 * تظهر أسماؤه عند الوقوف عليها.
 */
const props = defineProps({
	categories: { type: Array, required: true },
})
const emit = defineEmits(['select'])

const box = ref(null)
const measure = ref(null)
const shown = ref(props.categories.length)

const GAP_PX = 4

function fit() {
	const container = box.value
	const ruler = measure.value
	if (!container || !ruler) return

	const widths = [...ruler.querySelectorAll('[data-chip]')].map((el) => el.offsetWidth)
	const moreWidth = ruler.querySelector('[data-more]')?.offsetWidth ?? 0
	const available = container.clientWidth
	const total = widths.reduce((sum, w, i) => sum + w + (i ? GAP_PX : 0), 0)

	if (total <= available) {
		shown.value = widths.length
		return
	}

	let used = moreWidth
	let count = 0
	for (const w of widths) {
		if (used + GAP_PX + w > available) break
		used += GAP_PX + w
		count++
	}
	shown.value = count
}

const hiddenNames = () => props.categories.slice(shown.value).map((cat) => cat.name).join('، ')
const chipStyle = (cat) => ({
	backgroundColor: cat.background_color ?? '#22c55e',
	color: cat.text_color ?? '#ffffff',
	borderColor: cat.background_color ?? '#22c55e',
})

let observer = null

onMounted(() => {
	fit()
	observer = new ResizeObserver(() => fit())
	observer.observe(box.value)
})

onUnmounted(() => observer?.disconnect())

watch(() => props.categories, () => nextTick(fit), { deep: true })
</script>

<template>
	<div ref="box" class="relative flex-1 min-w-[1.75rem] flex flex-nowrap gap-1 items-center overflow-hidden">
		<span v-for="cat in categories.slice(0, shown)" :key="cat.uuid || cat.id"
			class="inline-flex shrink-0 items-center px-1.5 py-0.5 rounded text-xs font-medium cursor-pointer hover:opacity-90 border whitespace-nowrap"
			role="button" tabindex="0"
			@click.stop.prevent="emit('select', $event, cat.uuid || cat.id)"
			@keydown.enter.prevent="emit('select', $event, cat.uuid || cat.id)"
			@keydown.space.prevent="emit('select', $event, cat.uuid || cat.id)"
			:style="chipStyle(cat)">
			{{ cat.name }}
		</span>
		<span v-if="shown < categories.length" data-test="category-more" :title="hiddenNames()"
			class="inline-flex shrink-0 items-center px-1.5 py-0.5 rounded text-xs font-medium border border-slate-300 bg-slate-100 text-slate-600 whitespace-nowrap">
			+{{ categories.length - shown }}
		</span>

		<!-- نسخة غير مرئية لقياس عرض كل تصنيف وشارة «+N». -->
		<div ref="measure" aria-hidden="true" class="invisible absolute top-0 start-0 flex gap-1 whitespace-nowrap pointer-events-none">
			<span v-for="cat in categories" :key="'m-' + (cat.uuid || cat.id)" data-chip
				class="inline-flex items-center px-1.5 py-0.5 rounded text-xs font-medium border">{{ cat.name }}</span>
			<span data-more class="inline-flex items-center px-1.5 py-0.5 rounded text-xs font-medium border">+{{ categories.length }}</span>
		</div>
	</div>
</template>
