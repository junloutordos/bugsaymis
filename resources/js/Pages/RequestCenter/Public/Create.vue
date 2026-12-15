<script setup>
import { computed, nextTick, onMounted, onUnmounted, reactive, ref, watch } from 'vue'
import { Head, router, useForm } from '@inertiajs/vue3'
import AppButton from '@/Components/AppButton.vue'
import PublicShell from '../Components/PublicShell.vue'
import Stepper from '../Components/Stepper.vue'
import Field from '../Components/Field.vue'
import NameFields from '../Components/NameFields.vue'
import DocumentPicker from '../Components/DocumentPicker.vue'
import Requirements from '../Components/Requirements.vue'
import { input, peso } from '../Components/format'
import { STEPS, blockedMessage, draftOf, neededFiles, stepForError, validateStep } from '../Components/requestForm'

const props = defineProps({ documents: Array, privacyNotice: String, publishedPolicyUrl: String })

const form = useForm({
  series: 'A', requester_kind: 'self',
  scholar_last: '', scholar_first: '', scholar_middle: '', scholar_ext: '',
  requester_last: '', requester_first: '', requester_middle: '', requester_ext: '',
  batch_year: '', email: '', contact: '', consent: false,
  purpose: '', documents: [], pages: reactive({}), attachments: [], code: '', website: '',
})

const step = ref(1)
const reached = ref(1)
const tried = reactive({})
const codeSentTo = ref('')
const top = ref(null)

const chosen = computed(() => props.documents.filter((d) => form.documents.includes(d.id)))
const needed = computed(() => neededFiles(chosen.value, form.requester_kind))
const context = computed(() => ({ documents: props.documents, needed: needed.value }))
const feeOf = (d) => Number(d.fee) * (d.fee_unit === 'per_page' ? form.pages[d.id] || 1 : 1)
const total = computed(() => chosen.value.reduce((sum, d) => sum + feeOf(d), 0))
const days = computed(() => Math.max(0, ...chosen.value.map((d) => d.processing_days)))

const errors = computed(() => ({
  ...(tried[step.value] ? validateStep(step.value, form, context.value) : {}),
  ...Object.fromEntries(Object.entries(form.errors).filter(([key]) => stepForError(key) === step.value)),
}))
const problems = computed(() => Object.entries(errors.value))

const fullName = (who) => ['first', 'middle', 'last', 'ext'].map((p) => form[`${who}_${p}`].trim()).filter(Boolean).join(' ')
const summary = computed(() => [
  { step: 1, title: 'About you', rows: [
    ['Record of', fullName('scholar')],
    ...(form.requester_kind === 'self' ? [] : [['Filed by', fullName('requester')]]),
    ['Year', form.batch_year], ['Email', form.email], ['Contact', form.contact],
  ] },
  { step: 2, title: 'Documents', rows: [...chosen.value.map((d) => [d.name, peso(feeOf(d))]), ['Purpose', form.purpose]] },
  { step: 3, title: 'Requirements', rows: needed.value.map((n) => [n.label, form.attachments.find((a) => a.key === n.key)?.name ?? 'Not attached']) },
])

function show(n) {
  step.value = n
  reached.value = Math.max(reached.value, n)
  nextTick(() => top.value?.scrollIntoView({ block: 'start' }))
}

function focusOn(key) {
  const field = document.querySelector(`[data-field="${key}"]`) ?? document.querySelector(`[data-field="${key.split('.')[0]}"]`)
  field?.scrollIntoView({ block: 'center' })
  field?.querySelector('input, select, textarea')?.focus({ preventScroll: true })
}

function check(n) {
  tried[n] = true
  const found = Object.keys(validateStep(n, form, context.value))
  if (!found.length) return true
  show(n)
  nextTick(() => focusOn(found[0]))
  return false
}

const next = () => check(step.value) && show(step.value + 1)

// A server error belongs to one of the steps: open it and point at the field.
function toServerError(found) {
  const keys = Object.keys(found).sort((a, b) => stepForError(a) - stepForError(b))
  if (!keys.length) return
  show(stepForError(keys[0]))
  nextTick(() => focusOn(keys[0]))
}

function sendCode() {
  form.clearErrors()
  form.transform((d) => ({ email: d.email })).post(route('request-center.public.code'), {
    preserveScroll: true, preserveState: true, onSuccess: () => { codeSentTo.value = form.email }, onError: toServerError,
  })
}

