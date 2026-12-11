<script setup>
import { ref } from 'vue'
import { Head } from '@inertiajs/vue3'
import axios from 'axios'

const props = defineProps({
  typeName: String,
  firstName: String,
  subscribed: Boolean,
  actionUrl: String,
})

const subscribed = ref(props.subscribed)
const message = ref('')
const busy = ref(false)

async function send(action) {
  busy.value = true
  message.value = ''
  try {
    const { data } = await axios.post(props.actionUrl, { action })
    subscribed.value = data.subscribed
    message.value =
      action === 'unsubscribe_all'
        ? 'You have been unsubscribed from all email summaries.'
        : action === 'resubscribe'
          ? `You are subscribed to the ${props.typeName} again.`
          : `You will no longer receive the ${props.typeName}.`
  } catch {
    message.value = 'Something went wrong. Please try again, or open the link from your email again.'
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <Head title="Email summary preferences" />
  <div class="min-h-screen bg-slate-50 flex items-center justify-center px-4 py-10">
    <div class="w-full max-w-md rounded-2xl border border-slate-200 bg-white p-6 sm:p-8 shadow-sm">
      <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Atlas · PSHS-CRC</p>
      <h1 class="mt-2 text-xl font-semibold text-slate-900">Email summary preferences</h1>
      <p class="mt-3 text-sm text-slate-600">
        Hello {{ firstName }}. You are
        <strong class="text-slate-900">{{ subscribed ? 'subscribed to' : 'not subscribed to' }}</strong>
        the {{ typeName }}.
      </p>

      <div class="mt-6 flex flex-col gap-3">
        <button
          v-if="subscribed"
          type="button"
          :disabled="busy"
          class="bg-indigo-600 hover:bg-indigo-700 text-white px-4 py-2 rounded-lg text-sm font-medium disabled:opacity-60"
          @click="send('unsubscribe')"
        >
          Unsubscribe from this email
        </button>
        <button
          v-else
          type="button"
          :disabled="busy"
          class="bg-indigo-600 hover:bg-indigo-700 text-white px-4 py-2 rounded-lg text-sm font-medium disabled:opacity-60"
          @click="send('resubscribe')"
        >
          Subscribe again
        </button>
        <button
          type="button"
          :disabled="busy"
          class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-60"
          @click="send('unsubscribe_all')"
        >
          Unsubscribe from all summaries
        </button>
      </div>

      <p v-if="message" class="mt-5 rounded-lg bg-slate-50 px-3 py-2 text-sm text-slate-700" role="status">{{ message }}</p>
      <p class="mt-6 text-xs text-slate-500">You can also change this any time under Profile → Notifications once you are signed in.</p>
    </div>
  </div>
</template>
