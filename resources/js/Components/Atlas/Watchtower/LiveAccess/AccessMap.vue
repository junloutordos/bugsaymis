<script setup>
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import L from 'leaflet'
import 'leaflet/dist/leaflet.css'
import { ArrowsPointingInIcon, ArrowsPointingOutIcon, MinusIcon, PlusIcon } from '@heroicons/vue/24/outline'
import boundaries from '@/data/ph-provinces.json'
import PlaceMarker from './PlaceMarker.vue'
import { spreadMarkers } from '@/Utils/liveAccessLayout'
import { countryName } from './format'
import { SERVERS, SEVERITY_COLOURS, arc, pointOfCountry } from '@/Utils/threats'
import { AREA_RADIUS_M, TILE_MIN_ZOOM, pointFor, provinceFill, zoomForPlace } from '@/Utils/liveAccessMap'

const props = defineProps({
  places: { type: Array, default: () => [] }, // already filtered; each has `shown`
  campus: { type: Object, default: null }, // { lat, lon } of the campus itself
  selected: { type: String, default: null },
  threats: { type: Object, default: null }, // the threat board while the Threats switch is on
})
const emit = defineEmits(['select-place', 'select-person', 'open-list'])

const el = ref(null)
const map = shallowRef(null)
const size = ref({ x: 640, y: 480 })
const tick = ref(0) // bumps on every map move, so marker positions are worked out again
const zoom = ref(8)
const zooming = ref(false)
const full = ref(false)
const view = ref('caraga') // the preset last chosen; null once the user moves the map
const tileError = ref(false)
let provinces = null
let areas = null
let danger = null // arcs and pulses of threat signals
let world = null // street tiles for the zoomed-out world, only while threats are shown
let observer = null

const caraga = { type: 'FeatureCollection', features: boundaries.features.filter((f) => f.properties.caraga) }
const still = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches

const goTo = (point, level) => (still() ? map.value.setView(point, level) : map.value.flyTo(point, level, { duration: 0.9 }))
function show(preset) {
  view.value = preset
  if (preset === 'world') {
    const sources = (props.threats?.countries ?? []).map((c) => pointOfCountry(c.country)).filter(Boolean)
    const bounds = L.latLngBounds([SERVERS, [8.97, 125.59], ...sources, ...(sources.length ? [] : [[50, 40], [-20, 140]])])
    return still() ? map.value.fitBounds(bounds, { padding: [48, 48] }) : map.value.flyToBounds(bounds, { padding: [48, 48], duration: 1.2 })
  }
  if (preset === 'campus') return goTo([props.campus.lat, props.campus.lon], zoomForPlace({ campus: true }))
  const bounds = L.geoJSON(preset === 'caraga' ? caraga : boundaries).getBounds()
  return still() ? map.value.fitBounds(bounds, { padding: [32, 32] }) : map.value.flyToBounds(bounds, { padding: [32, 32], duration: 0.9 })
}

function styleProvinces() {
  const fill = provinceFill(map.value.getZoom())
  provinces.eachLayer((layer) => {
    const home = layer.feature.properties.caraga
    layer.setStyle({ fillOpacity: fill, weight: home ? 1.2 : 0.8, opacity: 0.35 + 0.65 * fill })
  })
}

function drawAreas() {
  areas.clearLayers()
  for (const place of props.places) {
    if (place.campus) continue
    L.circle(pointFor(place, props.campus), { radius: AREA_RADIUS_M, className: 'approx-area', interactive: false }).addTo(areas)
  }
}

const pulse = (point, severity, label) => L.marker(point, {
  keyboard: false,
  icon: L.divIcon({ className: 'threat-pulse', iconSize: [14, 14], html: `<i style="--c:${SEVERITY_COLOURS[severity]}"></i>` }),
}).bindTooltip(label, { direction: 'top' })

function drawThreats() {
  danger.clearLayers()
  if (!props.threats) return
  const home = pointFor({ campus: true }, props.campus)
  for (const source of props.threats.countries) {
    const from = pointOfCountry(source.country)
    if (!from) continue
    L.polyline(arc(from, SERVERS), { color: SEVERITY_COLOURS[source.severity], weight: 1.5 + Math.min(3, Math.log10(source.count + 1)), className: 'threat-arc', interactive: false }).addTo(danger)
    pulse(from, source.severity, `${countryName(source.country)}: ${source.count} signals`).addTo(danger)
  }
  const campus = props.threats.events.filter((e) => e.campus && e.severity !== 'info')
  if (campus.length) pulse(home, 'warn', `Campus network: ${campus.length} to check`).addTo(danger)
  L.marker(SERVERS, { keyboard: false, icon: L.divIcon({ className: 'threat-servers', iconSize: [18, 18], html: '<i></i>' }) })
    .bindTooltip('Atlas servers (Singapore)', { direction: 'bottom' }).addTo(danger)
}