function submit() {
  if (![1, 2, 3, 4].every(check)) return
  form.clearErrors()
  form.transform((d) => d).post(route('request-center.public.store'), {
    preserveScroll: true, onSuccess: () => sessionStorage.removeItem(DRAFT), onError: toServerError,
  })
}

// Typed answers survive a refresh of this tab. Files are not kept.
const DRAFT = 'rc-request-draft'
onMounted(() => {
  try {
    const saved = JSON.parse(sessionStorage.getItem(DRAFT) ?? 'null')
    if (saved) {
      const { pages, documents, ...typed } = saved
      Object.assign(form, typed)
      form.documents = (documents ?? []).filter((id) => props.documents.some((d) => d.id === id))
      Object.assign(form.pages, pages)
    }
  } catch { /* an unreadable draft is ignored */ }
  watch(() => draftOf(form.data()), (draft) => {
    try { sessionStorage.setItem(DRAFT, JSON.stringify(draft)) } catch { /* private mode */ }
  }, { deep: true })
})

// "Too many tries" and "too large" answers are not Inertia pages; say them here instead.
const blocked = ref('')
let stopListening
onMounted(() => {
  stopListening = router.on('invalid', (event) => {
    const message = blockedMessage(event.detail.response.status)
    if (!message) return
    event.preventDefault()
    blocked.value = message
  })
})
onUnmounted(() => stopListening?.())
watch([step, () => form.processing], ([, busy]) => { if (busy !== false) blocked.value = '' })

// A server message goes away once its field is changed.
Object.keys(form.data()).forEach((key) => watch(() => form[key], () => form.clearErrors(key), { deep: true }))
</script>

