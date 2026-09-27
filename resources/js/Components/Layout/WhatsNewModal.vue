<script setup>
import { computed, ref, watch } from 'vue'
import { usePage } from '@inertiajs/vue3'
import axios from 'axios'
import AppButton from '@/Components/AppButton.vue'
import AppIconButton from '@/Components/AppIconButton.vue'
import AppModal from '@/Components/AppModal.vue'
import { RectangleStackIcon, WrenchScrewdriverIcon, ArrowUpCircleIcon, XMarkIcon } from '@heroicons/vue/24/outline'

const COUNT_PILLS = [
  { key: 'features',     label: 'New Feature',  icon: RectangleStackIcon },
  { key: 'fixes',        label: 'Fix',          icon: WrenchScrewdriverIcon },
  { key: 'improvements', label: 'Improvement',  icon: ArrowUpCircleIcon },
]

const page = usePage()
const unseen = computed(() => page.props.appVersion?.unseen ?? null)

// Local copy so the modal doesn't vanish mid-animation if the shared prop
// changes underneath it (e.g. a background Inertia partial reload).
const entry = ref(null)
const show = ref(false)

watch(unseen, (value) => {
  if (value && !entry.value) {
    entry.value = value
    show.value = true
  }
}, { immediate: true })

const counts = computed(() => COUNT_PILLS
  .map((p) => ({ ...p, count: entry.value?.changes?.[p.key]?.length ?? 0 }))
  .filter((p) => p.count > 0))

const detailsHref = computed(() => entry.value
  ? `${route('changelog.index')}#version-${entry.value.version}`
  : route('changelog.index'))

function dismiss() {
  show.value = false
  const id = entry.value?.id
  if (id) {
    axios.post(route('notices.acknowledge', { type: 'app-version', id })).catch(() => {
      // Not worth surfacing — worst case it shows again next login.
    })
  }
}
</script>

<template>
  <AppModal
    :show="show"
    size="sm"
    :show-close-button="false"
    @close="dismiss"
  >
    <template #header>
      <div class="flex min-w-0 flex-1 items-center gap-2">
        <h2 class="font-heading text-base font-semibold text-slate-900">What's New</h2>
        <span class="shrink-0 rounded-full bg-blue-50 px-2 py-0.5 text-xs font-medium text-blue-700">
          v{{ entry?.version }}
        </span>
      </div>
      <AppIconButton label="Close" @click="dismiss"><XMarkIcon class="h-4 w-4" /></AppIconButton>
    </template>

    <div class="px-6 py-5">
      <p class="text-xs text-slate-400">{{ entry?.date }}</p>
      <p class="mt-2 text-sm leading-relaxed text-slate-700">{{ entry?.remarks }}</p>

      <div v-if="counts.length" class="mt-4 flex flex-wrap gap-2">
        <span
          v-for="p in counts"
          :key="p.key"
          class="inline-flex items-center gap-1.5 rounded-full bg-slate-50 px-2.5 py-1 text-xs font-medium text-slate-600 ring-1 ring-inset ring-slate-200"
        >
          <component :is="p.icon" class="h-3.5 w-3.5 text-slate-400" />
          {{ p.count }} {{ p.label }}{{ p.count > 1 ? 's' : '' }}
        </span>
      </div>
    </div>

    <template #footer>
      <AppButton variant="secondary" @click="dismiss">Dismiss</AppButton>
      <AppButton as="link" :href="detailsHref" @click="dismiss">View Details</AppButton>
    </template>
  </AppModal>
</template>