function showWorld(on) {
  if (on) {
    map.value.setMinZoom(0.5)
    world.addTo(map.value)
    show('world')
  } else {
    world.remove()
    map.value.setMinZoom(4.5)
    show('caraga')
  }
}

onMounted(() => {
  const m = L.map(el.value, { zoomControl: false, scrollWheelZoom: false, zoomSnap: 0.25, zoomDelta: 1, minZoom: 4.5, maxZoom: 18, worldCopyJump: false })
  map.value = m
  m.fitBounds(L.geoJSON(caraga).getBounds(), { padding: [32, 32] })
  m.attributionControl.setPrefix(false)
  L.control.scale({ imperial: false, position: 'bottomleft' }).addTo(m)

  L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
    minZoom: TILE_MIN_ZOOM,
    maxZoom: 19,
    attribution: '© <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a> contributors · Boundaries: NAMRIA, PSA, OCHA via geoBoundaries (CC BY 3.0 IGO)',
  }).on('tileerror', () => { tileError.value = true }).on('tileload', () => { tileError.value = false }).addTo(m)

  // Their own pane: above the street tiles, below the area circles.
  m.createPane('provinces').style.zIndex = 300
  provinces = L.geoJSON(boundaries, {
    pane: 'provinces',
    interactive: false,
    // Leaflet reads className only when the shape is made.
    style: (f) => ({ className: f.properties.caraga ? 'province province-home' : 'province' }),
  }).addTo(m)
  areas = L.layerGroup().addTo(m)
  danger = L.layerGroup().addTo(m)
  world = L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { minZoom: 0, noWrap: false, maxZoom: TILE_MIN_ZOOM - 0.01 })
  styleProvinces()
  drawAreas()

  const moved = () => { tick.value++; zoom.value = m.getZoom() }
  m.on('move zoom viewreset resize', moved)
  m.on('zoomanim', () => { zooming.value = true }) // markers hide for the CSS zoom, then land in place
  m.on('zoomend', () => { zooming.value = false; styleProvinces(); moved() })
  m.on('dragstart', () => { view.value = null })
  // The wheel scrolls the page until the map is clicked.
  m.on('click focus', () => m.scrollWheelZoom.enable())
  m.on('mouseout blur', () => m.scrollWheelZoom.disable())

  observer = new ResizeObserver(() => { m.invalidateSize(); size.value = m.getSize(); moved() })
  observer.observe(el.value)
  size.value = m.getSize()
  moved()
  if (props.threats) showWorld(true)
  drawThreats()
})

const escape = (event) => { if (event.key === 'Escape') full.value = false }
watch(full, (on) => window[on ? 'addEventListener' : 'removeEventListener']('keydown', escape))

onBeforeUnmount(() => {
  observer?.disconnect()
  window.removeEventListener('keydown', escape)
  map.value?.remove()
})

// Refreshes redraw what is on the map but never move it.
watch(() => [props.places, props.campus], () => map.value && drawAreas())
watch(() => props.threats, (now, before) => {
  if (!map.value) return
  if (!!now !== !!before) showWorld(!!now)
  drawThreats() // a refresh redraws the arcs and leaves the view alone
})
watch(() => props.selected, (key) => {
  const place = props.places.find((p) => p.key === key)
  if (place && map.value) {
    view.value = null
    goTo(pointFor(place, props.campus), zoomForPlace(place))
  }
})

