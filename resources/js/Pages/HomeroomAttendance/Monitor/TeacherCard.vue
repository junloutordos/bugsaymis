<script setup>
import { computed } from 'vue'
import AppButton from '@/Components/AppButton.vue'
import { BellAlertIcon, ChevronRightIcon, CheckCircleIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  teacher: { type: Object, required: true },
  reminding: { type: Boolean, default: false },
})
defineEmits(['remind', 'open'])

const initials = computed(() => props.teacher.name.split(/\s+/).filter(Boolean).slice(0, 2).map(w => w[0]).join('').toUpperCase())
const tone = computed(() => {
  const r = props.teacher.rate
  if (r === null) return { bar: 'bg-slate-300', text: 'text-slate-400' }
  return r >= 90 ? { bar: 'bg-emerald-500', text: 'text-emerald-600' } : r >= 70 ? { bar: 'bg-amber-500', text: 'text-amber-600' } : { bar: 'bg-red-500', text: 'text-red-600' }
})

const reminded = computed(() => {
  const at = props.teacher.last_reminded
  if (!at) return null
  const d = new Date(at)
  const sameDay = d.toDateString() === new Date().toDateString()
  return { sameDay, text: sameDay ? `Reminded today ${d.toLocaleTimeString('en-PH', { hour: 'numeric', minute: '2-digit' })}` : `Reminded ${d.toLocaleDateString('en-PH', { month: 'short', day: 'numeric' })}` }
})

const shortDate = d => new Date(d + 'T00:00:00').toLocaleDateString('en-PH', { month: 'short', day: 'numeric' })
</script>

<template>
  <div class="group rounded-xl bg-white ring-1 ring-slate-200/70 shadow-sm transition hover:shadow-md hover:ring-slate-300">
    <button type="button" class="flex w-full items-start gap-3 p-4 text-left" @click="$emit('open', teacher)">
      <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-slate-100 text-sm font-semibold text-slate-600">{{ initials }}</span>
      <div class="min-w-0 flex-1">
        <div class="flex items-center justify-between gap-2">
          <h4 class="truncate text-sm font-semibold text-slate-800">{{ teacher.name }}</h4>
          <span class="shrink-0 text-sm font-semibold tabular-nums" :class="tone.text">{{ teacher.rate !== null ? teacher.rate + '%' : '—' }}</span>
        </div>
        <div class="mt-1.5 h-1.5 w-full rounded-full bg-slate-100">
          <div class="h-1.5 rounded-full transition-all" :class="tone.bar" :style="{ width: (teacher.rate ?? 0) + '%' }"></div>
        </div>
        <div class="mt-2 text-xs text-slate-500">
          <template v-if="teacher.missing">
            <span class="font-semibold text-red-600">{{ teacher.missing }}</span> of {{ teacher.logged + teacher.missing }} meetings not logged
          </template>
          <span v-else class="inline-flex items-center gap-1 text-emerald-600"><CheckCircleIcon class="h-3.5 w-3.5" /> All caught up</span>
          <span v-if="teacher.waived" class="text-slate-400"> · {{ teacher.waived }} excused</span>
        </div>
        <ul v-if="teacher.missing" class="mt-2 space-y-1">
          <li v-for="s in teacher.subjects.filter(x => x.missing)" :key="s.key" class="text-[11px] leading-snug text-slate-600">
            <span class="font-medium text-slate-700">{{ s.name }}</span>
            <span class="text-slate-400"> · {{ s.dates.slice(0, 4).map(shortDate).join(', ') }}<template v-if="s.dates.length > 4"> +{{ s.dates.length - 4 }}</template></span>
          </li>
        </ul>
      </div>
      <ChevronRightIcon class="mt-1 h-4 w-4 shrink-0 text-slate-300 transition group-hover:text-slate-500" />
    </button>
    <div v-if="teacher.missing" class="flex items-center justify-between gap-2 border-t border-slate-100 px-4 py-2">
      <span class="text-[11px]" :class="reminded?.sameDay ? 'text-emerald-600' : 'text-slate-400'">{{ reminded?.text ?? 'Not reminded yet' }}</span>
      <AppButton size="sm" variant="secondary" :disabled="reminding || reminded?.sameDay" @click="$emit('remind', teacher)">
        <BellAlertIcon class="h-3.5 w-3.5" /> Remind
      </AppButton>
    </div>
  </div>
</template>
