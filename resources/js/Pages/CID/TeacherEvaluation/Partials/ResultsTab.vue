<script setup>
import { ref, computed, onMounted, watch } from 'vue'
import axios from 'axios'
import ResultDrawer from './ResultDrawer.vue'
import DeliveriesPanel from './DeliveriesPanel.vue'
import DigitalSignaturePin from '@/Components/DigitalSignaturePin.vue'

const props = defineProps({ period: Object })
const PER_PAGE = ref(15)

const rows = ref([])
const loading = ref(true)
const search = ref('')
const unit = ref('')
const page = ref(1)
const selected = ref(null)
const deliveries = ref(null)
const signing = ref({ can_sign: false, has_pin: false, signature_uri: null })
const canRelease = ref(false)
const showPin = ref(false)
const pinError = ref('')
const setupMissing = computed(() => canRelease.value && (!signing.value.has_pin || !signing.value.signature_uri))

async function load() {
  loading.value = true
  const { data } = await axios.get(route('cid.teacher-evaluations.results', props.period.id))
  rows.value = data.results
  signing.value = data.signing ?? signing.value
  canRelease.value = !!data.can_release
  loading.value = false
}
onMounted(load)
defineExpose({ load })

const units = computed(() => [...new Set(rows.value.map((r) => r.unit).filter(Boolean))].sort())
const filtered = computed(() => rows.value.filter((r) =>
  (!unit.value || r.unit === unit.value) &&
  (!search.value || `${r.teacher} ${r.subject}`.toLowerCase().includes(search.value.toLowerCase()))))
const totalPages = computed(() => Math.max(1, Math.ceil(filtered.value.length / PER_PAGE.value)))
const displayed = computed(() => filtered.value.slice((page.value - 1) * PER_PAGE.value, page.value * PER_PAGE.value))
watch([search, unit], () => { page.value = 1 })

const fmt = (n) => Number(n).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })

const selectedIds = ref([])
const confirmRelease = ref(false)
const releasing = ref(false)
const notice = ref(null)

const selectable = computed(() => filtered.value.filter((r) => !r.needs_remarks))
const allSelected = computed(() => selectable.value.length > 0 && selectable.value.every((r) => selectedIds.value.includes(r.id)))
function toggleAll() {
  selectedIds.value = allSelected.value ? [] : selectable.value.map((r) => r.id)
}

// "Release" in the confirm dialog opens the signature PIN modal; the PIN modal is the confirmation that signs.
function startSign() {
  pinError.value = ''
  confirmRelease.value = false
  showPin.value = true
}

async function release(pin) {
  releasing.value = true
  pinError.value = ''
  try {
    const { data } = await axios.post(route('cid.teacher-evaluations.release', props.period.id), { result_ids: selectedIds.value, pin })
    const blocked = Object.keys(data.blocked).length
    notice.value = { kind: blocked ? 'warn' : 'ok', text: `Signed and released ${data.released} result(s).${blocked ? ` ${blocked} need approved remarks first.` : ''}` }
    selectedIds.value = []
    showPin.value = false
    await load()
    deliveries.value?.load()
  } catch (e) {
    const pinMsg = e.response?.data?.errors?.pin?.[0]
    if (pinMsg) {
      pinError.value = pinMsg // stay open so the PIN can be retried
    } else {
      showPin.value = false
      notice.value = { kind: 'warn', text: e.response?.data?.message ?? 'Release failed.' }
    }
  } finally {
    releasing.value = false
  }
}
</script>

