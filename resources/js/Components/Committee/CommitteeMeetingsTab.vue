<script setup>
import { ref, computed, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import Swal from 'sweetalert2'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppModal from '@/Components/AppModal.vue'
import AppInput from '@/Components/AppInput.vue'
import AppSelect from '@/Components/AppSelect.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import EmptyState from '@/Components/EmptyState.vue'
import { confirmDelete, confirmAction } from '@/Composables/useConfirm.js'
import { useErrorHandler } from '@/Composables/useErrorHandler'
import {
  MEETING_STATUS, ATTENDANCE_STATUS, MEETING_TYPES,
  formatDate, formatDateTime, formatTime, relativeDay, initials, readAsDataUri,
} from '@/Composables/useCommitteeUi.js'
import {
  CalendarDaysIcon, PlusIcon, MapPinIcon, ClockIcon, LinkIcon, UsersIcon,
  ClipboardDocumentCheckIcon, PencilSquareIcon, TrashIcon, XCircleIcon,
  DocumentTextIcon, MicrophoneIcon, CheckCircleIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
  committee:  { type: Object, required: true },
  meetings:   { type: Array, default: () => [] },
  roster:     { type: Array, default: () => [] },
  canManage:  { type: Boolean, default: false },
  recorder:   { type: Object, default: () => ({ enabled: false }) },
})

const { showError } = useErrorHandler()
const flashOpts = { preserveScroll: true, preserveState: true }
const toast = (title) => Swal.fire({ icon: 'success', title, timer: 1200, showConfirmButton: false })

const canSchedule = computed(() => props.canManage && !props.committee.is_revoked)

// ── Filters ────────────────────────────────────────────────────────────────
const FILTERS = [
  { key: 'upcoming',  label: 'Upcoming' },
  { key: 'past',      label: 'Past' },
  { key: 'cancelled', label: 'Cancelled' },
  { key: 'all',       label: 'All' },
]
const filter = ref('upcoming')
const now = () => new Date()
const isUpcoming = (m) => m.status === 'scheduled' && new Date(m.scheduled_at) >= now()

const upcoming = computed(() =>
  props.meetings.filter(isUpcoming).sort((a, b) => new Date(a.scheduled_at) - new Date(b.scheduled_at)))
const nextMeeting = computed(() => upcoming.value[0] ?? null)

const counts = computed(() => ({
  upcoming: upcoming.value.length,
  past: props.meetings.filter((m) => m.status !== 'cancelled' && !isUpcoming(m)).length,
  cancelled: props.meetings.filter((m) => m.status === 'cancelled').length,
  all: props.meetings.length,
}))

const visible = computed(() => {
  switch (filter.value) {
    case 'upcoming': return upcoming.value
    case 'past': return props.meetings.filter((m) => m.status !== 'cancelled' && !isUpcoming(m))
      .sort((a, b) => new Date(b.scheduled_at) - new Date(a.scheduled_at))
    case 'cancelled': return props.meetings.filter((m) => m.status === 'cancelled')
    default: return props.meetings
  }
})

const EMPTY_COPY = {
  upcoming:  ['No upcoming meetings', 'Scheduled meetings will show up here.'],
  past:      ['No past meetings', 'Held or lapsed meetings will show up here.'],
  cancelled: ['No cancelled meetings', 'Cancelled meetings will show up here.'],
  all:       ['No meetings yet', 'Schedule the first meeting to invite all members.'],
}

