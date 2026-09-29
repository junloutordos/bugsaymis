<script setup>
import { ref, computed, onMounted, onBeforeUnmount, nextTick, watch } from 'vue'
import axios from 'axios'
import L from 'leaflet'
import 'leaflet/dist/leaflet.css'
import AppButton from '@/Components/AppButton.vue'
import AppIconButton from '@/Components/AppIconButton.vue'
import AppModal from '@/Components/AppModal.vue'
import {
  ArrowUturnLeftIcon, ArrowsPointingOutIcon, ArrowsPointingInIcon,
  GlobeAsiaAustraliaIcon, ExclamationTriangleIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
  geographic:   Object, // { provinces: [{code, name, count}], unmatched_count }
  schoolYearId: Number,
})

const mapEl = ref(null)
let map = null
let geoLayer = null

// Color buckets: 0 / 1-5 / 6-20 / 21-50 / 51+ students (blue scale).
const BUCKETS = [
  { max: 0,        color: '#f1f5f9' },
  { max: 5,        color: '#bfdbfe' },
  { max: 20,       color: '#60a5fa' },
  { max: 50,       color: '#2563eb' },
  { max: Infinity, color: '#1e40af' },
]

function colorFor(count) {
  return (BUCKETS.find(b => count <= b.max) ?? BUCKETS[BUCKETS.length - 1]).color
}

const provinceCounts = computed(() => {
  const counts = {}
  for (const p of props.geographic?.provinces ?? []) counts[p.code] = p.count
  return counts
})

const viewMode = ref('national') // 'national' | 'province'
const activeProvince = ref(null) // { code, name }
const loadingDrilldown = ref(false)

// ── Full-screen expand ──────────────────────────────────────────────────────

const isExpanded = ref(false)

function toggleExpand() {
  isExpanded.value = !isExpanded.value
  nextTick(() => map?.invalidateSize())
}

function onKeydown(e) {
  if (e.key === 'Escape' && isExpanded.value) toggleExpand()
}

onMounted(() => window.addEventListener('keydown', onKeydown))
onBeforeUnmount(() => window.removeEventListener('keydown', onKeydown))

// ── Camera: default to Mindanao (campus is PSHS-CRC, Caraga region) ────────

const MINDANAO_BOUNDS = [[4.3, 121.0], [10.3, 126.8]]
const PH_CENTER = [12.8797, 121.7740]
const PH_ZOOM = 6

const cameraScope = ref('mindanao') // 'mindanao' | 'national'

function focusMindanao() {
  map.fitBounds(MINDANAO_BOUNDS)
  cameraScope.value = 'mindanao'
}

function focusPhilippines() {
  map.setView(PH_CENTER, PH_ZOOM)
  cameraScope.value = 'national'
}

function toggleCamera() {
  cameraScope.value === 'mindanao' ? focusPhilippines() : focusMindanao()
}

// ── National / province layers ──────────────────────────────────────────────

async function loadNationalLayer() {
  const res = await fetch('/data/ph-boundaries/provinces.geojson')
  const geojson = await res.json()
  // Only features the fetch command matched to our psgc_provinces carry
  // `our_code` — features without it have no known PSGC counterpart and are
  // dropped rather than shown with a meaningless/undefined code.
  geojson.features = geojson.features.filter(f => f.properties.our_code)
  renderLayer(geojson, {
    codeOf:  f => f.properties.our_code,
    nameOf:  f => f.properties.adm2_en,
    countOf: code => provinceCounts.value[code] ?? 0,
    onClick: (code, name) => drillIntoProvince(code, name),
    fitBoundsAfter: false,
  })
  focusMindanao()
}

async function drillIntoProvince(code, name) {
  loadingDrilldown.value = true
  try {
    const [geoRes, countsRes] = await Promise.all([
      fetch(`/data/ph-boundaries/cities/${code}.geojson`),
      axios.get(route('registrar.analytics.geographic-cities', { provinceCode: code }), {
        params: { school_year_id: props.schoolYearId },
      }),
    ])
    const geojson = await geoRes.json()
    geojson.features = geojson.features.filter(f => f.properties.our_code)

    const cityCounts = {}
    for (const c of countsRes.data.cities) cityCounts[c.code] = c.count

    viewMode.value = 'province'
    activeProvince.value = { code, name }

    renderLayer(geojson, {
      codeOf:  f => f.properties.our_code,
      nameOf:  f => f.properties.adm3_en,
      countOf: c => cityCounts[c] ?? 0,
      onClick: (cityCode, cityName) => openCityModal(code, cityCode, cityName),
      onHover: (cityCode, cityName, count, layer) => previewCityStudents(code, cityCode, cityName, count, layer),
      fitBoundsAfter: true,
    })
  } finally {
    loadingDrilldown.value = false
  }
}

function backToNational() {
  viewMode.value = 'national'
  activeProvince.value = null
  loadNationalLayer()
}

