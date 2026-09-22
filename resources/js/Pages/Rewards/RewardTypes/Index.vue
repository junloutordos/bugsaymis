<script setup>
import { ref } from 'vue'
import { Head, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import { PlusIcon, TrashIcon, PencilIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ awardTypes: Array })

const showModal = ref(false)
const editing = ref(null)

function blankCriterion() {
  return { label: '', description: '', weight: 0 }
}

const form = useForm({
  code: '', name: '', official_form_no: '', level: 'campus', category: 'individual',
  scoring_mode: 'scored', min_years_employed: 2, min_vs_rating_periods: 2,
  requires_clearance: true, min_evaluators: 1, campus_cash_prize_max: 10000,
  campus_incentive_note: 'Certificate or plaque', is_active: true,
  criteria: [blankCriterion()],
})

const weightSum = () => form.criteria.reduce((sum, c) => sum + Number(c.weight || 0), 0)

function openCreate() {
  editing.value = null
  form.reset()
  form.criteria = [blankCriterion()]
  showModal.value = true
}

function openEdit(type) {
  editing.value = type
  form.code = type.code
  form.name = type.name
  form.official_form_no = type.official_form_no
  form.level = type.level
  form.category = type.category
  form.scoring_mode = type.scoring_mode
  form.min_years_employed = type.min_years_employed
  form.min_vs_rating_periods = type.min_vs_rating_periods
  form.requires_clearance = type.requires_clearance
  form.min_evaluators = type.min_evaluators
  form.campus_cash_prize_max = type.campus_cash_prize_max
  form.campus_incentive_note = type.campus_incentive_note
  form.is_active = type.is_active
  form.criteria = type.criteria.map(c => ({ label: c.label, description: c.description, weight: Number(c.weight) }))
  showModal.value = true
}

function addCriterion() {
  form.criteria.push(blankCriterion())
}

function removeCriterion(index) {
  form.criteria.splice(index, 1)
}

function submit() {
  const options = { preserveScroll: true, onSuccess: () => { showModal.value = false } }
  if (editing.value) {
    form.patch(route('rewards.types.update', editing.value.id), options)
  } else {
    form.post(route('rewards.types.store'), options)
  }
}

function destroy(type) {
  if (confirm(`Delete "${type.name}"? This cannot be undone.`)) {
    useForm({}).delete(route('rewards.types.destroy', type.id), { preserveScroll: true })
  }
}
</script>

<template>
  <Head title="PRAISE Award Types" />
  <AdminLayout title="PRAISE Award Types">
    <div class="max-w-5xl mx-auto py-6 px-4">
      <div class="flex items-center justify-between mb-6">
        <h1 class="text-xl font-semibold text-slate-800">Award Types</h1>
        <button @click="openCreate" class="bg-indigo-600 hover:bg-indigo-700 text-white px-4 py-2 rounded-lg text-sm font-medium flex items-center gap-1">
          <PlusIcon class="w-4 h-4" /> New Award Type
        </button>
      </div>

      <div class="space-y-3">
        <div v-for="type in awardTypes" :key="type.id" class="bg-white rounded-lg border border-slate-200 p-4">
          <div class="flex items-start justify-between">
            <div>
              <div class="font-medium text-slate-800">{{ type.name }}</div>
              <div class="text-xs text-slate-500">{{ type.code }} · {{ type.official_form_no || 'No official form' }} · {{ type.level }} · {{ type.scoring_mode }}</div>
            </div>
            <div class="flex gap-2">
              <button @click="openEdit(type)" class="text-slate-500 hover:text-indigo-600"><PencilIcon class="w-4 h-4" /></button>
              <button @click="destroy(type)" class="text-red-600 hover:text-red-700"><TrashIcon class="w-4 h-4" /></button>
            </div>
          </div>
          <div v-if="type.criteria.length" class="mt-2 text-xs text-slate-600">
            <span v-for="c in type.criteria" :key="c.id" class="inline-block mr-3">{{ c.label }} ({{ c.weight }}%)</span>
          </div>
        </div>
      </div>

      <div v-if="showModal" class="fixed inset-0 bg-black/40 flex items-center justify-center z-50 overflow-y-auto py-8" @click.self="showModal = false">
        <div class="bg-white rounded-lg p-6 w-full max-w-2xl">
          <h2 class="text-lg font-semibold mb-4">{{ editing ? 'Edit' : 'New' }} Award Type</h2>
          <form @submit.prevent="submit" class="space-y-3">
            <div class="grid grid-cols-2 gap-3">
              <input v-model="form.code" placeholder="Code (e.g. OUTSTANDING-L1)" required class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full" />
              <input v-model="form.name" placeholder="Name" required class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full" />
              <input v-model="form.official_form_no" placeholder="Official form no." class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full" />
              <select v-model="form.scoring_mode" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full">
                <option value="scored">Scored</option>
                <option value="eligibility_only">Eligibility only</option>
              </select>
              <select v-model="form.level" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full">
                <option value="campus">Campus</option>
                <option value="system">System</option>
              </select>
              <select v-model="form.category" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full">
                <option value="individual">Individual</option>
                <option value="team">Team</option>
              </select>
              <input v-model.number="form.min_years_employed" type="number" placeholder="Min years employed" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full" />
              <input v-model.number="form.min_vs_rating_periods" type="number" placeholder="Min VS-rating periods" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full" />
              <input v-model.number="form.min_evaluators" type="number" placeholder="Min evaluators" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full" />
              <input v-model.number="form.campus_cash_prize_max" type="number" placeholder="Campus cash prize max (₱)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full" />
              <input v-model="form.campus_incentive_note" placeholder="Incentive note" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full col-span-2" />
            </div>
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" v-model="form.requires_clearance" /> Requires clearance attestation</label>
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" v-model="form.is_active" /> Active</label>

            <div v-if="form.scoring_mode === 'scored'" class="border-t border-slate-200 pt-3">
              <div class="flex items-center justify-between mb-2">
                <h3 class="text-sm font-semibold text-slate-700">Criteria (must total 100%)</h3>
                <span :class="weightSum() === 100 ? 'text-green-600' : 'text-red-600'" class="text-xs font-medium">{{ weightSum() }}%</span>
              </div>
              <div v-for="(c, i) in form.criteria" :key="i" class="flex gap-2 mb-2 items-start">
                <input v-model="c.label" placeholder="Criterion label" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm flex-1" />
                <input v-model.number="c.weight" type="number" placeholder="%" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-20" />
                <button type="button" @click="removeCriterion(i)" class="text-red-500 hover:text-red-700 mt-2"><TrashIcon class="w-4 h-4" /></button>
              </div>
              <button type="button" @click="addCriterion" class="text-sm text-indigo-600 hover:text-indigo-700">+ Add criterion</button>
            </div>

            <div v-if="form.errors.criteria" class="text-sm text-red-600">{{ form.errors.criteria }}</div>

            <div class="flex justify-end gap-2 pt-2">
              <button type="button" @click="showModal = false" class="px-4 py-2 text-sm text-slate-600">Cancel</button>
              <button type="submit" :disabled="form.processing" class="bg-indigo-600 hover:bg-indigo-700 text-white px-4 py-2 rounded-lg text-sm font-medium">Save</button>
            </div>
          </form>
        </div>
      </div>
    </div>
  </AdminLayout>
</template>
