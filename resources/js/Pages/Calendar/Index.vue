<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { Head, router, usePage } from '@inertiajs/vue3'
import axios from 'axios'
import FullCalendar from '@fullcalendar/vue3'
import dayGridPlugin from '@fullcalendar/daygrid'
import timeGridPlugin from '@fullcalendar/timegrid'
import listPlugin from '@fullcalendar/list'
import interactionPlugin from '@fullcalendar/interaction'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import FlashMessage from '@/Components/FlashMessage.vue'
import EmptyState from '@/Components/EmptyState.vue'
import CalendarToolbar from '@/Components/Calendar/CalendarToolbar.vue'
import CalendarRail from '@/Components/Calendar/CalendarRail.vue'
import QuickAdd from '@/Components/Calendar/QuickAdd.vue'
import EventDrawer from '@/Components/Calendar/EventDrawer.vue'
import { confirmThen, notifyError, notifySuccess, errorMessage } from '@/Composables/useConfirm'
import '@/Components/Calendar/calendarStyles.css'

const props = defineProps({
  googleEnabled: { type: Boolean, default: false },
  googleStatus: { type: String, default: 'unavailable' },
  googleLastSyncedAt: { type: String, default: null },
  readOnly: { type: Boolean, default: false },
})

const page = usePage()
const flash = computed(() => page.props.flash || {})

// ── Layers (which kinds of items are shown) ─────────────────────────────────
const LAYER_DEFS = [
  { key: 'personal', label: 'My events', color: '#4F46E5', types: ['personal'] },
  { key: 'google', label: 'Google Calendar', color: '#0068D6', types: ['google'], google: true },
  { key: 'leave', label: 'Leave', color: '#0068D6', types: ['leave'] },
  { key: 'travel', label: 'Travel', color: '#0068D6', types: ['travel'] },
  { key: 'activity', label: 'Activities', color: '#0068D6', types: ['activity'] },
  { key: 'facility', label: 'Facility', color: '#0068D6', types: ['facility'] },
  { key: 'vehicle', label: 'Vehicle', color: '#0068D6', types: ['vehicle'] },
  { key: 'service', label: 'Service requests', color: '#0068D6', types: ['service'] },
  { key: 'itjr', label: 'IT job requests', color: '#0068D6', types: ['itjr'] },
  { key: 'lab', label: 'Computer lab', color: '#0068D6', types: ['lab'] },
  { key: 'document', label: 'Documents due', color: '#DC2626', types: ['document', 'overdue'] },
  { key: 'school', label: 'School calendar', color: '#D97706', types: ['holiday'] },
]
const STORE_KEY = 'atlas-calendar-layers'
const layerState = ref(readLayers())
function readLayers() {
  try { return JSON.parse(localStorage.getItem(STORE_KEY)) || {} } catch { return {} }
}
function toggleLayer(key) {
  layerState.value = { ...layerState.value, [key]: !(layerState.value[key] ?? true) }
  try { localStorage.setItem(STORE_KEY, JSON.stringify(layerState.value)) } catch { /* storage unavailable */ }
}
const layers = computed(() =>
  LAYER_DEFS.filter(l => !l.google || (props.googleEnabled && !props.readOnly)).map(l => ({ key: l.key, label: l.label, color: l.color, on: layerState.value[l.key] ?? true }))
)
const hiddenTypes = computed(() => {
  const set = new Set()
  for (const l of LAYER_DEFS) if (!(layerState.value[l.key] ?? true)) l.types.forEach(t => set.add(t))
  return set
})

// ── Events ──────────────────────────────────────────────────────────────────
const rawEvents = ref([])
const loading = ref(false)
const loadError = ref(null)
let loadToken = 0
let lastRange = null

async function loadRange(startStr, endStr) {
  lastRange = [startStr, endStr]
  const token = ++loadToken
  loading.value = true
  loadError.value = null
  try {
    const { data } = await axios.get(route('calendar.events.index'), { params: { start: startStr, end: endStr } })
    if (token === loadToken) rawEvents.value = data
  } catch (e) {
    if (token === loadToken) loadError.value = errorMessage(e, 'Could not load your calendar.')
  } finally {
    if (token === loadToken) loading.value = false
  }
}
const reload = () => lastRange && loadRange(...lastRange)

const visibleEvents = computed(() => rawEvents.value.filter(e => !hiddenTypes.value.has(e.type)))

function upsertEvent(ev) {
  rawEvents.value = [...rawEvents.value.filter(e => e.id !== ev.id), ev]
}

// ── Calendar wiring ─────────────────────────────────────────────────────────
const calendar = ref(null)
const api = () => calendar.value?.getApi()
const view = ref('dayGridMonth')
const title = ref('')
const current = ref(new Date())
const railOpen = ref(false)
const desktop = ref(true)
let mq = null
const onMq = (e) => { desktop.value = e.matches }

