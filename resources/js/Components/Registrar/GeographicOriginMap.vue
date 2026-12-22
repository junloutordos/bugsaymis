<script setup>
import SkeletonRows from '@/Components/SkeletonRows.vue'
import { ref, computed, onMounted, onBeforeUnmount, nextTick, watch } from 'vue'
import axios from 'axios'
import L from 'leaflet'
import 'leaflet/dist/leaflet.css'
import AppButton from '@/Components/AppButton.vue'
import AppIconButton from '@/Components/AppIconButton.vue'
import AppModal from '@/Components/AppModal.vue'
import {
  ArrowUturnLeftIcon, ArrowsPointingOutIcon, ArrowsPointingInIcon,
  GlobeAsiaAustraliaIcon, ExclamationTriangleIcon, PrinterIcon, MagnifyingGlassIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
  geographic:   Object, // { provinces: [{code, name, count}], unmatched_count }
  schoolYearId: Number,
})

const mapEl = ref(null)
let map = null
let geoLayer = null
let markerLayer = null // cities with no boundary polygon (see MISSING_BOUNDARY_CENTROIDS)

// Color buckets: 0 / 1-2 / 3-10 / 11-30 / 31+ students. Most municipalities
// in a given province have single-digit counts, so the old 1-5 bucket (a
// pale near-white blue) was visually indistinguishable from the 0 bucket —
// a province with several non-zero cities looked like it "only" had the one
// city with a large count. The 1-2 bucket is now a clearly-colored shade so
// any non-zero city reads as visibly different.
//
// Two scales share the same thresholds/zero-color: blue for Caraga (the
// campus's own region — PSHS-CRC), yellow/amber for every other province,
// so the national view reads "home region vs. everywhere else" at a glance.
const BLUE_BUCKETS = [
  { max: 0,        color: '#f1f5f9' },
  { max: 2,        color: '#93c5fd' },
  { max: 10,       color: '#60a5fa' },
  { max: 30,       color: '#2563eb' },
  { max: Infinity, color: '#1e40af' },
]
const YELLOW_BUCKETS = [
  { max: 0,        color: '#f1f5f9' },
  { max: 2,        color: '#fde68a' },
  { max: 10,       color: '#fbbf24' },
  { max: 30,       color: '#d97706' },
  { max: Infinity, color: '#92400e' },
]

// The 5 Caraga Region provinces (region_code 160000000 in psgc_provinces),
// by their PSGC code as carried on each province feature's `our_code`.
const CARAGA_PROVINCE_CODES = new Set([
  '160200000', // Agusan del Norte
  '160300000', // Agusan del Sur
  '166700000', // Surigao del Norte
  '166800000', // Surigao del Sur
  '168500000', // Dinagat Islands
])

function colorFor(count, provinceCode = null) {
  const buckets = (provinceCode !== null && !CARAGA_PROVINCE_CODES.has(provinceCode))
    ? YELLOW_BUCKETS
    : BLUE_BUCKETS
  return (buckets.find(b => count <= b.max) ?? buckets[buckets.length - 1]).color
}

// The free boundary dataset (faeldon/philippines-json-maps) has no polygon
// at all for several independent Highly Urbanized Cities — they're
// administratively separate from their geographic province, and this
// dataset's province-grouped municipality files simply omit them (verified:
// missing from Agusan del Norte, Iloilo, Negros Occidental, South Cotabato,
// Misamis Oriental's files; component cities like Cabadbaran/Digos/Silay are
// unaffected). A matched city with real counts but no polygon gets a marker
// at its approximate centroid instead of silently disappearing from the map.
const MISSING_BOUNDARY_CENTROIDS = {
  '160202000': [8.9475, 125.5406],   // City of Butuan
  '063022000': [10.7202, 122.5621],  // City of Iloilo
  '064501000': [10.6713, 122.9511],  // City of Bacolod
  '126303000': [6.1164, 125.1716],   // City of General Santos
  '104305000': [8.4822, 124.6472],   // City of Cagayan De Oro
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
  if (markerLayer) { map.removeLayer(markerLayer); markerLayer = null }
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
    shadeByRegion: true, // national view: blue = Caraga, yellow = everywhere else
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

    // Any matched city with a known centroid but no polygon in the geojson
    // (independent HUCs the free boundary dataset omits — see
    // MISSING_BOUNDARY_CENTROIDS) still needs to be visible on the map.
    const codesWithPolygons = new Set(geojson.features.map(f => f.properties.our_code))
    renderMissingBoundaryMarkers(countsRes.data.cities, codesWithPolygons, code)
  } finally {
    loadingDrilldown.value = false
  }
}

