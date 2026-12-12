<script setup>
import { ref } from 'vue'
import { Head, Link, useForm, usePage } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import AppCard from '@/Components/AppCard.vue'
import AppInput from '@/Components/AppInput.vue'
import AppModal from '@/Components/AppModal.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppSelect from '@/Components/AppSelect.vue'
import AppSwitch from '@/Components/AppSwitch.vue'
import EmptyState from '@/Components/EmptyState.vue'
import FlashMessage from '@/Components/FlashMessage.vue'
import { ChevronRightIcon, ClipboardDocumentCheckIcon, PlusIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  canManage: Boolean,
  canViewAll: Boolean,
  periods: { type: Array, default: () => [] },
  terms: { type: Array, default: () => [] },
  mine: { type: Array, default: () => [] },
})

const page = usePage()
const creating = ref(false)
const form = useForm({ academic_term_id: '', name: '', opens_on: '', closes_on: '', campus_only: true })

function pickTerm(id) {
  form.academic_term_id = id
  const term = props.terms.find((t) => String(t.id) === String(id))
  if (term) form.name = `ALP Adviser Evaluation, ${term.label}`
}
const create = () => form.post(route('alp.seaap.store'), { onSuccess: () => { creating.value = false; form.reset() } })

const STATUS = { draft: ['Draft', 'slate'], open: ['Open', 'green'], closed: ['Closed', 'amber'] }
const pct = (p) => (p.eligible ? Math.round((p.respondents / p.eligible) * 100) : 0)
const fmt = (d) => (d ? new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' }) : null)
const score = (v) => (v === null || v === undefined ? '—' : Number(v).toFixed(2))
</script>

<template>
  <Head title="ALP Adviser Evaluation" />
  <AdminLayout title="ALP Adviser Evaluation">
    <div class="space-y-6">
      <AppPageHeader hero title="ALP Adviser Evaluation" subtitle="Student Evaluation of ALP Adviser Performance (SEAAP), once each semester."
        :breadcrumb="[{ label: 'Alternative Learning Program', href: route('alp.index') }, { label: 'Adviser evaluation' }]">
        <template v-if="canManage" #actions>
          <AppButton data-help="alp-eval-new" :disabled="!terms.length" :title="terms.length ? null : 'Every semester of this school year already has an evaluation.'" @click="creating = true">
            <PlusIcon class="h-4 w-4" /> New evaluation
          </AppButton>
        </template>
      </AppPageHeader>

      <FlashMessage :success="page.props.flash?.success" :error="page.props.flash?.error" />

      <section v-if="mine.length" aria-labelledby="my-results" class="space-y-3" data-help="alp-eval-mine">
        <h2 id="my-results" class="font-heading text-sm font-semibold text-slate-900">My results</h2>
        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
          <Link v-for="m in mine" :key="`${m.period_id}-${m.cycle_id}`" :href="route('alp.seaap.result', [m.period_id, m.cycle_id, m.adviser_id])"
            class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70 transition-shadow hover:shadow-md focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500">
            <p class="font-heading text-sm font-semibold text-slate-800">{{ m.club }}</p>
            <p class="mt-0.5 text-xs text-slate-500">{{ m.period }}</p>
            <p class="mt-3 font-heading text-3xl font-semibold tabular-nums text-indigo-700">{{ score(m.overall) }}<span class="ml-1 text-sm font-medium text-slate-400">/ 5</span></p>
            <p class="mt-1 text-xs text-slate-500">{{ m.respondents }} of {{ m.eligible }} members answered</p>
          </Link>
        </div>
      </section>

      <AppCard v-if="canViewAll" data-help="alp-eval-list" title="Evaluations" :padded="false">
        <ul v-if="periods.length" class="divide-y divide-slate-100">
          <li v-for="p in periods" :key="p.id">
            <Link :href="route('alp.seaap.show', p.id)" class="flex flex-col gap-3 px-5 py-4 transition-colors hover:bg-indigo-50/40 focus:outline-none focus-visible:bg-indigo-50/40 sm:flex-row sm:items-center">
              <div class="min-w-0 flex-1">
                <div class="flex flex-wrap items-center gap-2">
                  <p class="font-medium text-slate-800">{{ p.name }}</p>
                  <AppBadge :color="STATUS[p.status][1]">{{ STATUS[p.status][0] }}</AppBadge>
                </div>
                <p class="mt-0.5 text-xs text-slate-500">
                  {{ p.term }}, S.Y. {{ p.school_year }}<span v-if="p.opens_on"> · {{ fmt(p.opens_on) }}<span v-if="p.closes_on"> to {{ fmt(p.closes_on) }}</span></span>
                </p>
              </div>
              <div v-if="p.status !== 'draft'" class="w-full sm:w-56">
                <div class="flex justify-between text-xs text-slate-500">
                  <span>{{ p.respondents }} of {{ p.eligible }} answered</span>
                  <span class="font-semibold tabular-nums text-slate-700">{{ pct(p) }}%</span>
                </div>
                <div class="mt-1.5 h-1.5 rounded-full bg-slate-100"><div class="h-1.5 rounded-full bg-indigo-500" :style="{ width: pct(p) + '%' }" /></div>
              </div>
              <ChevronRightIcon class="hidden h-4 w-4 shrink-0 text-slate-400 sm:block" />
            </Link>
          </li>
        </ul>
        <EmptyState v-else :icon="ClipboardDocumentCheckIcon" title="No evaluation yet" subtitle="Create one for the semester, then open it when students should answer." />
      </AppCard>

      <AppCard v-else-if="!mine.length" :padded="false">
        <EmptyState :icon="ClipboardDocumentCheckIcon" title="No result released yet" subtitle="Your result appears here after the ALP Coordinator releases it." />
      </AppCard>
    </div>

    <AppModal :show="creating" title="New adviser evaluation" size="lg" @close="creating = false">
      <form id="seaap-new" class="space-y-4" @submit.prevent="create">
        <AppSelect label="Semester" required :model-value="form.academic_term_id" :error="form.errors.academic_term_id" @update:model-value="pickTerm">
          <option v-for="t in terms" :key="t.id" :value="t.id">{{ t.label }}</option>
        </AppSelect>
        <AppInput v-model="form.name" label="Name shown to students" required maxlength="120" :error="form.errors.name" />
        <div class="grid gap-4 sm:grid-cols-2">
          <AppInput v-model="form.opens_on" type="date" label="Scheduled to start" :error="form.errors.opens_on" />
          <AppInput v-model="form.closes_on" type="date" label="Scheduled to end" :error="form.errors.closes_on" />
        </div>
        <div class="flex items-start justify-between gap-4 rounded-lg border border-slate-200 p-4">
          <div class="text-sm">
            <p class="font-medium text-slate-800">Campus network only</p>
            <p class="mt-0.5 text-slate-500">Students answer on campus Wi-Fi or a lab PC, so nobody at home answers for them.</p>
          </div>
          <AppSwitch v-model="form.campus_only" label="Campus network only" />
        </div>
        <p class="text-xs text-slate-500">The dates are for information. Students can answer only after you open the evaluation.</p>
      </form>
      <template #footer>
        <AppButton variant="secondary" @click="creating = false">Cancel</AppButton>
        <AppButton type="submit" form="seaap-new" :loading="form.processing" :disabled="!form.academic_term_id || !form.name">Create</AppButton>
      </template>
    </AppModal>
  </AdminLayout>
</template>
