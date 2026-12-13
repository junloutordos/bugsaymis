<script setup>
import { XMarkIcon } from '@heroicons/vue/24/outline'
import LiveAvatar from './LiveAvatar.vue'
import { timeAgo } from './format'

defineProps({
  person: { type: Object, default: null },
  place: { type: Object, default: null },
})
defineEmits(['close', 'select-person'])
</script>

<template>
  <div v-if="place" class="rounded-xl bg-white p-4 shadow-lg ring-1 ring-slate-200">
    <div class="flex items-start justify-between gap-3">
      <div v-if="person" class="flex min-w-0 items-center gap-3">
        <LiveAvatar :person="person" size="lg" />
        <div class="min-w-0">
          <p class="truncate text-sm font-semibold text-slate-900">{{ person.name }}</p>
          <p class="text-xs text-slate-500">{{ person.state === 'active' ? 'Active now' : 'Idle' }} · {{ place.label }}<span v-if="place.approximate"> (approximate)</span></p>
        </div>
      </div>
      <p v-else class="text-sm font-semibold text-slate-900">{{ place.label }} <span class="font-normal text-slate-500">· {{ place.people.length }} staff</span></p>
      <button type="button" class="rounded p-1 text-slate-400 hover:text-slate-700" aria-label="Close" @click="$emit('close')"><XMarkIcon class="h-4 w-4" /></button>
    </div>

    <ul v-if="person" class="mt-3 divide-y divide-slate-100">
      <li v-for="(d, i) in person.devices" :key="i" class="flex items-center justify-between gap-3 py-2 text-xs">
        <span class="min-w-0">
          <span class="font-medium capitalize text-slate-700">{{ d.device }}</span>
          <span class="text-slate-500"> · {{ d.os }} · {{ d.browser }}</span>
          <span class="block truncate text-slate-500">{{ d.module ?? '—' }}</span>
        </span>
        <span class="shrink-0 text-slate-400">{{ timeAgo(d.last_activity) }}</span>
      </li>
    </ul>
    <ul v-else class="mt-3 max-h-64 space-y-1 overflow-y-auto">
      <li v-for="p in place.people" :key="p.id">
        <button type="button" class="flex w-full items-center gap-3 rounded-lg px-2 py-1.5 text-left hover:bg-slate-50" @click="$emit('select-person', { person: p, place })">
          <LiveAvatar :person="p" />
          <span class="truncate text-sm text-slate-700">{{ p.name }}</span>
        </button>
      </li>
    </ul>
  </div>
</template>
