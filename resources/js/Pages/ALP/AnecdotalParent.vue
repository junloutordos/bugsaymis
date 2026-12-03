<script setup>
import { Head, useForm } from '@inertiajs/vue3'

const props = defineProps({
  state: { type: String, required: true }, // invalid | verify | ready
  token: { type: String, default: null },
  report: { type: Object, default: null },
})

const verifyForm = useForm({ birthday: '' })
const submitVerify = () => verifyForm.post(route('alp.anecdotal.parent.verify', props.token))
const signForm = useForm({ name: '', relationship: 'Mother', confirm: false })
const submitSign = () => signForm.post(route('alp.anecdotal.parent.sign', props.token), { preserveScroll: true })

const INPUT = 'mt-1.5 w-full rounded-lg border border-slate-200 bg-white px-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500'
const BUTTON = 'mt-5 w-full rounded-lg bg-indigo-600 px-4 py-2.5 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50'
</script>

<template>
  <Head title="ALP Anecdotal Report">
    <meta name="robots" content="noindex, nofollow" />
  </Head>

  <div class="min-h-screen bg-slate-50 px-4 py-6">
    <div class="mx-auto max-w-2xl">
      <div class="mb-6 text-center">
        <img src="/images/pshslogo.png" alt="PSHS-CRC" class="mx-auto mb-2 h-16 w-16 object-contain" />
        <p class="text-[11px] font-semibold uppercase tracking-widest text-indigo-600">PSHS – Caraga Region Campus</p>
        <h1 class="mt-1 text-xl font-bold text-slate-800">Alternative Learning Program</h1>
      </div>

      <div v-if="state === 'invalid'" class="rounded-xl border border-slate-100 bg-white p-6 text-center shadow-lg">
        <h2 class="text-base font-semibold text-slate-800">This link can’t be used</h2>
        <p class="mt-2 text-sm text-slate-500">It may have expired or been replaced. Please ask the ALP adviser to send it again.</p>
      </div>

      <form v-else-if="state === 'verify'" class="rounded-xl border border-slate-100 bg-white p-6 shadow-lg" @submit.prevent="submitVerify">
        <h2 class="text-base font-semibold text-slate-800">Confirm it’s you</h2>
        <p class="mt-1 text-sm text-slate-500">To protect your child’s privacy, please enter your child’s date of birth.</p>
        <label for="birthday" class="mt-5 block text-xs font-medium text-slate-600">Child’s date of birth</label>
        <input id="birthday" v-model="verifyForm.birthday" type="date" required autocomplete="off" :class="INPUT" />
        <p v-if="verifyForm.errors.birthday" class="mt-2 text-sm text-red-600">{{ verifyForm.errors.birthday }} The link locks after a few wrong attempts.</p>
        <button type="submit" :class="BUTTON" :disabled="verifyForm.processing || !verifyForm.birthday">Open the report</button>
      </form>

      <div v-else-if="report" class="space-y-4">
        <div class="rounded-xl border border-slate-100 bg-white p-6 shadow-lg">
          <h2 class="text-base font-semibold text-slate-900">Anecdotal Report</h2>
          <dl class="mt-3 grid grid-cols-1 gap-3 text-sm sm:grid-cols-2">
            <div><dt class="text-xs text-slate-400">Scholar</dt><dd class="font-medium text-slate-800">{{ report.student_name }}</dd></div>
            <div><dt class="text-xs text-slate-400">Club</dt><dd class="text-slate-700">{{ report.program }}</dd></div>
            <div><dt class="text-xs text-slate-400">Period</dt><dd class="text-slate-700">{{ report.quarter }}, S.Y. {{ report.school_year }}</dd></div>
            <div><dt class="text-xs text-slate-400">Adviser</dt><dd class="text-slate-700">{{ report.adviser }}</dd></div>
          </dl>
          <p class="mt-4 whitespace-pre-line border-t border-slate-100 pt-4 text-sm leading-relaxed text-slate-800">{{ report.narrative }}</p>
        </div>

        <div v-if="report.signed_by" class="rounded-xl border border-emerald-200 bg-emerald-50 p-6 text-center">
          <p class="text-sm font-semibold text-emerald-800">Signed by {{ report.signed_by }}. Thank you.</p>
        </div>

        <form v-else class="rounded-xl border border-slate-100 bg-white p-6 shadow-lg" @submit.prevent="submitSign">
          <h2 class="text-base font-semibold text-slate-800">Sign as parent/guardian</h2>
          <label for="name" class="mt-4 block text-xs font-medium text-slate-600">Your full name</label>
          <input id="name" v-model="signForm.name" type="text" required maxlength="150" autocomplete="name" :class="INPUT" />
          <p v-if="signForm.errors.name" class="mt-1 text-sm text-red-600">{{ signForm.errors.name }}</p>
          <label for="relationship" class="mt-4 block text-xs font-medium text-slate-600">Relationship to the scholar</label>
          <select id="relationship" v-model="signForm.relationship" :class="INPUT">
            <option>Mother</option><option>Father</option><option>Guardian</option>
          </select>
          <label class="mt-4 flex items-start gap-3 text-sm text-slate-700">
            <input v-model="signForm.confirm" type="checkbox" class="mt-0.5 rounded border-slate-300 text-indigo-600" />
            <span>I have read this report. Typing my name above and pressing Sign is my signature.</span>
          </label>
          <p v-if="signForm.errors.confirm" class="mt-1 text-sm text-red-600">{{ signForm.errors.confirm }}</p>
          <button type="submit" :class="BUTTON" :disabled="signForm.processing || !signForm.confirm || signForm.name.trim().length < 3">Sign</button>
        </form>
      </div>
    </div>
  </div>
</template>
