<script setup>
import { Head, Link } from '@inertiajs/vue3'
import ErrorIllustration from '@/Components/Errors/ErrorIllustration.vue'
import { ref } from 'vue'

const props = defineProps({ error: { type: Object, required: true } })
const copied = ref(false)
const goBack = () => window.history.back()
const copy = async () => {
  try { await navigator.clipboard.writeText(props.error.reference); copied.value = true; setTimeout(() => (copied.value = false), 1500) } catch { /* clipboard unavailable */ }
}
</script>

<template>
  <Head :title="error.title" />
  <div class="flex min-h-screen items-center justify-center bg-slate-50 px-4 py-10">
    <div class="w-full max-w-lg rounded-2xl border border-slate-100 bg-white p-8 text-center shadow-sm">
      <ErrorIllustration :code="error.code" class="mx-auto h-40 w-40" />
      <p class="mt-2 text-xs font-semibold uppercase tracking-wide text-slate-500">Error {{ error.status }}</p>
      <h1 class="mt-1 text-xl font-semibold text-slate-800">{{ error.title }}</h1>
      <p class="mt-2 text-sm text-slate-600">{{ error.message }}</p>

      <div class="mt-5 rounded-xl bg-slate-50 p-4 text-left">
        <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">What you can do</p>
        <ul class="mt-2 space-y-1.5 text-sm text-slate-700">
          <li v-for="(fix, i) in error.fixes" :key="i" class="flex gap-2"><span class="mt-1.5 h-1.5 w-1.5 shrink-0 rounded-full bg-indigo-500"></span>{{ fix }}</li>
        </ul>
      </div>

      <details v-if="error.debug" class="mt-4 rounded-xl border border-slate-200 p-3 text-left text-xs text-slate-600">
        <summary class="cursor-pointer font-semibold text-slate-700">Technical details (MIS only)</summary>
        <dl class="mt-2 space-y-1 font-mono">
          <div v-for="(v, k) in error.debug" :key="k" v-show="v !== null && v !== undefined" class="flex gap-2"><dt class="w-20 shrink-0 text-slate-400">{{ k }}</dt><dd class="break-all">{{ v }}</dd></div>
        </dl>
      </details>

      <div class="mt-6 flex flex-wrap items-center justify-center gap-3">
        <button type="button" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700" @click="goBack">Go back</button>
        <Link href="/" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">Home</Link>
      </div>
      <button type="button" class="mt-4 text-xs text-slate-500 hover:text-slate-700" @click="copy">
        Reference <span class="font-mono font-semibold text-indigo-600">{{ error.reference }}</span> · {{ copied ? 'copied' : 'copy' }}
      </button>
    </div>
  </div>
</template>
