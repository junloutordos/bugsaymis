<script setup>
import { ref, computed, watch } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import axios from 'axios'
import { ShieldCheckIcon, MagnifyingGlassIcon, UserPlusIcon, ArrowPathIcon, CalendarDaysIcon } from '@heroicons/vue/24/outline'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppCard from '@/Components/AppCard.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppModal from '@/Components/AppModal.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import { confirmAction, promptReason, notifySuccess, notifyError, errorMessage } from '@/Composables/useConfirm'

const props = defineProps({
  policy: { type: Object, required: true },
  counts: { type: Object, required: true },
  exemptions: { type: Array, default: () => [] },
  canManage: { type: Boolean, default: false },
  canReset: { type: Boolean, default: false },
  passkeysEnabled: { type: Boolean, default: false },
})

const input = 'w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500'

// ── Enforcement date ───────────────────────────────────────────────────────
const when = ref(props.policy.enforceAtLocal ?? '')
const saving = ref(false)
watch(() => props.policy.enforceAtLocal, (v) => { when.value = v ?? '' })

const percent = computed(() => props.counts.employees ? Math.round((props.counts.enrolled / props.counts.employees) * 100) : 0)
const stateBadge = computed(() => ({ voluntary: ['slate', 'Voluntary'], announced: ['amber', 'Scheduled'], enforced: ['green', 'Required'] }[props.policy.state]))
const fmtDate = (iso) => iso ? new Date(iso).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' }) : ''
const fmtDateTime = (iso) => iso ? new Date(iso).toLocaleString('en-PH', { year: 'numeric', month: 'long', day: 'numeric', hour: 'numeric', minute: '2-digit' }) : ''

const headline = computed(() => {
  if (props.policy.state === 'voluntary') return 'No date set'
  if (props.policy.state === 'enforced') return `Required since ${fmtDate(props.policy.enforceAt)}`
  const d = props.policy.daysLeft
  return d <= 0 ? 'Required today' : d === 1 ? 'Required tomorrow' : `Required in ${d} days`
})

function preset(days) {
  const d = new Date()
  d.setDate(d.getDate() + days)
  d.setHours(8, 0, 0, 0)
  const pad = (n) => String(n).padStart(2, '0')
  when.value = `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`
}

async function saveDate() {
  if (!when.value || saving.value) return
  const past = new Date(when.value).getTime() <= Date.now()
  const ok = await confirmAction({
    title: past ? 'Require it right now?' : 'Set the enforcement date?',
    text: past
      ? `That time has passed. All ${props.counts.notEnrolled} employees who haven't set it up will be asked to at their next sign-in.`
      : `From ${fmtDateTime(when.value)}, ${props.counts.notEnrolled} employees who haven't set it up yet will be required to. Everyone will see a countdown until then.`,
    confirmText: past ? 'Require now' : 'Set date',
    icon: past ? 'warning' : 'question',
  })
  if (!ok) return
  await submitDate(when.value, past)
}

async function clearDate() {
  const ok = await confirmAction({ title: 'Clear the date?', text: 'Two-step sign-in goes back to optional for people who have not set it up. Anyone already set up keeps using it.', confirmText: 'Clear date' })
  if (ok) await submitDate(null, false)
}

async function submitDate(value, immediate) {
  saving.value = true
  try {
    await axios.put(route('admin.mfa-policy.update'), { enforce_at: value, confirm_immediate: immediate })
    notifySuccess(value ? 'Enforcement date saved' : 'Date cleared')
    router.reload({ only: ['policy', 'counts'] })
  } catch (e) { notifyError(errorMessage(e)) } finally { saving.value = false }
}

// ── User picker (shared by exemption + reset) ──────────────────────────────
function useUserSearch() {
  const term = ref('')
  const results = ref([])
  const busy = ref(false)
  let t = null
  watch(term, (v) => {
    clearTimeout(t)
    if (v.trim().length < 2) { results.value = []; return }
    t = setTimeout(async () => {
      busy.value = true
      try { results.value = (await axios.get(route('admin.mfa-policy.users'), { params: { search: v } })).data.users } catch { results.value = [] } finally { busy.value = false }
    }, 250)
  })
  return { term, results, busy, clear: () => { term.value = ''; results.value = [] } }
}

