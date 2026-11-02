<script setup>
import { computed } from 'vue'

const props = defineProps({ flag: Object })

const LABELS = {
  missing_salary: 'No salary',
  negative_net: 'Negative net',
  low_net: 'Low net',
  net_change: 'Net changed',
  lates_not_posted: 'Lates not posted',
  new_hire: 'New hire',
  separation: 'Separation',
  has_override: 'Override',
  not_on_roster: 'Not on roster',
  loan_not_applied: 'Loan differs',
  loan_ending: 'Loan ending',
}
const TONE = {
  error: 'bg-danger-50 text-danger-600',
  warn: 'bg-warning-50 text-warning-700',
  info: 'bg-slate-100 text-slate-600',
}

const label = computed(() => LABELS[props.flag.code] ?? props.flag.code)
const tone = computed(() => TONE[props.flag.severity] ?? TONE.info)
</script>

<template>
  <span :title="flag.message" :class="['inline-flex items-center rounded-full px-1.5 py-0.5 text-[10px] font-medium leading-none', tone]">{{ label }}</span>
</template>
