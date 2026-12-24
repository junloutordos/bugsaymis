<script setup>
/* Shown to administrators and allowed users only, so nobody forgets that everyone else is on the greeting page. */
import { computed } from 'vue'

const props = defineProps({
  endsAt: { type: String, required: true },
  settings: { type: Boolean, default: false },
})

const until = computed(() => new Date(props.endsAt).toLocaleString('en-PH', { weekday: 'long', month: 'long', day: 'numeric', hour: 'numeric', minute: '2-digit' }))
</script>

<template>
  <div role="status" class="w-full border-b border-emerald-200 bg-emerald-50 px-4 py-2 text-center text-sm text-emerald-900 print:hidden">
    <span class="font-medium">Holiday break is on.</span> Everyone else sees the greeting until {{ until }}.
    <a v-if="settings" href="/admin/settings?tab=holiday" class="ml-1 font-medium underline underline-offset-2">Change</a>
  </div>
</template>