// ── Grant exemption ────────────────────────────────────────────────────────
const exOpen = ref(false)
const exSearch = useUserSearch()
const exUser = ref(null)
const exReason = ref('')
const exUntil = ref('')
const exBusy = ref(false)
const exError = ref('')

function openExempt() { exOpen.value = true; exUser.value = null; exReason.value = ''; exUntil.value = ''; exError.value = ''; exSearch.clear() }
async function grantExemption() {
  exError.value = ''
  exBusy.value = true
  try {
    await axios.post(route('admin.mfa-policy.exempt'), { user_id: exUser.value.id, reason: exReason.value, until: exUntil.value || null })
    exOpen.value = false
    notifySuccess('Exemption granted')
    router.reload({ only: ['exemptions', 'counts'] })
  } catch (e) { exError.value = errorMessage(e) } finally { exBusy.value = false }
}

async function removeExemption(row) {
  const ok = await confirmAction({ title: `Remove ${row.user.name}'s exemption?`, text: 'They will be required to set up two-step sign-in at their next sign-in once it is enforced.', confirmText: 'Remove exemption' })
  if (!ok) return
  try {
    await axios.delete(route('admin.mfa-policy.exempt.destroy', row.user.id))
    notifySuccess('Exemption removed')
    router.reload({ only: ['exemptions', 'counts'] })
  } catch (e) { notifyError(errorMessage(e)) }
}

const daysTo = (d) => Math.ceil((new Date(d + 'T23:59:59').getTime() - Date.now()) / 86400000)

// ── Reset ──────────────────────────────────────────────────────────────────
const rsSearch = useUserSearch()
async function resetUser(u) {
  const reason = await promptReason({
    title: `Reset ${u.name}'s two-step sign-in?`,
    text: 'Their authenticator, recovery codes, trusted browsers and Dyna sign-ins are removed, and they are emailed. They set it up again at next sign-in.',
    label: 'Reason (kept in the audit log)',
    placeholder: 'e.g. Lost phone, identity checked at the MIS office',
    confirmText: 'Reset', minLength: 10, destructive: true,
  })
  if (!reason) return
  try {
    await axios.post(route('admin.mfa.reset'), { user_id: u.id, reason })
    notifySuccess('Two-step sign-in reset')
    rsSearch.clear()
    router.reload({ only: ['counts'] })
  } catch (e) { notifyError(errorMessage(e)) }
}
</script>

