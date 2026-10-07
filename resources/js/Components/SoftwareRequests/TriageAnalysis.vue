<script setup>
import { computed } from 'vue'
import { ExclamationTriangleIcon, ArrowPathIcon, PlusIcon } from '@heroicons/vue/24/outline'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import { TYPE_META } from './meta'

const props = defineProps({
  triage:       { type: Object, default: null },
  triageStatus: { type: String, required: true },
  triageError:  { type: String, default: null },
})
const emit = defineEmits(['retry', 'ask'])

const working = computed(() => ['pending', 'running'].includes(props.triageStatus) && !props.triage)
const failed = computed(() => props.triageStatus === 'failed' && !props.triage)

const RISK_DOT = { low: 'bg-slate-300', medium: 'bg-amber-500', high: 'bg-red-500' }
const EFFORT = { S: 'Small', M: 'Medium', L: 'Large' }
const CONFIDENCE_COLOR = { low: 'amber', medium: 'slate', high: 'green' }
</script>

<template>
  <div v-if="working" class="flex items-center gap-3 rounded-2xl bg-white p-6 shadow-sm ring-1 ring-slate-200/70" role="status">
    <ArrowPathIcon class="h-5 w-5 animate-spin text-indigo-600 motion-reduce:animate-none" />
    <div>
      <p class="text-sm font-medium text-slate-800">Analysing the request…</p>
      <p class="text-xs text-slate-500">This usually takes under a minute. This page refreshes on its own.</p>
    </div>
  </div>

  <div v-else-if="failed" class="rounded-2xl border border-red-100 bg-red-50/50 p-6">
    <p class="text-sm font-semibold text-red-700">The analysis could not be completed</p>
    <p v-if="triageError" class="mt-1 text-xs text-red-600/80">{{ triageError }}</p>
    <p class="mt-2 text-sm text-slate-600">You can still review the request yourself and write the plan below, or try the analysis again.</p>
    <AppButton size="sm" variant="secondary" class="mt-3" @click="emit('retry')"><ArrowPathIcon class="h-4 w-4" />Run analysis again</AppButton>
  </div>

  <div v-else-if="triage" class="space-y-4">
    <div v-if="triage.overlap?.length" class="flex gap-3 rounded-2xl border border-amber-200 bg-amber-50/70 p-4">
      <ExclamationTriangleIcon class="mt-0.5 h-5 w-5 shrink-0 text-amber-600" />
      <div class="min-w-0">
        <p class="text-sm font-semibold text-amber-900">This may overlap with existing modules</p>
        <ul class="mt-1.5 space-y-1">
          <li v-for="o in triage.overlap" :key="o.module" class="text-sm text-amber-900/90"><span class="font-medium">{{ o.module }}</span> — {{ o.reason }}</li>
        </ul>
      </div>
    </div>

    <section class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70">
      <div class="flex flex-wrap items-center gap-2">
        <h3 class="font-heading text-sm font-semibold text-slate-800">Summary</h3>
        <AppBadge color="indigo">{{ TYPE_META[triage.classification.type]?.label }}</AppBadge>
        <AppBadge :color="CONFIDENCE_COLOR[triage.classification.confidence]">{{ triage.classification.confidence }} confidence</AppBadge>
        <AppBadge color="slate">Effort: {{ EFFORT[triage.effort] }}</AppBadge>
      </div>
      <p class="mt-3 text-sm leading-relaxed text-slate-700">{{ triage.summary }}</p>
    </section>

    <section v-if="triage.flow_steps?.length" class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70">
      <h3 class="font-heading text-sm font-semibold text-slate-800">Flow as understood</h3>
      <ol class="mt-3 space-y-2">
        <li v-for="(s, i) in triage.flow_steps" :key="i" class="flex gap-3 text-sm text-slate-700">
          <span class="flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-indigo-50 text-[11px] font-semibold text-indigo-700">{{ i + 1 }}</span>{{ s }}
        </li>
      </ol>
    </section>

    <section class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70">
      <h3 class="font-heading text-sm font-semibold text-slate-800">Impact</h3>
      <dl class="mt-3 grid gap-4 sm:grid-cols-3">
        <div v-for="[label, items] in [['Tables', triage.impact.tables], ['Routes', triage.impact.routes], ['Roles and permissions', triage.impact.roles_permissions]]" :key="label">
          <dt class="text-xs font-medium text-slate-500">{{ label }}</dt>
          <dd class="mt-1.5 space-y-1">
            <p v-if="!items.length" class="text-sm text-slate-400">None noted</p>
            <p v-for="i in items" :key="i" class="break-words font-mono text-xs text-slate-700">{{ i }}</p>
          </dd>
        </div>
      </dl>
    </section>

    <section v-if="triage.risks?.length" class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70">
      <h3 class="font-heading text-sm font-semibold text-slate-800">Risks</h3>
      <ul class="mt-3 space-y-2">
        <li v-for="(r, i) in triage.risks" :key="i" class="flex gap-3 text-sm text-slate-700">
          <span :class="['mt-1.5 h-2 w-2 shrink-0 rounded-full', RISK_DOT[r.level]]" :title="`${r.level} risk`"></span>
          <span><span class="sr-only">{{ r.level }} risk: </span>{{ r.text }}</span>
        </li>
      </ul>
    </section>

    <section v-if="triage.questions?.length" class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70">
      <h3 class="font-heading text-sm font-semibold text-slate-800">Open questions</h3>
      <ul class="mt-3 space-y-2">
        <li v-for="(q, i) in triage.questions" :key="i" class="flex items-start justify-between gap-3 text-sm text-slate-700">
          <span>{{ q }}</span>
          <button type="button" class="inline-flex shrink-0 items-center gap-1 rounded-md px-2 py-1 text-xs font-medium text-indigo-700 hover:bg-indigo-50" @click="emit('ask', q)">
            <PlusIcon class="h-3.5 w-3.5" />Ask requester
          </button>
        </li>
      </ul>
    </section>
  </div>
</template>
