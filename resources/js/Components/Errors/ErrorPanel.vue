<script setup>
import { computed, ref } from 'vue'
import { router } from '@inertiajs/vue3'
import { XMarkIcon } from '@heroicons/vue/24/outline'
import ErrorIllustration from '@/Components/Errors/ErrorIllustration.vue'
import ErrorReportModal from '@/Components/ErrorReportModal.vue'
import { useErrorHandler } from '@/Composables/useErrorHandler'

const { error, clearError } = useErrorHandler()

const copied = ref(false)
const reportOpen = ref(false)
const reportPrefill = ref(null)
const reportContext = ref(null)

const retryable = computed(() => ['network', 'server_error', 'unavailable', 'too_many_requests'].includes(error.value?.code))
const humanize = (key) => { const t = key.replace(/[._]/g, ' '); return t.charAt(0).toUpperCase() + t.slice(1) }

const copy = async () => {
  try { await navigator.clipboard.writeText(error.value.reference); copied.value = true; setTimeout(() => (copied.value = false), 1500) } catch { /* clipboard unavailable */ }
}
const retry = () => { clearError(); router.reload() }
const report = () => {
  // Title only — the reporter must write the description themselves. The technical
  // details ride along separately as read-only context.
  reportPrefill.value = { title: `${error.value.title} (${error.value.reference})` }
  reportContext.value = {
    status: error.value.status ?? null,
    code: error.value.code ?? null,
    title: error.value.title ?? null,
    message: error.value.message ?? null,
    reference: error.value.reference ?? null,
  }
  reportOpen.value = true
}
</script>

<template>
  <Transition
    enter-active-class="transition duration-200 ease-out motion-reduce:transition-none"
    enter-from-class="translate-y-3 opacity-0"
    leave-active-class="transition duration-150 ease-in motion-reduce:transition-none"
    leave-to-class="translate-y-3 opacity-0"
  >
    <div v-if="error" class="fixed bottom-4 right-4 z-[9998] w-[calc(100vw-2rem)] max-w-sm rounded-2xl border border-slate-200 bg-white p-4 shadow-lg" role="alert">
      <div class="flex items-start gap-3">
        <ErrorIllustration :code="error.code" class="h-14 w-14 shrink-0" />
        <div class="min-w-0 flex-1">
          <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-500">{{ error.status ? `Error ${error.status}` : 'Connection' }}</p>
          <h2 class="text-sm font-semibold text-slate-800">{{ error.title }}</h2>
          <p class="mt-0.5 text-sm text-slate-600">{{ error.message }}</p>
        </div>
        <button type="button" class="rounded p-1 text-slate-400 hover:text-slate-600" aria-label="Dismiss" @click="clearError"><XMarkIcon class="h-4 w-4" /></button>
      </div>

      <ul v-if="error.fields" class="mt-3 space-y-1 rounded-lg bg-slate-50 p-3 text-xs text-slate-700">
        <li v-for="(msg, field) in error.fields" :key="field"><span class="font-semibold">{{ humanize(field) }}:</span> {{ msg }}</li>
      </ul>

      <div class="mt-3">
        <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-500">What you can do</p>
        <ul class="mt-1.5 space-y-1 text-xs text-slate-700">
          <li v-for="(fix, i) in error.fixes" :key="i" class="flex gap-2"><span class="mt-1.5 h-1.5 w-1.5 shrink-0 rounded-full bg-indigo-500"></span>{{ fix }}</li>
        </ul>
      </div>

      <details v-if="error.debug" class="mt-3 rounded-lg border border-slate-200 p-2 text-xs text-slate-600">
        <summary class="cursor-pointer font-semibold text-slate-700">Technical details (MIS only)</summary>
        <dl class="mt-2 space-y-1 font-mono">
          <div v-for="(v, k) in error.debug" :key="k" v-show="v !== null && v !== undefined" class="flex gap-2"><dt class="w-16 shrink-0 text-slate-400">{{ k }}</dt><dd class="break-all">{{ v }}</dd></div>
        </dl>
      </details>

      <div class="mt-3 flex items-center justify-between gap-2">
        <button type="button" class="text-[11px] text-slate-500 hover:text-slate-700" @click="copy">
          <span class="font-mono font-semibold text-indigo-600">{{ error.reference }}</span> · {{ copied ? 'copied' : 'copy' }}
        </button>
        <div class="flex gap-2">
          <button v-if="retryable" type="button" class="rounded-lg bg-indigo-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-indigo-700" @click="retry">Retry</button>
          <button type="button" class="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50" @click="report">Report this</button>
        </div>
      </div>
    </div>
  </Transition>
  <ErrorReportModal :open="reportOpen" :prefill="reportPrefill" :context="reportContext" @close="reportOpen = false" />
</template>
