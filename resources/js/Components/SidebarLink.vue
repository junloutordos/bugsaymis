<script setup>
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'

const props = defineProps({
  href:      String,
  icon:      [Object, Function],
  label:     String,
  collapsed: Boolean,
  active:    Boolean,
  badge:     { type: [Number, String], default: 0 },
  // Small text chip after the label (e.g. "Preview" for a module in pilot testing).
  tag:       { type: String, default: '' },
  target:    { type: String, default: null },
  // Renders a <button> (opens a modal) instead of a navigation link.
  asButton:  { type: Boolean, default: false },
})

const emit = defineEmits(['click'])

const badgeCount = computed(() => {
  const n = parseInt(props.badge, 10)
  return isNaN(n) || n <= 0 ? 0 : Math.min(n, 99)
})

const badgeLabel = computed(() => badgeCount.value > 0 ? String(badgeCount.value) : '')
</script>

<template>
  <component
    :is="asButton ? 'button' : Link"
    v-bind="asButton ? { type: 'button' } : { href, target, rel: target === '_blank' ? 'noopener noreferrer' : null }"
    :title="collapsed ? label : null"
    :aria-current="active ? 'page' : null"
    :data-sidebar-active="active ? 'true' : null"
    class="group relative flex w-full items-center rounded-lg px-3 py-2.5 text-sm font-medium transition-colors duration-150 focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-indigo-500 md:py-2"
    :class="active
      ? 'bg-indigo-50 text-indigo-700'
      : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900'"
    @click="asButton && emit('click', $event)"
  >
    <span
      v-if="active"
      class="absolute left-0 top-1/2 h-5 w-[3px] -translate-y-1/2 rounded-r-full bg-indigo-600"
      aria-hidden="true"
    ></span>
    <component
      v-if="icon"
      :is="icon"
      class="h-4 w-4 shrink-0 transition-colors"
      :class="[
        collapsed ? 'mx-auto' : 'mr-2.5',
        active ? 'text-indigo-600' : 'text-slate-400 group-hover:text-slate-600'
      ]"
    />
    <span v-if="!collapsed" class="flex min-w-0 flex-1 items-center text-left">
      <span class="truncate">{{ label }}</span>
      <span
        v-if="tag"
        class="ml-2 inline-flex shrink-0 items-center rounded-full bg-amber-100 px-1.5 py-0.5 text-[11px] font-semibold uppercase leading-none tracking-wide text-amber-800 ring-1 ring-inset ring-amber-300"
      >{{ tag }}</span>
      <span
        v-if="badgeCount > 0"
        class="ml-auto inline-flex shrink-0 items-center justify-center rounded-full px-1.5 py-0.5 text-[11px] font-bold leading-none tabular-nums"
        :class="active ? 'bg-indigo-600 text-white' : 'bg-amber-400 text-slate-900'"
      >{{ badgeLabel }}<span class="sr-only"> pending</span></span>
    </span>
    <span v-else-if="label" class="sr-only">{{ label }}</span>
    <span
      v-if="collapsed && tag && badgeCount === 0"
      class="absolute right-1 top-1 h-1.5 w-1.5 rounded-full bg-amber-400"
      :title="tag"
      aria-hidden="true"
    ></span>
    <span
      v-if="collapsed && badgeCount > 0"
      class="absolute right-1 top-1 h-1.5 w-1.5 rounded-full bg-amber-400"
      aria-hidden="true"
    ></span>
  </component>
</template>
