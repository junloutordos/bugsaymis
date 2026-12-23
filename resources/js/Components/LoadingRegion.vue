<script setup>
/**
 * Wraps a layout's page slot while a visit loads. The slot is never removed or hidden: the new
 * page runs its setup under the skeleton (charts and calendars need their DOM and size), and a
 * search box keeps its focus while the list behind it reloads.
 */
import { computed, ref, watch } from 'vue'
import { usePage } from '@inertiajs/vue3'
import PageSkeleton from '@/Components/PageSkeleton.vue'
import { recalledHomeVariant } from '@/Composables/homeVariant.js'
import { navigationLoading } from '@/Composables/navigationLoading.js'
import { shapeFor, titleFor } from '@/Composables/pageSkeleton.js'

const props = defineProps({ menu: { type: Array, default: () => [] } })

const isPage = computed(() => navigationLoading.mode === 'page')

// A region created while the skeleton is up holds the page that is arriving. It must stay usable,
// or a field it focuses on mount is silently refused. Only a page being left is locked.
const arriving = ref(navigationLoading.mode === 'page')
watch(() => [navigationLoading.mode, navigationLoading.path], () => { arriving.value = false })
const shape = computed(() => shapeFor(navigationLoading.path ?? '/'))
const title = computed(() => titleFor(navigationLoading.path ?? '/', props.menu))
const page = usePage()
const homeVariant = computed(() => (shape.value === 'home' ? recalledHomeVariant(page.props.auth?.user?.id) : 'staff'))
</script>

<template>
  <div class="relative">
    <!-- Isolated only while covered, so sticky table headers cannot poke through the skeleton
         and page modals are never trapped the rest of the time. -->
    <div :class="isPage ? 'relative isolate z-0' : ''" :inert="isPage && !arriving">
      <slot />
    </div>

    <Transition leave-active-class="transition-opacity duration-150" leave-to-class="opacity-0">
      <div v-if="isPage" class="absolute -inset-1 z-[5] min-h-[70vh] bg-canvas p-1 print:hidden">
        <div class="sticky top-16 mx-auto w-full max-w-[1600px]">
          <PageSkeleton :type="shape" :title="title" :home-variant="homeVariant" :path="navigationLoading.path ?? ''" />
        </div>
      </div>
    </Transition>

    <div v-if="navigationLoading.mode === 'refresh'" class="pointer-events-none absolute inset-0 z-[15] bg-canvas/40 print:hidden" role="status" aria-label="Updating">
      <div class="sticky top-16 h-0.5 overflow-hidden rounded-full bg-indigo-100">
        <div class="skeleton-progress h-full w-1/3 rounded-full bg-indigo-500" />
      </div>
    </div>
  </div>
</template>
