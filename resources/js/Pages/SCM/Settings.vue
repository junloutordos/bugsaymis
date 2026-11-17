<script setup>
import { ref, computed } from 'vue'
import { Head, router, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import { PlusIcon, TrashIcon, ArrowUpIcon, ArrowDownIcon, DocumentDuplicateIcon } from '@heroicons/vue/24/outline'
import { confirmAction, confirmDelete } from '@/Composables/useConfirm.js'

const props = defineProps({
  schoolYears: Array, schoolYear: Object, groups: Array, strands: Array, rules: Object, signatories: Array, employees: Array,
})

const input = 'rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500 w-full'
const primary = 'bg-indigo-600 hover:bg-indigo-700 text-white px-4 py-2 rounded-lg text-sm font-medium disabled:opacity-50'
const ghost = 'rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 hover:bg-slate-50'
const th = 'text-xs font-semibold text-slate-500 uppercase tracking-wide'

const tab = ref('groups')
const level = ref(7)
const levels = [7, 8, 9, 10, 11, 12]

function changeYear(e) {
  router.get(route('scm.settings.index'), { school_year_id: e.target.value }, { preserveState: false })
}

// ── Subject groups ───────────────────────────────────────────────────────
const levelGroups = computed(() => props.groups.filter((g) => g.level_id === level.value))
const editing = ref(null)

function blankItem() {
  return { label: '', patterns: '', weight: 1, in_smct: false }
}
function newGroup() {
  editing.value = { id: null, level_id: level.value, strand: null, label: `Grade ${level.value}`, items: [blankItem()] }
}
function editGroup(g) {
  editing.value = {
    id: g.id, level_id: g.level_id, strand: g.strand, label: g.label,
    items: g.items.map((i) => ({
      label: i.label, patterns: i.patterns, weight: Number(i.weight), in_smct: !!i.in_smct,
      slot_key: i.slot_key ?? null, subject_ids: i.subject_ids ?? null, source_names: i.source_names ?? [],
    })),
  }
}
function move(i, d) {
  const items = editing.value.items
  const j = i + d
  if (j < 0 || j >= items.length) return
  ;[items[i], items[j]] = [items[j], items[i]]
}
function saveGroup() {
  const g = editing.value
  const payload = { level_id: g.level_id, strand: g.strand || null, label: g.label, items: g.items }
  const opts = { preserveScroll: true, onSuccess: () => (editing.value = null) }
  if (g.id) router.put(route('scm.settings.groups.update', g.id), payload, opts)
  else router.post(route('scm.settings.groups.store'), { ...payload, school_year_id: props.schoolYear.id }, opts)
}
async function removeGroup(g) {
  if (await confirmDelete(`Remove "${g.label}"? Existing frozen packets are not affected.`, { title: 'Remove group?', confirmText: 'Remove' }))
    router.delete(route('scm.settings.groups.destroy', g.id), { preserveScroll: true })
}
// Columns come from the Subjects module (Faculty Loading): sync builds them, the admin only reviews weights/SMCT.
function syncLevel() {
  router.post(route('scm.settings.groups.sync'), { school_year_id: props.schoolYear.id, level_id: level.value }, { preserveScroll: true })
}
async function syncAll() {
  if (!(await confirmAction({ title: 'Sync all levels?', text: 'Columns for every level will be rebuilt from the Subjects module.', confirmText: 'Sync all' }))) return
  router.post(route('scm.settings.groups.sync'), { school_year_id: props.schoolYear.id }, { preserveScroll: true })
}
function equalWeights() {
  editing.value.items.forEach((i) => (i.weight = 1))
}

// ── Rules ────────────────────────────────────────────────────────────────
const ruleLabels = {
  directors_list_gwa: ["Director's List — GWA (truncated) at or better than", '1.50'],
  standard_gwa: ['Meeting the standard — GWA/SMCT at or better than', '2.25'],
  max_unexcused: ['Maximum unexcused points for Director\'s List / standard', '7'],
  low_grade_threshold: ['Low grade — subject grade at or worse than', '2.75'],
  probation_at: ['Probationary from unexcused points', '8'],
  termination_at: ['Termination from unexcused points', '13'],
  character_min_raters: ['Character rating — minimum subject teachers per trait (CIM 4.6 §3.4.2.2)', '5'],
}
const ruleForm = useForm({ school_year_id: props.schoolYear.id, ...props.rules })
function saveRules() {
  ruleForm.put(route('scm.settings.rules.update'), { preserveScroll: true })
}

// ── Signatories ──────────────────────────────────────────────────────────
const sigs = ref(props.signatories.map((s) => ({ role_key: s.role_key, display_name: s.display_name, title: s.title, mode: s.mode || 'auto', base_role: s.base_role ?? null, user_id: s.user_id ?? null, grade_min: s.grade_min ?? null, grade_max: s.grade_max ?? null })))
const previewFor = (key) => props.signatories.find((s) => s.role_key === key)?.preview
const savingSigs = ref(false)
function saveSigs() {
  savingSigs.value = true
  router.put(route('scm.settings.signatories.update'), { signatories: sigs.value }, {
    preserveScroll: true, onFinish: () => (savingSigs.value = false),
  })
}
</script>

<template>
  <Head title="SCM Settings" />
  <AdminLayout title="SCM Settings">
    <div class="mx-auto max-w-5xl space-y-6">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 class="font-heading text-xl sm:text-2xl font-semibold text-slate-900 tracking-tight">SCM Documents — Settings</h1>
          <p class="text-sm text-slate-500">Subject groups, standing rules and signatories used to build the quarterly packets.</p>
        </div>
        <select :class="input + ' !w-44'" :value="schoolYear.id" @change="changeYear">
          <option v-for="sy in schoolYears" :key="sy.id" :value="sy.id">S.Y. {{ sy.name }}</option>
        </select>
      </div>

      <div class="flex gap-1 border-b border-slate-200">
        <button v-for="t in [['groups', 'Subject groups'], ['rules', 'Standing rules'], ['sigs', 'Signatories']]" :key="t[0]"
          class="-mb-px border-b-2 px-4 py-2 text-sm font-medium"
          :class="tab === t[0] ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-slate-500 hover:text-slate-700'"
          @click="tab = t[0]">{{ t[1] }}</button>
      </div>

      <!-- Subject groups -->
      <section v-if="tab === 'groups'" class="space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <div class="flex gap-1">
            <button v-for="l in levels" :key="l" class="rounded-lg px-3 py-1.5 text-sm font-medium"
              :class="level === l ? 'bg-indigo-600 text-white' : 'bg-white border border-slate-200 text-slate-600 hover:bg-slate-50'"
              @click="level = l; editing = null">G{{ l }}</button>
          </div>
          <div class="flex gap-2">
            <button :class="primary" @click="syncLevel"><DocumentDuplicateIcon class="mr-1 inline h-4 w-4" />Sync Grade {{ level }} from Subjects</button>
            <button :class="ghost" @click="syncAll">Sync all grades</button>
            <button :class="ghost" @click="newGroup"><PlusIcon class="mr-1 inline h-4 w-4" />Add group by hand</button>
          </div>
        </div>

        <p v-if="!levelGroups.length && !editing" class="rounded-lg border border-dashed border-slate-300 p-6 text-center text-sm text-slate-500">
          No subject group for Grade {{ level }} yet. Click "Sync Grade {{ level }} from Subjects" to build it from the Subjects module — packets cannot be generated until it exists.
        </p>

        <div v-for="g in levelGroups" :key="g.id" class="rounded-xl ring-1 ring-slate-200/70 bg-white p-4 shadow-sm">
          <div class="flex items-center justify-between">
            <div>
              <div class="font-medium text-slate-900">{{ g.label }} <span v-if="g.strand" class="text-slate-500">· {{ g.strand }}</span></div>
              <div class="text-xs text-slate-500">{{ g.items.map((i) => i.label).join(' · ') }}</div>
              <div v-if="g.items.some((i) => i.slot_key)" class="mt-0.5 text-[11px] text-indigo-600">Built from the Subjects module · review weights and the SMCT ticks</div>
            </div>
            <div class="flex gap-2">
              <button :class="ghost" @click="editGroup(g)">Edit</button>
              <button :class="ghost + ' text-red-600'" @click="removeGroup(g)">Remove</button>
            </div>
          </div>
        </div>

        <div v-if="editing" class="space-y-4 rounded-xl border border-indigo-200 bg-white p-4">
          <div class="grid gap-3 sm:grid-cols-3">
            <label class="text-sm"><span :class="th">Label</span><input v-model="editing.label" :class="input" /></label>
            <label class="text-sm"><span :class="th">Grade level</span>
              <select v-model.number="editing.level_id" :class="input"><option v-for="l in levels" :key="l" :value="l">Grade {{ l }}</option></select>
            </label>
            <label class="text-sm"><span :class="th">Strand (SHS, optional)</span>
              <input v-model="editing.strand" list="scm-strands" :class="input" placeholder="All strands" />
              <datalist id="scm-strands"><option v-for="s in strands" :key="s" :value="s" /></datalist>
            </label>
          </div>
          <div class="max-sm:overflow-x-auto"><table class="w-full text-sm">
            <thead><tr class="text-left"><th :class="th">Column label</th><th :class="th">Matches subject name containing</th><th :class="th + ' w-24'">Units</th><th :class="th + ' w-16 text-center'">SMCT</th><th class="w-28"></th></tr></thead>
            <tbody>
              <tr v-for="(it, i) in editing.items" :key="i" class="align-top">
                <td class="pr-2 pb-2"><input v-model="it.label" :class="input" placeholder="MATH 5" /></td>
                <td class="pr-2 pb-2">
                  <input v-model="it.patterns" :class="input" placeholder="math 5  (use | for alternatives: biology|chemistry|physics)" />
                  <p v-if="it.source_names?.length" class="mt-1 text-xs text-slate-400">From Subjects: {{ it.source_names.join(', ') }}</p>
                </td>
                <td class="pr-2 pb-2"><input v-model.number="it.weight" type="number" step="0.1" min="0.1" :class="input" /></td>
                <td class="pb-2 text-center"><input v-model="it.in_smct" type="checkbox" class="mt-2.5 h-4 w-4 rounded border-slate-300 text-indigo-600" /></td>
                <td class="pb-2 text-right">
                  <button class="p-1.5 text-slate-400 hover:text-slate-700" @click="move(i, -1)"><ArrowUpIcon class="h-4 w-4" /></button>
                  <button class="p-1.5 text-slate-400 hover:text-slate-700" @click="move(i, 1)"><ArrowDownIcon class="h-4 w-4" /></button>
                  <button class="p-1.5 text-slate-400 hover:text-red-600" @click="editing.items.splice(i, 1)"><TrashIcon class="h-4 w-4" /></button>
                </td>
              </tr>
            </tbody>
          </table></div>
          <div class="flex items-center justify-between">
            <div class="flex gap-2">
              <button :class="ghost" @click="editing.items.push(blankItem())"><PlusIcon class="mr-1 inline h-4 w-4" />Add subject</button>
              <button :class="ghost" title="Plain average — every column weighs 1 (Grade 9 convention)" @click="equalWeights">Equal weights</button>
            </div>
            <div class="flex gap-2"><button :class="ghost" @click="editing = null">Cancel</button><button :class="primary" @click="saveGroup">Save group</button></div>
          </div>
          <p class="text-xs text-slate-500">Default weight is the subject's units ÷ 3 (5u = 1.7, 4u = 1.3, 3u = 1.0); Research is 2.0. Subjects ticked SMCT count toward the SMCT average; every non-compliance subject counts toward GWA. Syncing again keeps your edits and only refreshes the source subjects.</p>
        </div>
      </section>

      <!-- Rules -->
      <section v-if="tab === 'rules'" class="rounded-xl border border-slate-200 bg-white p-5">
        <div class="grid gap-4 sm:grid-cols-2">
          <label v-for="(meta, key) in ruleLabels" :key="key" class="text-sm">
            <span class="block text-slate-700">{{ meta[0] }}</span>
            <input v-model.number="ruleForm[key]" type="number" step="0.01" :class="input + ' mt-1'" :placeholder="meta[1]" />
            <span v-if="ruleForm.errors[key]" class="text-xs text-red-600">{{ ruleForm.errors[key] }}</span>
          </label>
        </div>
        <div class="mt-5 flex justify-end"><button :class="primary" :disabled="ruleForm.processing" @click="saveRules">Save rules for S.Y. {{ schoolYear.name }}</button></div>
      </section>

      <!-- Signatories -->
      <section v-if="tab === 'sigs'" class="space-y-3 rounded-xl border border-slate-200 bg-white p-5">
        <div v-for="(s, i) in sigs" :key="i" class="space-y-1 rounded-lg border border-slate-100 p-2">
          <div class="grid gap-2 sm:grid-cols-[9rem_1fr_1fr_8.5rem_auto]">
            <input v-model="s.role_key" :class="input" placeholder="role_key" />
            <input v-model="s.display_name" :class="input" :placeholder="s.mode === 'auto' ? 'Typed name (used only if nobody holds the office)' : 'FULL NAME, PhD'" />
            <input v-model="s.title" :class="input" placeholder="Title" />
            <select v-model="s.mode" :class="input"><option value="auto">Automatic</option><option value="manual">Manual</option></select>
            <button class="p-2 text-slate-400 hover:text-red-600" @click="sigs.splice(i, 1)"><TrashIcon class="h-4 w-4" /></button>
          </div>
          <div class="flex flex-wrap items-center gap-2 px-1 text-xs text-slate-500">
            <label class="flex items-center gap-1.5">Signs as
              <select v-model="s.user_id" class="rounded-lg border border-slate-200 bg-white px-2 py-1 text-xs">
                <option :value="null">{{ s.mode === 'auto' ? 'Whoever holds the office' : '— nobody (cannot sign) —' }}</option>
                <option v-for="e in employees" :key="e.id" :value="e.id">{{ e.name }}</option>
              </select>
            </label>
            <label v-if="s.base_role || s.grade_min" class="flex items-center gap-1.5">Grades
              <select v-model="s.grade_min" class="rounded-lg border border-slate-200 bg-white px-2 py-1 text-xs"><option v-for="l in levels" :key="l" :value="l">{{ l }}</option></select>
              –
              <select v-model="s.grade_max" class="rounded-lg border border-slate-200 bg-white px-2 py-1 text-xs"><option v-for="l in levels" :key="l" :value="l">{{ l }}</option></select>
            </label>
            <span v-if="s.user_id" class="text-emerald-700">Linked: this person signs and is printed.</span>
            <template v-else-if="s.mode === 'auto'">
              <span>Today resolves to:</span>
              <span v-if="previewFor(s.role_key)" class="font-medium text-slate-700">{{ previewFor(s.role_key) }}</span>
              <span v-else class="text-amber-700">nobody holds this office — the typed name prints, but nobody can sign. Pick a person above.</span>
            </template>
            <span v-else class="text-amber-700">Typed name only — nobody can sign. Pick a person above.</span>
          </div>
        </div>
        <div class="flex items-center justify-between pt-2">
          <button :class="ghost" @click="sigs.push({ role_key: '', display_name: '', title: '', mode: 'manual' })"><PlusIcon class="mr-1 inline h-4 w-4" />Add signatory</button>
          <button :class="primary" :disabled="savingSigs" @click="saveSigs">Save signatories</button>
        </div>
        <p class="text-xs text-slate-500">Automatic rows follow the school's Designations and Division chiefs (the homeroom coordinator is resolved per section from its grade range). Names are copied into each packet when it is submitted, so later changes never alter a frozen packet.</p>
      </section>
    </div>
  </AdminLayout>
</template>
