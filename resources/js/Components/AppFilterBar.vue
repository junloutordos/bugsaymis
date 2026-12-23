<script setup>
/**
 * AppFilterBar — filter strip above a list.
 *
 * Desktop: inline row (unchanged). Phone: a compact bar with an optional `search`
 * slot and a "Filters" button; the default slot opens as a bottom sheet.
 *
 * Slots: default (filters), search (kept visible on phones), actions
 * Props: resultLabel, activeCount (badge on the phone Filters button)
 */
import { ref, watch, onBeforeUnmount } from 'vue'
import { AdjustmentsHorizontalIcon, XMarkIcon } from '@heroicons/vue/24/outline'

defineProps({
  resultLabel: { type: String, default: null },
  activeCount: { type: Number, default: 0 },
})

const open = ref(false)
watch(open, (v) => { document.body.style.overflow = v ? 'hidden' : '' })
onBeforeUnmount(() => { document.body.style.overflow = '' })
</script>

<template>
  <div class="mb-4 rounded-xl bg-white p-3 shadow-sm ring-1 ring-slate-200/70 sm:mb-5 sm:p-4">
    <!-- Phone bar -->
    <div class="flex items-center gap-2 sm:hidden">
      <div v-if="$slots.search" class="min-w-0 flex-1"><slot name="search" /></div>
      <button
        type="button"
        class="inline-flex h-10 items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 text-sm font-medium text-slate-700 active:bg-slate-50"
        :class="$slots.search ? '' : 'flex-1 justify-center'"
        @click="open = true"
      >
        <AdjustmentsHorizontalIcon class="h-4 w-4 text-slate-500" />
        Filters
        <span v-if="activeCount" class="inline-flex h-5 min-w-[20px] items-center justify-center rounded-full bg-indigo-600 px-1.5 text-[11px] font-semibold text-white">{{ activeCount }}</span>
      </button>
    </div>

    <div :class="['flex flex-wrap items-end gap-x-3 gap-y-3', ($slots.actions || resultLabel) ? 'max-sm:mt-3' : '']">
      <div v-if="$slots.search" class="hidden min-w-[14rem] flex-1 sm:block sm:max-w-sm">
        <slot name="search" />
      </div>

      <!-- Sheet backdrop (phone only) -->
      <div v-if="open" class="fixed inset-0 z-40 bg-slate-900/50 sm:hidden" @click="open = false" />

      <!-- Filters: inline on desktop, bottom sheet on phone -->
      <div
        :class="[
          open
            ? 'fixed inset-x-0 bottom-0 z-50 flex max-h-[85vh] max-h-[85dvh] flex-col gap-4 overflow-y-auto rounded-t-2xl bg-white px-4 pb-[max(1rem,env(safe-area-inset-bottom))] pt-2 shadow-2xl sm:contents'
            : 'hidden sm:contents',
        ]"
      >
        <div class="flex items-center justify-between border-b border-slate-100 pb-3 sm:hidden">
          <span class="absolute left-1/2 top-2 h-1 w-10 -translate-x-1/2 rounded-full bg-slate-300" aria-hidden="true" />
          <h3 class="pt-3 font-heading text-base font-semibold text-slate-900">Filters</h3>
          <button type="button" class="mt-2 rounded-lg p-2 text-slate-400 active:bg-slate-100" aria-label="Close filters" @click="open = false">
            <XMarkIcon class="h-5 w-5" />
          </button>
        </div>
        <div class="contents max-sm:[&>*]:!w-full max-sm:[&>*]:min-w-0 max-sm:[&>*]:max-w-none max-sm:flex max-sm:flex-col max-sm:gap-4">
          <slot />
        </div>
        <button
          type="button"
          class="h-11 w-full shrink-0 rounded-lg bg-indigo-600 text-sm font-medium text-white active:bg-indigo-700 sm:hidden"
          @click="open = false"
        >
          Show results
        </button>
      </div>

      <div v-if="$slots.actions || resultLabel" class="flex items-center gap-3 self-end max-sm:w-full max-sm:justify-between sm:ml-auto">
        <span v-if="resultLabel" class="pb-0.5 text-xs text-slate-400">{{ resultLabel }}</span>
        <div class="flex flex-wrap items-center gap-2 sm:contents"><slot name="actions" /></div>
      </div>
    </div>
  </div>
</template>
