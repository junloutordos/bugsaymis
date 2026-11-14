<script setup>
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import axios from 'axios'
import { XMarkIcon, TrashIcon } from '@heroicons/vue/24/outline'
import AppButton from '@/Components/AppButton.vue'
import ReminderEditor from '@/Components/Calendar/ReminderEditor.vue'
import { confirmThen, notifyError, errorMessage } from '@/Composables/useConfirm'

const props = defineProps({
  show: { type: Boolean, default: false },
  // Existing event: { eventId, title, start, end, allDay, description, location, color, source, reminders } — or null for a new one.
  event: { type: Object, default: null },
  // New event defaults from a grid selection: { start, end, allDay }
  initial: { type: Object, default: null },
  readOnly: { type: Boolean, default: false },
})
const emit = defineEmits(['close', 'saved', 'deleted'])

const COLORS = [
  { key: 'indigo', hex: '#4F46E5', label: 'Indigo' },
  { key: 'blue', hex: '#0068D6', label: 'Blue' },
  { key: 'emerald', hex: '#059669', label: 'Green' },
  { key: 'amber', hex: '#D97706', label: 'Amber' },
  { key: 'rose', hex: '#E11D48', label: 'Rose' },
  { key: 'slate', hex: '#475569', label: 'Slate' },
]

const isNew = computed(() => !props.event)
const draft = ref(blank())
const errors = ref({})
const saving = ref(false)
const titleInput = ref(null)

function addDays(ymd, n) {
  const [y, m, d] = ymd.split('-').map(Number)
  const dt = new Date(Date.UTC(y, m - 1, d + n))
  return dt.toISOString().slice(0, 10)
}
function nextHour() {
  const d = new Date()
  d.setMinutes(0, 0, 0)
  d.setHours(d.getHours() + 1)
  const p = (n) => String(n).padStart(2, '0')
  const f = (x) => `${x.getFullYear()}-${p(x.getMonth() + 1)}-${p(x.getDate())}T${p(x.getHours())}:00`
  return [f(d), f(new Date(d.getTime() + 3600000))]
}

function blank() {
  const [s, e] = nextHour()
  return { title: '', allDay: false, start: s, end: e, location: '', description: '', color: 'indigo', reminders: [{ minutes_before: 10, channels: ['in_app'] }] }
}

function load() {
  errors.value = {}
  if (props.event) {
    const ev = props.event
    const allDay = !!ev.allDay
    draft.value = {
      title: ev.title || '',
      allDay,
      start: allDay ? ev.start.slice(0, 10) : ev.start.slice(0, 16),
      // An all-day event's stored end is exclusive; the form shows the last day.
      end: allDay ? addDays((ev.end || addDays(ev.start.slice(0, 10), 1)).slice(0, 10), -1) : (ev.end || ev.start).slice(0, 16),
      location: ev.location || '',
      description: ev.description || '',
      color: ev.color || 'indigo',
      reminders: (ev.reminders || []).map(r => ({ minutes_before: r.minutes_before, channels: [...r.channels] })),
    }
  } else if (props.initial) {
    const i = props.initial
    const d = blank()
    if (i.allDay) {
      d.allDay = true
      d.start = i.start.slice(0, 10)
      d.end = i.end ? addDays(i.end.slice(0, 10), -1) : d.start
    } else {
      d.start = i.start.slice(0, 16)
      d.end = i.end ? i.end.slice(0, 16) : d.start
    }
    draft.value = d
  } else {
    draft.value = blank()
  }
}

watch(() => props.show, async (v) => {
  if (v) {
    load()
    await nextTick()
    titleInput.value?.focus()
    window.addEventListener('keydown', onKey)
  } else {
    window.removeEventListener('keydown', onKey)
  }
})
onBeforeUnmount(() => window.removeEventListener('keydown', onKey))
function onKey(e) {
  if (e.key === 'Escape') emit('close')
}

function setAllDay(on) {
  const d = draft.value
  const day = d.start.slice(0, 10)
  d.allDay = on
  if (on) {
    d.start = day
    d.end = d.end.slice(0, 10) >= day ? d.end.slice(0, 10) : day
  } else {
    d.start = `${day}T09:00`
    d.end = `${day}T10:00`
  }
}

const disabled = computed(() => props.readOnly || saving.value)

function payload() {
  const d = draft.value
  const body = {
    title: d.title.trim(),
    description: d.description.trim() || null,
    location: d.location.trim() || null,
    all_day: d.allDay,
    color: d.color,
    reminders: d.reminders,
  }
  if (d.allDay) {
    body.starts_at = `${d.start}T00:00:00+08:00`
    body.ends_at = `${addDays(d.end, 1)}T00:00:00+08:00`
  } else {
    body.starts_at = `${d.start}:00+08:00`
    body.ends_at = `${d.end}:00+08:00`
  }
  return body
}

async function save() {
  errors.value = {}
  const d = draft.value
  if (!d.title.trim()) { errors.value = { title: ['Add a title.'] }; titleInput.value?.focus(); return }
  if (d.end < d.start) { errors.value = { ends_at: ['The end must be after the start.'] }; return }
  saving.value = true
  try {
    const { data } = isNew.value
      ? await axios.post(route('calendar.events.store'), payload())
      : await axios.patch(route('calendar.events.update', props.event.eventId), payload())
    emit('saved', data.event)
    emit('close')
  } catch (e) {
    if (e.response?.status === 422) errors.value = e.response.data.errors || {}
    else notifyError(errorMessage(e))
  } finally {
    saving.value = false
  }
}

