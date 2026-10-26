<script setup>
import { computed } from 'vue'
import { UserIcon, UsersIcon } from '@heroicons/vue/24/outline'

/**
 * "My Requests" / "All Requests" switch for approver-style users.
 * Approver roles are additive — they must never replace the personal view —
 * so users who can see everything get both, everyone else sees nothing here.
 */
const props = defineProps({
  modelValue: { type: String, default: 'mine' }, // 'mine' | 'all'
  canViewAll: { type: Boolean, default: false },
  allLabel: { type: String, default: 'All Requests' },
})
const emit = defineEmits(['update:modelValue'])

const options = computed(() => [
  { key: 'mine', label: 'My Requests', icon: UserIcon },
  { key: 'all', label: props.allLabel, icon: UsersIcon },
])
</script>

<template>
  <div
    v-if="canViewAll"
    class="inline-flex items-center gap-1 rounded-xl bg-slate-100 p-1"
    role="tablist"
    aria-label="Request scope"
  >
    <button
      v-for="opt in options"
      :key="opt.key"
      type="button"
      role="tab"
      :aria-selected="modelValue === opt.key"
      :class="[
        'inline-flex items-center gap-1.5 rounded-lg px-3.5 py-1.5 text-sm font-medium transition-all focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500',
        modelValue === opt.key
          ? 'bg-white text-indigo-700 shadow-sm ring-1 ring-slate-200'
          : 'text-slate-500 hover:text-slate-700',
      ]"
      @click="emit('update:modelValue', opt.key)"
    >
      <component :is="opt.icon" class="h-4 w-4" aria-hidden="true" />
      {{ opt.label }}
    </button>
  </div>
</template>
