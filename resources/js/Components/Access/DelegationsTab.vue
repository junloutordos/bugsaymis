<script setup>
import { escapeHtml } from '@/Utils/escapeHtml'
import SkeletonRows from '@/Components/SkeletonRows.vue'
import { ref, computed, watch, onMounted } from 'vue'
import axios from 'axios'
import Swal from 'sweetalert2'
import AppButton from '@/Components/AppButton.vue'
import EmptyState from '@/Components/EmptyState.vue'
import PaginationControl from '@/Components/PaginationControl.vue'
import SlideOver from '@/Components/Access/SlideOver.vue'
import PersonPicker from '@/Components/Access/PersonPicker.vue'
import { MagnifyingGlassIcon, PlusIcon, UsersIcon, ArrowRightIcon } from '@heroicons/vue/24/outline'
import SearchInput from '@/Components/SearchInput.vue'

const props = defineProps({
  modules:     { type: Array, default: () => [] },     // [{ key, label }]
  canDelegate: { type: Boolean, default: false },
})
const emit = defineEmits(['changed'])

const rows = ref([])
const meta = ref({ current_page: 1, last_page: 1, total: 0 })
const perSel = ref(null)
const loading = ref(true)
const status = ref('current')
const q = ref('')

const STATUS_TABS = [
  { key: 'current', label: 'Current' },
  { key: 'history', label: 'History' },
  { key: 'all', label: 'All' },
]
const PHASE = {
  active:    { label: 'Active',    cls: 'bg-emerald-50 text-emerald-700 ring-emerald-100' },
  scheduled: { label: 'Scheduled', cls: 'bg-sky-50 text-sky-700 ring-sky-100' },
  expired:   { label: 'Expired',   cls: 'bg-slate-100 text-slate-600 ring-slate-200' },
  ended:     { label: 'Ended',     cls: 'bg-slate-100 text-slate-600 ring-slate-200' },
}

async function load(page = 1) {
  loading.value = true
  try {
    const { data } = await axios.get('/admin/rbac/delegations', { params: { page, per_page: perSel.value || undefined, status: status.value, q: q.value || undefined } })
    rows.value = data.data
    meta.value = { current_page: data.current_page, last_page: data.last_page, total: data.total, per_page: data.per_page, from: data.from, to: data.to }
  } finally { loading.value = false }
}
watch(status, () => load(1))
onMounted(() => load())

