<script setup>
import AppButton from '@/Components/AppButton.vue'

defineProps({
  transitions: { type: Array, required: true },
  busy: { type: Boolean, default: false },
})
defineEmits(['change'])

const BUTTON = {
  in_development: 'Mark in development', released: 'Mark released', approved: 'Back to Approved',
  deferred: 'Defer', declined: 'Decline', submitted: 'Reopen for review',
}

// Moves backwards or out of the pipeline are quieter than forward ones.
const FORWARD = ['in_development', 'released']
</script>

<template>
  <section v-if="transitions.length" class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70">
    <h2 class="font-heading text-sm font-semibold text-slate-800">Update status</h2>
    <p class="mt-1 text-xs text-slate-500">Every change is added to the history and the requester is notified, except when you send a request back to Approved.</p>
    <div class="mt-3 flex flex-wrap gap-2">
      <AppButton
        v-for="t in transitions" :key="t.status"
        size="sm" :variant="FORWARD.includes(t.status) ? 'primary' : t.status === 'declined' ? 'ghost' : 'secondary'"
        :disabled="busy" @click="$emit('change', t)"
      >{{ BUTTON[t.status] ?? t.status }}</AppButton>
    </div>
  </section>
</template>