const initialDate = (() => {
  const d = new URLSearchParams(window.location.search).get('date')
  return d && /^\d{4}-\d{2}-\d{2}$/.test(d) ? d : undefined
})()

const options = computed(() => ({
  plugins: [dayGridPlugin, timeGridPlugin, listPlugin, interactionPlugin],
  initialView: 'dayGridMonth',
  initialDate,
  headerToolbar: false,
  height: desktop.value ? '100%' : 'auto',
  fixedWeekCount: false,
  nowIndicator: true,
  dayMaxEvents: 4,
  eventDisplay: 'block',
  scrollTime: '07:00:00',
  slotMinTime: '05:00:00',
  slotEventOverlap: false,
  allDayText: 'All day',
  noEventsContent: 'Nothing scheduled in this range.',
  // On a phone the month grid is for browsing: a tap opens that day instead of starting a new event.
  selectable: !props.readOnly && (desktop.value || view.value !== 'dayGridMonth'),
  selectMirror: true,
  editable: !props.readOnly,
  eventStartEditable: !props.readOnly,
  events: visibleEvents.value,
  datesSet(info) {
    title.value = info.view.title
    view.value = info.view.type
    current.value = new Date(info.view.currentStart)
    loadRange(info.startStr, info.endStr)
  },
  dateClick(info) {
    if (!desktop.value && view.value === 'dayGridMonth') api()?.changeView('timeGridDay', info.dateStr)
  },
  select(info) {
    openDrawer(null, { start: info.startStr, end: info.endStr, allDay: info.allDay })
    api()?.unselect()
  },
  eventClick(info) {
    info.jsEvent.preventDefault()
    const ev = info.event
    if (ev.url) { router.visit(ev.url); return }
    if (ev.extendedProps.event_id) openDrawer(toDrawerEvent(ev))
  },
  eventDrop: onMoved,
  eventResize: onMoved,
}))

function toDrawerEvent(ev) {
  const x = ev.extendedProps
  return {
    eventId: x.event_id,
    title: ev.title,
    start: ev.startStr,
    end: ev.endStr || null,
    allDay: ev.allDay,
    description: x.description,
    location: x.location,
    color: x.color,
    source: ev.extendedProps.event_id && ev.classNames.includes('cal-google') ? 'google' : 'atlas',
    syncStatus: x.sync_status,
    reminders: x.reminders,
    editable: x.editable,
    recurring: ev.classNames.includes('cal-google') && !x.editable,
  }
}

async function onMoved(info) {
  const ev = info.event
  const x = ev.extendedProps
  const ymd = (s) => s.slice(0, 10)
  const addDay = (s) => new Date(Date.UTC(+s.slice(0, 4), +s.slice(5, 7) - 1, +s.slice(8, 10) + 1)).toISOString().slice(0, 10)
  let starts_at, ends_at
  if (ev.allDay) {
    starts_at = `${ymd(ev.startStr)}T00:00:00+08:00`
    ends_at = `${ev.endStr ? ymd(ev.endStr) : addDay(ymd(ev.startStr))}T00:00:00+08:00`
  } else {
    starts_at = ev.startStr
    ends_at = ev.endStr || new Date(ev.start.getTime() + 3600000).toISOString()
  }
  try {
    const { data } = await axios.patch(route('calendar.events.update', x.event_id), {
      title: ev.title, description: x.description, location: x.location, color: x.color,
      all_day: ev.allDay, starts_at, ends_at, reminders: x.reminders,
    })
    upsertEvent(data.event)
  } catch (e) {
    info.revert()
    notifyError(errorMessage(e))
  }
}

// ── Drawer ──────────────────────────────────────────────────────────────────
const drawer = ref({ show: false, event: null, initial: null })
function openDrawer(event = null, initial = null) {
  drawer.value = { show: true, event, initial }
}
const closeDrawer = () => { drawer.value = { ...drawer.value, show: false } }
const drawerReadOnly = computed(() => props.readOnly || (drawer.value.event ? drawer.value.event.editable === false : false))

function onSaved(ev) {
  upsertEvent(ev)
  notifySuccess('Event saved')
}
function onDeleted(id) {
  rawEvents.value = rawEvents.value.filter(e => e.extendedProps?.event_id !== id)
  notifySuccess('Event deleted')
}

// ── Navigation + rail actions ───────────────────────────────────────────────
const goto = (d) => api()?.gotoDate(d)
const changeView = (v) => api()?.changeView(v)
function selectDate(d) {
  goto(d)
  if (view.value === 'dayGridMonth') changeView('timeGridDay')
  railOpen.value = false
}

