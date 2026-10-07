<script setup>
import { CheckIcon } from '@heroicons/vue/20/solid'
import AppButton from '@/Components/AppButton.vue'

defineProps({ busy: { type: Boolean, default: false } })
defineEmits(['approve', 'clarify', 'defer', 'decline'])
</script>

<template>
  <div class="sticky bottom-0 z-10 -mx-1 flex flex-wrap items-center justify-between gap-3 rounded-2xl bg-white/95 px-5 py-3 shadow-md ring-1 ring-slate-200 backdrop-blur-sm">
    <p class="text-xs text-slate-500">Your decision is emailed to the requester.</p>
    <div class="flex flex-wrap items-center gap-2">
      <AppButton variant="ghost" size="sm" :disabled="busy" @click="$emit('decline')">Decline</AppButton>
      <AppButton variant="secondary" size="sm" :disabled="busy" @click="$emit('defer')">Defer</AppButton>
      <AppButton variant="secondary" size="sm" :disabled="busy" @click="$emit('clarify')">Ask for clarification</AppButton>
      <AppButton size="sm" :disabled="busy" @click="$emit('approve')"><CheckIcon class="h-4 w-4" />Approve</AppButton>
    </div>
  </div>
</template>