const fmtDate = (d) => (d ? new Date(`${d}T00:00:00`).toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' }) : null)
const fmtDateTime = (iso) => new Date(iso).toLocaleString('en-PH', { year: 'numeric', month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' })
const period = (d) => `${fmtDate(d.starts_on)} → ${d.ends_on ? fmtDate(d.ends_on) : 'until ended'}`

// ── Create ────────────────────────────────────────────────────────────────
const open = ref(false)
const today = () => new Date().toISOString().slice(0, 10)
const blank = () => ({ delegator: null, delegate: null, modules: props.modules.map((m) => m.key), starts_on: today(), ends_on: '', reason: '' })
const form = ref(blank())
const errors = ref({})
const busy = ref(false)

function openCreate() { form.value = blank(); errors.value = {}; open.value = true }
const canSave = computed(() => form.value.delegator && form.value.delegate && form.value.modules.length && !busy.value)
const allSelected = computed(() => form.value.modules.length === props.modules.length)
function toggleAll() { form.value.modules = allSelected.value ? [] : props.modules.map((m) => m.key) }

async function save() {
  busy.value = true
  errors.value = {}
  try {
    await axios.post('/admin/rbac/delegations', {
      delegator_id: form.value.delegator.id,
      delegate_id: form.value.delegate.id,
      modules: form.value.modules,
      starts_on: form.value.starts_on || null,
      ends_on: form.value.ends_on || null,
      reason: form.value.reason || null,
    })
    open.value = false
    Swal.fire({ icon: 'success', title: 'Delegation started', text: `${form.value.delegate.name} now covers ${form.value.delegator.name}.`, timer: 2200, showConfirmButton: false })
    status.value = 'current'
    await load(1)
    emit('changed')
  } catch (e) {
    if (e.response?.status === 422) {
      const err = e.response.data.errors ?? {}
      errors.value = Object.fromEntries(Object.entries(err).map(([k, v]) => [k, v[0]]))
      if (errors.value.delegation) Swal.fire('Not allowed', errors.value.delegation, 'error')
    } else {
      Swal.fire('Could not save', e.response?.data?.message ?? 'Unexpected error.', 'error')
    }
  } finally { busy.value = false }
}

// ── End ───────────────────────────────────────────────────────────────────
async function endIt(d) {
  const r = await Swal.fire({
    title: 'End this delegation?',
    html: `<b>${escapeHtml(d.delegate.name)}</b> will immediately lose access to <b>${escapeHtml(d.delegator.name)}</b>'s work. Anything they already did or signed stays on record.`,
    icon: 'warning',
    input: 'text',
    inputPlaceholder: 'Reason (optional)',
    showCancelButton: true,
    confirmButtonText: 'End delegation',
    confirmButtonColor: '#dc2626',
    reverseButtons: true,
  })
  if (!r.isConfirmed) return
  try {
    await axios.post(`/admin/rbac/delegations/${d.id}/end`, { reason: r.value || null })
    await load(meta.value.current_page)
    emit('changed')
  } catch (e) {
    Swal.fire('Could not end delegation', e.response?.data?.errors?.delegation?.[0] ?? e.response?.data?.message ?? 'Unexpected error.', 'error')
  }
}
</script>

<template>
  <div class="space-y-4">
    <div class="rounded-xl bg-indigo-50/60 p-4 text-sm text-slate-700 ring-1 ring-indigo-100">
      <p>
        <strong class="font-semibold text-slate-900">How delegation works.</strong>
        The person covering stays signed in as <em>themselves</em>. For the modules you pick, they can work on the absent person's
        records (grades, assessments, attendance, reviews) alongside their own. Everything they do is logged under their own name, and
        anything they sign uses <em>their own</em> PIN and signature, marked “for” the person they cover. Ending a delegation removes
        access immediately.
      </p>
    </div>

    <div class="flex flex-wrap items-center gap-3 rounded-xl bg-white p-3 shadow-sm ring-1 ring-slate-200/70">
      <div class="inline-flex rounded-lg bg-slate-100 p-0.5" role="group" aria-label="Filter delegations">
        <button
          v-for="t in STATUS_TABS" :key="t.key" type="button" :aria-pressed="status === t.key"
          :class="['rounded-md px-3 py-1.5 text-xs font-medium focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500', status === t.key ? 'bg-white text-indigo-700 shadow-sm' : 'text-slate-600 hover:text-slate-800']"
          @click="status = t.key"
        >{{ t.label }}</button>
      </div>
      <SearchInput v-model="q" placeholder="Search by name…" aria-label="Search delegations" @search="load(1)" />
      <span class="text-xs text-slate-500">{{ meta.total }} delegation{{ meta.total === 1 ? '' : 's' }}</span>
      <AppButton v-if="canDelegate" size="sm" @click="openCreate"><PlusIcon class="h-4 w-4" aria-hidden="true" /> New delegation</AppButton>
    </div>

    <div class="overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70">
      <SkeletonRows v-if="loading" :rows="4" height="h-20" class="p-4" />
      <ul v-else-if="rows.length" class="divide-y divide-slate-100">
        <li v-for="d in rows" :key="d.id" class="px-5 py-4">
          <div class="flex flex-wrap items-start gap-x-4 gap-y-2">
            <div class="min-w-0 flex-1 space-y-1.5">
              <p class="flex flex-wrap items-center gap-x-2 text-sm text-slate-700">
                <strong class="font-semibold text-slate-900">{{ d.delegate?.name }}</strong>
                <span class="text-slate-400">covers</span>
                <ArrowRightIcon class="h-3.5 w-3.5 text-slate-400" aria-hidden="true" />
                <strong class="font-semibold text-slate-900">{{ d.delegator?.name }}</strong>
                <span :class="['rounded-full px-2.5 py-0.5 text-xs font-medium ring-1', PHASE[d.phase]?.cls]">{{ PHASE[d.phase]?.label ?? d.phase }}</span>
              </p>
              <div class="flex flex-wrap gap-1.5">
                <span v-for="m in d.modules" :key="m.key" class="rounded bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-700">{{ m.label }}</span>
              </div>
              <p class="text-xs text-slate-500">
                {{ period(d) }}
                <template v-if="d.reason"> · {{ d.reason }}</template>
              </p>
              <p class="text-xs text-slate-400">
                Set by {{ d.created_by ?? 'System' }} on {{ fmtDateTime(d.created_at) }}
                <template v-if="d.ended_at"> · Ended by {{ d.ended_by ?? 'System' }} on {{ fmtDateTime(d.ended_at) }}<template v-if="d.end_reason"> — {{ d.end_reason }}</template></template>
              </p>
            </div>
            <AppButton v-if="canDelegate && d.status === 'active'" variant="secondary" size="sm" @click="endIt(d)">End delegation</AppButton>
          </div>
        </li>
      </ul>
      <EmptyState v-else :icon="UsersIcon" title="No delegations" :subtitle="status === 'current' ? 'Nobody is covering anyone right now.' : 'Nothing to show here yet.'" />
    </div>

    <PaginationControl :total="meta.total" :per-page="meta.per_page" :from="meta.from" :to="meta.to" :page-sizes="[10, 15, 25, 50, 100]" @per-page="perSel = $event; load(1)" :current-page="meta.current_page" :total-pages="meta.last_page" @prev="load(meta.current_page - 1)" @next="load(meta.current_page + 1)" @page="load($event)" />

    <SlideOver :show="open" title="New delegation" subtitle="Let one person cover another's work for a while" width="max-w-xl" @close="open = false">
      <form id="delegation-form" class="space-y-5" @submit.prevent="canSave && save()">
        <PersonPicker id="dlg-delegator" v-model="form.delegator" label="Person who is away" hint="Their records stay theirs." :exclude-id="form.delegate?.id" :error="errors.delegator_id" />
        <PersonPicker id="dlg-delegate" v-model="form.delegate" label="Person who will cover" hint="They keep using their own account and PIN." :exclude-id="form.delegator?.id" :error="errors.delegate_id" />

        <fieldset>
          <div class="mb-1 flex items-center justify-between">
            <legend class="app-label !mb-0">What they can cover</legend>
            <button type="button" class="text-xs font-medium text-indigo-600 hover:underline focus:outline-none focus-visible:underline" @click="toggleAll">{{ allSelected ? 'Clear all' : 'Select all' }}</button>
          </div>
          <div class="space-y-2 rounded-lg border border-slate-200 p-3">
            <label v-for="m in modules" :key="m.key" class="flex cursor-pointer items-center gap-2.5 text-sm text-slate-700">
              <input v-model="form.modules" type="checkbox" :value="m.key" class="h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
              {{ m.label }}
            </label>
          </div>
          <p v-if="errors.modules" class="mt-1 text-xs text-rose-600" role="alert">{{ errors.modules }}</p>
        </fieldset>

        <div class="grid gap-4 sm:grid-cols-2">
          <div>
            <label class="app-label" for="dlg-start">Starts</label>
            <input id="dlg-start" v-model="form.starts_on" type="date" class="app-input" />
            <p v-if="errors.starts_on" class="mt-1 text-xs text-rose-600" role="alert">{{ errors.starts_on }}</p>
          </div>
          <div>
            <label class="app-label" for="dlg-end">Ends <span class="font-normal text-slate-400">(optional)</span></label>
            <input id="dlg-end" v-model="form.ends_on" type="date" :min="form.starts_on" class="app-input" />
            <p v-if="errors.ends_on" class="mt-1 text-xs text-rose-600" role="alert">{{ errors.ends_on }}</p>
          </div>
        </div>
        <p class="-mt-2 text-xs text-slate-500">Leave “Ends” empty to keep the delegation open until you end it yourself.</p>

        <div>
          <label class="app-label" for="dlg-reason">Reason <span class="font-normal text-slate-400">(optional)</span></label>
          <textarea id="dlg-reason" v-model="form.reason" rows="2" maxlength="500" class="app-input" placeholder="e.g. Maternity leave, seminar, sick leave" />
        </div>
      </form>
      <template #footer>
        <div class="flex justify-end gap-2">
          <AppButton variant="secondary" @click="open = false">Cancel</AppButton>
          <AppButton type="submit" form="delegation-form" :disabled="!canSave" :loading="busy">Start delegation</AppButton>
        </div>
      </template>
    </SlideOver>
  </div>
</template>