const narrow = computed(() => size.value.x < 520)
const located = computed(() => {
  tick.value // eslint-disable-line no-unused-expressions
  // On a world map Caraga is a few pixels: spreading markers apart would put people in other countries.
  if (!map.value || zoom.value < 5.5) return { markers: [], outside: 0 }
  const points = props.places.map((place) => {
    const { x, y } = map.value.latLngToContainerPoint(pointFor(place, props.campus))
    return { place, x, y }
  })
  const inside = points.filter((p) => p.x > 0 && p.x < size.value.x && p.y > 0 && p.y < size.value.y)
  inside.sort((a, b) => Number(b.place.campus) - Number(a.place.campus))
  const spread = spreadMarkers(inside, narrow.value ? 100 : 130)
  return {
    markers: inside.map((p, i) => ({ place: p.place, x: spread[i].x, y: spread[i].y, trueX: p.x, trueY: p.y })),
    outside: points.length - inside.length,
  }
})
const together = computed(() => {
  tick.value // eslint-disable-line no-unused-expressions
  if (!map.value || zoom.value >= 5.5 || !props.places.length) return null
  const { x, y } = map.value.latLngToContainerPoint(pointFor({ campus: true }, props.campus))
  return { x, y, people: props.places.reduce((sum, p) => sum + p.shown, 0) }
})
const lines = computed(() => {
  const hub = located.value.markers.find((m) => m.place.campus)
  if (!hub || zoom.value >= 10.5) return []
  return located.value.markers.filter((m) => !m.place.campus).map((m) => {
    const mx = (m.x + hub.x) / 2
    const my = (m.y + hub.y) / 2 - Math.hypot(m.x - hub.x, m.y - hub.y) * 0.18
    return { key: m.place.key, d: `M ${m.x} ${m.y} Q ${mx} ${my} ${hub.x} ${hub.y}` }
  })
})

const step = (by) => { view.value = null; map.value.setZoom(map.value.getZoom() + by) }
</script>

<template>
  <Teleport to="body" :disabled="!full">
    <div class="isolate overflow-hidden" :class="full ? 'fixed inset-0 z-[9000] bg-white p-2' : 'relative rounded-xl ring-1 ring-slate-200'">
      <div class="relative" :class="full ? 'h-full overflow-hidden rounded-xl' : 'h-[26rem] sm:h-[32rem] xl:h-[38rem]'">
        <!-- Leaflet owns this element's classes: never bind :class on it. -->
        <div ref="el" class="access-map absolute inset-0" role="region" aria-label="Map of where Atlas is being used" />

        <div v-show="!zooming" class="pointer-events-none absolute inset-0 z-[650] overflow-hidden">
          <svg class="absolute inset-0 h-full w-full">
            <path v-for="l in lines" :key="l.key" :d="l.d" class="flow fill-none stroke-indigo-500" stroke-width="1.5" stroke-dasharray="4 6" />
            <line v-for="m in located.markers" :key="`t-${m.place.key}`" :x1="m.x" :y1="m.y" :x2="m.trueX" :y2="m.trueY" class="stroke-slate-400" stroke-width="1" />
          </svg>
          <button v-if="together" type="button" class="pointer-events-auto absolute flex -translate-x-1/2 items-center gap-1 whitespace-nowrap rounded-full bg-indigo-600 px-2.5 py-1 text-[11px] font-semibold text-white shadow-lg" :style="{ left: `${together.x}px`, top: `${together.y - 30}px` }" @click="show('caraga')">
            {{ together.people }} on Atlas
          </button>
          <PlaceMarker
            v-for="m in located.markers" :key="m.place.key" class="pointer-events-auto !absolute" :style="{ left: `${m.x}px`, top: `${m.y}px` }"
            :place="m.place" :selected="selected === m.place.key" :max-avatars="narrow || zoom < 8 ? 2 : 4"
            @select-place="emit('select-place', $event)" @select-person="emit('select-person', $event)" @open-list="emit('open-list', $event)"
          />
        </div>

        <div class="absolute left-3 top-3 z-[700] flex flex-col overflow-hidden rounded-lg bg-white/95 shadow-md ring-1 ring-slate-200 backdrop-blur">
          <button type="button" class="flex h-9 w-9 items-center justify-center text-slate-700 hover:bg-indigo-50" aria-label="Zoom in" @click="step(1)"><PlusIcon class="h-4 w-4" /></button>
          <button type="button" class="flex h-9 w-9 items-center justify-center border-t border-slate-200 text-slate-700 hover:bg-indigo-50" aria-label="Zoom out" @click="step(-1)"><MinusIcon class="h-4 w-4" /></button>
        </div>

        <div class="absolute right-3 top-3 z-[700] flex items-center gap-2">
          <div class="flex rounded-lg bg-white/95 p-0.5 text-xs font-medium shadow-md ring-1 ring-slate-200 backdrop-blur">
            <button v-for="v in [['campus', 'Campus'], ['caraga', 'Caraga'], ['ph', narrow && threats ? 'PH' : 'Philippines'], ...(threats ? [['world', 'World']] : [])]" :key="v[0]" type="button" class="rounded-md px-2.5 py-1.5" :class="view === v[0] ? 'bg-indigo-600 text-white' : 'text-slate-600 hover:text-slate-900'" :aria-pressed="view === v[0]" @click="show(v[0])">{{ v[1] }}</button>
          </div>
          <button type="button" class="flex h-9 w-9 items-center justify-center rounded-lg bg-white/95 text-slate-700 shadow-md ring-1 ring-slate-200 backdrop-blur hover:bg-indigo-50" :aria-label="full ? 'Leave full screen' : 'Full screen'" @click="full = !full">
            <component :is="full ? ArrowsPointingInIcon : ArrowsPointingOutIcon" class="h-4 w-4" />
          </button>
        </div>

        <div class="pointer-events-none absolute inset-x-0 top-14 z-[700] flex flex-col items-center gap-1">
          <button v-if="located.outside" type="button" class="pointer-events-auto rounded-full bg-white px-3 py-1 text-xs font-medium text-indigo-700 shadow ring-1 ring-slate-200" @click="show('ph')">
            {{ located.outside }} {{ located.outside === 1 ? 'place' : 'places' }} beyond this view
          </button>
          <p v-if="tileError && zoom >= TILE_MIN_ZOOM" class="rounded-full bg-warning-50 px-3 py-1 text-xs text-warning-700 shadow">Street map could not load.</p>
        </div>

        <div class="absolute inset-0 z-[800] pointer-events-none [&>*]:pointer-events-auto [&>p]:pointer-events-none"><slot /></div>
      </div>
    </div>
  </Teleport>
