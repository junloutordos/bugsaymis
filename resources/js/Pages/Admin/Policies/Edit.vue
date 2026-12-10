<script setup>
import { computed, ref, watch } from 'vue'
import { Head, useForm, usePage } from '@inertiajs/vue3'
import axios from 'axios'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import AppCard from '@/Components/AppCard.vue'
import AppInput from '@/Components/AppInput.vue'
import AppModal from '@/Components/AppModal.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppSwitch from '@/Components/AppSwitch.vue'
import FlashMessage from '@/Components/FlashMessage.vue'
import PolicyProse from '@/Components/Policies/PolicyProse.vue'
import { CalendarDaysIcon, ExclamationTriangleIcon, NoSymbolIcon, PaperAirplaneIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  document: { type: Object, required: true },
  preview: { type: String, default: '' },
  blanks: { type: Array, default: () => [] },
  today: { type: String, required: true },
  versions: { type: Array, default: () => [] },
  effective: { type: Object, default: null },
})

const page = usePage()
const form = useForm({ title: props.document.title, draft_body: props.document.draft_body })
const html = ref(props.preview)
const open = ref(props.blanks)
const tab = ref('write')

let timer = null
watch(() => form.draft_body, (body) => {
  clearTimeout(timer)
  timer = setTimeout(async () => {
    const { data } = await axios.post(route('admin.policies.preview'), { draft_body: body })
    html.value = data.html
    open.value = data.blanks
  }, 500)
})

const save = () => form.put(route('admin.policies.update', props.document.key), { preserveScroll: true, onSuccess: () => form.defaults() })

// The version in effect; a withdrawn document has none and publishes like a new one.
const latest = computed(() => props.versions.find((v) => !v.withdrawn_at) ?? null)
const asks = computed(() => props.document.action !== 'choose')
const blockedBecause = computed(() => {
  if (form.isDirty) return 'Save the draft first.'
  if (open.value.length) return `Fill in the ${open.value.length} highlighted blank(s) first.`
  if (latest.value?.same_as_draft) return 'Nothing has changed since the last version.'
  return null
})

const publishing = ref(false)
const publishForm = useForm({ requires_reacceptance: true, required_from: '' })
const needsDate = computed(() => asks.value && (!latest.value || publishForm.requires_reacceptance))
const publish = () => publishForm
  .transform((d) => ({ ...d, required_from: needsDate.value ? d.required_from : null }))
  .post(route('admin.policies.publish', props.document.key), { preserveScroll: true, onSuccess: () => { publishing.value = false; publishForm.reset() } })

const rescheduling = ref(false)
const dateForm = useForm({ required_from: '' })
const openReschedule = () => {
  dateForm.clearErrors()
  dateForm.required_from = props.effective.required_from >= props.today ? props.effective.required_from : ''
  rescheduling.value = true
}
const reschedule = () => dateForm.post(route('admin.policies.reschedule', props.document.key), { preserveScroll: true, onSuccess: () => { rescheduling.value = false } })

const withdrawing = ref(false)
const withdrawForm = useForm({})
const withdraw = () => withdrawForm.post(route('admin.policies.withdraw', props.document.key), { preserveScroll: true, onFinish: () => { withdrawing.value = false } })
const withdrawEffect = computed(() => ({
  privacy_notice: 'People will no longer be asked to read it, and the public privacy page goes back to the previous one.',
  student_notice: 'Students under 18 will be given the full Privacy Notice instead, if it is published, and may be asked to accept it.',
  terms_of_use: 'People will no longer be asked to agree to it, and the public terms page is taken down.',
  optional_consents: 'The choices will no longer be offered. Answers already given stay on record, but people cannot change them here until you publish again.',
}[props.document.key]))

const viewing = ref(null)
const fmt = (d) => new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })
</script>

