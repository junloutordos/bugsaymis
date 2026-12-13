<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { geoMercator, geoPath } from 'd3-geo'
import boundaries from '@/data/ph-provinces.json'
import PlaceMarker from './PlaceMarker.vue'
import { spreadMarkers } from '@/Utils/liveAccessLayout'

const props = defineProps({
  places: { type: Array, default: () => [] }, // already filtered; each has `shown`
  view: { type: String, default: 'caraga' }, // ph | caraga
  selected: { type: String, default: null },
})
const emit = defineEmits(['select-place', 'select-person', 'open-list', 'show-country'])

// The map redraws at the box's own size, so avatars keep their pixel size on phones and wide screens.
const box = ref(null)
const width = ref(640)
let observer = null
onMounted(() => {
  observer = new ResizeObserver(([entry]) => { width.value = Math.max(280, Math.round(entry.contentRect.width)) })
  observer.observe(box.value)
})
onBeforeUnmount(() => observer?.disconnect())
const height = computed(() => Math.round(Math.min(640, Math.max(420, width.value * 0.9))))
const narrow = computed(() => width.value < 520)

const projection = computed(() => {
  const features = props.view === 'caraga' ? boundaries.features.filter((f) => f.properties.caraga) : boundaries.features
  const pad = narrow.value ? 40 : 56
  return geoMercator().fitExtent([[pad, pad], [width.value - pad, height.value - pad]], { type: 'FeatureCollection', features })
})
const shapes = computed(() => {
  const path = geoPath(projection.value)
  return boundaries.features.map((f) => ({ name: f.properties.name, caraga: f.properties.caraga, d: path(f) }))
})

const located = computed(() => {
  const points = props.places.map((place) => {
    const [x, y] = projection.value([place.lon, place.lat]) ?? [null, null]
    return { place, x, y }
  })
  const inside = points.filter((p) => p.x > 0 && p.x < width.value && p.y > 0 && p.y < height.value)
  inside.sort((a, b) => Number(b.place.campus) - Number(a.place.campus))
  const spread = spreadMarkers(inside, narrow.value ? 100 : 130)
  return {
    markers: inside.map((p, i) => ({ place: p.place, x: spread[i].x, y: spread[i].y, trueX: p.x, trueY: p.y })),
    outside: points.length - inside.length,
  }
})
const hub = computed(() => located.value.markers.find((m) => m.place.campus) ?? null)
const lines = computed(() => {
  if (!hub.value) return []
  return located.value.markers.filter((m) => !m.place.campus).map((m) => {
    const mx = (m.x + hub.value.x) / 2
    const my = (m.y + hub.value.y) / 2 - Math.hypot(m.x - hub.value.x, m.y - hub.value.y) * 0.18
    return { key: m.place.key, d: `M ${m.x} ${m.y} Q ${mx} ${my} ${hub.value.x} ${hub.value.y}` }
  })
})
</script>

<template>
  <div>
  <div ref="box" class="relative w-full overflow-hidden rounded-lg bg-slate-50" :style="{ height: `${height}px` }">
    <svg :width="width" :height="height" class="absolute inset-0" role="img" aria-label="Map of where Atlas is being used">
      <path v-for="s in shapes" :key="s.name" :d="s.d" :class="s.caraga ? 'fill-indigo-100 stroke-indigo-300 night:fill-indigo-900 night:stroke-indigo-600' : 'fill-slate-200 stroke-slate-300 night:fill-slate-700 night:stroke-slate-600'" stroke-width="0.8">
        <title>{{ s.name }}</title>
      </path>
      <path v-for="l in lines" :key="l.key" :d="l.d" class="flow fill-none stroke-indigo-500" stroke-width="1.5" stroke-dasharray="4 6" />
      <line v-for="m in located.markers" :key="`t-${m.place.key}`" :x1="m.x" :y1="m.y" :x2="m.trueX" :y2="m.trueY" class="stroke-slate-400" stroke-width="1" />
    </svg>

    <PlaceMarker
      v-for="m in located.markers" :key="m.place.key" class="!absolute" :style="{ left: `${m.x}px`, top: `${m.y}px` }"
      :place="m.place" :selected="selected === m.place.key" :max-avatars="narrow || view === 'ph' ? 2 : 4"
      @select-place="emit('select-place', $event)" @select-person="emit('select-person', $event)" @open-list="emit('open-list', $event)"
    />

    <button v-if="located.outside" type="button" class="absolute left-2 top-2 rounded-full bg-white px-3 py-1 text-xs font-medium text-indigo-700 shadow ring-1 ring-slate-200" @click="emit('show-country')">
      {{ located.outside }} {{ located.outside === 1 ? 'place' : 'places' }} beyond this view
    </button>
  </div>
  <p class="mt-1 text-right text-[10px] text-slate-400">Boundaries: NAMRIA, PSA, OCHA via geoBoundaries (CC BY 3.0 IGO)</p>
  </div>
</template>

<style scoped>
@media (prefers-reduced-motion: no-preference) {
  .flow { animation: flow 1.4s linear infinite; }
}
@keyframes flow { to { stroke-dashoffset: -20; } }
</style>