function renderMissingBoundaryMarkers(cities, codesWithPolygons, provinceCode) {
  if (markerLayer) map.removeLayer(markerLayer)
  markerLayer = L.layerGroup()

  for (const city of cities) {
    if (codesWithPolygons.has(city.code)) continue
    const centroid = MISSING_BOUNDARY_CENTROIDS[city.code]
    if (!centroid) continue // unknown gap — nothing we can place on the map for it

    const marker = L.circleMarker(centroid, {
      radius:      10,
      fillColor:   colorFor(city.count),
      fillOpacity: 0.9,
      color:       '#ffffff',
      weight:      2,
    })
    marker.bindTooltip(`${city.name}: ${city.count} student${city.count === 1 ? '' : 's'} (no boundary data)`, { sticky: true })
    marker.on('click', () => openCityModal(provinceCode, city.code, city.name))
    marker.on('mouseover', () => previewCityStudents(provinceCode, city.code, city.name, city.count, marker))
    markerLayer.addLayer(marker)
  }

  markerLayer.addTo(map)
}

function backToNational() {
  viewMode.value = 'national'
  activeProvince.value = null
  loadNationalLayer()
}

function renderLayer(geojson, { codeOf, nameOf, countOf, onClick, onHover, fitBoundsAfter, shadeByRegion = false }) {
  if (geoLayer) map.removeLayer(geoLayer)

  if (geojson.features.length === 0) {
    geoLayer = null
    return
  }

  geoLayer = L.geoJSON(geojson, {
    style: (feature) => {
      const code = codeOf(feature)
      return {
        fillColor:   colorFor(countOf(code), shadeByRegion ? code : null),
        fillOpacity: 0.85,
        color:       '#ffffff',
        weight:      1,
      }
    },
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
  fetchCaragaBreakdown()
})

onBeforeUnmount(() => { if (map) map.remove() })

watch(() => props.geographic, () => {
  if (viewMode.value === 'national') loadNationalLayer()
})

// ── Caraga region overlay (PSHS-CRC's home region, always visible) ─────────

const caragaBreakdown = ref({ caraga: [], other: [] })

async function fetchCaragaBreakdown() {
  try {
    const { data } = await axios.get(route('registrar.analytics.caraga-breakdown'), {
      params: { school_year_id: props.schoolYearId },
    })
    caragaBreakdown.value = data
  } catch {
    caragaBreakdown.value = { caraga: [], other: [] }
  }
}

watch(() => props.schoolYearId, fetchCaragaBreakdown)

// Client-side filter — data's already loaded, no need to round-trip the server.
// A province name match keeps all its cities; otherwise only its matching cities.
const overlaySearch = ref('')

function filterProvinces(provinces, query) {
  const q = query.trim().toLowerCase()
  if (!q) return provinces
  return provinces
    .map(p => {
      const provinceMatches = p.name.toLowerCase().includes(q)
      const cities = provinceMatches ? p.cities : p.cities.filter(c => c.name.toLowerCase().includes(q))
      return (provinceMatches || cities.length) ? { ...p, cities } : null
    })
    .filter(Boolean)
}

const filteredCaraga = computed(() => filterProvinces(caragaBreakdown.value.caraga, overlaySearch.value))
const filteredOther = computed(() => filterProvinces(caragaBreakdown.value.other, overlaySearch.value))

const printBreakdownUrl = computed(() => route('registrar.analytics.geographic-print', {
  school_year_id: props.schoolYearId,
}))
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

    Fullscreen z-index is z-[45]: AdminLayout's sidebar is `z-40` (sticky on
    desktop), so z-30 here let it paint over the map's left edge. z-45 clears
    the sidebar while staying below AppModal's z-50, so a modal opened while
    the map is fullscreen still wins.
  -->
  <div
    class="bg-white isolate"
    :class="isExpanded ? 'fixed inset-3 z-[45] flex flex-col rounded-xl shadow-xl ring-1 ring-slate-200/70 p-4' : ''"
  >
    <div class="flex items-center justify-between mb-2 flex-wrap gap-2">
      <p class="text-sm text-slate-600">
        <span v-if="viewMode === 'province'">Showing cities/municipalities in <strong>{{ activeProvince?.name }}</strong></span>
        <span v-else>Showing all provinces nationwide</span>
        <button
          v-if="geographic?.unmatched_count"
          type="button"
          @click="openUnidentifiableModal"
          class="ml-2 text-xs text-amber-600 hover:text-amber-800 hover:underline"
        >
          ({{ geographic.unmatched_count }} student address{{ geographic.unmatched_count === 1 ? '' : 'es' }} could not be matched to a province)
        </button>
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
    <!--
      Leaflet adds its own classes (`leaflet-container`, `leaflet-touch`, …)
      directly to the element it's initialized on via classList — imperative
      DOM mutations Vue doesn't know about. If Vue's reactive `:class` lived
      on that same element, every re-render would overwrite `className`
      wholesale and wipe those out. That's exactly what broke fullscreen: it
      stripped `leaflet-container`, which silently defeats leaflet.css's
      `.leaflet-container .leaflet-tile { max-width: none !important }` rule
      — Tailwind's Preflight `img { max-width: 100% }` took over instead, and
      every tile image collapsed to 0 width (confirmed live: tiles loaded
      200 OK, rendered at computed width:0). Fix: reactive sizing classes go
      on this wrapper; the ref="mapEl" node Leaflet owns keeps a static class
      that never changes, so Vue never touches its className after mount.
    -->
    <div class="relative rounded-lg overflow-hidden border border-slate-200" :class="isExpanded ? 'flex-1' : 'h-96'">
      <div ref="mapEl" class="w-full h-full"></div>

      <!--
        Caraga region overlay: always-visible glass card, PSHS-CRC's home
        region. z-[1000] because it shares this `isolate`-trapped stacking
        context with Leaflet's own internal panes (zoom control tops out at
        z-index 1000 — see leaflet.css), so it needs to clear that to stay on
        top of the map itself. Height is proportional to width (aspect-[3/4])
        rather than stretching to fill the whole map — capped at the map's
        own height so it never overflows a short viewport. Header (title,
        print, search) is a sticky flex item so it stays visible while the
        list below it scrolls.
      -->
      <div
        v-if="caragaBreakdown.caraga.length || caragaBreakdown.other.length"
        class="absolute top-2 right-2 w-64 aspect-[3/4] max-h-[calc(100%-1rem)] flex flex-col overflow-hidden rounded-xl bg-white/70 backdrop-blur-md ring-1 ring-white/60 shadow-lg z-[1000]"
      >
        <div class="shrink-0 p-3 pb-2 border-b border-slate-300/40">
          <div class="flex items-center justify-between mb-2">
            <p class="text-xs font-semibold text-slate-700 uppercase tracking-wide">Caraga Region</p>
            <a :href="printBreakdownUrl" target="_blank"
              class="text-slate-500 hover:text-slate-700" title="Print this list">
              <PrinterIcon class="w-4 h-4" />
            </a>
          </div>
          <div class="relative">
            <MagnifyingGlassIcon class="w-3.5 h-3.5 text-slate-400 absolute left-2 top-1/2 -translate-y-1/2 pointer-events-none" />
            <input
              v-model="overlaySearch"
              type="text"
              placeholder="Search province or city…"
              class="w-full pl-7 pr-2 py-1 text-xs rounded-lg border border-slate-200 bg-white/80 focus:outline-none focus:ring-2 focus:ring-indigo-500"
            />
          </div>
        </div>

        <div class="overflow-y-auto p-3 pt-2 flex-1">
          <p v-if="!filteredCaraga.length && !filteredOther.length" class="text-xs text-slate-400 italic text-center py-4">
            No matches for "{{ overlaySearch }}"
          </p>

          <div v-for="province in filteredCaraga" :key="province.code" class="mb-3 last:mb-0">
            <p class="text-xs font-semibold text-slate-800 flex items-center justify-between">
              <span>{{ province.name }}</span>
              <span class="text-slate-500 font-normal">{{ province.total }}</span>
            </p>
            <ul class="mt-1 space-y-0.5">
              <li v-for="city in province.cities" :key="city.code" class="flex items-center justify-between text-xs text-slate-600">
                <span class="truncate">{{ city.name }}</span>
                <span class="text-slate-500 shrink-0 ml-2">{{ city.count }}</span>
              </li>
              <li v-if="!province.cities.length && !province.unidentified_count" class="text-xs text-slate-400 italic">No matched cities</li>
              <li v-if="province.unidentified_count" class="flex items-center justify-between text-xs text-amber-700">
                <span class="truncate">Unidentified city</span>
                <span class="shrink-0 ml-2">{{ province.unidentified_count }}</span>
              </li>
            </ul>
          </div>

          <!-- Outside Caraga: only provinces/cities with at least one matched
               student — listing every zero-count municipality nationwide would
               be ~1,600 rows of noise with no local-recruitment purpose here. -->
          <template v-if="filteredOther.length">
            <p class="text-xs font-semibold text-slate-700 uppercase tracking-wide mt-4 mb-2 pt-3 border-t border-slate-300/50">
              Other Provinces
            </p>
            <div v-for="province in filteredOther" :key="province.code" class="mb-3 last:mb-0">
              <p class="text-xs font-semibold text-slate-800 flex items-center justify-between">
                <span>{{ province.name }}</span>
                <span class="text-slate-500 font-normal">{{ province.total }}</span>
              </p>
              <ul class="mt-1 space-y-0.5">
                <li v-for="city in province.cities" :key="city.code" class="flex items-center justify-between text-xs text-slate-600">
                  <span class="truncate">{{ city.name }}</span>
                  <span class="text-slate-500 shrink-0 ml-2">{{ city.count }}</span>
                </li>
                <li v-if="province.unidentified_count" class="flex items-center justify-between text-xs text-amber-700">
                  <span class="truncate">Unidentified city</span>
                  <span class="shrink-0 ml-2">{{ province.unidentified_count }}</span>
                </li>
              </ul>
            </div>
          </template>
        </div>
      </div>
    </div>
  </div>

  <!-- Backdrop when expanded: z-[44] clears the sidebar's z-40 (so it dims
       too, not just the page content) while staying below both the map
       itself (z-[45]) and AppModal's z-50, so a modal opened while the map
       is fullscreen always stacks above it. -->
  <div v-if="isExpanded" class="fixed inset-0 bg-slate-900/40 z-[44]" @click="toggleExpand" />

  <!-- City students modal -->
  <AppModal
    :show="cityModal.show"
    :title="cityModal.name"
    :subtitle="`${cityModal.students.length} student${cityModal.students.length === 1 ? '' : 's'} from this municipality/city`"
    size="lg"
    @close="cityModal.show = false"
  >
    <SkeletonRows v-if="cityModal.loading" :rows="4" height="h-8" class="py-2" />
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
    <SkeletonRows v-if="unidentifiableModal.loading" :rows="4" height="h-8" class="py-2" />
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
