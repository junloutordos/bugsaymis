<script setup>
import { computed } from 'vue'
import { CheckBadgeIcon } from '@heroicons/vue/24/solid'
import { formatSignedAt } from '@/Utils/signatureDate'

// Two columns: signature image | "Digitally signed by" / name / date & time.
// Used for every on-screen digital signature so they all read the same.
const props = defineProps({
  image:      { type: String, default: null },
  name:       { type: String, default: null },
  position:   { type: String, default: null },
  signedAt:   { type: String, default: null },
  historical: { type: Boolean, default: false },
  compact:    { type: Boolean, default: false },
})

const label = computed(() => (props.historical ? 'Recorded signature by' : 'Digitally signed by'))
const when = computed(() => formatSignedAt(props.signedAt))
</script>

<template>
  <div class="flex items-stretch overflow-hidden rounded-xl ring-1 ring-slate-200/70 bg-white shadow-sm">
    <div v-if="image"
      class="flex shrink-0 items-center justify-center border-r border-slate-200 bg-slate-50"
      :class="compact ? 'w-28 px-2 py-1.5' : 'w-40 px-3 py-2'">
      <img :src="image" alt="Signature" class="theme-light bg-white object-contain" :class="compact ? 'max-h-9' : 'max-h-12'" />
    </div>
    <div class="min-w-0 flex-1" :class="compact ? 'px-3 py-1.5' : 'px-4 py-2.5'">
      <p class="flex items-center gap-1 text-[11px] font-semibold tracking-wide text-slate-500">
        <CheckBadgeIcon class="h-3.5 w-3.5 shrink-0" :class="historical ? 'text-slate-400' : 'text-emerald-600'" />
        {{ label }}
      </p>
      <p class="mt-0.5 truncate text-sm font-semibold text-slate-900">{{ name || '—' }}</p>
      <p v-if="position && !compact" class="truncate text-xs text-slate-500">{{ position }}</p>
      <p v-if="when" class="mt-0.5 text-xs tabular-nums text-slate-500">{{ when }}</p>
    </div>
  </div>
</template>
