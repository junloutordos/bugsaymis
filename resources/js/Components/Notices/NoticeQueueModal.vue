<script setup>
import { ref, computed, onMounted } from 'vue'
import axios from 'axios'
import { storageUrl } from '@/Composables/useStorage'

// The holiday greeting shows emergencies only; announcements stay pending until the person is back in Atlas.
const props = defineProps({ emergencyOnly: { type: Boolean, default: false } })

const pending = ref({ emergency_alerts: [], announcements: [] })
const loaded = ref(false)
const fullscreenImage = ref(null)

const fmtDate = (d) => new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })

function openFullscreen(src) {
  fullscreenImage.value = src
}

function closeFullscreen() {
  fullscreenImage.value = null
}

// Emergency alerts always come first — a life-safety notice must never
// wait behind "no classes Friday" in the queue.
const queue = computed(() => [
  ...pending.value.emergency_alerts.map(e => ({ ...e, kind: 'emergency-alert' })),
  ...(props.emergencyOnly ? [] : pending.value.announcements).map(a => ({ ...a, kind: 'announcement' })),
])
const current = computed(() => queue.value[0] ?? null)
const currentIndex = computed(() => current.value ? queue.value.indexOf(current.value) : -1)

async function fetchPending() {
  try {
    const { data } = await axios.get('/notices/pending')
    pending.value = data
  } catch {
    // Silent — the modal just won't show; it isn't worth blocking the page over.
  } finally {
    loaded.value = true
  }
}

async function acknowledge() {
  if (!current.value) return
  const item = current.value
  try {
    await axios.post(`/notices/${item.kind}/${item.id}/acknowledge`)
  } catch {
    return // leave it in the queue, try again next load
  }
  if (item.kind === 'emergency-alert') {
    pending.value.emergency_alerts = pending.value.emergency_alerts.filter(e => e.id !== item.id)
  } else {
    pending.value.announcements = pending.value.announcements.filter(a => a.id !== item.id)
  }
}

/** Called by AdminLayout when a live emergency broadcast arrives on the Echo channel. */
function receiveEmergencyAlert(alert) {
  if (pending.value.emergency_alerts.some(e => e.id === alert.id)) return
  pending.value.emergency_alerts = [alert, ...pending.value.emergency_alerts]
}

defineExpose({ receiveEmergencyAlert })

function handleKeydown(e) {
  if (e.key === 'Escape' && fullscreenImage.value) {
    closeFullscreen()
  }
}

onMounted(() => {
  fetchPending()
  window.addEventListener('keydown', handleKeydown)
})
</script>

<template>
  <div v-if="loaded && current" class="fixed inset-0 z-[100] flex items-end justify-center bg-slate-900/60 backdrop-blur-sm sm:items-center sm:p-4">
    <div
      class="notice-panel flex max-h-[92vh] max-h-[92dvh] w-full max-w-2xl flex-col overflow-hidden rounded-t-2xl bg-white shadow-2xl ring-1 ring-slate-200/60 sm:max-h-[90vh] sm:rounded-2xl"
      :class="current.kind === 'emergency-alert' ? 'border-t-4 border-red-600 sm:border-4' : ''"
      role="dialog" aria-modal="true" :aria-label="current.title"
    >
      <div class="flex shrink-0 justify-center pt-2 sm:hidden" aria-hidden="true">
        <span class="h-1 w-10 rounded-full bg-slate-300" />
      </div>

      <div class="min-h-0 flex-1 overflow-y-auto">
        <img
          v-if="current.poster_path"
          :src="storageUrl(current.poster_path)"
          :alt="current.title"
          class="max-h-64 w-full cursor-zoom-in border-b border-slate-100 bg-slate-50 object-contain sm:max-h-80"
          @click="openFullscreen(storageUrl(current.poster_path))"
        />

        <div class="px-4 pb-2 pt-4 sm:px-6 sm:pt-5">
          <div class="mb-2 flex flex-wrap items-center gap-2">
            <span
              v-if="current.kind === 'emergency-alert'"
              class="inline-block rounded-full bg-red-600 px-2.5 py-1 text-xs font-semibold uppercase tracking-wide text-white"
            >
              Emergency alert{{ current.severity ? ` — ${current.severity}` : '' }}
            </span>
            <span v-else class="text-[11px] font-semibold uppercase tracking-wider text-indigo-600">Announcement</span>
            <span v-if="queue.length > 1" class="ml-auto text-xs font-medium tabular-nums text-slate-400">
              {{ currentIndex + 1 }} of {{ queue.length }}
            </span>
          </div>

          <h2 class="font-heading break-words text-lg font-semibold leading-snug text-slate-900 sm:text-xl">{{ current.title }}</h2>
          <p v-if="current.published_at" class="mt-0.5 text-xs text-slate-400">{{ fmtDate(current.published_at) }}</p>
          <p class="mt-3 whitespace-pre-line break-words text-sm leading-relaxed text-slate-600">{{ current.body || current.message }}</p>
        </div>
      </div>

      <div class="shrink-0 border-t border-slate-100 bg-slate-50/60 px-4 py-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] sm:px-6 sm:py-4">
        <button
          class="min-h-11 w-full rounded-lg px-4 py-2 text-sm font-medium text-white transition-colors"
          :class="current.kind === 'emergency-alert' ? 'bg-red-600 hover:bg-red-700' : 'bg-indigo-600 hover:bg-indigo-700'"
          @click="acknowledge"
        >
          {{ current.kind === 'emergency-alert' ? 'Acknowledge' : 'Mark as read' }}
        </button>
      </div>
    </div>

    <div
      v-if="fullscreenImage"
      class="fixed inset-0 z-[110] flex items-center justify-center bg-black/90 p-4"
      @click="closeFullscreen"
    >
      <button
        class="absolute right-4 top-4 rounded-full bg-white/10 p-2 text-white hover:bg-white/20"
        aria-label="Close fullscreen image"
        @click.stop="closeFullscreen"
      >
        <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
          <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
        </svg>
      </button>
      <img
        :src="fullscreenImage"
        :alt="current?.title"
        class="max-h-full max-w-full cursor-zoom-out rounded-lg object-contain"
        @click.stop="closeFullscreen"
      />
    </div>
  </div>
</template>

<style scoped>
@media (max-width: 639px) {
  .notice-panel { animation: notice-sheet 220ms cubic-bezier(0.22, 1, 0.36, 1); }
}
@keyframes notice-sheet {
  from { transform: translateY(100%); }
  to   { transform: translateY(0); }
}
@media (prefers-reduced-motion: reduce) {
  .notice-panel { animation: none; }
}
</style>