<template>
  <Head title="Request a school record" />
  <PublicShell>
    <div ref="top" :class="['scroll-mt-4', chosen.length && 'pb-16 lg:pb-0']">
      <h1 class="font-heading text-2xl font-bold tracking-tight text-slate-900 sm:text-3xl">Request a school record</h1>
      <p class="mt-1 text-sm text-slate-500">For alumni, former students and their authorized representatives. No account needed.</p>
      <p class="mt-3 rounded-xl border border-indigo-200 bg-indigo-50 px-4 py-2.5 text-sm text-slate-700">
        Currently enrolled? Request through the <a :href="route('student-portal.login')" class="font-semibold text-indigo-700 underline">Student Portal</a> instead.
      </p>

      <Stepper class="my-5" :current="step" :reached="reached" @go="show" />

      <div class="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_19rem]">
        <form class="rounded-2xl border border-slate-200 bg-white p-5 sm:p-6" novalidate @submit.prevent="step === 4 ? submit() : next()">
          <h2 class="text-lg font-bold text-slate-900">{{ ['About you', 'Which documents do you need?', 'Attach your requirements', 'Review and verify your email'][step - 1] }} <span v-if="step === 2" class="text-danger-600" aria-hidden="true">*</span></h2>
          <p class="text-sm text-slate-500">{{ [
            'We use these to find the record and to reach you. Use the name you had while at PSHS.',
            'Choose one or more. Fees are paid at the campus cashier.',
            'PDF, JPG or PNG. Up to 5 MB each, 12 MB in all. A clear phone photo is fine.',
            'Check the details, then confirm your email address with a code.',
          ][step - 1] }}</p>

          <p v-if="blocked" role="alert" class="mt-4 rounded-xl border border-warning-100 bg-warning-50 px-4 py-3 text-sm font-semibold text-warning-700">{{ blocked }}</p>
          <div v-if="problems.length" role="alert" class="mt-4 rounded-xl border border-danger-100 bg-danger-50 px-4 py-3 text-sm text-danger-600">
            <p class="font-bold">{{ problems.length === 1 ? 'One thing needs' : `${problems.length} things need` }} your attention</p>
            <ul class="mt-1 list-inside list-disc">
              <li v-for="[key, message] in problems" :key="key"><button type="button" class="text-left underline" @click="focusOn(key)">{{ message }}</button></li>
            </ul>
          </div>

          <div v-if="step === 1" data-help="rc-form-who" class="mt-5 space-y-4">
            <fieldset class="grid gap-3 sm:grid-cols-2">
              <legend class="sr-only">Whose record is this?</legend>
              <label v-for="[value, title, sub] in [['self', 'It is my own record', 'Alumni or former student'], ['other', 'I am filing for someone', 'Parent, guardian or representative']]" :key="value"
                     :class="['flex cursor-pointer gap-3 rounded-2xl border p-4 ring-1 ring-inset', (value === 'self') === (form.requester_kind === 'self') ? 'border-indigo-600 bg-indigo-50 ring-indigo-600' : 'border-slate-200 ring-transparent']">
                <input type="radio" name="whose" class="mt-0.5 text-indigo-600" :checked="(value === 'self') === (form.requester_kind === 'self')" @change="form.requester_kind = value === 'self' ? 'self' : 'representative'" />
                <span><span class="block text-sm font-semibold text-slate-900">{{ title }}</span><span class="block text-xs text-slate-500">{{ sub }}</span></span>
              </label>
            </fieldset>

            <template v-if="form.requester_kind !== 'self'">
              <Field name="requester_kind" label="Your relationship" required>
                <select v-model="form.requester_kind" :class="[input, '!py-2.5']">
                  <option value="representative">Authorized representative</option>
                  <option value="parent_guardian">Parent or guardian</option>
                </select>
              </Field>
              <h3 class="pt-1 text-sm font-bold text-slate-900">Your name</h3>
              <NameFields :form="form" who="requester" :errors="errors" />
              <h3 class="pt-1 text-sm font-bold text-slate-900">Whose record</h3>
            </template>
            <NameFields :form="form" who="scholar" :errors="errors" />

            <div class="grid gap-4 sm:grid-cols-2">
              <Field v-slot="{ invalid }" name="batch_year" label="Year graduated or last attended" required :error="errors.batch_year">
                <input v-model="form.batch_year" type="number" inputmode="numeric" min="1990" max="2100" :class="[input, '!py-2.5', invalid && '!border-danger-600 !bg-danger-50']" />
              </Field>
              <div class="hidden sm:block"></div>
              <Field v-slot="{ invalid }" name="email" label="Email address" required :error="errors.email">
                <input v-model="form.email" type="email" autocomplete="email" :class="[input, '!py-2.5', invalid && '!border-danger-600 !bg-danger-50']" />
              </Field>
              <Field v-slot="{ invalid }" name="contact" label="Contact number" required :error="errors.contact">
                <input v-model="form.contact" type="tel" autocomplete="tel" maxlength="40" placeholder="09XX XXX XXXX" :class="[input, '!py-2.5', invalid && '!border-danger-600 !bg-danger-50']" />
              </Field>
            </div>
            <input v-model="form.website" type="text" tabindex="-1" autocomplete="off" aria-hidden="true" class="absolute -left-[9999px]" />

            <div data-field="consent" :class="['rounded-2xl border p-4 text-sm', errors.consent ? 'border-danger-600 bg-danger-50' : 'border-slate-200']">
              <label class="flex items-start gap-3">
                <input v-model="form.consent" type="checkbox" class="mt-0.5 rounded border-slate-300 text-indigo-600" />
                <span>I have read the privacy notice and agree to the use of my information for this request. <span class="text-danger-600" aria-hidden="true">*</span></span>
              </label>
              <p v-if="publishedPolicyUrl" class="mt-2 pl-7 text-xs"><a :href="publishedPolicyUrl" target="_blank" rel="noopener" class="font-semibold text-indigo-600">Read the privacy notice</a></p>
              <details v-if="privacyNotice" class="mt-2 pl-7 text-xs text-slate-600"><summary class="cursor-pointer font-semibold text-indigo-600">{{ publishedPolicyUrl ? 'About this form' : 'Read the privacy notice' }}</summary><p class="mt-2 whitespace-pre-line">{{ privacyNotice }}</p></details>
            </div>
          </div>

          <div v-else-if="step === 2" class="mt-5 space-y-4">
            <DocumentPicker v-model="form.documents" :documents="documents" :pages="form.pages" :errors="errors" />
            <Field v-slot="{ invalid }" name="purpose" label="What is it for?" required :error="errors.purpose">
              <input v-model="form.purpose" maxlength="500" placeholder="For example: college application, employment" :class="[input, '!py-2.5', invalid && '!border-danger-600 !bg-danger-50']" />
            </Field>
          </div>

          <div v-else-if="step === 3" class="mt-5">
            <Requirements v-if="needed.length" v-model="form.attachments" :items="needed" :errors="errors" />
            <p v-else class="rounded-xl bg-slate-50 p-4 text-sm text-slate-600">Nothing to attach for these documents. Continue to the review.</p>
          </div>

          <div v-else class="mt-5 space-y-3">
            <section v-for="block in summary" :key="block.step" class="rounded-2xl border border-slate-200 p-4">
              <div class="mb-1 flex justify-between"><h3 class="text-sm font-bold text-slate-900">{{ block.title }}</h3><button type="button" class="text-sm font-semibold text-indigo-600" @click="show(block.step)">Edit</button></div>
              <dl>
                <div v-for="[k, v] in block.rows" :key="k" class="flex justify-between gap-4 border-t border-slate-100 py-1.5 text-sm first:border-0">
                  <dt class="text-slate-500">{{ k }}</dt><dd class="min-w-0 break-words text-right font-semibold text-slate-800">{{ v }}</dd>
                </div>
              </dl>
            </section>

            <div data-field="code" class="rounded-2xl border border-indigo-200 bg-indigo-50 p-4">
              <template v-if="codeSentTo === form.email">
                <Field v-slot="{ invalid }" name="code" :label="`6-digit code sent to ${form.email}`" required :error="errors.code">
                  <input v-model="form.code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" :class="[input, '!w-52 !py-3 text-center text-2xl font-bold tracking-[0.4em]', invalid && '!border-danger-600']" />
                </Field>
                <p class="mt-2 text-xs text-slate-500">Valid for 10 minutes. Check your spam folder if you do not see it.
                  <button type="button" class="font-semibold text-indigo-600" :disabled="form.processing" @click="sendCode">Send a new code</button></p>
              </template>
              <template v-else>
                <p class="mb-3 text-sm text-slate-700">We will email a 6-digit code to <span class="font-semibold">{{ form.email }}</span>.</p>
                <AppButton :loading="form.processing" @click="sendCode">Email me a code</AppButton>
                <p v-if="errors.code" class="mt-2 text-xs font-medium text-danger-600">{{ errors.code }}</p>
              </template>
            </div>
          </div>

          <div data-help="rc-form-next" class="mt-6 flex justify-between gap-3 border-t border-slate-200 pt-4">
            <AppButton v-if="step > 1" variant="secondary" @click="show(step - 1)">Back</AppButton>
            <span v-else></span>
            <AppButton v-if="step < STEPS.length" type="submit">Continue</AppButton>
            <AppButton v-else type="submit" :loading="form.processing" :disabled="codeSentTo !== form.email">Submit request</AppButton>
          </div>
        </form>

        <aside data-help="rc-form-summary" class="hidden rounded-2xl border border-slate-200 bg-white p-5 lg:sticky lg:top-4 lg:block">
          <h2 class="mb-2 text-sm font-bold text-slate-900">Your request</h2>
          <template v-if="chosen.length">
            <div v-for="d in chosen" :key="d.id" class="flex justify-between gap-3 border-b border-slate-100 py-2 text-sm">
              <span>{{ d.name }}</span><span class="font-semibold">{{ peso(feeOf(d)) }}</span>
            </div>
            <p class="flex justify-between py-2 text-base font-bold text-slate-900"><span>Pay at cashier</span><span>{{ peso(total) }}</span></p>
            <p class="text-xs text-slate-500">About {{ days }} working days after the office receives your complete requirements. Nothing is paid online.</p>
          </template>
          <template v-else>
            <p class="text-sm text-slate-500">Your documents and fees appear here.</p>
            <p class="mt-3 text-xs text-slate-500">Fields marked <span class="text-danger-600">*</span> are required.</p>
          </template>
        </aside>
      </div>

      <div v-if="chosen.length" class="fixed inset-x-0 bottom-0 z-10 flex items-center justify-between border-t border-slate-200 bg-white px-4 py-3 lg:hidden">
        <span class="text-xs text-slate-500">To pay at cashier, about {{ days }} working days</span>
        <span class="text-base font-bold text-slate-900">{{ peso(total) }}</span>
      </div>
    </div>
  </PublicShell>
</template>
