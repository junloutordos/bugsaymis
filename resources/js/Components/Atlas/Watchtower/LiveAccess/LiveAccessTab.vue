<script setup>
import SkeletonRows from '@/Components/SkeletonRows.vue'
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { AcademicCapIcon, ComputerDesktopIcon, GlobeAsiaAustraliaIcon, InformationCircleIcon, MapPinIcon, SignalIcon, ShieldExclamationIcon } from '@heroicons/vue/24/outline'
import AppCard from '@/Components/AppCard.vue'
import WatchStatTile from '@/Components/Atlas/WatchStatTile.vue'
import AccessMap from './AccessMap.vue'
import Breakdowns from './Breakdowns.vue'
import CloudFlow from './CloudFlow.vue'
import ThreatPanel from './ThreatPanel.vue'
import LiveFeed from './LiveFeed.vue'
import PersonCard from './PersonCard.vue'
import ReplayTimeline from './ReplayTimeline.vue'
import { countryName } from './format'
import { useWatchData } from '@/Composables/useWatchData'
import { filterFeed, filterPlaces } from '@/Utils/liveAccessLayout'

const props = defineProps({ canThreats: { type: Boolean, default: false }, active: { type: Boolean, default: true } })

// Threat signals are read only while the switch is on.
const threatsOn = ref(false)
const board = ref(null)
const boardError = ref(null)
let boardTimer = null
async function readThreats() {
  try {
    board.value = (await window.axios.get(route('atlas.watchtower.threats'))).data
    boardError.value = null
  } catch (e) {
    boardError.value = 'Threat signals could not be loaded.'
  }
}
function toggleThreats() {
  threatsOn.value = !threatsOn.value
  clearInterval(boardTimer)
  if (!threatsOn.value) return
  readThreats()
  boardTimer = setInterval(() => { if (!document.hidden && props.active) readThreats() }, 30000)
}
onBeforeUnmount(() => clearInterval(boardTimer))
const threats = computed(() => (threatsOn.value && !replay.value ? board.value : null))

const { data, loading, error, refresh } = useWatchData(() => route('atlas.watchtower.live-access'), () => ({}), { every: 15000, enabled: () => props.active })
// Polling pauses while another tab is showing: catch up as soon as this one is opened again.
watch(() => props.active, (on) => { if (on) { refresh(); if (threatsOn.value) readThreats() } })

const mode = ref('map') // map | flow
const placeKey = ref(null)
const device = ref(null)
const moduleName = ref(null)
const picked = ref(null) // { personId, placeKey } — ids, so the card follows each refresh
const showNote = ref(false)

const replay = ref(null) // the hour being replayed, or null for live
const showHour = (hour) => { replay.value = hour; picked.value = null; device.value = null; moduleName.value = null }

// The flow is live only: leaving the map ends a replay.
const setMode = (value) => { mode.value = value; if (value === 'flow') { replay.value = null; picked.value = null } }

const counts = computed(() => data.value?.counts ?? null)
// History is counts only: no avatars, and no device or module to filter by.
const places = computed(() => (replay.value
  ? filterPlaces(replay.value.places.map((p) => ({ ...p, approximate: !p.campus, people: [] })), {})
  : filterPlaces(data.value?.places ?? [], { device: device.value, module: moduleName.value })))
const cardPlace = computed(() => places.value.find((p) => p.key === picked.value?.placeKey) ?? null)
const cardPerson = computed(() => cardPlace.value?.people.find((p) => p.id === picked.value?.personId) ?? null)
const listed = computed(() => (placeKey.value ? places.value.filter((p) => p.key === placeKey.value) : places.value))
const filtered = computed(() => placeKey.value || device.value || moduleName.value)

const togglePlace = (key) => { placeKey.value = placeKey.value === key ? null : key }
const selectPerson = ({ person, place }) => { picked.value = { personId: person.id, placeKey: place.key } }
const openList = (place) => { picked.value = { personId: null, placeKey: place.key } }
const clear = () => { placeKey.value = null; device.value = null; moduleName.value = null }

// One of device or module at a time: the server has no counts for the two together.
const setDevice = (value) => { device.value = value; if (value) moduleName.value = null }
const setModule = (value) => { moduleName.value = value; if (value) device.value = null }

const feed = computed(() => filterFeed(data.value?.feed ?? [], { placeKey: placeKey.value, device: device.value, module: moduleName.value }))
// With a place picked, devices and modules are that place's; OS and browser are only known overall.
const breakdown = computed(() => {
  const place = placeKey.value ? places.value.find((p) => p.key === placeKey.value) : null
  return place ? { ...data.value.breakdown, devices: place.devices, modules: place.modules } : data.value?.breakdown
})
</script>

