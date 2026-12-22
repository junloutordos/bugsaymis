<script setup>
import SkeletonRows from '@/Components/SkeletonRows.vue'
import { ref, onMounted } from 'vue'
import { EnvelopeIcon } from '@heroicons/vue/24/outline'
import AppCard from '@/Components/AppCard.vue'
import AppModal from '@/Components/AppModal.vue'
import axios from 'axios'

const digests = ref([])
const loading = ref(true)
const savingKey = ref('')
const error = ref('')

// "See an example": my own next email, rendered by the server. Nothing is sent.
const example = ref(null)   // { name, loading, empty, subject, html, failed }
async function showExample(d) {
  const shown = { name: d.name, loading: true }
  example.value = shown
  try {
    const { data } = await axios.get(route('profile.digests.preview', d.key))
    if (example.value?.name === shown.name) example.value = { name: d.name, ...data }
  } catch {
    if (example.value?.name === shown.name) example.value = { name: d.name, failed: true }
  }
}

const schedule = {
  daily: 'Every weekday at 7:00 AM',
  weekly: 'Every Monday morning',
  monthly: 'First morning of each month',
  quarterly: 'After each school-year quarter closes',
  annual: 'After the school year ends',
}

const when = (iso) =>
  iso
    ? new Date(iso).toLocaleString('en-PH', {
        timeZone: 'Asia/Manila', month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit',
      })
    : null

onMounted(async () => {
  try {
    const { data } = await axios.get(route('profile.digests'))
    digests.value = data.digests
  } catch {
    error.value = 'Could not load your email summary settings.'
  } finally {
    loading.value = false
  }
})

async function toggle(d) {
  savingKey.value = d.key
  error.value = ''
  const next = !d.subscribed
  try {
    const { data } = await axios.put(route('profile.digests.update'), {
      subscriptions: [{ key: d.key, enabled: next }],
    })
    digests.value = data.digests
  } catch {
    error.value = 'Could not save that change. Please try again.'
  } finally {
    savingKey.value = ''
  }
}
</script>

<template>
  <AppCard padding="none">
    <div class="px-5 pt-4 pb-3 border-b border-slate-100">
      <h3 class="font-heading text-sm font-semibold text-slate-900 flex items-center gap-2">
        <EnvelopeIcon class="h-4 w-4 text-indigo-500" />
        Email summaries
      </h3>
      <p class="mt-1 text-xs text-slate-500">
        The morning briefing is about your day. The others look back over a period. Each email has an unsubscribe link, and changes here save right away.
      </p>
    </div>

    <SkeletonRows v-if="loading" :rows="3" height="h-10" class="px-5 py-4" />
    <p v-else-if="!digests.length && !error" class="px-5 py-4 text-sm text-slate-500">No email summaries are available right now.</p>

    <div
      v-for="d in digests"
      :key="d.key"
      class="flex items-start justify-between gap-4 px-5 py-3 border-b border-slate-50 last:border-0"
    >
      <div class="min-w-0">
        <p class="text-sm font-medium text-slate-800">{{ d.name }}</p>
        <p class="text-xs text-slate-600">{{ d.description }}</p>
        <p class="mt-0.5 text-xs text-slate-500">{{ schedule[d.key] }}</p>
        <p v-if="d.subscribed && d.next_send_at" class="mt-0.5 text-xs text-slate-400">Next: {{ when(d.next_send_at) }}</p>
        <p v-if="d.last_received_at" class="text-xs text-slate-400">Last received: {{ when(d.last_received_at) }}</p>
        <button type="button" class="mt-1 text-xs font-semibold text-indigo-600 hover:text-indigo-800 focus:outline-none focus-visible:underline" @click="showExample(d)">See an example</button>
      </div>
      <button
        type="button"
        role="switch"
        :aria-checked="d.subscribed"
        :aria-label="`${d.name}: ${d.subscribed ? 'on' : 'off'}`"
        :disabled="savingKey === d.key"
        class="relative mt-0.5 inline-flex h-6 w-11 shrink-0 items-center rounded-full transition-colors focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 disabled:opacity-60"
        :class="d.subscribed ? 'bg-indigo-600' : 'bg-slate-300'"
        @click="toggle(d)"
      >
        <span
          class="inline-block h-5 w-5 transform rounded-full bg-white shadow transition-transform"
          :class="d.subscribed ? 'translate-x-5' : 'translate-x-0.5'"
        />
      </button>
    </div>

    <p v-if="error" class="px-5 pb-3 text-sm text-red-600">{{ error }}</p>

    <AppModal :show="!!example" :title="example ? `Example: ${example.name}` : ''" subtitle="Built from your own information right now. Nothing is sent." size="2xl" @close="example = null">
      <p v-if="example?.loading" class="py-8 text-center text-sm text-slate-500">Preparing your example…</p>
      <p v-else-if="example?.failed" class="py-8 text-center text-sm text-red-600">Could not prepare the example. Please try again.</p>
      <p v-else-if="example?.empty" class="rounded-lg bg-slate-50 px-4 py-8 text-center text-sm text-slate-600">
        There is nothing for you in this one right now, so no email would be sent. We only email you when there is something to read.
      </p>
      <template v-else-if="example">
        <p class="mb-2 text-xs text-slate-500">Subject: <span class="font-medium text-slate-800">{{ example.subject }}</span></p>
        <iframe :srcdoc="example.html" sandbox="" title="Example email" class="h-[60vh] w-full rounded-lg border border-slate-200 bg-white" />
      </template>
    </AppModal>
  </AppCard>
</template>
