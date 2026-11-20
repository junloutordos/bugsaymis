<script setup>
import { Head, useForm, router } from '@inertiajs/vue3'

const props = defineProps({
  state:    { type: String, required: true }, // invalid | unverifiable | verify | ready
  token:    { type: String, default: null },
  attempts: { type: Number, default: 5 },
  letter:   { type: Object, default: null },
})

const form = useForm({ birthday: '' })
const submitVerify = () => form.post(route('correspondence.public.verify', props.token))

const acknowledge = () => router.post(route('correspondence.public.acknowledge', props.token), {}, { preserveScroll: true })

const typeLabel = (t) => ({ academic: 'Academic status', behavioral: 'Behavioral status', both: 'Academic and behavioral status' }[t] ?? t)
const fmtDate = (d) => d ? new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' }) : ''
const fmtDateTime = (d) => d ? new Date(d).toLocaleString('en-PH', { year: 'numeric', month: 'long', day: 'numeric', hour: 'numeric', minute: '2-digit' }) : ''
</script>

<template>
  <Head title="Letter from the Records Office">
    <meta name="robots" content="noindex, nofollow" />
  </Head>

  <div class="min-h-screen bg-gradient-to-b from-indigo-50 via-white to-white px-4 py-6">
    <div class="mx-auto max-w-2xl">

      <div class="mb-6 text-center">
        <img src="/images/pshslogo.png" alt="PSHS-CRC" class="mx-auto mb-2 h-16 w-16 object-contain" />
        <p class="text-[11px] font-semibold uppercase tracking-widest text-indigo-600">PSHS – Caraga Region Campus</p>
        <h1 class="mt-1 text-xl font-bold text-slate-800">Records Office</h1>
      </div>

      <!-- Invalid / expired / locked / revoked: deliberately one message for all -->
      <div v-if="state === 'invalid'" class="rounded-xl border border-slate-100 bg-white p-6 text-center shadow-lg">
        <h2 class="text-base font-semibold text-slate-800">This link can’t be used</h2>
        <p class="mt-2 text-sm text-slate-500">It may have expired or been replaced. If you were expecting a letter from the school, please contact the Records Office and ask for the notice to be sent again.</p>
      </div>

      <div v-else-if="state === 'unverifiable'" class="rounded-xl border border-slate-100 bg-white p-6 text-center shadow-lg">
        <h2 class="text-base font-semibold text-slate-800">We can’t verify this letter right now</h2>
        <p class="mt-2 text-sm text-slate-500">Please contact the Records Office so they can help you open it.</p>
      </div>

      <!-- Verify -->
      <form v-else-if="state === 'verify'" @submit.prevent="submitVerify" class="rounded-xl border border-slate-100 bg-white p-6 shadow-lg">
        <h2 class="text-base font-semibold text-slate-800">Confirm it’s you</h2>
        <p class="mt-1 text-sm text-slate-500">A letter from the Records Office is waiting for you. To protect your child’s privacy, please enter your child’s date of birth.</p>

        <label class="mt-5 block text-xs font-medium text-slate-600">Child’s date of birth</label>
        <input v-model="form.birthday" type="date" required autocomplete="off"
          class="mt-1.5 w-full rounded-lg border border-slate-200 bg-white px-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
        <p v-if="form.errors.birthday" class="mt-2 text-sm text-red-600">{{ form.errors.birthday }}</p>
        <p v-if="form.errors.birthday" class="mt-1 text-xs text-slate-400">For your security this link locks after a few wrong attempts.</p>

        <button type="submit" :disabled="form.processing || !form.birthday"
          class="mt-5 w-full rounded-lg bg-indigo-600 px-4 py-2.5 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50">
          {{ form.processing ? 'Checking…' : 'Open the letter' }}
        </button>
      </form>

      <!-- Ready -->
      <div v-else-if="state === 'ready' && letter" class="space-y-4">
        <div class="rounded-xl border border-slate-100 bg-white p-6 shadow-lg">
          <p class="text-xs text-slate-400">Reference {{ letter.reference_no }}</p>
          <h2 class="mt-1 text-lg font-semibold text-slate-900">{{ letter.subject }}</h2>
          <dl class="mt-4 grid grid-cols-2 gap-3 text-sm">
            <div><dt class="text-xs text-slate-400">Concerning</dt><dd class="font-medium text-slate-800">{{ letter.student_name }}</dd></div>
            <div><dt class="text-xs text-slate-400">About</dt><dd class="text-slate-700">{{ typeLabel(letter.type) }}</dd></div>
            <div><dt class="text-xs text-slate-400">Released</dt><dd class="text-slate-700">{{ fmtDate(letter.released_at) }}</dd></div>
          </dl>

          <a :href="letter.file_url" target="_blank" rel="noopener"
             class="mt-5 inline-flex w-full items-center justify-center rounded-lg bg-indigo-600 px-4 py-2.5 text-sm font-medium text-white hover:bg-indigo-700">
            Open the letter (PDF)
          </a>
        </div>

        <iframe :src="letter.file_url" title="Letter" class="hidden h-[34rem] w-full rounded-xl border border-slate-200 bg-white md:block"></iframe>

        <div class="rounded-xl border border-slate-100 bg-white p-5 shadow-sm">
          <template v-if="letter.acknowledged_at">
            <p class="text-sm font-medium text-emerald-700">Thank you. You confirmed receipt on {{ fmtDateTime(letter.acknowledged_at) }}.</p>
          </template>
          <template v-else>
            <p class="text-sm text-slate-600">Once you have read the letter, please let the school know you received it.</p>
            <button type="button" @click="acknowledge"
              class="mt-3 w-full rounded-lg border border-indigo-200 px-4 py-2.5 text-sm font-medium text-indigo-700 hover:bg-indigo-50 sm:w-auto">
              I have received and read this letter
            </button>
          </template>
        </div>
      </div>

      <p class="mt-6 text-center text-xs text-slate-400">This page is confidential and intended only for the parent or guardian of the scholar.</p>
    </div>
  </div>
</template>