<template>
  <div class="space-y-4">
    <p v-if="period.status !== 'finalized'" class="rounded-lg bg-amber-50 px-4 py-3 text-sm text-amber-800">
      Results are computed when the period is finalized. Close the evaluation, then choose “Finalize results”.
    </p>
    <template v-else>
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex flex-wrap gap-3">
            <input v-model="search" placeholder="Search teacher or subject…" class="w-64 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
            <select v-model="unit" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
              <option value="">All units</option>
              <option v-for="u in units" :key="u" :value="u">{{ u }}</option>
            </select>
        </div>
        <div class="flex items-center gap-2">
          <p v-if="!canRelease" class="max-w-xs rounded-lg bg-slate-100 px-3 py-2 text-xs text-slate-600">The CID Chief signs releases. You can prepare results and approve remarks.</p>
          <button v-else :disabled="!selectedIds.length || releasing || setupMissing" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50" @click="confirmRelease = true">
            Release selected ({{ selectedIds.length }})
          </button>
        </div>
      </div>
      <p v-if="setupMissing" class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
        Releases must be signed. {{ !signing.has_pin ? 'You have not set a signature PIN yet.' : 'You have not added a signature image yet.' }}
        Set them up under <a :href="route('profile.edit')" class="font-medium underline">Profile → Digital Signature</a>, then come back.
      </p>
      <p v-if="notice" class="rounded-lg px-4 py-3 text-sm" :class="notice.kind === 'ok' ? 'bg-emerald-50 text-emerald-800' : 'bg-amber-50 text-amber-800'">{{ notice.text }}</p>

      <div v-if="confirmRelease" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 backdrop-blur-sm p-4" @click.self="confirmRelease = false">
        <div class="w-full max-w-md space-y-4 rounded-xl bg-white p-6 shadow-xl">
          <h2 class="text-lg font-semibold text-slate-900">Release {{ selectedIds.length }} result(s)?</h2>
          <p class="text-sm text-slate-600">Each teacher is notified in Atlas and receives an email with their PDF. Each Academic Unit Head is also notified and emailed the consolidated summary for their unit (without student comments). You can release again after changing comments or remarks; teachers get a new version.</p>
          <div class="flex justify-end gap-2">
            <button class="rounded-lg px-4 py-2 text-sm text-slate-600 hover:bg-slate-100" @click="confirmRelease = false">Cancel</button>
            <button :disabled="releasing" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-60" @click="startSign">Release</button>
          </div>
        </div>
      </div>

      <div class="overflow-hidden rounded-xl ring-1 ring-slate-200/70 bg-white shadow-sm">
        <p v-if="loading" class="p-6 text-sm text-slate-500">Loading…</p>
        <div v-else class="max-sm:overflow-x-auto"><table class="w-full text-sm">
          <thead class="bg-slate-50 text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
            <tr><th class="px-4 py-3"><input type="checkbox" :checked="allSelected" @change="toggleAll" /></th><th class="px-4 py-3">Teacher</th><th class="px-4 py-3">Subject</th><th class="px-4 py-3">Grade</th><th class="px-4 py-3">Respondents</th><th class="px-4 py-3 text-right">GWA</th><th class="px-4 py-3">Remarks</th><th class="px-4 py-3">Status</th></tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-for="r in displayed" :key="r.id" class="cursor-pointer hover:bg-slate-50" @click="selected = r.id">
              <td class="px-4 py-3" @click.stop><input v-model="selectedIds" type="checkbox" :value="r.id" :disabled="r.needs_remarks" :title="r.needs_remarks ? 'Approve the remarks first' : ''" /></td>
              <td class="px-4 py-3"><div class="font-medium text-slate-800">{{ r.teacher }}</div><div class="text-xs text-slate-400">{{ r.unit }}</div></td>
              <td class="px-4 py-3 text-slate-600">{{ r.subject }}</td>
              <td class="px-4 py-3 text-slate-600">{{ r.grade_level }}</td>
              <td class="px-4 py-3 text-slate-600">{{ r.respondents }} / {{ r.enrolled }}
                <span v-if="r.small" class="ml-1 rounded-full bg-amber-50 px-2 py-0.5 text-xs text-amber-700" title="Comments are hidden from the teacher below the minimum respondents">small class</span></td>
              <td class="px-4 py-3 text-right font-semibold" :class="r.low ? 'text-rose-600' : 'text-slate-900'">{{ fmt(r.gwa) }}</td>
              <td class="px-4 py-3 text-xs capitalize text-slate-600">{{ r.remarks_status }}<span v-if="r.needs_remarks" class="ml-1 rounded-full bg-amber-50 px-2 py-0.5 normal-case text-amber-700">approve remarks</span></td>
              <td class="px-4 py-3"><span class="rounded-full px-2 py-0.5 text-xs font-medium" :class="r.released ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-600'">{{ r.released ? `Released v${r.release_version}` : 'Not released' }}</span></td>
            </tr>
          </tbody>
        </table></div>
        <p v-if="!loading && !filtered.length" class="p-6 text-center text-sm text-slate-500">No results.</p>
      </div>

      <DeliveriesPanel ref="deliveries" :period-id="period.id" />

      <PaginationControl class="rounded-xl ring-1 ring-slate-200/70 shadow-sm" :current-page="page" :total-pages="totalPages" :total="filtered.length" :per-page="PER_PAGE" @prev="page--" @next="page++" @page="page = $event" :page-sizes="[10, 15, 25, 50, 100]" @per-page="PER_PAGE = $event; page = 1" />
    </template>
    <DigitalSignaturePin
      :show="showPin"
      :has-pin="signing.has_pin"
      :signature-uri="signing.signature_uri"
      :loading="releasing"
      :server-error="pinError"
      confirm-label="Sign and release"
      @confirm="release"
      @cancel="showPin = false"
    />
    <ResultDrawer v-if="selected" :period-id="period.id" :result-id="selected" @close="selected = null" @changed="load" />
  </div>
</template>
