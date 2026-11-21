<script setup>
import { computed } from 'vue'
import { Head, usePage } from '@inertiajs/vue3'
import { NoSymbolIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  reason: { type: String, default: '' },
  until: { type: String, default: null },
})

const page = usePage()
const appVersion = computed(() => page.props?.appVersion?.current ?? '')

const untilLabel = computed(() => {
  if (!props.until) return ''
  const d = new Date(props.until)
  return Number.isNaN(d.getTime()) ? '' : d.toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })
})
</script>

<template>
  <Head title="Account suspended" />
  <div class="flex min-h-screen min-h-[100dvh] flex-col bg-slate-50 font-sans text-slate-600">
    <main class="flex flex-1 items-center justify-center px-4 py-10 sm:px-8">
      <div class="w-full max-w-[28rem] rounded-xl border border-slate-200 bg-white p-6 shadow-sm sm:p-8">
        <img src="/images/atlas-mark.png?v=2" alt="Atlas" class="mb-6 h-10 w-10" />

        <div class="flex items-center gap-2 text-sm font-medium text-red-700">
          <NoSymbolIcon class="h-5 w-5 shrink-0" aria-hidden="true" />
          Access suspended
        </div>
        <h1 class="mt-2 text-2xl font-semibold text-[#0f1f3d]">Your account is suspended</h1>
        <p class="mt-2 text-sm leading-relaxed text-slate-500">
          You have been signed out. Atlas and its apps are unavailable for this account
          <template v-if="untilLabel">until <span class="font-medium text-slate-700">{{ untilLabel }}</span>.</template>
          <template v-else>until an administrator lifts the suspension.</template>
        </p>

        <dl class="mt-6 divide-y divide-slate-100 rounded-lg border border-slate-200">
          <div class="px-4 py-3">
            <dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Reason</dt>
            <dd class="mt-1 whitespace-pre-line break-words text-sm text-[#0f1f3d]">{{ reason || 'No reason was given.' }}</dd>
          </div>
          <div class="px-4 py-3">
            <dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Suspended until</dt>
            <dd class="mt-1 text-sm text-[#0f1f3d]">{{ untilLabel || 'Until lifted by an administrator' }}</dd>
          </div>
        </dl>

        <p class="mt-6 text-sm leading-relaxed text-slate-600">
          If you think this is a mistake, contact the MIS office.
        </p>

        <a
          href="/login"
          class="mt-6 inline-flex h-11 w-full items-center justify-center rounded-lg bg-indigo-600 px-4 text-sm font-medium text-white hover:bg-indigo-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 focus-visible:ring-offset-2"
        >
          Back to sign in
        </a>
      </div>
    </main>
    <p class="pb-6 text-center text-xs text-slate-400">© 2026 PSHS-CRC<span v-if="appVersion"> · v{{ appVersion }}</span></p>
  </div>
</template>
