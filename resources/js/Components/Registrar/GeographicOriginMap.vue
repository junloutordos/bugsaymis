<script setup>
import { ref, computed, onMounted, onUnmounted, watch } from 'vue'
import axios from 'axios'
import L from 'leaflet'
import 'leaflet/dist/leaflet.css'
import AppButton from '@/Components/AppButton.vue'
import { ArrowUturnLeftIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  geographic:   Object, // { provinces: [{code, name, count}], unmatched_count }
  schoolYearId: Number,
})

const mapEl = ref(null)
let map = null
let geoLayer = null

// Color buckets: 0 / 1-5 / 6-20 / 21-50 / 51+ students.
const BUCKETS = [
  { max: 0,        color: '#f1f5f9' },
  { max: 5,        color: '#c7d2fe' },
  { max: 20,       color: '#818cf8' },
  { max: 50,       color: '#4f46e5' },
  { max: Infinity, color: '#3730a3' },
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
  })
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
      onClick: () => {},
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

function renderLayer(geojson, { codeOf, nameOf, countOf, onClick }) {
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
    },
  }).addTo(map)

  map.fitBounds(geoLayer.getBounds())
}

onMounted(() => {
  map = L.map(mapEl.value, { scrollWheelZoom: false }).setView([12.8797, 121.7740], 6)
  L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
    attribution: '&copy; OpenStreetMap contributors',
  }).addTo(map)
  loadNationalLayer()
})

onUnmounted(() => { if (map) map.remove() })

watch(() => props.geographic, () => {
  if (viewMode.value === 'national') loadNationalLayer()
})
</script>

<template>
  <div>
    <div class="flex items-center justify-between mb-2 flex-wrap gap-2">
      <p class="text-sm text-slate-600">
        <span v-if="viewMode === 'province'">Showing cities/municipalities in <strong>{{ activeProvince?.name }}</strong></span>
        <span v-else>Showing all provinces nationwide</span>
        <span v-if="geographic?.unmatched_count" class="ml-2 text-xs text-amber-600">
          ({{ geographic.unmatched_count }} student address{{ geographic.unmatched_count === 1 ? '' : 'es' }} could not be matched to a province)
        </span>
      </p>
      <AppButton v-if="viewMode === 'province'" size="sm" variant="secondary" @click="backToNational">
        <ArrowUturnLeftIcon class="w-4 h-4" /> Back to National View
      </AppButton>
    </div>
    <div ref="mapEl" class="w-full h-96 rounded-lg overflow-hidden border border-slate-200"></div>
  </div>
</template>
