<script setup>
import { computed, ref, watch } from 'vue'
import { Head, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import StiPatentsFields from './ExtraFields/StiPatentsFields.vue'
import StiInnovationsFields from './ExtraFields/StiInnovationsFields.vue'
import PublicationFields from './ExtraFields/PublicationFields.vue'
import ResearchImpactFields from './ExtraFields/ResearchImpactFields.vue'
import CommunityImpactFields from './ExtraFields/CommunityImpactFields.vue'

const props = defineProps({ awardTypes: Array, employees: Array })

const form = useForm({
  award_type_id: '',
  nominee_id: '',
  team_members: [],
  narrative_fields: {},
  extra_fields: {},
  period: '',
  supporting_documents: [],
  clearance_attested: false,
  cash_advance_attested: false,
})

const selectedType = computed(() => props.awardTypes.find(t => t.id === Number(form.award_type_id)))
const isTeamAward = computed(() => selectedType.value?.category === 'team')

const extraFieldsComponents = {
  'STI-PATENTS': StiPatentsFields,
  'STI-INNOVATIONS': StiInnovationsFields,
  'PUBLICATION': PublicationFields,
  'RESEARCH-IMPACT': ResearchImpactFields,
  'COMMUNITY-IMPACT': CommunityImpactFields,
}
const extraFieldsComponent = computed(() => selectedType.value ? extraFieldsComponents[selectedType.value.code] : null)

watch(selectedType, (type) => {
  form.narrative_fields = {}
  form.extra_fields = {}
  if (type) {
    type.criteria.forEach(c => { form.narrative_fields[c.id] = '' })
  }
})

const teamMemberInput = ref('')
function addTeamMember() {
  if (teamMemberInput.value.trim()) {
    form.team_members.push(teamMemberInput.value.trim())
    teamMemberInput.value = ''
  }
}
function removeTeamMember(i) {
  form.team_members.splice(i, 1)
}

function onFileChange(e) {
  const files = Array.from(e.target.files || [])
  files.forEach(file => {
    const reader = new FileReader()
    reader.onload = () => form.supporting_documents.push(reader.result)
    reader.readAsDataURL(file)
  })
}

function submit() {
  form.post(route('rewards.nominations.store'), { preserveScroll: true })
}
</script>

<template>
  <Head title="New PRAISE Nomination" />
  <AdminLayout title="New PRAISE Nomination">
    <div class="max-w-3xl mx-auto py-6 px-4">
      <h1 class="text-xl font-semibold text-slate-800 mb-6">Program on Awards and Incentives for Service Excellence (PRAISE)</h1>

      <form @submit.prevent="submit" class="space-y-5 bg-white rounded-lg border border-slate-200 p-6">
        <div>
          <label class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Award</label>
          <select v-model="form.award_type_id" required class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1">
            <option value="" disabled>Select an award</option>
            <option v-for="t in awardTypes" :key="t.id" :value="t.id">{{ t.name }}<template v-if="t.official_form_no"> ({{ t.official_form_no }})</template></option>
          </select>
        </div>

        <template v-if="selectedType">
          <div v-if="!isTeamAward">
            <label class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Nominee</label>
            <select v-model="form.nominee_id" required class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1">
              <option value="" disabled>Select employee</option>
              <option v-for="e in employees" :key="e.id" :value="e.id">{{ e.name }}</option>
            </select>
          </div>

          <div v-else>
            <label class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Unit / Office Members</label>
            <div class="flex gap-2 mt-1">
              <input v-model="teamMemberInput" @keydown.enter.prevent="addTeamMember" placeholder="Add member or unit name" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm flex-1" />
              <button type="button" @click="addTeamMember" class="bg-slate-100 hover:bg-slate-200 px-3 py-2 rounded-lg text-sm">Add</button>
            </div>
            <div class="flex flex-wrap gap-2 mt-2">
              <span v-for="(m, i) in form.team_members" :key="i" class="bg-slate-100 text-xs px-2 py-1 rounded flex items-center gap-1">
                {{ m }} <button type="button" @click="removeTeamMember(i)" class="text-slate-400 hover:text-red-600">×</button>
              </span>
            </div>
          </div>

          <div>
            <label class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Period</label>
            <input v-model="form.period" placeholder="e.g. CY 2026" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
          </div>

          <component :is="extraFieldsComponent" v-if="extraFieldsComponent" v-model="form.extra_fields" />

          <div v-if="selectedType.scoring_mode === 'scored'" class="space-y-4 border-t border-slate-200 pt-4">
            <div v-for="c in selectedType.criteria" :key="c.id">
              <label class="text-sm font-medium text-slate-700">{{ c.weight }}% — {{ c.label }}</label>
              <p v-if="c.description" class="text-xs text-slate-500 mb-1">{{ c.description }}</p>
              <textarea v-model="form.narrative_fields[c.id]" rows="4" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full"></textarea>
            </div>
          </div>

          <div class="border-t border-slate-200 pt-4 space-y-2">
            <label class="text-xs font-semibold text-slate-500 uppercase tracking-wide block">Supporting Documents (PDF, Word, JPG, PNG — 5MB max each)</label>
            <input type="file" multiple accept=".pdf,.doc,.docx,.jpg,.jpeg,.png" @change="onFileChange" class="text-sm" />
          </div>

          <div v-if="selectedType.requires_clearance" class="border-t border-slate-200 pt-4 space-y-2">
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" v-model="form.clearance_attested" /> No pending administrative or criminal case</label>
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" v-model="form.cash_advance_attested" /> No unliquidated cash advances</label>
          </div>

          <div v-if="Object.keys(form.errors).length" class="text-sm text-red-600 space-y-1">
            <p v-for="(msg, key) in form.errors" :key="key">{{ msg }}</p>
          </div>

          <button type="submit" :disabled="form.processing" class="bg-indigo-600 hover:bg-indigo-700 text-white px-4 py-2 rounded-lg text-sm font-medium">
            Submit Nomination
          </button>
        </template>
      </form>
    </div>
  </AdminLayout>
</template>
