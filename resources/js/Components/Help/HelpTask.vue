<script setup>
// One "I want to…" card: collapsible, numbered vertical stepper with tick-off progress.
import { computed } from 'vue'
import { CheckIcon, ChevronDownIcon, LightBulbIcon, UserIcon } from '@heroicons/vue/24/outline'
import { doneSteps, setTaskDone, toggleStep } from '@/Composables/useHelpGuide'

const props = defineProps({
  slug: { type: String, required: true },
  version: { type: String, default: '1' },
  task: { type: Object, required: true },
  open: { type: Boolean, default: false },
  onThisPage: { type: Boolean, default: false },
  forYou: { type: Boolean, default: false },
})
defineEmits(['toggle'])

const done = computed(() => doneSteps(props.slug, props.task.id, props.version))
const count = computed(() => props.task.steps.length)
const complete = computed(() => done.value.length >= count.value && count.value > 0)

// progress ring geometry (r = 11)
const C = 2 * Math.PI * 11
const dash = computed(() => `${(done.value.length / Math.max(count.value, 1)) * C} ${C}`)
</script>

<template>
  <section
    :id="`help-task-${task.id}`"
    class="rounded-xl bg-white ring-1 transition-shadow motion-reduce:transition-none"
    :class="open ? 'shadow-sm ring-indigo-200' : 'ring-slate-200/70 hover:ring-slate-300'"
  >
    <button
      type="button"
      class="flex w-full items-center gap-3 rounded-xl px-3.5 py-3 text-left focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
      :aria-expanded="open"
      :aria-controls="`help-task-body-${task.id}`"
      @click="$emit('toggle')"
    >
      <span class="relative flex h-7 w-7 shrink-0 items-center justify-center" aria-hidden="true">
        <svg viewBox="0 0 28 28" class="absolute inset-0 -rotate-90">
          <circle cx="14" cy="14" r="11" fill="none" stroke-width="2.5" class="stroke-slate-100" />
          <circle
            cx="14" cy="14" r="11" fill="none" stroke-width="2.5" stroke-linecap="round"
            class="stroke-indigo-500 transition-all duration-300 motion-reduce:transition-none"
            :stroke-dasharray="dash"
          />
        </svg>
        <CheckIcon v-if="complete" class="relative h-3.5 w-3.5 text-indigo-600" stroke-width="3" />
        <span v-else class="relative text-[10px] font-semibold text-slate-500">{{ done.length }}/{{ count }}</span>
      </span>
      <span class="min-w-0 flex-1">
        <span class="flex flex-wrap items-center gap-x-2 gap-y-0.5">
          <span class="text-sm font-semibold text-slate-800">{{ task.title }}</span>
          <span v-if="onThisPage" class="rounded-full bg-indigo-600 px-1.5 py-px text-[10px] font-semibold uppercase tracking-wide text-white">On this page</span>
          <span v-else-if="forYou" class="rounded-full bg-emerald-50 px-1.5 py-px text-[10px] font-semibold uppercase tracking-wide text-emerald-700 ring-1 ring-emerald-200">For your role</span>
        </span>
        <span v-if="task.who" class="mt-0.5 flex items-center gap-1 text-xs text-slate-400">
          <UserIcon class="h-3 w-3" />{{ task.who }}
        </span>
      </span>
      <ChevronDownIcon class="h-4 w-4 shrink-0 text-slate-400 transition-transform motion-reduce:transition-none" :class="{ 'rotate-180': open }" />
    </button>

    <div v-if="open" :id="`help-task-body-${task.id}`" class="border-t border-slate-100 px-3.5 pb-3.5 pt-3">
      <ol class="m-0 list-none p-0">
        <li v-for="(step, i) in task.steps" :key="i" class="flex gap-3">
          <div class="flex flex-col items-center">
            <button
              type="button"
              class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full border text-[11px] font-semibold transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 focus-visible:ring-offset-1 motion-reduce:transition-none"
              :class="done.includes(i)
                ? 'border-indigo-600 bg-indigo-600 text-white'
                : 'border-slate-300 bg-white text-slate-500 hover:border-indigo-400 hover:text-indigo-600'"
              :aria-pressed="done.includes(i)"
              :aria-label="`Step ${i + 1}: mark ${done.includes(i) ? 'not done' : 'done'}`"
              @click="toggleStep(slug, task.id, i, version)"
            >
              <CheckIcon v-if="done.includes(i)" class="h-3.5 w-3.5" stroke-width="3" />
              <span v-else>{{ i + 1 }}</span>
            </button>
            <span v-if="i < count - 1" class="my-1 w-px flex-1" :class="done.includes(i) ? 'bg-indigo-300' : 'bg-slate-200'" aria-hidden="true"></span>
          </div>
          <p class="min-w-0 flex-1 pb-4 text-sm leading-relaxed" :class="done.includes(i) ? 'text-slate-400' : 'text-slate-600'">{{ step }}</p>
        </li>
      </ol>

      <div v-if="task.tip" class="flex gap-2 rounded-lg bg-amber-50 px-3 py-2.5 text-xs leading-relaxed text-amber-900 ring-1 ring-amber-100">
        <LightBulbIcon class="mt-0.5 h-4 w-4 shrink-0 text-amber-500" />
        <p>{{ task.tip }}</p>
      </div>

      <div class="mt-3 flex items-center justify-between text-xs">
        <span class="text-slate-400">{{ complete ? 'All steps done' : `${done.length} of ${count} steps done` }}</span>
        <button
          type="button"
          class="rounded font-medium text-indigo-600 hover:text-indigo-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
          @click="setTaskDone(slug, task.id, count, version, !complete)"
        >{{ complete ? 'Reset progress' : 'Mark all done' }}</button>
      </div>
    </div>
  </section>
</template>
