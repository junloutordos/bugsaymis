<script setup>
/* Watchtower Overview card: how many employees have set up two-step sign-in. Opens the MFA tab. */
import { computed } from 'vue'
import { ShieldCheckIcon, ArrowRightIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ mfa: { type: Object, required: true } })
defineEmits(['open'])

const percent = computed(() => Math.round(props.mfa.percent ?? 0))
const caption = computed(() => {
  if (props.mfa.state === 'voluntary') return 'Optional. No enforcement date set.'
  if (props.mfa.state === 'enforced') return 'Required for everyone.'
  const d = props.mfa.daysUntilEnforcement
  return d <= 0 ? 'Required today.' : d === 1 ? 'Required tomorrow.' : `Required in ${d} days.`
})
const urgent = computed(() => props.mfa.state === 'announced' && (props.mfa.daysUntilEnforcement ?? 99) <= 3 && props.mfa.notEnrolled > 0)
</script>

<template>
  <div class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70">
    <div class="flex items-start justify-between gap-3">
      <div class="flex items-center gap-3">
        <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-indigo-50 text-indigo-600"><ShieldCheckIcon class="h-5 w-5" /></span>
        <div>
          <p class="text-sm font-semibold text-slate-900">Two-step sign-in</p>
          <p :class="['text-xs', urgent ? 'font-medium text-amber-700' : 'text-slate-500']">{{ caption }}</p>
        </div>
      </div>
      <button type="button" class="inline-flex shrink-0 items-center gap-1 rounded-lg px-2.5 py-1.5 text-xs font-medium text-indigo-600 hover:bg-indigo-50" @click="$emit('open')">
        View<ArrowRightIcon class="h-3.5 w-3.5" />
      </button>
    </div>

    <div class="mt-4 flex items-end justify-between gap-4">
      <p class="text-3xl font-semibold tabular-nums leading-none text-slate-900">{{ percent }}<span class="text-lg text-slate-400">%</span></p>
      <p class="text-right text-xs text-slate-500">
        <span class="font-medium text-slate-700">{{ mfa.enrolled }}</span> of {{ mfa.employees }} set up<br />
        <span :class="mfa.notEnrolled ? 'font-medium text-amber-700' : ''">{{ mfa.notEnrolled }} not yet</span>
      </p>
    </div>
    <div class="mt-3 h-2 overflow-hidden rounded-full bg-slate-100" role="progressbar" :aria-valuenow="percent" aria-valuemin="0" aria-valuemax="100">
      <div class="h-full rounded-full bg-indigo-600 transition-all duration-500 motion-reduce:transition-none" :style="{ width: percent + '%' }" />
    </div>
  </div>
</template>
