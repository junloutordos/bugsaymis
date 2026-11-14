<script setup>
import { ChevronLeftIcon, ChevronRightIcon, PlusIcon, Squares2X2Icon } from '@heroicons/vue/24/outline'
import AppButton from '@/Components/AppButton.vue'

defineProps({
  title: { type: String, default: '' },
  view: { type: String, default: 'dayGridMonth' },
  canCreate: { type: Boolean, default: true },
  loading: { type: Boolean, default: false },
})
defineEmits(['today', 'prev', 'next', 'view', 'create', 'toggle-rail'])

const VIEWS = [
  { key: 'dayGridMonth', label: 'Month', hint: 'M' },
  { key: 'timeGridWeek', label: 'Week', hint: 'W' },
  { key: 'timeGridDay', label: 'Day', hint: 'D' },
  { key: 'listWeek', label: 'Agenda', hint: 'A' },
]
</script>

<template>
  <div class="flex flex-wrap items-center gap-x-3 gap-y-2 border-b border-slate-100 px-4 py-3">
    <button type="button" class="rounded-lg border border-slate-200 p-2 text-slate-600 hover:bg-slate-50 lg:hidden" aria-label="Show calendars" @click="$emit('toggle-rail')">
      <Squares2X2Icon class="h-4 w-4" />
    </button>

    <AppButton size="sm" variant="secondary" @click="$emit('today')">Today</AppButton>
    <div class="flex items-center">
      <button type="button" class="rounded-lg p-1.5 text-slate-500 hover:bg-slate-100" aria-label="Previous" title="Previous (←)" @click="$emit('prev')">
        <ChevronLeftIcon class="h-5 w-5" />
      </button>
      <button type="button" class="rounded-lg p-1.5 text-slate-500 hover:bg-slate-100" aria-label="Next" title="Next (→)" @click="$emit('next')">
        <ChevronRightIcon class="h-5 w-5" />
      </button>
    </div>
    <h2 class="font-heading text-base font-semibold text-indigo-900 sm:text-lg">{{ title }}</h2>

    <div class="ml-auto flex items-center gap-2">
      <div class="inline-flex rounded-lg bg-slate-100 p-0.5" role="tablist" aria-label="Calendar view">
        <button
          v-for="v in VIEWS"
          :key="v.key"
          type="button"
          role="tab"
          :aria-selected="view === v.key"
          :title="`${v.label} (${v.hint})`"
          class="rounded-md px-2.5 py-1 text-xs font-medium transition sm:px-3 sm:text-sm"
          :class="view === v.key ? 'bg-white text-indigo-700 shadow-sm' : 'text-slate-600 hover:text-slate-900'"
          @click="$emit('view', v.key)"
        >
          {{ v.label }}
        </button>
      </div>
      <AppButton v-if="canCreate" size="sm" title="New event (C)" @click="$emit('create')">
        <PlusIcon class="h-4 w-4" /> <span class="hidden sm:inline">New event</span>
      </AppButton>
    </div>
  </div>
  <div class="h-0.5 overflow-hidden bg-transparent">
    <div v-if="loading" class="h-full w-1/3 animate-pulse rounded bg-indigo-500" />
  </div>
</template>