</template>

<style scoped>
@media (prefers-reduced-motion: no-preference) {
  .flow { animation: flow 1.4s linear infinite; }
}
@keyframes flow { to { stroke-dashoffset: -20; } }

.access-map { background: #f8fafc; font-family: inherit; }
/* Streets in one Atlas-blue tint: OpenStreetMap's own purple borders and ferry lines go with the colour,
   and the markers stay the loudest thing on the map. Colours below are the brand scale (tailwind.config.js). */
.access-map :deep(.leaflet-tile-pane) { filter: grayscale(1) sepia(0.25) saturate(1.6) hue-rotate(170deg) brightness(1.03); }
.access-map :deep(.province) { fill: #e2e8f0; stroke: #cbd5e1; }
.access-map :deep(.province-home) { fill: #D9EEFF; stroke: #3FA8F6; }
.access-map :deep(.approx-area) { fill: #0088F0; fill-opacity: 0.1; stroke: #0068D6; stroke-opacity: 0.6; stroke-width: 1.5; stroke-dasharray: 5 5; }
.access-map :deep(.leaflet-control-attribution) { font-size: 10px; }
.access-map :deep(.threat-arc) { fill: none; stroke-dasharray: 8 10; stroke-linecap: round; }
.access-map :deep(.threat-pulse i), .access-map :deep(.threat-servers i) { display: block; height: 100%; border-radius: 9999px; border: 2px solid #FFFFFF; }
.access-map :deep(.threat-pulse i) { background: var(--c); }
.access-map :deep(.threat-servers i) { background: #0A2A5E; border-radius: 5px; }
@media (prefers-reduced-motion: no-preference) {
  .access-map :deep(.threat-arc) { animation: threat-flow 1.2s linear infinite; }
  .access-map :deep(.threat-pulse i) { animation: threat-ring 1.6s ease-out infinite; }
}
@keyframes threat-flow { to { stroke-dashoffset: -36; } }
@keyframes threat-ring { from { box-shadow: 0 0 0 0 var(--c); } to { box-shadow: 0 0 0 16px transparent; } }
/* On a phone the credit line takes the whole bottom edge. */
@media (max-width: 639px) {
  .access-map :deep(.leaflet-control-scale) { display: none; }
}
</style>

<style>
.dark .access-map { background: #131416; }
.dark .access-map .leaflet-tile-pane { filter: grayscale(1) invert(1) sepia(0.35) saturate(1.8) hue-rotate(170deg) brightness(0.9) contrast(0.9); }
.dark .access-map .province { fill: #303338; stroke: #44474E; }
.dark .access-map .province-home { fill: #0A2A5E; stroke: #0088F0; }
.dark .access-map .leaflet-control-attribution,
.dark .access-map .leaflet-control-scale-line { background: rgba(19, 20, 22, 0.8); color: #D2D5DA; }
.dark .access-map .leaflet-control-attribution a { color: #84C8FB; }
</style>
