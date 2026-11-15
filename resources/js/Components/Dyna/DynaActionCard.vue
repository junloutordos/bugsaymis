<script setup>
import { CheckCircleIcon, ExclamationTriangleIcon, XCircleIcon } from '@heroicons/vue/24/outline'

defineProps({ action: { type: Object, required: true } })
defineEmits(['confirm', 'cancel'])
</script>

<template>
  <div class="mt-3 overflow-hidden rounded-xl border border-slate-200 bg-white" role="group" :aria-label="action.preview?.title || 'Confirm action'">
    <div class="border-b border-slate-100 bg-slate-50 px-4 py-2.5 text-sm font-semibold text-slate-800">{{ action.preview?.title || 'Confirm this action' }}</div>

    <dl v-if="action.preview?.rows?.length" class="divide-y divide-slate-100 px-4 text-sm">
      <div v-for="r in action.preview.rows" :key="r.label" class="flex gap-3 py-2">
        <dt class="w-24 shrink-0 text-slate-500">{{ r.label }}</dt>
        <dd class="min-w-0 break-words text-slate-800">{{ r.value }}</dd>
      </div>
    </dl>

    <ul v-if="action.preview?.warnings?.length" class="space-y-1 px-4 pb-2 text-xs text-amber-700">
      <li v-for="w in action.preview.warnings" :key="w" class="flex gap-1.5"><ExclamationTriangleIcon class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />{{ w }}</li>
    </ul>

    <p v-if="action.error" class="px-4 pb-2 text-xs text-red-600" role="alert">{{ action.error }}</p>

    <div v-if="action.state === 'pending' || action.state === 'working'" class="flex justify-end gap-2 border-t border-slate-100 px-4 py-3">
      <button type="button" class="rounded-lg px-3 py-1.5 text-sm font-medium text-slate-600 hover:bg-slate-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 disabled:opacity-50" :disabled="action.state === 'working'" @click="$emit('cancel')">Cancel</button>
      <button type="button" class="rounded-lg bg-indigo-600 px-4 py-1.5 text-sm font-medium text-white hover:bg-indigo-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 focus-visible:ring-offset-2 disabled:opacity-60" :disabled="action.state === 'working'" @click="$emit('confirm')">
        {{ action.state === 'working' ? 'Working…' : 'Confirm' }}
      </button>
    </div>
    <p v-else-if="action.state === 'done'" class="flex items-center gap-1.5 border-t border-slate-100 px-4 py-3 text-sm text-emerald-700"><CheckCircleIcon class="h-4 w-4" aria-hidden="true" /> Done</p>
    <p v-else-if="action.state === 'cancelled'" class="flex items-center gap-1.5 border-t border-slate-100 px-4 py-3 text-sm text-slate-500"><XCircleIcon class="h-4 w-4" aria-hidden="true" /> Cancelled</p>
    <p v-else-if="action.state === 'failed'" class="flex items-center gap-1.5 border-t border-slate-100 px-4 py-3 text-sm text-red-600"><XCircleIcon class="h-4 w-4" aria-hidden="true" /> Not done</p>
    <p v-else-if="action.state === 'expired'" class="border-t border-slate-100 px-4 py-3 text-sm text-slate-500">This confirmation expired. Ask Dyna again.</p>
  </div>
</template>
