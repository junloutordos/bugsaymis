<script setup>
import { Head, Link } from '@inertiajs/vue3'
import { ref } from 'vue'
import { ArrowLeftIcon, HomeIcon, ClipboardDocumentIcon, CheckIcon } from '@heroicons/vue/24/outline'
import ErrorShell from '@/Components/Errors/ErrorShell.vue'
import ErrorScene from '@/Components/Errors/ErrorScene.vue'

const props = defineProps({ error: { type: Object, required: true } })
const copied = ref(false)
const goBack = () => window.history.back()
const copy = async () => {
  try { await navigator.clipboard.writeText(props.error.reference); copied.value = true; setTimeout(() => (copied.value = false), 1500) } catch { /* clipboard unavailable */ }
}
</script>

<template>
  <Head :title="error.title" />
  <ErrorShell :eyebrow="`Error ${error.status}`">
    <h1 class="font-heading text-3xl font-semibold leading-tight text-[#0f1f3d] night:text-slate-900 sm:text-4xl">{{ error.title }}</h1>
    <p class="mt-3 max-w-md text-base leading-relaxed text-slate-600">{{ error.message }}</p>

    <div class="mt-6 flex flex-wrap items-center gap-3">
      <button type="button" class="inline-flex h-11 items-center gap-2 rounded-lg bg-indigo-600 px-5 text-sm font-medium text-white hover:bg-indigo-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 focus-visible:ring-offset-2" @click="goBack">
        <ArrowLeftIcon class="h-4 w-4" aria-hidden="true" /> Go back
      </button>
      <Link href="/" class="inline-flex h-11 items-center gap-2 rounded-lg border border-slate-200 bg-white px-5 text-sm font-medium text-slate-700 hover:bg-slate-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 focus-visible:ring-offset-2">
        <HomeIcon class="h-4 w-4" aria-hidden="true" /> Home
      </Link>
    </div>

    <section v-if="error.fixes?.length" class="mt-8 max-w-md border-t border-slate-200 pt-5" aria-labelledby="err-fixes">
      <h2 id="err-fixes" class="text-xs font-semibold uppercase tracking-wide text-slate-500">What you can do</h2>
      <ol class="mt-3 space-y-2.5">
        <li v-for="(fix, i) in error.fixes" :key="i" class="flex gap-3 text-sm leading-relaxed text-slate-700">
          <span class="mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-indigo-50 text-[11px] font-semibold text-indigo-700">{{ i + 1 }}</span>{{ fix }}
        </li>
      </ol>
    </section>

    <details v-if="error.debug" class="mt-6 max-w-md rounded-lg border border-slate-200 bg-white p-3 text-xs text-slate-600">
      <summary class="cursor-pointer font-semibold text-slate-700">Technical details (MIS only)</summary>
      <dl class="mt-2 space-y-1 font-mono">
        <div v-for="(v, k) in error.debug" :key="k" v-show="v !== null && v !== undefined" class="flex gap-2"><dt class="w-20 shrink-0 text-slate-400">{{ k }}</dt><dd class="break-all">{{ v }}</dd></div>
      </dl>
    </details>

    <button type="button" class="mt-6 inline-flex items-center gap-1.5 text-xs text-slate-500 hover:text-slate-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500" @click="copy">
      <component :is="copied ? CheckIcon : ClipboardDocumentIcon" class="h-4 w-4" aria-hidden="true" />
      Reference <span class="font-mono font-semibold text-indigo-600">{{ error.reference }}</span> · {{ copied ? 'copied' : 'copy to share with MIS' }}
    </button>

    <template #scene><ErrorScene :code="error.code" /></template>
  </ErrorShell>
</template>