<template>
  <Head :title="document.title" />
  <AdminLayout :title="document.title">
    <div class="space-y-6">
      <AppPageHeader hero :title="document.title" :subtitle="document.summary"
        :breadcrumb="[{ label: 'Privacy & Terms', href: route('admin.policies.index') }, { label: document.title }]">
        <template #actions>
          <AppButton variant="secondary" :disabled="!form.isDirty" :loading="form.processing" @click="save">Save draft</AppButton>
          <AppButton :disabled="!!blockedBecause" :title="blockedBecause" @click="publishing = true"><PaperAirplaneIcon class="h-4 w-4" /> Publish</AppButton>
        </template>
      </AppPageHeader>

      <FlashMessage :success="page.props.flash?.success" :error="page.props.flash?.error || page.props.errors?.publish || page.props.errors?.withdraw" />

      <AppCard v-if="effective">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
          <div class="min-w-0 flex-1">
            <p class="flex flex-wrap items-center gap-2 text-sm font-semibold text-slate-900">
              <AppBadge color="green">In effect</AppBadge> Version {{ effective.version }}
            </p>
            <p v-if="asks && effective.required_from" class="mt-1 text-xs text-slate-500">
              Required from {{ fmt(effective.required_from) }}.
              <span v-if="effective.first_required_from !== effective.required_from">People who never accepted an earlier version: {{ fmt(effective.first_required_from) }}.</span>
            </p>
          </div>
          <div class="flex flex-wrap gap-2">
            <AppButton v-if="asks" variant="secondary" size="sm" @click="openReschedule"><CalendarDaysIcon class="h-4 w-4" /> Change date</AppButton>
            <AppButton variant="secondary" size="sm" class="!text-danger-600" @click="withdrawing = true"><NoSymbolIcon class="h-4 w-4" /> Withdraw</AppButton>
          </div>
        </div>
      </AppCard>

      <div v-if="open.length" class="rounded-xl bg-warning-50 px-4 py-3.5 text-sm text-warning-700 ring-1 ring-warning-100">
        <p class="flex items-center gap-2 font-semibold"><ExclamationTriangleIcon class="h-5 w-5" /> {{ open.length }} blank(s) to fill before this can be published</p>
        <ul class="mt-1.5 list-disc space-y-0.5 pl-9 text-xs">
          <li v-for="(b, i) in open" :key="i">{{ b }}</li>
        </ul>
        <p class="mt-2 pl-7 text-xs">Replace each one, including its double square brackets, in the text below.</p>
      </div>
      <p v-else-if="blockedBecause" class="text-xs text-slate-500">{{ blockedBecause }}</p>

      <div class="flex gap-1 rounded-xl bg-slate-100 p-1 lg:hidden" role="tablist">
        <button v-for="t in ['write', 'preview']" :key="t" type="button" role="tab" :aria-selected="tab === t"
          class="flex-1 rounded-lg px-3 py-1.5 text-sm font-medium capitalize" :class="tab === t ? 'bg-white text-indigo-700 shadow-sm' : 'text-slate-500'" @click="tab = t">{{ t }}</button>
      </div>

      <div class="grid items-start gap-4 lg:grid-cols-2">
        <AppCard title="Draft" subtitle="## heading, - list, **bold**, | tables |" :class="{ 'hidden lg:block': tab !== 'write' }">
          <div class="space-y-4">
            <AppInput v-model="form.title" label="Title" required maxlength="150" :error="form.errors.title" />
            <div>
              <label for="policy-body" class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">Text</label>
              <textarea id="policy-body" v-model="form.draft_body" rows="24" spellcheck="true"
                class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 font-mono text-xs leading-relaxed text-slate-700 focus:outline-none focus:ring-2 focus:ring-indigo-500" />
              <p v-if="form.errors.draft_body" class="mt-1 text-xs text-danger-600">{{ form.errors.draft_body }}</p>
              <p v-if="document.action === 'choose'" class="mt-1 text-xs text-slate-500">
                Each choice is its own line: <code class="rounded bg-slate-100 px-1">- (publicity) Text</code>. Add <code class="rounded bg-slate-100 px-1">|student</code> after the name to ask students only.
              </p>
            </div>
          </div>
        </AppCard>

        <AppCard title="Preview" :padded="false" :class="{ 'hidden lg:block': tab !== 'preview' }">
          <div class="max-h-[44rem] overflow-y-auto p-5"><PolicyProse :html="html" /></div>
        </AppCard>
      </div>

      <AppCard title="Published versions" subtitle="Published text cannot be edited, so each record points to exactly what the person saw." :padded="false">
        <ul v-if="versions.length" class="divide-y divide-slate-100">
          <li v-for="v in versions" :key="v.id" class="flex flex-col gap-2 px-5 py-3.5 sm:flex-row sm:items-center">
            <div class="min-w-0 flex-1">
              <p class="flex flex-wrap items-center gap-2 text-sm font-medium text-slate-800">
                Version {{ v.version }}
                <AppBadge v-if="v.id === latest?.id" color="green">Current</AppBadge>
                <AppBadge v-if="v.withdrawn_at" color="amber">Withdrawn</AppBadge>
                <AppBadge v-if="asks && !v.requires_reacceptance">Minor edit</AppBadge>
              </p>
              <p class="mt-0.5 text-xs text-slate-500">
                {{ fmt(v.published_at) }}<span v-if="v.published_by"> by {{ v.published_by }}</span><span v-if="v.required_from"> · required from {{ fmt(v.required_from) }}</span>
              </p>
              <p v-if="v.withdrawn_at" class="mt-0.5 text-xs text-slate-500">Withdrawn {{ fmt(v.withdrawn_at) }}<span v-if="v.withdrawn_by"> by {{ v.withdrawn_by }}</span></p>
            </div>
            <AppButton variant="secondary" size="sm" @click="viewing = v">View</AppButton>
          </li>
        </ul>
        <p v-else class="px-5 py-6 text-sm text-slate-500">Nothing has been published yet.</p>
      </AppCard>
    </div>

    <AppModal :show="publishing" title="Publish this version" :subtitle="document.title" size="lg" @close="publishing = false">
      <form id="policy-publish" class="space-y-4" @submit.prevent="publish">
        <p class="text-sm text-slate-600">
          <template v-if="asks">Employees and Student Portal users will be asked to respond. Once published, this text cannot be changed.</template>
          <template v-else>Employees and adult students will be offered these choices. Once published, this text cannot be changed.</template>
        </p>
        <div v-if="asks && latest" class="flex items-start justify-between gap-4 rounded-lg border border-slate-200 p-3.5">
          <div>
            <p class="text-sm font-medium text-slate-800">People must accept again</p>
            <p class="mt-0.5 text-xs text-slate-500">Turn off only for small corrections that do not change what people agreed to.</p>
          </div>
          <AppSwitch v-model="publishForm.requires_reacceptance" label="People must accept again" />
        </div>
        <div v-if="needsDate">
          <AppInput v-model="publishForm.required_from" type="date" label="Required from" required :min="today" :error="publishForm.errors.required_from" />
          <p class="mt-1 text-xs text-slate-500">Before this date people can choose “Remind me later”. From this date Atlas asks them to respond before continuing.</p>
        </div>
        <p v-if="publishForm.errors.publish" class="text-sm text-danger-600">{{ publishForm.errors.publish }}</p>
      </form>
      <template #footer>
        <AppButton variant="secondary" @click="publishing = false">Cancel</AppButton>
        <AppButton type="submit" form="policy-publish" :loading="publishForm.processing" :disabled="needsDate && !publishForm.required_from">Publish</AppButton>
      </template>
    </AppModal>

    <AppModal :show="rescheduling" title="Change the required date" :subtitle="document.title" size="lg" @close="rescheduling = false">
      <form id="policy-date" class="space-y-3" @submit.prevent="reschedule">
        <p class="text-sm text-slate-600">Applies to everyone who has not yet accepted. The published text and past responses do not change.</p>
        <AppInput v-model="dateForm.required_from" type="date" label="Required from" required :min="today" :error="dateForm.errors.required_from" />
      </form>
      <template #footer>
        <AppButton variant="secondary" @click="rescheduling = false">Cancel</AppButton>
        <AppButton type="submit" form="policy-date" :loading="dateForm.processing" :disabled="!dateForm.required_from">Save date</AppButton>
      </template>
    </AppModal>

    <AppModal :show="withdrawing" title="Withdraw this document?" :subtitle="document.title" size="lg" @close="withdrawing = false">
      <div class="space-y-3 text-sm text-slate-600">
        <p>{{ withdrawEffect }}</p>
        <p>Every version and response is kept on record. To bring it back, publish again<span v-if="asks">; everyone will be asked to accept again</span>.</p>
      </div>
      <template #footer>
        <AppButton variant="secondary" @click="withdrawing = false">Cancel</AppButton>
        <AppButton variant="danger" :loading="withdrawForm.processing" @click="withdraw">Withdraw</AppButton>
      </template>
    </AppModal>

    <AppModal :show="!!viewing" :title="viewing ? `Version ${viewing.version}` : ''" :subtitle="document.title" size="2xl" @close="viewing = null">
      <PolicyProse v-if="viewing" :html="viewing.html" />
    </AppModal>
  </AdminLayout>
</template>
