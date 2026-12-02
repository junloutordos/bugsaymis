<script setup>
import AppModal from '@/Components/AppModal.vue'
import AppButton from '@/Components/AppButton.vue'
import { METHODS, dateTime } from './format.js'

defineProps({ event: { type: Object, default: null } })
defineEmits(['close'])
</script>

<template>
  <AppModal :show="!!event" title="Signature use" :subtitle="event ? dateTime(event.occurred_at) : ''" size="lg" @close="$emit('close')">
    <dl v-if="event" class="grid grid-cols-1 gap-4 text-sm sm:grid-cols-2">
      <div class="sm:col-span-2">
        <dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Document</dt>
        <dd class="mt-0.5 break-words text-slate-900">{{ event.document_title || 'PIN used to authorise an action (no document record)' }}</dd>
      </div>
      <div><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Module</dt><dd class="mt-0.5 text-slate-900">{{ event.module }}</dd></div>
      <div><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Method</dt><dd class="mt-0.5 text-slate-900">{{ METHODS[event.method]?.label ?? event.method }}</dd></div>
      <div><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Device</dt><dd class="mt-0.5 text-slate-900">{{ event.method === 'not_recorded' ? 'Not recorded' : event.device }}</dd></div>
      <div><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">IP address</dt><dd class="mt-0.5 text-slate-900">{{ event.ip_address || 'Not recorded' }}</dd></div>
      <div v-if="event.document_hash" class="sm:col-span-2">
        <dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Document fingerprint</dt>
        <dd class="mt-0.5 break-all font-mono text-xs text-slate-700">{{ event.document_hash }}</dd>
      </div>
    </dl>
    <div v-if="event?.verify_url" class="mt-5 flex justify-end">
      <AppButton as="a" :href="event.verify_url" target="_blank" rel="noopener">Open verification page</AppButton>
    </div>
  </AppModal>
</template>