// ── Helpers ────────────────────────────────────────────────────────────────
const monthOf = (iso) => new Date(iso).toLocaleDateString('en-PH', { month: 'short' })
const dayOf = (iso) => new Date(iso).getDate()
const statusInfo = (s) => MEETING_STATUS[s] ?? MEETING_STATUS.scheduled
const timeRange = (m) => m.ends_at ? `${formatTime(m.scheduled_at)} – ${formatTime(m.ends_at)}` : formatTime(m.scheduled_at)
const quorumMet = (m) => m.quorum_required != null && m.present_count >= m.quorum_required
const attendanceSummary = (m) => `${m.present_count ?? 0}/${m.attendees?.length ?? 0} present`
const typeColor = (t) => (t === 'emergency' ? 'red' : t === 'special' ? 'amber' : 'slate')
const firstError = (e) => (Array.isArray(e) ? e[0] : e)
const toLocalInput = (iso) => {
  if (!iso) return ''
  const d = new Date(iso)
  const p = (n) => String(n).padStart(2, '0')
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}T${p(d.getHours())}:${p(d.getMinutes())}`
}
const toBackendDateTime = (v) => (v ? v.replace('T', ' ') : null)

// ── Schedule / edit modal ──────────────────────────────────────────────────
const showForm = ref(false)
const editingId = ref(null)
const saving = ref(false)
const formErrors = ref({})
const blankForm = () => ({
  title: '', type: 'regular', scheduled_at: '', ends_at: '', venue: '',
  meeting_link: '', quorum_required: '', agenda: '',
})
const form = ref(blankForm())

const openCreate = () => {
  editingId.value = null
  form.value = blankForm()
  formErrors.value = {}
  showForm.value = true
}
const openEdit = (m) => {
  editingId.value = m.id
  form.value = {
    title: m.title ?? '', type: m.type ?? 'regular',
    scheduled_at: toLocalInput(m.scheduled_at), ends_at: toLocalInput(m.ends_at),
    venue: m.venue ?? '', meeting_link: m.meeting_link ?? '',
    quorum_required: m.quorum_required ?? '', agenda: m.agenda ?? '',
  }
  formErrors.value = {}
  showForm.value = true
}
const payloadFrom = (f) => ({
  title: f.title,
  type: f.type,
  scheduled_at: toBackendDateTime(f.scheduled_at),
  ends_at: toBackendDateTime(f.ends_at),
  venue: f.venue || null,
  meeting_link: f.meeting_link || null,
  quorum_required: f.quorum_required === '' || f.quorum_required == null ? null : Number(f.quorum_required),
  agenda: f.agenda || null,
})
const submitForm = () => {
  if (saving.value) return
  saving.value = true
  formErrors.value = {}
  const opts = {
    ...flashOpts,
    onSuccess: () => { showForm.value = false },
    onError: (errors) => { formErrors.value = errors },
    onFinish: () => { saving.value = false },
  }
  const body = payloadFrom(form.value)
  if (editingId.value) {
    router.put(route('pm-committees.meetings.update', [props.committee.id, editingId.value]), body, opts)
  } else {
    router.post(route('pm-committees.meetings.store', props.committee.id), body, opts)
  }
}

// ── Detail modal ───────────────────────────────────────────────────────────
const selectedId = ref(null)
const selected = computed(() => props.meetings.find((m) => m.id === selectedId.value) ?? null)
const canEditSelected = computed(() => props.canManage && !props.committee.is_revoked && selected.value)

const attendance = ref({})
const minutesText = ref('')
const minutesFile = ref(null)
const minutesFileError = ref('')
const markHeld = ref(false)
const busy = ref({ attendance: false, minutes: false, action: false })
const actionForm = ref({ title: '', description: '', due_date: '', priority: 'medium', assignee_ids: [] })
const actionErrors = ref({})
const minutesErrors = ref({})

const resetDetailState = () => {
  const m = selected.value
  if (!m) return
  attendance.value = Object.fromEntries((m.attendees ?? []).map((a) => [a.user_id, a.status]))
  minutesText.value = m.minutes_text ?? ''
  minutesFile.value = null
  minutesFileError.value = ''
  markHeld.value = m.status === 'scheduled'
  minutesErrors.value = {}
}
watch(selectedId, () => {
  resetDetailState()
  actionForm.value = { title: '', description: '', due_date: '', priority: 'medium', assignee_ids: [] }
  actionErrors.value = {}
})
// Refresh server-backed fields after Inertia reloads (without clobbering unsaved minutes typing).
watch(() => selected.value?.attendees, (list) => {
  if (list) attendance.value = Object.fromEntries(list.map((a) => [a.user_id, a.status]))
})

const openDetail = (m) => { selectedId.value = m.id }
const closeDetail = () => { selectedId.value = null }

const livePresent = computed(() => Object.values(attendance.value).filter((s) => s === 'present').length)
const liveQuorumMet = computed(() => selected.value?.quorum_required != null && livePresent.value >= selected.value.quorum_required)
const attendanceDirty = computed(() => (selected.value?.attendees ?? []).some((a) => attendance.value[a.user_id] !== a.status))

const ATTENDANCE_OPTIONS = [
  { key: 'present', label: 'Present', on: 'bg-success-600 text-white' },
  { key: 'absent',  label: 'Absent',  on: 'bg-danger-600 text-white' },
  { key: 'excused', label: 'Excused', on: 'bg-warning-500 text-white' },
]
const markAllPresent = () => {
  for (const a of selected.value?.attendees ?? []) attendance.value[a.user_id] = 'present'
}
const saveAttendance = () => {
  const m = selected.value
  if (!m || busy.value.attendance) return
  busy.value.attendance = true
  const payload = {}
  for (const a of m.attendees ?? []) {
    const s = attendance.value[a.user_id]
    if (s && s !== 'invited') payload[a.user_id] = s
  }
  router.post(route('pm-committees.meetings.attendance', [props.committee.id, m.id]), { attendance: payload }, {
    ...flashOpts,
    onError: (errors) => showError({ errors }),
    onFinish: () => { busy.value.attendance = false },
  })
}

// Minutes
const MAX_MINUTES_BYTES = 15 * 1024 * 1024
const onMinutesFile = (e) => {
  const file = e.target.files?.[0] ?? null
  minutesFileError.value = ''
  if (file && file.size > MAX_MINUTES_BYTES) {
    minutesFileError.value = 'File is larger than 15 MB.'
    minutesFile.value = null
    e.target.value = ''
    return
  }
  minutesFile.value = file
}
const saveMinutes = async () => {
  const m = selected.value
  if (!m || busy.value.minutes) return
  busy.value.minutes = true
  minutesErrors.value = {}
  try {
    const body = { minutes_text: minutesText.value, mark_held: markHeld.value }
    if (minutesFile.value) {
      body.file_base64 = await readAsDataUri(minutesFile.value)
      body.file_name = minutesFile.value.name
    }
    router.post(route('pm-committees.meetings.minutes', [props.committee.id, m.id]), body, {
      ...flashOpts,
      onSuccess: () => { minutesFile.value = null; markHeld.value = false },
      onError: (errors) => { minutesErrors.value = errors },
      onFinish: () => { busy.value.minutes = false },
    })
  } catch (err) {
    busy.value.minutes = false
    minutesFileError.value = 'Could not read the selected file.'
  }
}

// Action items
const toggleAssignee = (id) => {
  const list = actionForm.value.assignee_ids
  actionForm.value.assignee_ids = list.includes(id) ? list.filter((x) => x !== id) : [...list, id]
}
const saveActionItem = () => {
  const m = selected.value
  if (!m || busy.value.action) return
  if (!actionForm.value.title.trim()) {
    actionErrors.value = { title: 'Title is required.' }
    return
  }
  busy.value.action = true
  actionErrors.value = {}
  const f = actionForm.value
  router.post(route('pm-committees.meetings.action-items', [props.committee.id, m.id]), {
    title: f.title,
    description: f.description || null,
    due_date: f.due_date || null,
    priority: f.priority,
    assignee_ids: f.assignee_ids,
  }, {
    ...flashOpts,
    onSuccess: () => {
      actionForm.value = { title: '', description: '', due_date: '', priority: 'medium', assignee_ids: [] }
      toast('Action item added')
    },
    onError: (errors) => { actionErrors.value = errors },
    onFinish: () => { busy.value.action = false },
  })
}

// Cancel / delete
const cancelMeeting = async () => {
  const m = selected.value
  if (!m) return
  const ok = await confirmAction({
    title: 'Cancel this meeting?',
    text: 'Members will be notified that the meeting is cancelled.',
    confirmText: 'Cancel meeting',
    icon: 'warning',
  })
  if (!ok) return
  const body = {
    ...payloadFrom({
      title: m.title, type: m.type,
      scheduled_at: toLocalInput(m.scheduled_at), ends_at: toLocalInput(m.ends_at),
      venue: m.venue ?? '', meeting_link: m.meeting_link ?? '',
      quorum_required: m.quorum_required ?? '', agenda: m.agenda ?? '',
    }),
    cancel: true,
  }
  router.put(route('pm-committees.meetings.update', [props.committee.id, m.id]), body, {
    ...flashOpts,
    onError: (errors) => showError({ errors }),
  })
}
const deleteMeeting = async () => {
  const m = selected.value
  if (!m) return
  if (!(await confirmDelete(`Delete "${m.title}"? This cannot be undone.`))) return
  router.delete(route('pm-committees.meetings.destroy', [props.committee.id, m.id]), {
    ...flashOpts,
    onSuccess: () => closeDetail(),
    onError: (errors) => showError({ errors }),
  })
}

const minutesFileUrl = computed(() =>
  selected.value ? route('pm-committees.meetings.minutes-file', [props.committee.id, selected.value.id]) : '#')

const PRIORITIES = [
  { key: 'low', label: 'Low' }, { key: 'medium', label: 'Medium' },
  { key: 'high', label: 'High' }, { key: 'urgent', label: 'Urgent' },
]
</script>

<template>
  <div class="space-y-5">
    <!-- Header -->
    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
      <div role="tablist" aria-label="Meeting filter" class="inline-flex flex-wrap gap-1 rounded-xl bg-slate-100 p-1">
        <button
          v-for="f in FILTERS" :key="f.key" type="button" role="tab" :aria-selected="filter === f.key"
          :class="['rounded-lg px-3 py-1.5 text-sm font-medium transition focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500',
            filter === f.key ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-600 hover:text-slate-900']"
          @click="filter = f.key"
        >
          {{ f.label }}
          <span class="ml-1 text-xs tabular-nums text-slate-400">{{ counts[f.key] }}</span>
        </button>
      </div>
      <AppButton v-if="canSchedule" @click="openCreate">
        <PlusIcon class="h-4 w-4" /> Schedule meeting
      </AppButton>
    </div>

    <!-- Next meeting highlight -->
    <div v-if="nextMeeting" class="relative overflow-hidden rounded-xl bg-gradient-to-br from-indigo-600 to-indigo-500 p-5 text-white shadow-sm ring-1 ring-indigo-700/20">
      <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
        <div class="flex items-center gap-4">
          <div class="flex h-14 w-14 shrink-0 flex-col items-center justify-center rounded-xl bg-white/15 backdrop-blur">
            <span class="text-[10px] font-semibold uppercase tracking-wider">{{ monthOf(nextMeeting.scheduled_at) }}</span>
            <span class="font-heading text-xl font-semibold leading-none">{{ dayOf(nextMeeting.scheduled_at) }}</span>
          </div>
          <div class="min-w-0">
            <p class="text-xs font-semibold uppercase tracking-wider text-indigo-100">Next meeting · {{ relativeDay(nextMeeting.scheduled_at) }}</p>
            <h3 class="mt-0.5 truncate font-heading text-lg font-semibold">{{ nextMeeting.title }}</h3>
            <p class="mt-0.5 text-sm text-indigo-100">
              {{ timeRange(nextMeeting) }}<span v-if="nextMeeting.venue"> · {{ nextMeeting.venue }}</span>
            </p>
          </div>
        </div>
        <div class="flex shrink-0 gap-2">
          <a v-if="nextMeeting.meeting_link" :href="nextMeeting.meeting_link" target="_blank" rel="noopener noreferrer"
             class="inline-flex items-center gap-1.5 rounded-lg bg-white px-3 py-1.5 text-xs font-semibold text-indigo-700 shadow-sm hover:bg-indigo-50">
            <LinkIcon class="h-4 w-4" /> Join link
          </a>
          <button type="button" class="inline-flex items-center rounded-lg bg-white/15 px-3 py-1.5 text-xs font-semibold text-white hover:bg-white/25 focus:outline-none focus-visible:ring-2 focus-visible:ring-white"
                  @click="openDetail(nextMeeting)">
            View details
          </button>
        </div>
      </div>
    </div>

    <!-- List -->
    <EmptyState
      v-if="visible.length === 0"
      :title="EMPTY_COPY[filter][0]" :subtitle="EMPTY_COPY[filter][1]" :icon="CalendarDaysIcon"
    />
    <ul v-else class="space-y-3">
      <li v-for="m in visible" :key="m.id">
        <button
          type="button"
          class="group flex w-full items-start gap-4 rounded-xl bg-white p-4 text-left shadow-sm ring-1 ring-slate-200/70 transition hover:ring-indigo-300 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
          @click="openDetail(m)"
        >
          <div :class="['flex h-14 w-14 shrink-0 flex-col items-center justify-center rounded-xl',
            m.status === 'cancelled' ? 'bg-slate-100 text-slate-400' : 'bg-indigo-50 text-indigo-700']">
            <span class="text-[10px] font-semibold uppercase tracking-wider">{{ monthOf(m.scheduled_at) }}</span>
            <span class="font-heading text-xl font-semibold leading-none">{{ dayOf(m.scheduled_at) }}</span>
          </div>
          <div class="min-w-0 flex-1">
            <div class="flex flex-wrap items-center gap-2">
              <h3 :class="['font-heading text-base font-semibold text-slate-900 group-hover:text-indigo-700', m.status === 'cancelled' && 'line-through decoration-slate-300']">{{ m.title }}</h3>
              <AppBadge :color="typeColor(m.type)">{{ MEETING_TYPES[m.type] ?? m.type }}</AppBadge>
              <AppBadge :key="m.status" :color="statusInfo(m.status).color">{{ statusInfo(m.status).label }}</AppBadge>
              <AppBadge v-if="m.status === 'held' && m.quorum_required != null" :key="String(quorumMet(m))" :color="quorumMet(m) ? 'green' : 'amber'">
                {{ quorumMet(m) ? 'Quorum met' : 'No quorum' }}
              </AppBadge>
            </div>
            <div class="mt-2 flex flex-wrap items-center gap-x-4 gap-y-1 text-sm text-slate-500">
              <span class="inline-flex items-center gap-1"><ClockIcon class="h-4 w-4" />{{ timeRange(m) }}</span>
              <span v-if="m.venue" class="inline-flex items-center gap-1"><MapPinIcon class="h-4 w-4" />{{ m.venue }}</span>
              <a v-if="m.meeting_link" :href="m.meeting_link" target="_blank" rel="noopener noreferrer"
                 class="inline-flex items-center gap-1 font-medium text-indigo-600 hover:underline" @click.stop>
                <LinkIcon class="h-4 w-4" />Join link
              </a>
              <span class="inline-flex items-center gap-1"><UsersIcon class="h-4 w-4" />{{ attendanceSummary(m) }}<template v-if="m.quorum_required != null"> · quorum {{ m.quorum_required }}</template></span>
              <span v-if="m.action_items_count" class="inline-flex items-center gap-1"><ClipboardDocumentCheckIcon class="h-4 w-4" />{{ m.action_items_count }} action {{ m.action_items_count === 1 ? 'item' : 'items' }}</span>
              <span v-if="m.has_minutes_file || m.minutes_text" class="inline-flex items-center gap-1"><DocumentTextIcon class="h-4 w-4" />Minutes</span>
            </div>
          </div>
        </button>
      </li>
    </ul>

    <!-- Detail modal -->
    <AppModal :show="!!selected" :title="selected?.title ?? ''" :subtitle="selected ? formatDateTime(selected.scheduled_at) : ''" size="4xl" @close="closeDetail">
      <div v-if="selected" class="space-y-6">
        <div class="flex flex-wrap items-center gap-2">
          <AppBadge :color="typeColor(selected.type)">{{ MEETING_TYPES[selected.type] ?? selected.type }}</AppBadge>
          <AppBadge :key="selected.status" :color="statusInfo(selected.status).color">{{ statusInfo(selected.status).label }}</AppBadge>
          <span class="text-sm text-slate-500">{{ formatDate(selected.scheduled_at, { weekday: 'long', year: 'numeric', month: 'long', day: 'numeric' }) }} · {{ timeRange(selected) }}</span>
        </div>
        <div class="flex flex-wrap gap-x-5 gap-y-1 text-sm text-slate-600">
          <span v-if="selected.venue" class="inline-flex items-center gap-1"><MapPinIcon class="h-4 w-4 text-slate-400" />{{ selected.venue }}</span>
          <a v-if="selected.meeting_link" :href="selected.meeting_link" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-1 font-medium text-indigo-600 hover:underline">
            <LinkIcon class="h-4 w-4" />Join link
          </a>
        </div>

        <!-- Agenda -->
        <section>
          <h4 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Agenda</h4>
          <p v-if="selected.agenda" class="mt-2 whitespace-pre-wrap rounded-xl bg-slate-50 p-4 text-sm text-slate-700 ring-1 ring-slate-200/70">{{ selected.agenda }}</p>
          <p v-else class="mt-2 text-sm text-slate-400">No agenda provided.</p>
        </section>

        <!-- Attendance -->
        <section>
          <div class="flex flex-wrap items-center justify-between gap-2">
            <h4 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Attendance</h4>
            <div class="flex items-center gap-2 text-sm">
              <span class="tabular-nums text-slate-600">
                {{ canEditSelected ? livePresent : selected.present_count }}<template v-if="selected.quorum_required != null"> / {{ selected.quorum_required }} needed</template>
                <template v-else> present</template>
              </span>
              <AppBadge v-if="selected.quorum_required != null" :key="String(canEditSelected ? liveQuorumMet : quorumMet(selected))" :color="(canEditSelected ? liveQuorumMet : quorumMet(selected)) ? 'green' : 'amber'">
                {{ (canEditSelected ? liveQuorumMet : quorumMet(selected)) ? 'Quorum met' : 'Quorum not met' }}
              </AppBadge>
            </div>
          </div>

          <ul class="mt-3 divide-y divide-slate-100 rounded-xl ring-1 ring-slate-200/70">
            <li v-for="a in selected.attendees" :key="a.user_id" class="flex flex-wrap items-center justify-between gap-3 px-4 py-2.5">
              <div class="flex min-w-0 items-center gap-3">
                <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-indigo-50 text-xs font-semibold text-indigo-700">{{ initials(a.name) }}</span>
                <span class="truncate text-sm font-medium text-slate-800">{{ a.name }}</span>
              </div>
              <div v-if="canEditSelected" class="inline-flex overflow-hidden rounded-lg ring-1 ring-slate-200" role="group" :aria-label="`Attendance for ${a.name}`">
                <button
                  v-for="o in ATTENDANCE_OPTIONS" :key="o.key" type="button"
                  :aria-pressed="attendance[a.user_id] === o.key"
                  :class="['px-3 py-1 text-xs font-medium transition focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-indigo-500',
                    attendance[a.user_id] === o.key ? o.on : 'bg-white text-slate-600 hover:bg-slate-50']"
                  @click="attendance[a.user_id] = o.key"
                >{{ o.label }}</button>
              </div>
              <AppBadge v-else :key="a.status" :color="(ATTENDANCE_STATUS[a.status] ?? ATTENDANCE_STATUS.invited).color">
                {{ (ATTENDANCE_STATUS[a.status] ?? ATTENDANCE_STATUS.invited).label }}
              </AppBadge>
            </li>
            <li v-if="!selected.attendees?.length" class="px-4 py-3 text-sm text-slate-400">No attendees recorded.</li>
          </ul>

          <div v-if="canEditSelected && selected.attendees?.length" class="mt-3 flex flex-wrap justify-end gap-2">
            <AppButton variant="secondary" size="sm" @click="markAllPresent"><CheckCircleIcon class="h-4 w-4" /> Mark all present</AppButton>
            <AppButton size="sm" :disabled="!attendanceDirty || busy.attendance" :loading="busy.attendance" @click="saveAttendance">Save attendance</AppButton>
          </div>
        </section>

        <!-- Minutes -->
        <section>
          <div class="flex flex-wrap items-center justify-between gap-2">
            <h4 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Minutes</h4>
            <a v-if="selected.has_minutes_file" :href="minutesFileUrl" target="_blank" rel="noopener noreferrer"
               class="inline-flex items-center gap-1 text-sm font-medium text-indigo-600 hover:underline">
              <DocumentTextIcon class="h-4 w-4" /> View minutes file<span v-if="selected.minutes_filename" class="text-slate-400"> ({{ selected.minutes_filename }})</span>
            </a>
          </div>

          <div v-if="canEditSelected" class="mt-3 space-y-3">
            <AppTextarea v-model="minutesText" label="Minutes of the meeting" :rows="8" placeholder="Record discussions, decisions and resolutions…" :error="firstError(minutesErrors.minutes_text)" />
            <div>
              <label class="app-label" for="minutes-file">Attach minutes file (optional)</label>
              <input id="minutes-file" type="file" accept=".pdf,.doc,.docx,.png,.jpg"
                     class="block w-full text-sm text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-indigo-50 file:px-3 file:py-2 file:text-sm file:font-medium file:text-indigo-700 hover:file:bg-indigo-100"
                     @change="onMinutesFile" />
              <p class="mt-1 text-xs text-slate-500">PDF, Word or image · up to 15 MB. Uploading replaces the current file.</p>
              <p v-if="minutesFileError" class="mt-1 text-xs text-danger-600">{{ minutesFileError }}</p>
              <p v-for="k in ['file_base64', 'file_name']" :key="k" v-show="minutesErrors[k]" class="mt-1 text-xs text-danger-600">{{ firstError(minutesErrors[k]) }}</p>
            </div>
            <label v-if="selected.status !== 'cancelled'" class="flex items-center gap-2 text-sm text-slate-700">
              <input v-model="markHeld" type="checkbox" class="h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
              Mark meeting as held
            </label>
            <div class="flex justify-end">
              <AppButton size="sm" :disabled="busy.minutes" :loading="busy.minutes" @click="saveMinutes">Save minutes</AppButton>
            </div>
          </div>
          <template v-else>
            <p v-if="selected.minutes_text" class="mt-2 whitespace-pre-wrap rounded-xl bg-slate-50 p-4 text-sm text-slate-700 ring-1 ring-slate-200/70">{{ selected.minutes_text }}</p>
            <p v-else-if="!selected.has_minutes_file" class="mt-2 text-sm text-slate-400">No minutes recorded yet.</p>
          </template>

          <!-- Recorder placeholder (never calls any endpoint) -->
          <div class="mt-4 flex flex-col gap-3 rounded-xl border border-dashed border-slate-300 bg-slate-50/70 p-4 sm:flex-row sm:items-center sm:justify-between">
            <div class="flex items-start gap-3">
              <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-slate-100 text-slate-400"><MicrophoneIcon class="h-5 w-5" /></span>
              <div>
                <p class="text-sm font-medium text-slate-600">AI meeting recorder &amp; transcript</p>
                <p class="mt-0.5 text-xs text-slate-500">
                  <template v-if="recorder?.enabled">Coming soon in this tab</template>
                  <template v-else>Not enabled yet — recording and transcription are billed per minute and will be switched on later.</template>
                </p>
              </div>
            </div>
            <AppButton variant="secondary" size="sm" disabled>Start recording</AppButton>
          </div>
        </section>

        <!-- Action items -->
        <section v-if="canEditSelected">
          <h4 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Add action item</h4>
          <p class="mt-1 text-xs text-slate-500">Action items appear on the Task Board.</p>
          <form class="mt-3 space-y-3 rounded-xl bg-slate-50 p-4 ring-1 ring-slate-200/70" @submit.prevent="saveActionItem">
            <AppInput v-model="actionForm.title" label="Title" required :error="firstError(actionErrors.title)" />
            <AppTextarea v-model="actionForm.description" label="Description" :rows="2" :error="firstError(actionErrors.description)" />
            <div class="grid gap-3 sm:grid-cols-2">
              <AppInput v-model="actionForm.due_date" type="date" label="Due date" :error="firstError(actionErrors.due_date)" />
              <AppSelect v-model="actionForm.priority" label="Priority" :show-blank="false" :error="firstError(actionErrors.priority)">
                <option v-for="p in PRIORITIES" :key="p.key" :value="p.key">{{ p.label }}</option>
              </AppSelect>
            </div>
            <fieldset>
              <legend class="app-label">Assignees</legend>
              <div class="mt-1 grid gap-1.5 sm:grid-cols-2">
                <label v-for="r in roster" :key="r.user_id" class="flex items-center gap-2 text-sm text-slate-700">
                  <input type="checkbox" class="h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
                         :checked="actionForm.assignee_ids.includes(r.user_id)" @change="toggleAssignee(r.user_id)" />
                  <span class="truncate">{{ r.name }}</span>
                </label>
              </div>
              <p v-if="actionErrors.assignee_ids" class="mt-1 text-xs text-danger-600">{{ firstError(actionErrors.assignee_ids) }}</p>
            </fieldset>
            <div class="flex justify-end">
              <AppButton type="submit" size="sm" :disabled="busy.action" :loading="busy.action">Add action item</AppButton>
            </div>
          </form>
        </section>
        <p v-else-if="selected.action_items_count" class="text-sm text-slate-500">
          {{ selected.action_items_count }} action {{ selected.action_items_count === 1 ? 'item' : 'items' }} from this meeting are on the Task Board.
        </p>
      </div>

      <template #footer>
        <template v-if="canEditSelected">
          <AppButton v-if="selected.status !== 'held'" variant="danger" size="sm" class="mr-auto" @click="deleteMeeting">
            <TrashIcon class="h-4 w-4" /> Delete
          </AppButton>
          <AppButton v-if="selected.status === 'scheduled'" variant="warning" size="sm" @click="cancelMeeting">
            <XCircleIcon class="h-4 w-4" /> Cancel meeting
          </AppButton>
          <AppButton variant="secondary" size="sm" @click="openEdit(selected)">
            <PencilSquareIcon class="h-4 w-4" /> Edit
          </AppButton>
        </template>
        <AppButton variant="secondary" size="sm" @click="closeDetail">Close</AppButton>
      </template>
    </AppModal>

    <!-- Schedule / edit modal -->
    <AppModal :show="showForm" :title="editingId ? 'Edit meeting' : 'Schedule meeting'" subtitle="All members are invited and notified automatically." size="2xl" @close="showForm = false">
      <form id="meeting-form" class="space-y-4" @submit.prevent="submitForm">
        <AppInput v-model="form.title" label="Title" required :error="firstError(formErrors.title)" />
        <div class="grid gap-4 sm:grid-cols-2">
          <AppSelect v-model="form.type" label="Type" :show-blank="false" :error="firstError(formErrors.type)">
            <option v-for="(label, key) in MEETING_TYPES" :key="key" :value="key">{{ label }}</option>
          </AppSelect>
          <AppInput v-model="form.quorum_required" type="number" min="1" label="Quorum required" :error="firstError(formErrors.quorum_required)" />
          <AppInput v-model="form.scheduled_at" type="datetime-local" label="Starts" required :error="firstError(formErrors.scheduled_at)" />
          <AppInput v-model="form.ends_at" type="datetime-local" label="Ends (optional)" :error="firstError(formErrors.ends_at)" />
        </div>
        <AppInput v-model="form.venue" label="Venue" :error="firstError(formErrors.venue)" />
        <AppInput v-model="form.meeting_link" type="url" label="Meeting link" placeholder="https://" :error="firstError(formErrors.meeting_link)" />
        <AppTextarea v-model="form.agenda" label="Agenda" :rows="5" :error="firstError(formErrors.agenda)" />
      </form>
      <template #footer>
        <AppButton variant="secondary" :disabled="saving" @click="showForm = false">Cancel</AppButton>
        <AppButton :disabled="saving || !form.title || !form.scheduled_at" :loading="saving" @click="submitForm">
          {{ editingId ? 'Save changes' : 'Schedule meeting' }}
        </AppButton>
      </template>
    </AppModal>
  </div>
</template>
