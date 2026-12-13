<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { Head } from '@inertiajs/vue3'
import { WrenchScrewdriverIcon } from '@heroicons/vue/24/outline'

// Standalone on purpose: rendered before the shared props / auth exist, so no layout and no route() calls.
const props = defineProps({
  message: { type: String, default: '' },
  ends_at: { type: String, default: null },
})

const endsAt = computed(() => {
  if (!props.ends_at) return null
  const d = new Date(props.ends_at)
  return Number.isNaN(d.getTime()) ? null : d
})

const endsLabel = computed(() => endsAt.value
  ? endsAt.value.toLocaleString('en-PH', { year: 'numeric', month: 'long', day: 'numeric', hour: 'numeric', minute: '2-digit' })
  : '')

const now = ref(Date.now())
let timer = null
onMounted(() => { timer = setInterval(() => { now.value = Date.now() }, 1000) })
onUnmounted(() => { if (timer) clearInterval(timer) })

const remaining = computed(() => (endsAt.value ? Math.max(0, Math.floor((endsAt.value.getTime() - now.value) / 1000)) : 0))

const parts = computed(() => {
  const s = remaining.value
  return [
    { label: 'Days', value: Math.floor(s / 86400) },
    { label: 'Hours', value: Math.floor((s % 86400) / 3600) },
    { label: 'Minutes', value: Math.floor((s % 3600) / 60) },
    { label: 'Seconds', value: s % 60 },
  ].filter((p, i) => i > 0 || p.value > 0)
})

const pad = (n) => String(n).padStart(2, '0')
</script>

<template>
  <Head title="Under maintenance" />
  <div class="flex min-h-screen min-h-[100dvh] flex-col bg-slate-50 font-sans text-slate-600">
    <main class="flex flex-1 items-center justify-center px-4 py-10 sm:px-8">
      <div class="w-full max-w-[28rem] rounded-xl border border-slate-200 bg-white p-6 shadow-sm sm:p-8">
        <img src="/images/atlas-mark.png?v=2" alt="Atlas" class="mb-6 h-10 w-10" />

        <div class="flex items-center gap-2 text-sm font-medium text-indigo-700">
          <WrenchScrewdriverIcon class="h-5 w-5 shrink-0" aria-hidden="true" />
          Scheduled maintenance
        </div>
        <h1 class="mt-2 text-2xl font-semibold text-[#0f1f3d] night:text-slate-900">We'll be right back</h1>
        <p class="mt-2 whitespace-pre-line break-words text-sm leading-relaxed text-slate-500">
          {{ message || 'The system is undergoing maintenance. Please check back shortly.' }}
        </p>

        <div class="mt-6 rounded-lg border border-slate-200 px-4 py-4">
          <template v-if="endsAt && remaining > 0">
            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Expected back in</p>
            <div class="mt-3 flex gap-2" role="timer" aria-live="off">
              <div v-for="p in parts" :key="p.label" class="min-w-0 flex-1 rounded-md bg-slate-50 px-1 py-2 text-center">
                <div class="text-xl font-semibold tabular-nums text-[#0f1f3d] night:text-slate-900 sm:text-2xl">{{ pad(p.value) }}</div>
                <div class="mt-0.5 text-[11px] text-slate-500">{{ p.label }}</div>
              </div>
            </div>
            <p class="mt-3 text-sm text-slate-600">
              Around <span class="font-medium text-[#0f1f3d] night:text-slate-900">{{ endsLabel }}</span>
            </p>
          </template>
          <template v-else>
            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Status</p>
            <p class="mt-1 text-sm text-[#0f1f3d] night:text-slate-900">Back soon. Try again in a few minutes.</p>
          </template>
        </div>

        <a
          href="/"
          class="mt-6 inline-flex h-11 w-full items-center justify-center rounded-lg bg-indigo-600 px-4 text-sm font-medium text-white hover:bg-indigo-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 focus-visible:ring-offset-2"
        >
          Try again
        </a>
        <p class="mt-4 text-center text-xs text-slate-400">
          Administrator? <a href="/login" class="font-medium text-indigo-600 hover:text-indigo-700">Sign in</a>
        </p>
      </div>
    </main>
    <p class="pb-6 text-center text-xs text-slate-400">© 2026 PSHS-CRC</p>
  </div>
</template>
