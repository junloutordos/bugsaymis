<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { Head } from '@inertiajs/vue3'
import { ArrowPathIcon } from '@heroicons/vue/24/outline'
import ErrorShell from '@/Components/Errors/ErrorShell.vue'
import ErrorScene from '@/Components/Errors/ErrorScene.vue'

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
let watcher = null
// Maintenance is a 503 on every page except a few exempt routes, so the home page answering anything else means the
// system is back: open it. A network error (the server is restarting) just waits for the next check.
async function backUp() {
  try {
    const res = await fetch('/', { headers: { Accept: 'application/json' }, redirect: 'manual', cache: 'no-store' })
    if (res.status !== 503) window.location.assign('/')
  } catch { /* still down */ }
}
onMounted(() => {
  timer = setInterval(() => { now.value = Date.now() }, 1000)
  watcher = setInterval(backUp, 20000)
})
onUnmounted(() => { if (timer) clearInterval(timer); if (watcher) clearInterval(watcher) })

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
  <ErrorShell eyebrow="Maintenance">
    <p class="flex items-center gap-2 text-sm font-medium text-indigo-700">
      <span class="relative flex h-2.5 w-2.5"><span class="absolute inline-flex h-full w-full animate-ping rounded-full bg-indigo-400 opacity-60 motion-reduce:animate-none"></span><span class="relative inline-flex h-2.5 w-2.5 rounded-full bg-indigo-600"></span></span>
      Scheduled maintenance in progress
    </p>
    <h1 class="mt-3 font-heading text-3xl font-semibold leading-tight text-[#0f1f3d] night:text-slate-900 sm:text-4xl">We'll be right back</h1>
    <p class="mt-3 max-w-md whitespace-pre-line break-words text-base leading-relaxed text-slate-600">
      {{ message || 'The system is undergoing maintenance. Please check back shortly.' }}
    </p>

    <div class="mt-6 max-w-md rounded-xl border border-slate-200 bg-white p-4 sm:p-5">
      <template v-if="endsAt && remaining > 0">
        <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Expected back in</p>
        <div class="mt-3 flex gap-2" role="timer" aria-live="off">
          <div v-for="p in parts" :key="p.label" class="min-w-0 flex-1 rounded-lg bg-slate-50 px-1 py-2.5 text-center">
            <div class="text-2xl font-semibold tabular-nums text-[#0f1f3d] night:text-slate-900 sm:text-3xl">{{ pad(p.value) }}</div>
            <div class="mt-0.5 text-[11px] text-slate-500">{{ p.label }}</div>
          </div>
        </div>
        <p class="mt-3 text-sm text-slate-600">Around <span class="font-medium text-[#0f1f3d] night:text-slate-900">{{ endsLabel }}</span></p>
      </template>
      <template v-else>
        <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Status</p>
        <p class="mt-1 text-sm text-[#0f1f3d] night:text-slate-900">Back soon. This page checks for you and opens the system as soon as it is ready.</p>
      </template>
    </div>

    <div class="mt-6 flex flex-wrap items-center gap-3">
      <a href="/" class="inline-flex h-11 items-center gap-2 rounded-lg bg-indigo-600 px-5 text-sm font-medium text-white hover:bg-indigo-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 focus-visible:ring-offset-2">
        <ArrowPathIcon class="h-4 w-4" aria-hidden="true" /> Try again
      </a>
      <a href="https://status.bugsaymis.online" target="_blank" rel="noopener" class="inline-flex h-11 items-center rounded-lg border border-slate-200 bg-white px-5 text-sm font-medium text-slate-700 hover:bg-slate-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 focus-visible:ring-offset-2">System status</a>
    </div>
    <p class="mt-5 text-xs text-slate-400">Administrator? <a href="/login" class="font-medium text-indigo-600 hover:text-indigo-700">Sign in</a></p>

    <template #scene><ErrorScene code="maintenance" /></template>
  </ErrorShell>
</template>