function renderLayer(geojson, { codeOf, nameOf, countOf, onClick, onHover, fitBoundsAfter }) {
  if (geoLayer) map.removeLayer(geoLayer)

  if (geojson.features.length === 0) {
    geoLayer = null
    return
  }

  geoLayer = L.geoJSON(geojson, {
    style: (feature) => ({
      fillColor:   colorFor(countOf(codeOf(feature))),
      fillOpacity: 0.85,
      color:       '#ffffff',
      weight:      1,
    }),
    onEachFeature: (feature, layer) => {
      const code  = codeOf(feature)
      const name  = nameOf(feature)
      const count = countOf(code)
      layer.bindTooltip(`${name}: ${count} student${count === 1 ? '' : 's'}`, { sticky: true })
      layer.on('click', () => onClick(code, name))
      if (onHover) layer.on('mouseover', () => onHover(code, name, count, layer))
    },
  }).addTo(map)

  if (fitBoundsAfter) map.fitBounds(geoLayer.getBounds())
}

// ── Hover preview + click-through modal for a municipality/city ────────────

const studentCache = new Map() // `${provinceCode}:${cityCode}` -> Promise<students[]>

function fetchCityStudents(provinceCode, cityCode) {
  const key = `${provinceCode}:${cityCode}`
  if (!studentCache.has(key)) {
    studentCache.set(key, axios
      .get(route('registrar.analytics.geographic-students', { provinceCode, cityCode }), {
        params: { school_year_id: props.schoolYearId },
      })
      .then(res => res.data)
      .catch(() => []))
  }
  return studentCache.get(key)
}

function escapeHtml(text) {
  const div = document.createElement('div')
  div.textContent = text
  return div.innerHTML
}

async function previewCityStudents(provinceCode, cityCode, cityName, count, layer) {
  if (count === 0) return
  const students = await fetchCityStudents(provinceCode, cityCode)
  const preview = students.slice(0, 10)
    .map(s => `<div>${escapeHtml(s.name)} — Gr.${s.grade}${s.section ? ' ' + escapeHtml(s.section) : ''}</div>`)
    .join('')
  const more = students.length > 10
    ? `<div class="italic mt-1">and ${students.length - 10} more — click for full list</div>`
    : ''
  layer.setTooltipContent(
    `<strong>${escapeHtml(cityName)}</strong> (${count})<div class="mt-1 text-xs leading-relaxed">${preview}${more}</div>`
  )
}

const cityModal = ref({ show: false, loading: false, name: '', students: [] })

async function openCityModal(provinceCode, cityCode, cityName) {
  cityModal.value = { show: true, loading: true, name: cityName, students: [] }
  const students = await fetchCityStudents(provinceCode, cityCode)
  cityModal.value = { show: true, loading: false, name: cityName, students }
}

// ── Unidentifiable addresses (province and/or city text didn't resolve) ────

const unidentifiableModal = ref({ show: false, loading: false, students: [] })

async function openUnidentifiableModal() {
  unidentifiableModal.value = { show: true, loading: true, students: [] }
  try {
    const { data } = await axios.get(route('registrar.analytics.unidentifiable-addresses'), {
      params: { school_year_id: props.schoolYearId },
    })
    unidentifiableModal.value = { show: true, loading: false, students: data }
  } catch {
    unidentifiableModal.value = { show: true, loading: false, students: [] }
  }
}

onMounted(() => {
  map = L.map(mapEl.value, { scrollWheelZoom: false }).setView(PH_CENTER, PH_ZOOM)
  L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
    attribution: '&copy; OpenStreetMap contributors',
  }).addTo(map)
  loadNationalLayer()
})

onBeforeUnmount(() => { if (map) map.remove() })

watch(() => props.geographic, () => {
  if (viewMode.value === 'national') loadNationalLayer()
})
</script>

