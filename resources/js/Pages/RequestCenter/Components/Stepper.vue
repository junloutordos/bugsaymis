<script setup>
import { CheckIcon } from '@heroicons/vue/24/solid'
import { STEPS } from './requestForm'

defineProps({ current: Number, reached: Number })
defineEmits(['go'])
</script>

<template>
  <nav aria-label="Progress" data-help="rc-form-steps">
    <ol class="grid grid-cols-4 gap-2 sm:gap-3">
      <li v-for="(name, i) in STEPS" :key="name">
        <button type="button" :disabled="i + 1 > reached" :aria-current="current === i + 1 ? 'step' : undefined" :aria-label="`Step ${i + 1}: ${name}`"
                :class="['flex w-full items-center gap-2 border-t-4 pt-2.5 text-left text-sm font-semibold disabled:cursor-default',
                  current === i + 1 ? 'border-indigo-600 text-slate-900' : i + 1 < reached ? 'border-success-500 text-success-700' : 'border-slate-200 text-slate-400']"
                @click="$emit('go', i + 1)">
          <span :class="['grid h-6 w-6 shrink-0 place-items-center rounded-full border-2 text-xs',
            current === i + 1 ? 'border-indigo-600 bg-indigo-600 text-white' : i + 1 < reached ? 'border-success-500 bg-success-500 text-white' : 'border-slate-300']">
            <CheckIcon v-if="i + 1 < reached && current !== i + 1" class="h-3.5 w-3.5" />
            <template v-else>{{ i + 1 }}</template>
          </span>
          <span class="hidden truncate sm:block">{{ name }}</span>
        </button>
      </li>
    </ol>
    <p class="mt-2 text-xs text-slate-500 sm:hidden">Step {{ current }} of {{ STEPS.length }}: <span class="font-semibold text-slate-700">{{ STEPS[current - 1] }}</span></p>
  </nav>
</template>
