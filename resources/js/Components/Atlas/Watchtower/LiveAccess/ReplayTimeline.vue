<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { PauseIcon, PlayIcon } from '@heroicons/vue/24/solid'
import { useWatchData } from '@/Composables/useWatchData'

// Replays saved hourly counts. Emits the hour being shown, or null for "live".
const emit = defineEmits(['show'])

const range = ref('24h')
const { data, error } = useWatchData(() => route('atlas.watchtower.live-access.history'), () => ({ range: range.value }))

const hours = computed(() => data.value?.hours ?? [])
const index = ref(null) // null = live
const playing = ref(false)
let timer = null

const label = (iso) => new Date(iso).toLocaleString('en-PH', { month: 'short', day: 'numeric', hour: 'numeric' })
const total = (h) => h.places.reduce((n, p) => n + p.staff + p.students + p.parents, h.other.students + h.other.parents)

function stop() {
  playing.value = false
  clearInterval(timer)
}
function play() {
  if (playing.value) return stop()
  if (!hours.value.length) return
  if (index.value === null || index.value >= hours.value.length - 1) index.value = 0
  playing.value = true
  timer = setInterval(() => (index.value >= hours.value.length - 1 ? stop() : index.value++), 800)
}
function live() {
  stop()
  index.value = null
}

watch(range, live)
watch(index, (i) => emit('show', i === null ? null : (hours.value[i] ?? null)))
onBeforeUnmount(stop)

const insights = computed(() => data.value?.insights ?? null)
</script>

<template>
  <div class="rounded-lg bg-slate-50 p-3">
    <div class="flex flex-wrap items-center gap-3">
      <button type="button" class="flex h-8 w-8 items-center justify-center rounded-full bg-indigo-600 text-white disabled:opacity-40" :disabled="!hours.length" :aria-label="playing ? 'Pause replay' : 'Play replay'" @click="play">
        <PauseIcon v-if="playing" class="h-4 w-4" /><PlayIcon v-else class="h-4 w-4" />
      </button>
      <div class="flex rounded-lg bg-white p-0.5 text-xs font-medium ring-1 ring-slate-200">
        <button v-for="r in [['24h', '24 hours'], ['7d', '7 days']]" :key="r[0]" type="button" class="rounded-md px-2 py-1" :class="range === r[0] ? 'bg-indigo-50 text-indigo-700' : 'text-slate-500'" :aria-pressed="range === r[0]" @click="range = r[0]">{{ r[1] }}</button>
      </div>
      <input
        type="range" class="min-w-32 flex-1 accent-indigo-600" aria-label="Hour to show" :disabled="!hours.length"
        min="0" :max="Math.max(0, hours.length - 1)" :value="index ?? Math.max(0, hours.length - 1)"
        @input="stop(); index = Number($event.target.value)"
      />
      <button type="button" class="rounded-full px-3 py-1 text-xs font-semibold" :class="index === null ? 'bg-emerald-50 text-emerald-700' : 'bg-white text-indigo-700 ring-1 ring-slate-200'" @click="live">● Live</button>
    </div>
    <p class="mt-2 text-xs text-slate-500">
      <template v-if="error">{{ error }}</template>
      <template v-else-if="index !== null && hours[index]">{{ label(hours[index].at) }} · {{ total(hours[index]) }} on Atlas at the busiest moment of the hour (counts only)</template>
      <template v-else-if="!hours.length">No history yet. Counts are saved every 5 minutes while collection is on.</template>
      <template v-else>
        <span v-if="insights?.peak_hour">Busiest: {{ label(insights.peak_hour.at) }} ({{ insights.peak_hour.people }})</span>
        <span v-if="insights?.top_place"> · Top place off campus: {{ insights.top_place.label }} ({{ insights.top_place.people }})</span>
      </template>
    </p>
  </div>
</template>
