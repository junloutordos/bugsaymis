<script setup>
import { Head, useForm, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import { confirmAction } from '@/Composables/useConfirm.js'

const props = defineProps({ nomination: Object })

const screenForm = useForm({ decision: 'pass', remarks: '' })
function submitScreen(decision) {
  screenForm.decision = decision
  screenForm.post(route('rewards.nominations.screen', props.nomination.id), { preserveScroll: true })
}

const appealForm = useForm({ scope: 'campus', reason: '' })
function fileAppeal(scope) {
  appealForm.scope = scope
  appealForm.post(route('rewards.appeals.store', props.nomination.id), { preserveScroll: true })
}
async function forwardToSystem() {
  if (!(await confirmAction({ title: 'Forward to the system?', text: 'This nomination will be forwarded and the next reviewers notified.', confirmText: 'Forward' }))) return
  router.post(route('rewards.system-forwards.store', props.nomination.id), {}, { preserveScroll: true })
}
</script>

<template>
  <Head :title="`Nomination — ${nomination.nominee?.name || 'Team'}`" />
  <AdminLayout title="PRAISE Nomination">
    <div class="max-w-3xl mx-auto space-y-6">
      <div class="bg-white rounded-xl ring-1 ring-slate-200/70 p-6 shadow-sm">
        <h1 class="font-heading text-xl sm:text-2xl font-semibold text-slate-900 tracking-tight">{{ nomination.award_type.name }}</h1>
        <p class="text-sm text-slate-500">{{ nomination.nominee?.name || (nomination.team_members || []).join(', ') }} · Status: {{ nomination.status.replace('_', ' ') }}</p>
        <a :href="route('rewards.nominations.pdf', nomination.id)" target="_blank" class="inline-block mt-3 text-sm text-indigo-600 hover:text-indigo-700 font-medium">
          Download PDF
        </a>
        <a :href="route('rewards.surveys.index', nomination.id)" class="inline-block mt-3 ml-4 text-sm text-indigo-600 hover:text-indigo-700 font-medium">
          Manage Survey Rosters
        </a>

        <div v-if="nomination.qualification_snapshot" class="mt-4 grid grid-cols-2 gap-2 text-xs">
          <div :class="nomination.qualification_snapshot.years_employed_ok ? 'text-green-700' : 'text-red-700'">
            Years employed: {{ nomination.qualification_snapshot.years_employed }} {{ nomination.qualification_snapshot.years_employed_ok ? '✓' : '✗' }}
          </div>
          <div :class="nomination.qualification_snapshot.vs_rating_ok ? 'text-green-700' : 'text-red-700'">
            VS ratings: {{ (nomination.qualification_snapshot.vs_ratings || []).join(', ') || 'none' }} {{ nomination.qualification_snapshot.vs_rating_ok ? '✓' : '✗' }}
          </div>
          <div :class="nomination.qualification_snapshot.clearance_attested ? 'text-green-700' : 'text-amber-700'">
            Clearance attested: {{ nomination.qualification_snapshot.clearance_attested ? 'Yes' : 'No' }}
          </div>
          <div :class="nomination.qualification_snapshot.cash_advance_attested ? 'text-green-700' : 'text-amber-700'">
            No cash advance attested: {{ nomination.qualification_snapshot.cash_advance_attested ? 'Yes' : 'No' }}
          </div>
        </div>

        <div v-if="nomination.narrative_fields" class="mt-6 space-y-4">
          <div v-for="c in nomination.award_type.criteria" :key="c.id">
            <p class="text-sm font-medium text-slate-700">{{ c.weight }}% — {{ c.label }}</p>
            <p class="text-sm text-slate-600 whitespace-pre-line mt-1">{{ nomination.narrative_fields[c.id] || '—' }}</p>
          </div>
        </div>

        <div v-if="nomination.qualification_snapshot?.classification_tier" class="mt-4 border-t border-slate-200 pt-4">
          <p class="text-sm font-medium text-slate-700">Classification: <span class="text-indigo-700">{{ nomination.qualification_snapshot.classification_tier }}</span></p>
        </div>

        <div v-if="nomination.weighted_total !== null && nomination.weighted_total !== undefined" class="mt-4 border-t border-slate-200 pt-4">
          <p class="text-sm font-medium text-slate-700">Weighted Total Score: {{ nomination.weighted_total }}</p>
        </div>

        <div v-if="nomination.extra_fields" class="mt-4 border-t border-slate-200 pt-4 space-y-1">
          <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Additional Details</p>
          <div v-for="(value, key) in nomination.extra_fields" :key="key" class="text-sm text-slate-600">
            <span class="font-medium">{{ key.replace(/_/g, ' ') }}:</span>
            <span v-if="typeof value === 'object'"> {{ JSON.stringify(value) }}</span>
            <span v-else> {{ value }}</span>
          </div>
        </div>
      </div>

      <div v-if="nomination.status === 'submitted'" class="bg-white rounded-xl ring-1 ring-slate-200/70 p-6 shadow-sm">
        <h2 class="font-heading text-sm font-semibold text-slate-900 mb-2">Screening</h2>
        <textarea v-model="screenForm.remarks" placeholder="Remarks (optional)" class="app-input mb-2"></textarea>
        <div class="flex gap-2">
          <button @click="submitScreen('pass')" class="bg-green-600 hover:bg-green-700 text-white px-4 py-2 rounded-lg text-sm font-medium">Pass</button>
          <button @click="submitScreen('fail')" class="bg-red-600 hover:bg-red-700 text-white px-4 py-2 rounded-lg text-sm font-medium">Fail</button>
        </div>
      </div>

      <div v-if="nomination.status === 'approved'" class="bg-white rounded-xl ring-1 ring-slate-200/70 p-6 shadow-sm">
        <h2 class="font-heading text-sm font-semibold text-slate-900 mb-2">System-Level Forwarding</h2>
        <button @click="forwardToSystem" class="bg-indigo-600 hover:bg-indigo-700 text-white px-4 py-2 rounded-lg text-sm font-medium">
          Forward to System Level
        </button>
      </div>

      <div v-if="['screened_fail', 'rejected'].includes(nomination.status)" class="bg-white rounded-xl ring-1 ring-slate-200/70 p-6 shadow-sm">
        <h2 class="font-heading text-sm font-semibold text-slate-900 mb-2">File an Appeal</h2>
        <textarea v-model="appealForm.reason" placeholder="State the grounds for your appeal" class="app-input mb-2"></textarea>
        <button @click="fileAppeal('campus')" :disabled="appealForm.processing" class="bg-amber-600 hover:bg-amber-700 text-white px-4 py-2 rounded-lg text-sm font-medium">
          File Appeal
        </button>
      </div>

      <div class="bg-white rounded-xl ring-1 ring-slate-200/70 p-6 shadow-sm">
        <h2 class="font-heading text-sm font-semibold text-slate-900 mb-2">History</h2>
        <ul class="text-xs text-slate-500 space-y-1">
          <li v-for="log in nomination.logs" :key="log.id">{{ new Date(log.acted_at).toLocaleString('en-PH') }} — {{ log.actor?.name }}: {{ log.action }}</li>
        </ul>
      </div>
    </div>
  </AdminLayout>
</template>