<template>
  <Head title="Two-step sign-in" />
  <AdminLayout title="Two-step sign-in">
    <AppPageHeader title="Two-step sign-in" subtitle="Choose when it becomes required, and manage exemptions and resets." />

    <div class="space-y-5">
      <!-- Enforcement -->
      <AppCard>
        <div class="flex items-start justify-between gap-3">
          <div>
            <h2 class="font-heading text-sm font-semibold text-slate-900 flex items-center gap-2"><ShieldCheckIcon class="h-4 w-4 text-indigo-500" />Enforcement</h2>
            <p class="mt-1 text-lg font-semibold text-slate-900 sm:text-xl">{{ headline }}</p>
            <p v-if="policy.state !== 'voluntary'" class="text-xs text-slate-500">{{ fmtDateTime(policy.enforceAt) }}<span v-if="policy.updatedBy"> · set by {{ policy.updatedBy }}</span></p>
          </div>
          <AppBadge :color="stateBadge[0]">{{ stateBadge[1] }}</AppBadge>
        </div>

        <div class="mt-5">
          <div class="flex items-baseline justify-between text-sm">
            <span class="font-medium text-slate-800">{{ counts.enrolled }} of {{ counts.employees }} set up</span>
            <span class="tabular-nums text-slate-500">{{ percent }}%</span>
          </div>
          <div class="mt-2 h-2 overflow-hidden rounded-full bg-slate-100" role="progressbar" :aria-valuenow="percent" aria-valuemin="0" aria-valuemax="100">
            <div class="h-full rounded-full bg-indigo-600 transition-all duration-500 motion-reduce:transition-none" :style="{ width: percent + '%' }" />
          </div>
        </div>

        <div :class="['mt-5 grid gap-3 text-center', passkeysEnabled ? 'grid-cols-2 sm:grid-cols-4' : 'grid-cols-3']">
          <div class="rounded-lg bg-slate-50 px-2 py-3"><p class="text-xl font-semibold tabular-nums text-slate-900">{{ counts.enrolled }}</p><p class="text-[11px] text-slate-500">Set up</p></div>
          <div class="rounded-lg bg-slate-50 px-2 py-3"><p class="text-xl font-semibold tabular-nums text-slate-900">{{ counts.notEnrolled }}</p><p class="text-[11px] text-slate-500">Not yet</p></div>
          <div class="rounded-lg bg-slate-50 px-2 py-3"><p class="text-xl font-semibold tabular-nums text-slate-900">{{ counts.exempt }}</p><p class="text-[11px] text-slate-500">Exempt</p></div>
          <div v-if="passkeysEnabled" class="rounded-lg bg-slate-50 px-2 py-3"><p class="text-xl font-semibold tabular-nums text-slate-900">{{ counts.withPasskey ?? 0 }}</p><p class="text-[11px] text-slate-500">With a passkey</p></div>
        </div>

        <div v-if="canManage" class="mt-6 border-t border-slate-100 pt-5">
          <label for="mfa-when" class="mb-1.5 flex items-center gap-1.5 text-xs font-medium text-slate-600"><CalendarDaysIcon class="h-4 w-4 text-slate-400" />Required from</label>
          <input id="mfa-when" v-model="when" type="datetime-local" :class="[input, 'sm:max-w-xs']" />
          <div class="mt-2 flex flex-wrap gap-1.5">
            <button v-for="p in [[14, '2 weeks'], [21, '3 weeks'], [30, '1 month']]" :key="p[0]" type="button" class="rounded-full border border-slate-200 bg-white px-3 py-1 text-xs font-medium text-slate-600 hover:bg-slate-50" @click="preset(p[0])">In {{ p[1] }}</button>
          </div>
          <p class="mt-2 text-xs text-slate-500">Two to three weeks gives people time to be shown how. Everyone sees a countdown until then.</p>
          <div class="mt-4 flex flex-col gap-2 sm:flex-row">
            <AppButton class="justify-center" :loading="saving" :disabled="!when" @click="saveDate">Save date</AppButton>
            <AppButton v-if="policy.state !== 'voluntary'" variant="secondary" class="justify-center" :disabled="saving" @click="clearDate">Clear date</AppButton>
          </div>
        </div>
      </AppCard>

      <!-- Exemptions -->
      <AppCard>
        <div class="flex items-start justify-between gap-3">
          <div>
            <h2 class="font-heading text-sm font-semibold text-slate-900">Exemptions</h2>
            <p class="mt-1 text-xs text-slate-500">For people who can't use a phone yet. Always time-limited. Administrators, HR, Payroll and OCD can't be exempted.</p>
          </div>
          <AppButton v-if="canManage" size="sm" class="shrink-0" @click="openExempt"><UserPlusIcon class="h-4 w-4" />Add</AppButton>
        </div>

        <p v-if="!exemptions.length" class="mt-4 rounded-lg bg-slate-50 px-4 py-5 text-center text-sm text-slate-500">No one is exempt.</p>
        <ul v-else class="mt-4 divide-y divide-slate-100 rounded-lg border border-slate-200">
          <li v-for="row in exemptions" :key="row.user.id" class="flex flex-col gap-2 px-4 py-3 sm:flex-row sm:items-center sm:gap-4">
            <div class="min-w-0 flex-1">
              <p class="truncate text-sm font-medium text-slate-800">{{ row.user.name }}</p>
              <p class="text-xs text-slate-500">{{ row.reason }}<span v-if="row.by"> · by {{ row.by }}</span></p>
            </div>
            <div class="flex items-center justify-between gap-3 sm:justify-end">
              <AppBadge :color="daysTo(row.until) <= 14 ? 'amber' : 'slate'">Until {{ fmtDate(row.until) }}</AppBadge>
              <button v-if="canManage" type="button" class="rounded-md px-2 py-1.5 text-xs font-medium text-slate-600 hover:bg-slate-100 hover:text-red-600" @click="removeExemption(row)">Remove</button>
            </div>
          </li>
        </ul>
      </AppCard>

      <!-- Reset -->
      <AppCard v-if="canReset">
        <h2 class="font-heading text-sm font-semibold text-slate-900 flex items-center gap-2"><ArrowPathIcon class="h-4 w-4 text-slate-400" />Reset someone's two-step sign-in</h2>
        <p class="mt-1 text-xs text-slate-500">For a lost or replaced phone. Check who they are first. You can't reset your own.</p>
        <div class="relative mt-4">
          <MagnifyingGlassIcon class="pointer-events-none absolute left-3 top-2.5 h-4 w-4 text-slate-400" />
          <input v-model="rsSearch.term.value" type="search" placeholder="Search by name or email" :class="[input, 'pl-9']" aria-label="Search employees" />
        </div>
        <ul v-if="rsSearch.results.value.length" class="mt-2 divide-y divide-slate-100 rounded-lg border border-slate-200">
          <li v-for="u in rsSearch.results.value" :key="u.id" class="flex items-center justify-between gap-3 px-4 py-2.5">
            <div class="min-w-0">
              <p class="truncate text-sm font-medium text-slate-800">{{ u.name }}</p>
              <p class="truncate text-xs text-slate-500">{{ u.email }}</p>
            </div>
            <AppButton v-if="u.enrolled" variant="secondary" size="sm" class="shrink-0" @click="resetUser(u)">Reset</AppButton>
            <span v-else class="shrink-0 text-xs text-slate-400">Not set up</span>
          </li>
        </ul>
      </AppCard>
    </div>

    <!-- Grant exemption -->
    <AppModal :show="exOpen" title="Exempt someone" size="md" @close="exOpen = false">
      <div v-if="!exUser">
        <div class="relative">
          <MagnifyingGlassIcon class="pointer-events-none absolute left-3 top-2.5 h-4 w-4 text-slate-400" />
          <input v-model="exSearch.term.value" type="search" placeholder="Search by name or email" :class="[input, 'pl-9']" aria-label="Search employees" />
        </div>
        <ul v-if="exSearch.results.value.length" class="mt-2 divide-y divide-slate-100 rounded-lg border border-slate-200">
          <li v-for="u in exSearch.results.value" :key="u.id">
            <button type="button" :disabled="!u.can_exempt" class="flex w-full items-center justify-between gap-3 px-4 py-2.5 text-left hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-60" @click="exUser = u">
              <span class="min-w-0"><span class="block truncate text-sm font-medium text-slate-800">{{ u.name }}</span><span class="block truncate text-xs text-slate-500">{{ u.email }}</span></span>
              <span v-if="!u.can_exempt" class="shrink-0 text-xs text-slate-400">Can't be exempted</span>
              <span v-else-if="u.exempt" class="shrink-0 text-xs text-slate-400">Already exempt</span>
            </button>
          </li>
        </ul>
      </div>
      <div v-else class="space-y-4">
        <div class="flex items-center justify-between rounded-lg bg-slate-50 px-4 py-3">
          <div class="min-w-0"><p class="truncate text-sm font-medium text-slate-800">{{ exUser.name }}</p><p class="truncate text-xs text-slate-500">{{ exUser.email }}</p></div>
          <button type="button" class="text-xs font-medium text-indigo-600 hover:underline" @click="exUser = null">Change</button>
        </div>
        <AppTextarea v-model="exReason" label="Reason" required :rows="3" placeholder="e.g. No smartphone until the new unit is issued" />
        <div>
          <label for="ex-until" class="mb-1.5 block text-xs font-medium text-slate-600">Exempt until</label>
          <input id="ex-until" v-model="exUntil" type="date" :min="new Date(Date.now() + 86400000).toISOString().slice(0, 10)" :class="input" />
          <p class="mt-1 text-xs text-slate-500">Leave empty for 90 days.</p>
        </div>
        <p v-if="exError" class="text-sm text-red-600" role="alert">{{ exError }}</p>
        <div class="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
          <AppButton variant="secondary" class="justify-center" @click="exOpen = false">Cancel</AppButton>
          <AppButton class="justify-center" :loading="exBusy" :disabled="exReason.trim().length < 10" @click="grantExemption">Grant exemption</AppButton>
        </div>
      </div>
    </AppModal>
  </AdminLayout>
</template>