<template>
  <!--
    `isolate` is load-bearing: Leaflet sets its own internal z-index values up
    to 1000 (zoom controls) / 700 (popups) / 650 (tooltips) — see leaflet.css.
    Without a stacking context boundary here, those values compete directly
    against the AppModal instances below (teleported to <body>, z-50) in the
    same top-level stacking context, and Leaflet wins — the modal renders,
    just invisible behind the map. `isolate` traps all of that inside this
    wrapper so nothing here can ever paint above a sibling modal.
  -->
  <div
    class="bg-white isolate"
    :class="isExpanded ? 'fixed inset-3 z-30 flex flex-col rounded-2xl shadow-xl ring-1 ring-slate-200/70 p-4' : ''"
  >
    <div class="flex items-center justify-between mb-2 flex-wrap gap-2">
      <p class="text-sm text-slate-600">
        <span v-if="viewMode === 'province'">Showing cities/municipalities in <strong>{{ activeProvince?.name }}</strong></span>
        <span v-else>Showing all provinces nationwide</span>
        <span v-if="geographic?.unmatched_count" class="ml-2 text-xs text-amber-600">
          ({{ geographic.unmatched_count }} student address{{ geographic.unmatched_count === 1 ? '' : 'es' }} could not be matched to a province)
        </span>
      </p>
      <div class="flex items-center gap-1.5 shrink-0">
        <button type="button" @click="openUnidentifiableModal"
          class="inline-flex items-center gap-1 text-xs font-medium text-amber-700 hover:text-amber-800 hover:underline">
          <ExclamationTriangleIcon class="w-3.5 h-3.5" /> Unidentifiable Addresses
        </button>
        <AppButton v-if="viewMode === 'province'" size="sm" variant="secondary" @click="backToNational">
          <ArrowUturnLeftIcon class="w-4 h-4" /> Back to National View
        </AppButton>
        <AppIconButton size="sm" :label="cameraScope === 'mindanao' ? 'Show all Philippines' : 'Focus on Mindanao'" @click="toggleCamera">
          <GlobeAsiaAustraliaIcon class="w-4 h-4" />
        </AppIconButton>
        <AppIconButton size="sm" :label="isExpanded ? 'Collapse' : 'Expand'" @click="toggleExpand">
          <ArrowsPointingInIcon v-if="isExpanded" class="w-4 h-4" />
          <ArrowsPointingOutIcon v-else class="w-4 h-4" />
        </AppIconButton>
      </div>
    </div>
    <div ref="mapEl" class="w-full rounded-lg overflow-hidden border border-slate-200" :class="isExpanded ? 'flex-1' : 'h-96'"></div>
  </div>

  <!-- Backdrop when expanded (kept below AppModal's z-40/z-50 on purpose, so a
       modal opened while the map is fullscreen always stacks above it) -->
  <div v-if="isExpanded" class="fixed inset-0 bg-slate-900/40 z-20" @click="toggleExpand" />

  <!-- City students modal -->
  <AppModal
    :show="cityModal.show"
    :title="cityModal.name"
    :subtitle="`${cityModal.students.length} student${cityModal.students.length === 1 ? '' : 's'} from this municipality/city`"
    size="lg"
    @close="cityModal.show = false"
  >
    <div v-if="cityModal.loading" class="text-sm text-slate-500 py-6 text-center">Loading…</div>
    <table v-else class="w-full text-sm">
      <thead>
        <tr class="text-xs font-semibold text-slate-500 uppercase tracking-wide text-left border-b border-slate-100">
          <th class="py-2 pr-3">Name</th>
          <th class="py-2 pr-3">Grade</th>
          <th class="py-2 pr-3">Section</th>
          <th class="py-2">Address</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="(s, i) in cityModal.students" :key="i" class="border-b border-slate-50">
          <td class="py-1.5 pr-3">{{ s.name }}</td>
          <td class="py-1.5 pr-3">{{ s.grade }}</td>
          <td class="py-1.5 pr-3">{{ s.section ?? '—' }}</td>
          <td class="py-1.5 text-slate-500">{{ s.address || '—' }}</td>
        </tr>
      </tbody>
    </table>
  </AppModal>

  <!-- Unidentifiable addresses modal -->
  <AppModal
    :show="unidentifiableModal.show"
    title="Unidentifiable Addresses"
    :subtitle="`${unidentifiableModal.students.length} student${unidentifiableModal.students.length === 1 ? '' : 's'} whose address text couldn't be resolved to a city/municipality`"
    size="2xl"
    @close="unidentifiableModal.show = false"
  >
    <div v-if="unidentifiableModal.loading" class="text-sm text-slate-500 py-6 text-center">Loading…</div>
    <p v-else-if="!unidentifiableModal.students.length" class="text-sm text-slate-500 py-6 text-center">
      Every enrolled student's address matched a known city/municipality.
    </p>
    <table v-else class="w-full text-sm">
      <thead>
        <tr class="text-xs font-semibold text-slate-500 uppercase tracking-wide text-left border-b border-slate-100">
          <th class="py-2 pr-3">Name</th>
          <th class="py-2 pr-3">Grade</th>
          <th class="py-2 pr-3">Section</th>
          <th class="py-2 pr-3">Address</th>
          <th class="py-2 pr-3">Province (as entered)</th>
          <th class="py-2">Municipal/City (as entered)</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="(s, i) in unidentifiableModal.students" :key="i" class="border-b border-slate-50">
          <td class="py-1.5 pr-3">{{ s.name }}</td>
          <td class="py-1.5 pr-3">{{ s.grade }}</td>
          <td class="py-1.5 pr-3">{{ s.section ?? '—' }}</td>
          <td class="py-1.5 pr-3 text-slate-500">{{ s.address || '—' }}</td>
          <td class="py-1.5 pr-3 text-amber-700">{{ s.province_text || '—' }}</td>
          <td class="py-1.5 text-amber-700">{{ s.municipal_text || '—' }}</td>
        </tr>
      </tbody>
    </table>
  </AppModal>
</template>
