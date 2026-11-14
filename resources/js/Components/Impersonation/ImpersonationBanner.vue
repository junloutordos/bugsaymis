<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { usePage, router } from '@inertiajs/vue3'
import { EyeIcon } from '@heroicons/vue/24/outline'
import { leaveViewAs } from '@/Composables/useImpersonation'

const page = usePage()
const info = computed(() => page.props.impersonating)

const now = ref(Date.now())
let timer = null
const remaining = computed(() => {
  if (!info.value?.expires_at) return null
  const ms = new Date(info.value.expires_at).getTime() - now.value
  if (ms <= 0) return 'time is up'
  const s = Math.floor(ms / 1000)
  return `${String(Math.floor(s / 60)).padStart(2, '0')}:${String(s % 60).padStart(2, '0')} left`
})

const PREFIX = '[VIEW AS] '
function markTitle() {
  if (info.value && typeof document !== 'undefined' && !document.title.startsWith(PREFIX)) {
    document.title = PREFIX + document.title
  }
}
let offNavigate = null
onMounted(() => {
  timer = setInterval(() => { now.value = Date.now() }, 1000)
  markTitle()
  offNavigate = router.on('navigate', () => setTimeout(markTitle, 0))
})
onBeforeUnmount(() => { clearInterval(timer); offNavigate?.() })
watch(info, markTitle)
</script>

<template>
  <div
    v-if="info"
    role="status"
    class="sticky top-0 z-40 flex w-full flex-wrap items-center justify-between gap-x-4 gap-y-1 bg-amber-500 px-4 py-2 text-sm text-slate-900"
  >
    <div class="flex min-w-0 items-center gap-2">
      <EyeIcon class="h-4 w-4 shrink-0" aria-hidden="true" />
      <span class="min-w-0">
        Viewing as <strong>{{ info.name }}</strong>
        <span v-if="info.roles?.length">({{ info.roles.join(', ') }})</span>
        <span class="hidden sm:inline"> · {{ info.reason }}</span>
      </span>
    </div>
    <div class="flex shrink-0 items-center gap-3">
      <span v-if="info.rehearsal_enabled" class="hidden text-xs md:inline">Signing and PIN approvals are a rehearsal — nothing is saved.</span>
      <span v-if="info.rehearsed" class="rounded bg-slate-900 px-2 py-0.5 text-xs font-medium text-white">Rehearsal only — nothing was saved or signed</span>
      <span class="text-xs tabular-nums">{{ remaining }}</span>
      <button
        type="button"
        class="rounded-lg bg-slate-900 px-3 py-1 text-xs font-medium text-white hover:bg-slate-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-white"
        @click="leaveViewAs"
      >
        Exit
      </button>
    </div>
  </div>
</template>
