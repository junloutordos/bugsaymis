<script setup>
import { ref } from 'vue'
import axios from 'axios'
import { PlusIcon } from '@heroicons/vue/24/outline'
import { notifyError, errorMessage } from '@/Composables/useConfirm'

defineProps({ disabled: { type: Boolean, default: false } })
const emit = defineEmits(['created'])

const title = ref('')
const busy = ref(false)

// One hour starting at the next full hour, Manila wall-clock.
function nextHourRange() {
  const start = new Date()
  start.setMinutes(0, 0, 0)
  start.setHours(start.getHours() + 1)
  const end = new Date(start.getTime() + 3600000)
  const iso = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}T${String(d.getHours()).padStart(2, '0')}:00:00+08:00`
  return [iso(start), iso(end)]
}

async function submit() {
  const t = title.value.trim()
  if (!t || busy.value) return
  busy.value = true
  try {
    const [starts_at, ends_at] = nextHourRange()
    const { data } = await axios.post(route('calendar.events.store'), {
      title: t, starts_at, ends_at, all_day: false, color: 'indigo',
      reminders: [{ minutes_before: 10, channels: ['in_app'] }],
    })
    title.value = ''
    emit('created', data.event)
  } catch (e) {
    notifyError(errorMessage(e))
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <form class="relative" @submit.prevent="submit">
    <PlusIcon class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
    <input
      v-model="title"
      type="text"
      maxlength="200"
      :disabled="disabled || busy"
      placeholder="Quick add — type a title, press Enter"
      class="w-full rounded-lg border border-slate-200 bg-white py-2 pl-9 pr-3 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500 disabled:bg-slate-50"
      aria-label="Quick add event"
    >
  </form>
</template>
