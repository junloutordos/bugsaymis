<script setup>
import { computed, reactive, ref } from 'vue'
import { Head, useForm } from '@inertiajs/vue3'
import AppButton from '@/Components/AppButton.vue'
import PublicShell from '../Components/PublicShell.vue'
import DocumentPicker from '../Components/DocumentPicker.vue'
import Requirements from '../Components/Requirements.vue'
import { input, label, peso } from '../Components/format'

const props = defineProps({ documents: Array, privacyNotice: String, publishedPolicyUrl: String })

const form = useForm({
  series: 'A', requester_kind: 'self', requester_name: '', scholar_name: '', batch_year: '', email: '', contact: '',
  purpose: '', documents: [], pages: reactive({}), attachments: [], consent: false, code: '', website: '',
})
const codeSent = ref(false)

const offered = computed(() => props.documents.filter((d) => d.audiences.includes(form.series === 'A' ? 'alumni' : 'student')))
const chosen = computed(() => offered.value.filter((d) => form.documents.includes(d.id)))
const total = computed(() => chosen.value.reduce((sum, d) => sum + Number(d.fee) * (d.fee_unit === 'per_page' ? form.pages[d.id] || 1 : 1), 0))
const days = computed(() => Math.max(0, ...chosen.value.map((d) => d.processing_days)))
const needed = computed(() => {
  const list = [...new Map(chosen.value.flatMap((d) => d.requirements).map((r) => [r.key, r])).values()]
  if (form.requester_kind !== 'self') list.push({ key: 'requester_id', label: 'Your own valid ID' }, { key: 'authorization_letter', label: 'Signed authorization letter' })
  return list
})
const errors = computed(() => [...new Set(Object.values(form.errors))])

const setSeries = (s) => { form.series = s; form.documents = [] }

function sendCode() {
  form.transform((d) => ({ email: d.email })).post(route('request-center.public.code'), {
    preserveScroll: true, preserveState: true, onSuccess: () => { codeSent.value = true },
  })
}

function submit() {
  form.transform((d) => ({ ...d, requester_name: d.requester_kind === 'self' ? d.scholar_name : d.requester_name }))
    .post(route('request-center.public.store'), { preserveScroll: true })
}
</script>

