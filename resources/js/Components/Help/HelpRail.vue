<script setup>
import { ref, watch } from 'vue'
import { Link } from '@inertiajs/vue3'
import { ChevronDownIcon } from '@heroicons/vue/24/outline'
import { helpIcon } from './helpIcons'

const props = defineProps({
  tree: { type: Array, required: true },
  current: { type: String, default: null },
  showAll: { type: Boolean, default: false },
})

// The group holding the open article starts expanded; the rest stay folded.
const open = ref(new Set())
watch(() => props.current, () => {
  const g = props.tree.find(g => g.modules.some(m => m.slug === props.current))
  if (g) open.value.add(g.id)
}, { immediate: true })

function toggle(id) {
  open.value.has(id) ? open.value.delete(id) : open.value.add(id)
}
const suffix = () => (props.showAll ? '?all=1' : '')
</script>

<template>
  <nav aria-label="Help topics" class="text-sm">
    <div v-for="g in tree" :key="g.id" class="border-b border-slate-100 py-1 last:border-0">
      <button type="button"
        class="flex w-full items-center justify-between rounded-md px-2 py-1.5 text-left text-xs font-semibold uppercase tracking-wide text-slate-500 hover:text-indigo-700"
        :aria-expanded="open.has(g.id)" @click="toggle(g.id)">
        {{ g.label }}
        <ChevronDownIcon :class="['h-3.5 w-3.5 transition-transform', open.has(g.id) ? 'rotate-180' : '']" />
      </button>
      <ul v-show="open.has(g.id)" class="mb-1 space-y-0.5">
        <li v-for="m in g.modules" :key="m.slug">
          <Link :href="route('docs.show', m.slug) + suffix()" :title="m.title"
            :class="['flex items-center gap-2 rounded-md px-2 py-1.5 transition-colors',
              m.slug === current ? 'bg-indigo-50 font-medium text-indigo-700' : 'text-slate-600 hover:bg-slate-50 hover:text-indigo-700',
              m.restricted ? 'opacity-60' : '']">
            <component :is="helpIcon(m.icon)" class="h-4 w-4 shrink-0 text-slate-400" :class="m.slug === current ? '!text-indigo-600' : ''" />
            <span class="truncate">{{ m.title }}</span>
          </Link>
        </li>
      </ul>
    </div>
  </nav>
</template>
