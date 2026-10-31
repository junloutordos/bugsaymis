<script setup>
import { computed } from 'vue'
import { UserGroupIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  sections: { type: Array, required: true }, // [{ id, levelid, sectionname, pending }]
  activeId: { type: Number, default: null },
})
const emit = defineEmits(['select'])

const total = computed(() => props.sections.reduce((n, s) => n + s.pending, 0))

const byGrade = computed(() => {
  const groups = new Map()
  for (const s of props.sections) {
    if (!groups.has(s.levelid)) groups.set(s.levelid, { level: s.levelid, pending: 0, sections: [] })
    const g = groups.get(s.levelid)
    g.pending += s.pending
    g.sections.push(s)
  }
  return [...groups.values()].sort((a, b) => a.level - b.level)
})

function onSelectChange(e) {
  emit('select', e.target.value ? Number(e.target.value) : null)
}
</script>

<template>
  <div>
    <!-- Mobile: compact select -->
    <div class="lg:hidden">
      <label class="app-label">Section</label>
      <select class="app-input" :value="activeId ?? ''" @change="onSelectChange">
        <option value="">All sections ({{ total }} pending)</option>
        <optgroup v-for="g in byGrade" :key="g.level" :label="`Grade ${g.level}`">
          <option v-for="s in g.sections" :key="s.id" :value="s.id">{{ s.sectionname }} ({{ s.pending }} pending)</option>
        </optgroup>
      </select>
    </div>

    <!-- Desktop: grouped rail -->
    <nav class="hidden max-h-[calc(100vh-9rem)] overflow-y-auto rounded-xl bg-white p-2 shadow-sm ring-1 ring-slate-200/70 lg:block" aria-label="Sections">
      <button
        type="button"
        class="flex w-full items-center gap-2.5 rounded-lg px-3 py-2.5 text-left text-sm font-medium transition-colors"
        :class="activeId === null ? 'bg-indigo-50 text-indigo-700' : 'text-slate-700 hover:bg-slate-50'"
        @click="emit('select', null)"
      >
        <UserGroupIcon class="h-4 w-4 shrink-0" />
        <span class="flex-1">All sections</span>
        <span
          class="rounded-full px-2 py-0.5 text-[11px] font-semibold tabular-nums"
          :class="total ? 'bg-amber-100 text-amber-700' : 'bg-slate-100 text-slate-400'"
        >{{ total }}</span>
      </button>

      <div v-for="g in byGrade" :key="g.level" class="mt-2">
        <p class="flex items-center justify-between px-3 pb-1 pt-2 text-[11px] font-semibold uppercase tracking-wider text-slate-400">
          <span>Grade {{ g.level }}</span>
          <span v-if="g.pending" class="tabular-nums text-amber-600">{{ g.pending }}</span>
        </p>
        <button
          v-for="s in g.sections"
          :key="s.id"
          type="button"
          class="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-left text-sm transition-colors"
          :class="activeId === s.id
            ? 'bg-indigo-50 font-medium text-indigo-700'
            : s.pending ? 'text-slate-700 hover:bg-slate-50' : 'text-slate-400 hover:bg-slate-50'"
          @click="emit('select', s.id)"
        >
          <span class="h-1.5 w-1.5 shrink-0 rounded-full" :class="s.pending ? 'bg-amber-400' : 'bg-slate-200'"></span>
          <span class="min-w-0 flex-1 truncate">{{ s.sectionname }}</span>
          <span
            v-if="s.pending"
            class="rounded-full bg-amber-100 px-2 py-0.5 text-[11px] font-semibold tabular-nums text-amber-700"
          >{{ s.pending }}</span>
        </button>
      </div>
    </nav>
  </div>
</template>