<template>
  <div class="space-y-4">
    <div v-if="error" class="rounded-lg border border-warning-100 bg-warning-50 px-4 py-3 text-sm text-warning-700">{{ error }}</div>
    <div v-else-if="data && !data.available" class="rounded-lg border border-warning-100 bg-warning-50 px-4 py-3 text-sm text-warning-700">
      Live data is unavailable right now. This does not mean nobody is on Atlas.
    </div>
    <SkeletonRows v-if="!data && loading" :rows="4" height="h-16" />

    <template v-if="!error && data?.available">
      <p v-if="replay" class="rounded-lg bg-indigo-50 px-4 py-2 text-xs font-medium text-indigo-700">Replaying history on the map. The faded figures, lists and breakdowns are still live.</p>
      <div class="grid grid-cols-2 gap-3 lg:grid-cols-5" :class="replay ? 'opacity-40' : ''">
        <WatchStatTile label="Online now" :icon="SignalIcon" :value="counts.online" caption="active in 5 min" tone="good" />
        <WatchStatTile label="On campus network" :icon="AcademicCapIcon" :value="counts.campus" />
        <WatchStatTile label="Elsewhere" :icon="GlobeAsiaAustraliaIcon" :value="counts.elsewhere" caption="not on campus network" />
        <WatchStatTile label="Devices" :icon="ComputerDesktopIcon" :value="counts.devices" />
        <WatchStatTile label="Places" :icon="MapPinIcon" :value="counts.places" />
      </div>

      <ThreatPanel v-if="threatsOn" :board="board" :error="boardError" />

      <div class="grid grid-cols-1 gap-4 xl:grid-cols-4">
        <div class="space-y-4 xl:col-span-3">
          <AppCard :title="mode === 'map' ? 'Where Atlas is being used' : 'Traffic to the cloud'" :subtitle="mode === 'map' ? 'Updates every 15 seconds' : 'From your users to the servers in Singapore'" padding="sm">
            <template #header>
              <div class="flex flex-wrap items-center justify-end gap-2">
                <button v-if="props.canThreats" type="button" role="switch" :aria-checked="threatsOn" class="flex items-center gap-1.5 rounded-lg px-2.5 py-1.5 text-xs font-semibold ring-1" :class="threatsOn ? 'bg-[#0A2A5E] text-[#FFFFFF] ring-[#0A2A5E]' : 'bg-white text-slate-600 ring-slate-200 hover:bg-slate-50'" @click="toggleThreats"> <!-- theme-ok: fixed navy when on -->
                  <ShieldExclamationIcon class="h-4 w-4" /> Threats
                </button>
                <div class="flex rounded-lg bg-slate-100 p-0.5 text-xs font-medium">
                  <button v-for="m in [['map', 'Map'], ['flow', 'Cloud flow']]" :key="m[0]" type="button" class="whitespace-nowrap rounded-md px-2.5 py-1" :class="mode === m[0] ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-500'" :aria-pressed="mode === m[0]" @click="setMode(m[0])">{{ m[1] }}</button>
                </div>
                <button v-show="mode === 'map'" type="button" class="rounded p-1 text-slate-400 hover:text-slate-700" aria-label="About locations" :aria-expanded="showNote" @click="showNote = !showNote"><InformationCircleIcon class="h-5 w-5" /></button>
              </div>
            </template>
            <CloudFlow v-if="mode === 'flow'" :data="data" :threats="threats" />
            <!-- Hidden, not removed, so the map keeps its zoom and position. -->
            <div v-show="mode === 'map'">
              <p v-if="showNote" class="mb-3 rounded-lg bg-slate-50 p-3 text-xs text-slate-600">
                Places are approximate, to about a city; the shaded circle is that area, not a street address. Mobile data often shows as Manila or Cebu even in Caraga, and “not on campus network” does not prove someone is away. Avatars are arranged around a marker; they are not anyone’s position.
              </p>
              <div v-if="filtered" class="mb-3 flex flex-wrap items-center gap-2 text-xs">
                <span class="text-slate-500">Filtered:</span>
                <span v-if="placeKey" class="rounded-full bg-indigo-50 px-2 py-0.5 text-indigo-700">{{ listed[0]?.label ?? 'place' }}</span>
                <span v-if="device" class="rounded-full bg-indigo-50 px-2 py-0.5 capitalize text-indigo-700">{{ device }}</span>
                <span v-if="moduleName" class="rounded-full bg-indigo-50 px-2 py-0.5 text-indigo-700">{{ moduleName }}</span>
                <button type="button" class="font-medium text-indigo-600 hover:underline" @click="clear">Clear</button>
              </div>
              <AccessMap :places="listed" :campus="data.campus" :threats="threats" :selected="placeKey" @select-place="togglePlace" @select-person="selectPerson" @open-list="openList">
                <PersonCard :person="cardPerson" :place="cardPlace" class="absolute inset-x-2 bottom-10 z-10 sm:bottom-7 sm:left-auto sm:w-80" @close="picked = null" @select-person="selectPerson" />
                <p v-if="!listed.length" class="pointer-events-none absolute inset-x-0 top-1/2 z-10 text-center text-sm font-medium text-slate-600">{{ replay ? 'No one to show for this hour.' : 'No one to show on the map right now.' }}</p>
              </AccessMap>
              <ReplayTimeline v-if="mode === 'map'" class="mt-3" @show="showHour" />
            </div>
          </AppCard>

          <div v-if="data.other.students || data.other.parents || data.unknown || data.outside_ph.length" class="grid grid-cols-1 gap-3 sm:grid-cols-3" :class="replay ? 'opacity-40' : ''">
            <AppCard title="Other places" subtitle="Small groups, not mapped" padding="sm">
              <p class="text-sm text-slate-700">{{ data.other.students }} students · {{ data.other.parents }} parents</p>
            </AppCard>
            <AppCard title="Location unavailable" padding="sm"><p class="text-sm text-slate-700">{{ data.unknown }}</p></AppCard>
            <AppCard title="Outside the Philippines" padding="sm">
              <p v-if="!data.outside_ph.length" class="text-sm text-slate-400">None</p>
              <p v-for="c in data.outside_ph" :key="c.country" class="flex justify-between text-sm text-slate-700"><span>{{ countryName(c.country) }}</span><span class="tabular-nums">{{ c.count }}</span></p>
            </AppCard>
          </div>

          <LiveFeed v-if="data.feed.length" :feed="feed" :class="replay ? 'opacity-40' : ''" />
        </div>

        <Breakdowns :device="device" :module="moduleName" :breakdown="breakdown" @update:device="setDevice" @update:module="setModule" :class="replay ? 'pointer-events-none opacity-40' : ''" />
      </div>
    </template>
  </div>
</template>
