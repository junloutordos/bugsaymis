<script setup>
import { ref } from 'vue'
import { Head, Link, useForm, usePage } from '@inertiajs/vue3'
import AppButton from '@/Components/AppButton.vue'
import PublicShell from '../Components/PublicShell.vue'
import { useCsmQuestions } from '@/Composables/useCsmQuestions'
import { input, label } from '../Components/format'

const props = defineProps({ number: String, internal: Boolean, answered: Boolean, submitUrl: String, backUrl: String })

const { confirmLowRatings, clientTypes, cc1Options, cc2Options, cc3Options, sqdColumns, sqdItems } = useCsmQuestions()
const form = useForm({
  client_type: props.internal ? 'government' : 'citizen', sex: null, age: null, region_of_residence: 'Caraga',
  cc1: 1, cc2: 1, cc3: 1, ...Object.fromEntries(sqdItems.map((i) => [i.key, null])), suggestions: '',
})
const missing = ref(false)

async function submit() {
  missing.value = sqdItems.some((i) => form[i.key] === null)
  if (missing.value || !(await confirmLowRatings(form))) return
  form.post(props.submitUrl, { preserveScroll: true })
}
</script>

<template>
  <Head title="Client satisfaction survey" />
  <PublicShell>
    <div class="mx-auto max-w-2xl space-y-4">
      <div>
        <h1 class="text-xl font-bold text-slate-900">How was our service?</h1>
        <p class="text-sm text-slate-500">Request {{ number }}. This is the Client Satisfaction Measurement required of government offices.</p>
      </div>

      <div v-if="answered || usePage().props.flash?.success" class="rounded-2xl border border-slate-200 bg-white p-6 text-center">
        <p class="text-sm font-semibold text-slate-900">Your answer is in. Thank you.</p>
        <Link :href="backUrl" class="text-sm font-semibold text-indigo-600">Back to my request</Link>
      </div>

      <form v-else class="space-y-4" @submit.prevent="submit">
        <section class="grid gap-3 rounded-2xl border border-slate-200 bg-white p-5 sm:grid-cols-2">
          <label><span :class="label">I am a</span><select v-model="form.client_type" :class="input"><option v-for="o in clientTypes" :key="o.value" :value="o.value">{{ o.label }}</option></select></label>
          <label><span :class="label">Region of residence</span><input v-model="form.region_of_residence" :class="input" /></label>
          <label><span :class="label">Sex (optional)</span><select v-model="form.sex" :class="input"><option :value="null">Prefer not to say</option><option value="male">Male</option><option value="female">Female</option></select></label>
          <label><span :class="label">Age (optional)</span><input v-model="form.age" type="number" min="1" max="120" :class="input" /></label>
        </section>

        <section class="space-y-3 rounded-2xl border border-slate-200 bg-white p-5">
          <h2 class="text-sm font-semibold text-slate-900">Citizen's Charter</h2>
          <fieldset>
            <legend :class="label">Which best describes what you know about it?</legend>
            <label v-for="o in cc1Options" :key="o.value" class="flex items-start gap-2 py-1 text-sm"><input v-model="form.cc1" type="radio" :value="o.value" class="mt-0.5 text-indigo-600" />{{ o.label }}</label>
          </fieldset>
          <template v-if="form.cc1 <= 3">
            <label class="block"><span :class="label">This office's Charter was</span><select v-model="form.cc2" :class="input"><option v-for="o in cc2Options" :key="o.value" :value="o.value">{{ o.label }}</option></select></label>
            <label class="block"><span :class="label">How much did it help you?</span><select v-model="form.cc3" :class="input"><option v-for="o in cc3Options" :key="o.value" :value="o.value">{{ o.label }}</option></select></label>
          </template>
        </section>

        <section class="rounded-2xl border border-slate-200 bg-white p-5">
          <h2 class="mb-1 text-sm font-semibold text-slate-900">Your experience <span class="text-danger-600" aria-hidden="true">*</span></h2>
          <p class="mb-2 text-xs text-slate-500">1 means strongly disagree, 5 means strongly agree.</p>
          <fieldset v-for="item in sqdItems" :key="item.key" class="border-t border-slate-100 py-3">
            <legend class="sr-only">{{ item.label }}</legend>
            <p class="mb-2 text-sm text-slate-800">{{ item.label }}</p>
            <div class="flex flex-wrap gap-2">
              <label v-for="c in sqdColumns" :key="c.value" :title="c.label" :class="['cursor-pointer rounded-lg border px-3 py-1.5 text-sm font-semibold focus-within:ring-2 focus-within:ring-indigo-500', form[item.key] === c.value ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-slate-200 text-slate-600']">
                <input v-model="form[item.key]" type="radio" :name="item.key" :value="c.value" class="sr-only" />{{ c.value === 6 ? 'N/A' : c.value }}
              </label>
            </div>
          </fieldset>
          <label class="mt-2 block"><span :class="label">Suggestions (optional)</span><textarea v-model="form.suggestions" rows="3" :class="input" /></label>
        </section>

        <p v-if="missing" class="text-sm text-danger-600">Answer every statement in "Your experience".</p>
        <p v-for="e in Object.values(form.errors)" :key="e" class="text-sm text-danger-600">{{ e }}</p>
        <AppButton type="submit" block :loading="form.processing">Send my answers</AppButton>
      </form>
    </div>
  </PublicShell>
</template>