<template>
  <Head title="Request a school record" />
  <PublicShell>
    <h1 class="font-heading text-2xl font-semibold tracking-tight text-slate-900">Request a school record</h1>
    <p class="mt-1 text-sm text-slate-500">For students, alumni and their authorized representatives. No account needed.</p>

    <div class="mt-5 grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_20rem]">
      <div class="space-y-4">
        <section data-help="rc-form-who" class="rounded-2xl border border-slate-200 bg-white p-5">
          <h2 class="mb-3 text-sm font-semibold text-slate-900">Who is the record for?</h2>
          <div class="mb-4 inline-flex rounded-xl bg-slate-100 p-1">
            <button v-for="[v, t] in [['A', 'An alumnus'], ['S', 'A current student']]" :key="v" type="button" :aria-pressed="form.series === v"
                    :class="['rounded-lg px-3 py-2 text-sm font-semibold', form.series === v ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-500']" @click="setSeries(v)">{{ t }}</button>
          </div>
          <div class="grid gap-3 sm:grid-cols-2">
            <label><span :class="label">I am</span>
              <select v-model="form.requester_kind" :class="input">
                <option value="self">the scholar or alumnus</option>
                <option value="parent_guardian">a parent or guardian</option>
                <option value="representative">an authorized representative</option>
              </select>
            </label>
            <label><span :class="label">Scholar's full name</span><input v-model="form.scholar_name" :class="input" autocomplete="name" /></label>
            <label v-if="form.requester_kind !== 'self'"><span :class="label">Your full name</span><input v-model="form.requester_name" :class="input" /></label>
            <label><span :class="label">Batch (year graduated or to graduate)</span><input v-model="form.batch_year" type="number" :class="input" /></label>
            <label><span :class="label">Email address</span><input v-model="form.email" type="email" :class="input" autocomplete="email" /></label>
            <label><span :class="label">Contact number</span><input v-model="form.contact" :class="input" autocomplete="tel" /></label>
          </div>
          <input v-model="form.website" type="text" tabindex="-1" autocomplete="off" aria-hidden="true" class="absolute -left-[9999px]" />
        </section>

        <section data-help="rc-form-documents" class="rounded-2xl border border-slate-200 bg-white p-5">
          <h2 class="mb-3 text-sm font-semibold text-slate-900">Which documents do you need?</h2>
          <DocumentPicker v-model="form.documents" :documents="offered" :pages="form.pages" />
          <label class="mt-3 block"><span :class="label">Purpose</span><input v-model="form.purpose" :class="input" maxlength="500" /></label>
        </section>

        <section v-if="needed.length" class="rounded-2xl border border-slate-200 bg-white p-5">
          <h2 class="mb-3 text-sm font-semibold text-slate-900">Attach your requirements</h2>
          <Requirements v-model="form.attachments" :items="needed" />
        </section>
      </div>

      <aside data-help="rc-form-summary" class="rounded-2xl border border-slate-200 bg-white p-5 lg:sticky lg:top-4">
        <h2 class="mb-2 text-sm font-semibold text-slate-900">Your request</h2>
        <p v-if="!chosen.length" class="text-sm text-slate-500">Choose a document to see the fee.</p>
        <div v-for="d in chosen" :key="d.id" class="flex justify-between gap-3 border-b border-slate-100 py-2 text-sm">
          <span>{{ d.name }}</span><span class="font-semibold">{{ peso(Number(d.fee) * (d.fee_unit === 'per_page' ? form.pages[d.id] || 1 : 1)) }}</span>
        </div>
        <template v-if="chosen.length">
          <p class="flex justify-between py-2 font-semibold text-slate-900"><span>To pay at the cashier</span><span>{{ peso(total) }}</span></p>
          <p class="text-xs text-slate-500">About {{ days }} working days after the office receives your complete requirements. Nothing is paid online.</p>
        </template>
        <p v-if="publishedPolicyUrl" class="mt-3 text-xs"><a :href="publishedPolicyUrl" target="_blank" rel="noopener" class="font-semibold text-indigo-600">Read the privacy notice</a></p>
        <details v-if="privacyNotice" class="mt-3 text-xs text-slate-600"><summary class="cursor-pointer font-semibold">{{ publishedPolicyUrl ? 'About this form' : 'Read the privacy notice' }}</summary><p class="mt-2 whitespace-pre-line">{{ privacyNotice }}</p></details>
        <label class="my-3 flex items-center gap-2 text-sm"><input v-model="form.consent" type="checkbox" class="rounded border-slate-300 text-indigo-600" />I agree to the privacy notice.</label>
        <label v-if="codeSent" class="mb-3 block"><span :class="label">6-digit code from your email</span><input v-model="form.code" inputmode="numeric" maxlength="6" :class="[input, 'tracking-widest']" autocomplete="one-time-code" /></label>
        <ul v-if="errors.length" class="mb-3 space-y-1 text-sm text-danger-600"><li v-for="e in errors" :key="e">{{ e }}</li></ul>
        <AppButton v-if="!codeSent" block :loading="form.processing" :disabled="!form.email || !chosen.length || !form.consent" @click="sendCode">Email me a code</AppButton>
        <template v-else>
          <AppButton block :loading="form.processing" :disabled="form.code.length !== 6 || !chosen.length || !form.consent" @click="submit">Submit request</AppButton>
          <AppButton block variant="ghost" class="mt-1" @click="sendCode">Send a new code</AppButton>
        </template>
      </aside>
    </div>
  </PublicShell>
</template>
