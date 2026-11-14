<script setup>
import { PlusIcon, XMarkIcon } from '@heroicons/vue/24/outline'

const model = defineModel({ type: Array, default: () => [] })
defineProps({ disabled: { type: Boolean, default: false } })

const OFFSETS = [
  { value: 0, label: 'At start' },
  { value: 10, label: '10 minutes before' },
  { value: 30, label: '30 minutes before' },
  { value: 60, label: '1 hour before' },
  { value: 1440, label: '1 day before' },
]
const CHANNELS = [
  { key: 'in_app', label: 'In-app' },
  { key: 'email', label: 'Email' },
  { key: 'push', label: 'Push' },
]
const MAX = 5

function add() {
  if (model.value.length >= MAX) return
  const used = new Set(model.value.map(r => r.minutes_before))
  const next = OFFSETS.find(o => !used.has(o.value)) || OFFSETS[1]
  model.value = [...model.value, { minutes_before: next.value, channels: ['in_app'] }]
}
function remove(i) {
  model.value = model.value.filter((_, idx) => idx !== i)
}
function setOffset(i, v) {
  model.value = model.value.map((r, idx) => (idx === i ? { ...r, minutes_before: Number(v) } : r))
}
function toggleChannel(i, key) {
  model.value = model.value.map((r, idx) => {
    if (idx !== i) return r
    const has = r.channels.includes(key)
    const channels = has ? r.channels.filter(c => c !== key) : [...r.channels, key]
    return { ...r, channels: channels.length ? channels : r.channels } // keep at least one
  })
}
</script>

<template>
  <div class="space-y-2">
    <div v-for="(r, i) in model" :key="i" class="rounded-lg border border-slate-200 p-2.5">
      <div class="flex items-center gap-2">
        <select
          :value="r.minutes_before"
          :disabled="disabled"
          class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500"
          :aria-label="`Reminder ${i + 1} timing`"
          @change="setOffset(i, $event.target.value)"
        >
          <option v-for="o in OFFSETS" :key="o.value" :value="o.value">{{ o.label }}</option>
        </select>
        <button v-if="!disabled" type="button" class="rounded-md p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-600" :aria-label="`Remove reminder ${i + 1}`" @click="remove(i)">
          <XMarkIcon class="h-4 w-4" />
        </button>
      </div>
      <div class="mt-2 flex flex-wrap gap-1.5">
        <button
          v-for="c in CHANNELS"
          :key="c.key"
          type="button"
          :disabled="disabled"
          :aria-pressed="r.channels.includes(c.key)"
          class="rounded-full border px-2.5 py-0.5 text-xs font-medium transition"
          :class="r.channels.includes(c.key) ? 'border-indigo-200 bg-indigo-50 text-indigo-700' : 'border-slate-200 text-slate-500 hover:bg-slate-50'"
          @click="toggleChannel(i, c.key)"
        >
          {{ c.label }}
        </button>
      </div>
    </div>
    <button v-if="!disabled && model.length < MAX" type="button" class="inline-flex items-center gap-1 text-sm font-medium text-indigo-600 hover:text-indigo-700" @click="add">
      <PlusIcon class="h-4 w-4" /> Add reminder
    </button>
  </div>
</template>
