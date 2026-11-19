<script setup>
import { PaperClipIcon } from '@heroicons/vue/24/outline'

// Conversation on one statement. `evidenceHref(message)` builds the proxy link so the same thread serves employee and HR pages.
defineProps({
  messages:     { type: Array, default: () => [] },
  evidenceHref: { type: Function, default: null },
})

const KIND = {
  confirm:  'Confirmed the statement',
  concern:  'Raised a concern',
  reply:    'Replied',
  decision: 'Decision',
}
const DECISION = { accepted: 'Accepted', adjusted: 'Adjusted', declined: 'Declined' }
const DECISION_CLASS = { accepted: 'bg-green-50 text-green-700', adjusted: 'bg-blue-50 text-blue-700', declined: 'bg-slate-100 text-slate-600' }

const stamp = (v) => new Date(v).toLocaleString('en-PH', { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' })
const day = (d) => new Date(`${d}T00:00:00`).toLocaleDateString('en-PH', { month: 'short', day: 'numeric' })
</script>

<template>
  <ol v-if="messages.length" class="space-y-3">
    <li v-for="m in messages" :key="m.id" class="flex" :class="m.mine ? 'justify-end' : 'justify-start'">
      <div class="max-w-[92%] rounded-xl border px-4 py-3 sm:max-w-[80%]" :class="m.mine ? 'border-indigo-100 bg-indigo-50/60' : 'border-slate-200 bg-white'">
        <p class="flex flex-wrap items-center gap-x-2 text-xs text-slate-500">
          <span class="font-medium text-slate-700">{{ m.author ?? 'HR' }}</span>
          <span>{{ KIND[m.kind] }}</span>
          <span v-if="m.revision > 1" class="rounded bg-slate-100 px-1.5 py-0.5 text-[10px] font-medium text-slate-500">Revision {{ m.revision }}</span>
          <span class="ml-auto">{{ stamp(m.at) }}</span>
        </p>
        <span v-if="m.decision" class="mt-1.5 inline-block rounded-full px-2 py-0.5 text-xs font-medium" :class="DECISION_CLASS[m.decision]">{{ DECISION[m.decision] }}</span>
        <p v-if="m.body" class="mt-1.5 whitespace-pre-line text-sm text-slate-800">{{ m.body }}</p>
        <p v-if="m.days?.length" class="mt-2 flex flex-wrap gap-1">
          <span v-for="d in m.days" :key="d" class="rounded bg-slate-100 px-1.5 py-0.5 text-xs text-slate-600">{{ day(d) }}</span>
        </p>
        <a v-if="m.has_evidence && evidenceHref" :href="evidenceHref(m)" target="_blank" rel="noopener"
          class="mt-2 inline-flex items-center gap-1 text-xs font-medium text-indigo-600 hover:text-indigo-700">
          <PaperClipIcon class="h-3.5 w-3.5" />View evidence
        </a>
      </div>
    </li>
  </ol>
  <p v-else class="text-sm text-slate-500">No messages yet.</p>
</template>