function remove() {
  confirmThen({
    title: 'Delete this event?',
    text: props.event?.source === 'google' || props.event?.syncStatus === 'synced'
      ? 'It will also be removed from your Google Calendar.'
      : 'This cannot be undone.',
    confirmText: 'Delete',
    destructive: true,
  }, async () => {
    try {
      await axios.delete(route('calendar.events.destroy', props.event.eventId)) // confirm-ok: runs inside confirmThen() above
      emit('deleted', props.event.eventId)
      emit('close')
    } catch (e) {
      notifyError(errorMessage(e))
    }
  })
}

const err = (k) => errors.value[k]?.[0]
const inputCls = 'w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500 disabled:bg-slate-50 disabled:text-slate-500'
</script>

<template>
  <Teleport to="body">
    <Transition
      enter-active-class="transition ease-out duration-150"
      enter-from-class="opacity-0"
      enter-to-class="opacity-100"
      leave-active-class="transition ease-in duration-100"
      leave-from-class="opacity-100"
      leave-to-class="opacity-0"
    >
      <div v-if="show" class="fixed inset-0 z-50 flex items-end justify-end sm:items-stretch">
        <div class="absolute inset-0 bg-slate-900/40" @click="emit('close')" />

        <section
          class="relative flex max-h-[92vh] w-full flex-col rounded-t-2xl bg-white shadow-xl sm:max-h-none sm:w-[420px] sm:rounded-none"
          role="dialog"
          aria-modal="true"
          :aria-label="isNew ? 'New event' : 'Event details'"
        >
          <header class="flex items-center justify-between border-b border-slate-100 px-5 py-4">
            <h3 class="font-heading text-base font-semibold text-indigo-900">
              {{ readOnly ? 'Event details' : isNew ? 'New event' : 'Edit event' }}
            </h3>
            <button type="button" class="rounded-md p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-600" aria-label="Close" @click="emit('close')">
              <XMarkIcon class="h-5 w-5" />
            </button>
          </header>

          <div class="flex-1 space-y-4 overflow-y-auto px-5 py-4">
            <div>
              <input ref="titleInput" v-model="draft.title" type="text" maxlength="200" :disabled="disabled" placeholder="Add title" :class="[inputCls, 'text-base font-medium']" @keydown.enter.prevent="save">
              <p v-if="err('title')" class="mt-1 text-xs text-red-600">{{ err('title') }}</p>
            </div>

            <label class="flex items-center gap-2 text-sm text-slate-700">
              <input type="checkbox" class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" :checked="draft.allDay" :disabled="disabled" @change="setAllDay($event.target.checked)">
              All day
            </label>

            <div class="grid grid-cols-1 gap-3">
              <div>
                <label class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">Starts</label>
                <input v-model="draft.start" :type="draft.allDay ? 'date' : 'datetime-local'" :disabled="disabled" :class="inputCls">
                <p v-if="err('starts_at')" class="mt-1 text-xs text-red-600">{{ err('starts_at') }}</p>
              </div>
              <div>
                <label class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">Ends</label>
                <input v-model="draft.end" :type="draft.allDay ? 'date' : 'datetime-local'" :min="draft.start" :disabled="disabled" :class="inputCls">
                <p v-if="err('ends_at')" class="mt-1 text-xs text-red-600">{{ err('ends_at') }}</p>
              </div>
            </div>

            <div>
              <label class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">Location</label>
              <input v-model="draft.location" type="text" maxlength="255" :disabled="disabled" placeholder="Add location" :class="inputCls">
            </div>

            <div>
              <label class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">Notes</label>
              <textarea v-model="draft.description" rows="3" maxlength="5000" :disabled="disabled" placeholder="Add notes" :class="inputCls" />
            </div>

            <div>
              <label class="mb-1.5 block text-xs font-semibold uppercase tracking-wide text-slate-500">Color</label>
              <div class="flex gap-2">
                <button
                  v-for="c in COLORS"
                  :key="c.key"
                  type="button"
                  :disabled="disabled"
                  :aria-label="c.label"
                  :aria-pressed="draft.color === c.key"
                  class="h-6 w-6 rounded-full ring-offset-2 transition"
                  :class="draft.color === c.key ? 'ring-2 ring-slate-400' : 'hover:scale-110'"
                  :style="{ backgroundColor: c.hex }"
                  @click="draft.color = c.key"
                />
              </div>
            </div>

            <div>
              <label class="mb-1.5 block text-xs font-semibold uppercase tracking-wide text-slate-500">Reminders</label>
              <ReminderEditor v-model="draft.reminders" :disabled="disabled" />
              <p v-if="err('reminders')" class="mt-1 text-xs text-red-600">{{ err('reminders') }}</p>
            </div>

            <p v-if="event?.source === 'google'" class="text-xs text-slate-500">This event comes from your Google Calendar. Changes sync back to Google.</p>
            <p v-if="readOnly && event?.recurring" class="text-xs text-slate-500">Recurring Google events can only be edited in Google Calendar.</p>
          </div>

          <footer class="flex items-center gap-2 border-t border-slate-100 px-5 py-3">
            <AppButton v-if="!isNew && !readOnly" variant="ghost" size="sm" @click="remove">
              <TrashIcon class="h-4 w-4" /> Delete
            </AppButton>
            <div class="ml-auto flex items-center gap-2">
              <AppButton variant="secondary" size="sm" @click="emit('close')">{{ readOnly ? 'Close' : 'Cancel' }}</AppButton>
              <AppButton v-if="!readOnly" size="sm" :loading="saving" @click="save">Save</AppButton>
            </div>
          </footer>
        </section>
      </div>
    </Transition>
  </Teleport>
</template>