const syncing = ref(false)
function connectGoogle() { window.location.href = route('calendar.google.connect') }
async function syncNow() {
  syncing.value = true
  try {
    await axios.post(route('calendar.google.sync'))
    // The pull runs on the queue; give it a moment, then refresh.
    setTimeout(() => {
      router.reload({ only: ['googleStatus', 'googleLastSyncedAt'] })
      reload()
      syncing.value = false
    }, 4000)
  } catch (e) {
    syncing.value = false
    notifyError(errorMessage(e))
  }
}
function disconnectGoogle() {
  confirmThen({
    title: 'Disconnect Google Calendar?',
    text: 'Events synced from Google will be removed from Atlas. Your own events stay here; copies already in Google are not deleted, and reconnecting re-links them.',
    confirmText: 'Disconnect',
    destructive: true,
  }, async () => {
    try {
      await axios.delete(route('calendar.google.disconnect')) // confirm-ok: runs inside confirmThen() above
      router.reload({ only: ['googleStatus', 'googleLastSyncedAt'], onSuccess: reload })
    } catch (e) {
      notifyError(errorMessage(e))
    }
  })
}

// ── Keyboard shortcuts ──────────────────────────────────────────────────────
function onKey(e) {
  if (e.metaKey || e.ctrlKey || e.altKey || drawer.value.show) return
  const t = e.target
  if (t && (t.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(t.tagName))) return
  const k = e.key.toLowerCase()
  const map = { m: 'dayGridMonth', w: 'timeGridWeek', d: 'timeGridDay', a: 'listWeek' }
  if (map[k]) changeView(map[k])
  else if (k === 't') api()?.today()
  else if (e.key === 'ArrowLeft') api()?.prev()
  else if (e.key === 'ArrowRight') api()?.next()
  else if (k === 'c' && !props.readOnly) { e.preventDefault(); openDrawer() }
  else return
}

onMounted(() => {
  mq = window.matchMedia('(min-width: 1024px)')
  desktop.value = mq.matches
  mq.addEventListener('change', onMq)
  window.addEventListener('keydown', onKey)
})
onBeforeUnmount(() => {
  mq?.removeEventListener('change', onMq)
  window.removeEventListener('keydown', onKey)
})

const agendaEmpty = computed(() => view.value === 'listWeek' && !loading.value && !loadError.value && visibleEvents.value.length === 0)
</script>

<template>
  <Head title="My Calendar" />
  <AdminLayout title="My Calendar">
    <FlashMessage v-bind="flash" />

    <div v-if="readOnly" class="mb-4 rounded-xl border border-amber-200 bg-amber-50 px-4 py-2.5 text-sm text-amber-800">
      Read-only while viewing as another user — Google and editing are turned off.
    </div>

    <div class="flex flex-col gap-5 lg:flex-row lg:items-start">
      <aside class="w-full shrink-0 space-y-4 lg:block lg:w-72" :class="railOpen ? 'block' : 'hidden'">
        <QuickAdd :disabled="readOnly" @created="upsertEvent" />
        <CalendarRail
          :date="current"
          :events="visibleEvents"
          :layers="layers"
          :google-enabled="googleEnabled"
          :google-status="googleStatus"
          :google-last-synced-at="googleLastSyncedAt"
          :syncing="syncing"
          :read-only="readOnly"
          @select-date="selectDate"
          @month="goto"
          @toggle-layer="toggleLayer"
          @connect="connectGoogle"
          @sync="syncNow"
          @disconnect="disconnectGoogle"
        />
      </aside>

      <section class="atlas-cal min-w-0 flex-1 overflow-hidden rounded-xl bg-white ring-1 ring-slate-200/70">
        <CalendarToolbar
          :title="title"
          :view="view"
          :can-create="!readOnly"
          :loading="loading"
          @today="api()?.today()"
          @prev="api()?.prev()"
          @next="api()?.next()"
          @view="changeView"
          @create="openDrawer()"
          @toggle-rail="railOpen = !railOpen"
        />

        <div v-if="loadError" class="m-4 flex items-center justify-between gap-3 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
          <span>{{ loadError }}</span>
          <button type="button" class="font-semibold underline" @click="reload">Retry</button>
        </div>

        <div class="p-3 lg:h-[calc(100vh-14rem)] lg:min-h-[560px]">
          <EmptyState v-if="agendaEmpty" title="Nothing scheduled this week." />
          <FullCalendar v-show="!agendaEmpty" ref="calendar" :options="options" />
        </div>
      </section>
    </div>

    <EventDrawer
      :show="drawer.show"
      :event="drawer.event"
      :initial="drawer.initial"
      :read-only="drawerReadOnly"
      @close="closeDrawer"
      @saved="onSaved"
      @deleted="onDeleted"
    />
  </AdminLayout>
</template>
