<script setup>
// One employee and their unreturned passes; expands to the per-pass actions.
import { ref } from 'vue'
import { ChevronDownIcon, BellAlertIcon, LockOpenIcon, ClockIcon } from '@heroicons/vue/24/outline'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import { fmtDate, plural, initials } from './returnFormat'

const props = defineProps({
  employee: { type: Object, required: true },
  selected: { type: Boolean, default: false },
  blockOn: { type: Boolean, default: false },
  ownId: { type: Number, default: null },
})
defineEmits(['toggle', 'remind', 'release', 'record', 'resolve'])

const open = ref(false)
const isOwn = () => props.ownId === props.employee.user_id
</script>

<template>
  <li :class="['transition-colors', selected ? 'bg-indigo-50/50' : '']">
    <div class="flex items-start gap-3 px-4 py-3.5 sm:items-center sm:px-5">
      <input type="checkbox" :checked="selected" :aria-label="`Select ${employee.name}`" @change="$emit('toggle')"
             class="mt-2.5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500 sm:mt-0" />

      <button type="button" class="flex min-w-0 flex-1 items-start gap-3 text-left sm:items-center" :aria-expanded="open" @click="open = !open">
        <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-indigo-100 text-sm font-bold text-indigo-700" aria-hidden="true">{{ initials(employee.name) }}</span>
        <span class="min-w-0 flex-1">
          <span class="block font-medium text-slate-900 sm:truncate">{{ employee.name }}</span>
          <span class="block text-xs text-slate-500 sm:truncate">{{ employee.category || 'No category' }}<template v-if="employee.division"> · {{ employee.division }}</template></span>
        </span>
        <span class="flex shrink-0 flex-col items-end gap-1 sm:flex-row sm:items-center sm:gap-6">
          <AppBadge :color="employee.overdue_count ? 'red' : 'amber'">{{ plural(employee.count, 'pass', 'passes') }}</AppBadge>
          <span class="text-xs text-slate-500 sm:w-28 sm:text-right">oldest {{ plural(employee.oldest_days, 'day') }}</span>
          <span class="hidden w-32 text-right text-xs text-slate-500 md:block">{{ employee.last_reminded ? `Reminded ${fmtDate(employee.last_reminded, { month: 'short', day: 'numeric' })}` : 'Not reminded' }}</span>
        </span>
        <ChevronDownIcon :class="['mt-1 h-4 w-4 shrink-0 text-slate-400 transition-transform sm:mt-0', open ? 'rotate-180' : '']" aria-hidden="true" />
      </button>
    </div>

    <div v-if="open" class="border-t border-slate-100 bg-slate-50/70 px-4 py-3 sm:px-5 sm:pl-16">
      <ul class="space-y-2">
        <li v-for="p in employee.passes" :key="p.gatepass_id" class="flex flex-col gap-3 rounded-lg bg-white p-3 ring-1 ring-slate-200/70 lg:flex-row lg:items-center">
          <div class="min-w-0 flex-1">
            <p class="text-sm font-medium text-slate-800">
              {{ fmtDate(p.date, { weekday: 'short', month: 'short', day: 'numeric' }) }} · {{ p.type || 'Gate pass' }}
              <span class="ml-1 font-mono text-xs font-normal text-slate-500">{{ p.controlno }}</span>
            </p>
            <p class="text-xs text-slate-500 lg:truncate">
              {{ p.destination || '—' }} · applied {{ p.applied_out || '—' }} to {{ p.applied_in || '—' }}
              · <span :class="p.overdue ? 'font-semibold text-rose-600' : 'text-amber-600'">{{ p.overdue ? `${plural(p.working_days, 'working day')} unreturned` : 'within grace period' }}</span>
            </p>
          </div>
          <div v-if="!isOwn()" class="flex flex-wrap gap-2">
            <AppButton size="sm" @click="$emit('record', p)"><ClockIcon class="h-3.5 w-3.5" />Record time</AppButton>
            <AppButton size="sm" variant="secondary" @click="$emit('resolve', p, 'not_used')">Not used</AppButton>
            <AppButton size="sm" variant="ghost" @click="$emit('resolve', p, 'waived')">Waive</AppButton>
          </div>
          <p v-else class="text-xs text-slate-400">Another HR user must settle your own pass.</p>
        </li>
      </ul>
      <div class="mt-3 flex flex-wrap items-center gap-2">
        <AppButton size="sm" variant="secondary" :disabled="!employee.overdue_count" @click="$emit('remind')"><BellAlertIcon class="h-3.5 w-3.5" />Send reminder</AppButton>
        <AppButton v-if="blockOn && !isOwn() && !employee.released && employee.overdue_count" size="sm" variant="secondary" @click="$emit('release')"><LockOpenIcon class="h-3.5 w-3.5" />Release DTR</AppButton>
        <AppBadge v-if="employee.released" color="slate">DTR released</AppBadge>
      </div>
    </div>
  </li>
</template>
