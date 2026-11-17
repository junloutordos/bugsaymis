<script setup>
/*
 * Watchtower → Two-step sign-in tab: coverage by division, the people who haven't set it up yet
 * (with remind / exempt actions for administrators), and recent MFA activity.
 */
import { ref, computed, watch, onMounted } from 'vue'
import { Link } from '@inertiajs/vue3'
import axios from 'axios'
import {
  CheckBadgeIcon, UserGroupIcon, ClockIcon, DevicePhoneMobileIcon, MagnifyingGlassIcon,
  ArrowDownTrayIcon, BellAlertIcon, Cog6ToothIcon, ShieldCheckIcon, FingerPrintIcon,
} from '@heroicons/vue/24/outline'
import AppCard from '@/Components/AppCard.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import AppModal from '@/Components/AppModal.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import EmptyState from '@/Components/EmptyState.vue'
import WatchStatTile from '@/Components/Atlas/WatchStatTile.vue'
import { timeAgo } from '@/Utils/watchtowerTime'
import { notifySuccess, notifyError, errorMessage } from '@/Composables/useConfirm'

const loading = ref(true)
const failed = ref(false)
const data = ref(null)
const search = ref('')
const divisionId = ref('')
const role = ref('')
const status = ref('not_enrolled')
const STATUS_OPTIONS = [
  { value: 'not_enrolled', label: 'Not yet set up' },
  { value: 'enrolled', label: 'Set up' },
  { value: 'exempt', label: 'Exempt' },
  { value: 'all', label: 'Everyone' },
]
const selected = ref(new Set())
const page = ref(1)
const showAllDivisions = ref(false)
const PER_PAGE = 15

const ctl = 'w-full min-w-0 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500'

const filterParams = () => ({ search: search.value || undefined, division_id: divisionId.value || undefined, role: role.value || undefined, status: status.value })

let timer = null
async function load(retries = 1) {
  try {
    const { data: d } = await axios.get(route('atlas.watchtower.mfa'), { params: filterParams() })
    data.value = d
    failed.value = false
    selected.value = new Set()
    loading.value = false
  } catch (e) {
    console.error('Two-step sign-in coverage failed to load', e)
    if (retries > 0) { await new Promise((r) => setTimeout(r, 1500)); return load(retries - 1) }
    failed.value = true
    loading.value = false
  }
}
onMounted(load)
watch([search], () => { clearTimeout(timer); timer = setTimeout(() => { page.value = 1; load() }, 300) })
watch([divisionId, role, status], () => { page.value = 1; load() })

const s = computed(() => data.value?.summary)
const rows = computed(() => data.value?.rows ?? [])
const totalPages = computed(() => Math.max(1, Math.ceil(rows.value.length / PER_PAGE)))
const shown = computed(() => rows.value.slice((page.value - 1) * PER_PAGE, page.value * PER_PAGE))
const divisions = computed(() => (showAllDivisions.value ? s.value.divisions : s.value.divisions.slice(0, 8)))

const enforceTone = computed(() => {
  if (!s.value) return 'neutral'
  if (s.value.state === 'enforced') return s.value.notEnrolled ? 'warn' : 'good'
  if (s.value.state === 'announced' && s.value.daysUntilEnforcement <= 3 && s.value.notEnrolled) return 'warn'
  return 'neutral'
})
const enforceValue = computed(() => s.value.state === 'voluntary' ? 'Optional' : s.value.state === 'enforced' ? 'On' : `${s.value.daysUntilEnforcement} d`)
const short = (iso) => new Date(iso).toLocaleDateString('en-PH', { month: 'short', day: 'numeric' })
const enforceCaption = computed(() => s.value.state === 'announced' ? `on ${short(s.value.enforceAt)}` : s.value.state === 'enforced' ? `since ${short(s.value.enforceAt)}` : 'no date set')

const fmtDate = (iso) => iso ? new Date(iso).toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' }) : ''
const ago = (iso) => iso ? timeAgo(iso) : 'never'
const daysTo = (d) => Math.ceil((new Date(d + 'T23:59:59').getTime() - Date.now()) / 86400000)
const pct = (n, total) => `${total ? (n / total) * 100 : 0}%`

// ── selection ──
const allOnPageSelected = computed(() => shown.value.length > 0 && shown.value.every((r) => selected.value.has(r.id)))
function toggle(id) { const n = new Set(selected.value); n.has(id) ? n.delete(id) : n.add(id); selected.value = n }
function togglePage() { const n = new Set(selected.value); shown.value.forEach((r) => (allOnPageSelected.value ? n.delete(r.id) : n.add(r.id))); selected.value = n }

// ── actions ──
const busy = ref(false)
async function remind(ids) {
  busy.value = true
  try {
    const { data: r } = await axios.post(route('admin.mfa.remind'), ids ? { user_ids: ids } : { all: true })
    notifySuccess(`${r.queued} reminder${r.queued === 1 ? '' : 's'} on the way${r.skipped ? `, ${r.skipped} skipped (reminded in the last day)` : ''}`)
    await load()
  } catch (e) { notifyError(errorMessage(e)) } finally { busy.value = false }
}

const exOpen = ref(false)
const exRow = ref(null)
const exReason = ref('')
const exUntil = ref('')
const exBusy = ref(false)
const exError = ref('')
function openExempt(row) { exRow.value = row; exReason.value = ''; exUntil.value = ''; exError.value = ''; exOpen.value = true }
async function grant() {
  exBusy.value = true; exError.value = ''
  try {
    await axios.post(route('admin.mfa-policy.exempt'), { user_id: exRow.value.id, reason: exReason.value, until: exUntil.value || null })
    exOpen.value = false
    notifySuccess('Exemption granted')
    await load()
  } catch (e) { exError.value = errorMessage(e) } finally { exBusy.value = false }
}

const exportUrl = computed(() => route('atlas.watchtower.mfa', { export: 'csv', ...filterParams() }))

const statusLabel = computed(() => STATUS_OPTIONS.find((o) => o.value === status.value)?.label ?? '')
const filtered = computed(() => !!(search.value || divisionId.value || role.value))
const canAct = (r) => r.status !== 'enrolled'
const setFilter = (v) => { status.value = v }
</script>

<template>
  <div class="space-y-5">
    <div v-if="loading" class="grid grid-cols-2 gap-3 lg:grid-cols-4" aria-busy="true">
      <div v-for="i in 4" :key="i" class="h-[86px] animate-pulse rounded-xl bg-slate-100" />
    </div>
    <div v-else-if="failed" class="rounded-lg border border-red-100 bg-red-50 px-4 py-3 text-sm text-red-700">
      Couldn't load two-step sign-in coverage. <button type="button" class="font-medium underline" @click="load">Try again</button>
    </div>

    <template v-else>
      <!-- Headline numbers -->
      <div :class="['grid grid-cols-2 gap-3', s.passkeysEnabled ? 'lg:grid-cols-5' : 'lg:grid-cols-4']">
        <button type="button" class="rounded-xl text-left focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500" :aria-label="`Show people who have set it up (${s.enrolled})`" @click="setFilter('enrolled')">
          <WatchStatTile label="Set up" :icon="CheckBadgeIcon" :value="`${Math.round(s.percent)}%`" :caption="`${s.enrolled} of ${s.employees}`" tone="neutral" />
        </button>
        <button type="button" class="rounded-xl text-left focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500" :aria-label="`Show people who have not set it up (${s.notEnrolled})`" @click="setFilter('not_enrolled')">
          <WatchStatTile label="Not yet" :icon="UserGroupIcon" :value="s.notEnrolled" :caption="s.exempt ? `${s.exempt} exempt` : 'no exemptions'" :tone="s.notEnrolled && s.state === 'enforced' ? 'warn' : 'neutral'" />
        </button>
        <WatchStatTile label="Enforcement" :icon="ClockIcon" :value="enforceValue" :caption="enforceCaption" :tone="enforceTone" />
        <WatchStatTile label="Trusted" :icon="DevicePhoneMobileIcon" :value="s.trustedDevices" caption="30-day trust" />
        <WatchStatTile v-if="s.passkeysEnabled" label="Passkeys" :icon="FingerPrintIcon" :value="s.withPasskey" caption="people with one" />
      </div>

      <!-- Division coverage -->
      <AppCard>
        <template #header>
          <div class="flex w-full items-center justify-between gap-3">
            <div class="flex items-center gap-2 text-sm font-semibold text-slate-900"><ShieldCheckIcon class="h-4 w-4 text-indigo-500" />Coverage by division</div>
            <div class="flex items-center gap-3 text-[11px] text-slate-500">
              <span class="flex items-center gap-1"><i class="h-2 w-2 rounded-full bg-indigo-600" />Set up</span>
              <span class="hidden items-center gap-1 sm:flex"><i class="h-2 w-2 rounded-full bg-slate-300" />Exempt</span>
              <span class="flex items-center gap-1"><i class="h-2 w-2 rounded-full bg-amber-400" />Not yet</span>
            </div>
          </div>
        </template>
        <ul class="space-y-3.5">
          <li v-for="d in divisions" :key="d.id ?? 'none'">
            <div class="flex items-baseline justify-between gap-3 text-sm">
              <span class="min-w-0 truncate font-medium text-slate-700">{{ d.name }}</span>
              <span class="shrink-0 text-xs tabular-nums text-slate-500">{{ d.enrolled }}/{{ d.total }}</span>
            </div>
            <div class="mt-1.5 flex h-2 overflow-hidden rounded-full bg-slate-100">
              <div class="bg-indigo-600" :style="{ width: pct(d.enrolled, d.total) }" />
              <div class="bg-slate-300" :style="{ width: pct(d.exempt, d.total) }" />
              <div class="bg-amber-400" :style="{ width: pct(d.not_enrolled, d.total) }" />
            </div>
          </li>
        </ul>
        <button v-if="s.divisions.length > 8" type="button" class="mt-4 text-xs font-medium text-indigo-600 hover:underline" @click="showAllDivisions = !showAllDivisions">
          {{ showAllDivisions ? 'Show fewer' : `Show all ${s.divisions.length}` }}
        </button>
      </AppCard>

      <!-- Not yet set up -->
      <AppCard padding="none">
        <div class="border-b border-slate-100 px-4 py-4 sm:px-5">
          <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
              <h3 class="font-heading text-sm font-semibold text-slate-900">{{ statusLabel }}</h3>
              <p class="mt-0.5 text-xs text-slate-500">{{ rows.length }} {{ rows.length === 1 ? 'person' : 'people' }}<span v-if="filtered"> match these filters</span></p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
              <a :href="exportUrl" class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50"><ArrowDownTrayIcon class="h-4 w-4" />CSV</a>
              <Link v-if="data.canManage || data.canReset" :href="route('admin.mfa-policy.index')" class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50"><Cog6ToothIcon class="h-4 w-4" />Policy</Link>
              <AppButton v-if="data.canManage && status !== 'enrolled'" size="sm" :loading="busy" :disabled="!rows.some(canAct)" @click="remind(selected.size ? [...selected] : null)">
                <BellAlertIcon class="h-4 w-4" />{{ selected.size ? `Remind ${selected.size} selected` : 'Remind everyone' }}
              </AppButton>
            </div>
          </div>
          <div class="mt-3 grid gap-2 sm:grid-cols-[minmax(0,1fr)_10rem_12rem_12rem]">
            <div class="relative">
              <MagnifyingGlassIcon class="pointer-events-none absolute left-3 top-2.5 h-4 w-4 text-slate-400" />
              <input v-model="search" type="search" placeholder="Search name or email" :class="[ctl, 'w-full pl-9']" aria-label="Search" />
            </div>
            <select v-model="status" :class="ctl" aria-label="Two-step status"><option v-for="o in STATUS_OPTIONS" :key="o.value" :value="o.value">{{ o.label }}</option></select>
            <select v-model="divisionId" :class="ctl" aria-label="Division"><option value="">All divisions</option><option v-for="d in data.filters.divisions" :key="d.id" :value="d.id">{{ d.name }}</option></select>
            <select v-model="role" :class="ctl" aria-label="Role"><option value="">All roles</option><option v-for="r in data.filters.roles" :key="r" :value="r">{{ r }}</option></select>
          </div>
        </div>

        <EmptyState v-if="!rows.length" :title="filtered || status !== 'not_enrolled' ? 'No one to show' : 'Everyone is set up'" :subtitle="filtered || status !== 'not_enrolled' ? 'No one matches these filters.' : 'No employee is missing two-step sign-in.'" :icon="CheckBadgeIcon" />

        <template v-else>
          <!-- Desktop table -->
          <div class="hidden overflow-x-auto md:block">
            <table class="w-full text-sm">
              <thead>
                <tr class="border-b border-slate-100 text-left text-[11px] font-semibold uppercase tracking-wide text-slate-500">
                  <th class="w-10 py-2.5 pl-5"><input v-if="data.canManage && status !== 'enrolled'" type="checkbox" class="h-4 w-4 rounded border-slate-300 text-indigo-600" :checked="allOnPageSelected" aria-label="Select page" @change="togglePage" /></th>
                  <th class="py-2.5 pr-3">Person</th><th class="hidden py-2.5 pr-3 lg:table-cell">Division</th><th class="py-2.5 pr-3">Last sign-in</th><th class="py-2.5 pr-3">Reminded</th><th class="py-2.5 pr-3">Status</th><th class="py-2.5 pr-5 text-right">Actions</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-slate-50">
                <tr v-for="r in shown" :key="r.id" class="hover:bg-slate-50/60">
                  <td class="py-3 pl-5"><input v-if="data.canManage && canAct(r)" type="checkbox" class="h-4 w-4 rounded border-slate-300 text-indigo-600" :checked="selected.has(r.id)" :aria-label="`Select ${r.name}`" @change="toggle(r.id)" /></td>
                  <td class="min-w-[12rem] py-3 pr-3"><p class="font-medium text-slate-800">{{ r.name }}</p><p class="text-xs text-slate-500">{{ r.role ?? '—' }}<span class="lg:hidden" v-if="r.division"> · {{ r.division }}</span></p></td>
                  <td class="hidden py-3 pr-3 text-slate-600 lg:table-cell">{{ r.division ?? '—' }}</td>
                  <td class="whitespace-nowrap py-3 pr-3 text-xs tabular-nums text-slate-500">{{ ago(r.last_login_at) }}</td>
                  <td class="whitespace-nowrap py-3 pr-3 text-xs tabular-nums text-slate-500">{{ canAct(r) ? ago(r.last_reminded_at) : '—' }}</td>
                  <td class="whitespace-nowrap py-3 pr-3">
                    <AppBadge v-if="r.status === 'enrolled'" color="green">Set up{{ r.enrolled_at ? ` · ${fmtDate(r.enrolled_at)}` : '' }}</AppBadge>
                    <AppBadge v-else-if="r.status === 'exempt'" :color="daysTo(r.exempt_until) <= 14 ? 'amber' : 'slate'">Exempt until {{ fmtDate(r.exempt_until) }}</AppBadge>
                    <AppBadge v-else color="amber">Not started</AppBadge>
                    <span v-if="r.has_passkey" class="ml-1.5 inline-flex align-middle text-slate-400" title="Has a passkey"><FingerPrintIcon class="h-4 w-4" /></span>
                  </td>
                  <td class="whitespace-nowrap py-3 pr-5 text-right">
                    <template v-if="data.canManage && canAct(r)">
                      <button type="button" class="rounded-md px-2 py-1 text-xs font-medium text-indigo-600 hover:bg-indigo-50" @click="remind([r.id])">Remind</button>
                      <button v-if="r.can_exempt && r.status !== 'exempt'" type="button" class="rounded-md px-2 py-1 text-xs font-medium text-slate-600 hover:bg-slate-100" @click="openExempt(r)">Exempt</button>
                    </template>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>

          <!-- Phone cards -->
          <ul class="divide-y divide-slate-100 md:hidden">
            <li v-for="r in shown" :key="r.id" class="px-4 py-3.5">
              <div class="flex items-start gap-3">
                <input v-if="data.canManage && canAct(r)" type="checkbox" class="mt-1 h-5 w-5 shrink-0 rounded border-slate-300 text-indigo-600" :checked="selected.has(r.id)" :aria-label="`Select ${r.name}`" @change="toggle(r.id)" />
                <div class="min-w-0 flex-1">
                  <div class="flex items-start justify-between gap-2">
                    <p class="font-medium text-slate-800">{{ r.name }}</p>
                    <AppBadge v-if="r.status === 'enrolled'" color="green">Set up</AppBadge>
                    <AppBadge v-else-if="r.status === 'exempt'" :color="daysTo(r.exempt_until) <= 14 ? 'amber' : 'slate'">Exempt</AppBadge>
                    <AppBadge v-else color="amber">Not started</AppBadge>
                  </div>
                  <p class="mt-0.5 text-xs text-slate-500">{{ r.role ?? '—' }}<span v-if="r.division"> · {{ r.division }}</span></p>
                  <p class="mt-1 text-xs text-slate-400">Signed in {{ ago(r.last_login_at) }}<template v-if="r.status === 'enrolled'"> · set up {{ fmtDate(r.enrolled_at) }}<template v-if="r.has_passkey"> · passkey</template></template><template v-else> · reminded {{ ago(r.last_reminded_at) }}</template></p>
                  <p v-if="r.status === 'exempt'" class="mt-1 text-xs text-slate-500">Exempt until {{ fmtDate(r.exempt_until) }}</p>
                  <div v-if="data.canManage && canAct(r)" class="mt-2.5 flex gap-2">
                    <button type="button" class="h-9 flex-1 rounded-lg border border-slate-200 bg-white text-xs font-medium text-indigo-600" @click="remind([r.id])">Remind</button>
                    <button v-if="r.can_exempt && r.status !== 'exempt'" type="button" class="h-9 flex-1 rounded-lg border border-slate-200 bg-white text-xs font-medium text-slate-600" @click="openExempt(r)">Exempt</button>
                  </div>
                </div>
              </div>
            </li>
          </ul>

          <div v-if="totalPages > 1" class="flex items-center justify-between border-t border-slate-100 px-4 py-3 text-xs text-slate-500 sm:px-5">
            <span>Page {{ page }} of {{ totalPages }}</span>
            <div class="flex gap-2">
              <button type="button" class="h-8 rounded-lg border border-slate-200 bg-white px-3 font-medium text-slate-600 disabled:opacity-40" :disabled="page === 1" @click="page--">Previous</button>
              <button type="button" class="h-8 rounded-lg border border-slate-200 bg-white px-3 font-medium text-slate-600 disabled:opacity-40" :disabled="page === totalPages" @click="page++">Next</button>
            </div>
          </div>
        </template>
      </AppCard>

      <!-- Recent activity -->
      <AppCard title="Recent activity">
        <p v-if="!data.activity.length" class="text-sm text-slate-500">Nothing yet.</p>
        <ul v-else class="divide-y divide-slate-100">
          <li v-for="a in data.activity" :key="a.id" class="flex items-start justify-between gap-3 py-2.5 first:pt-0 last:pb-0">
            <p class="text-sm text-slate-700"><span class="font-medium text-slate-900">{{ a.actor }}</span> {{ a.what.charAt(0).toLowerCase() + a.what.slice(1) }}</p>
            <span class="shrink-0 whitespace-nowrap text-xs text-slate-400">{{ ago(a.when_iso) }}</span>
          </li>
        </ul>
      </AppCard>
    </template>

    <AppModal :show="exOpen" :title="exRow ? `Exempt ${exRow.name}` : 'Exempt'" size="md" @close="exOpen = false">
      <div class="space-y-4">
        <AppTextarea v-model="exReason" label="Reason" required :rows="3" placeholder="e.g. No smartphone until the new unit is issued" />
        <div>
          <label for="wt-ex-until" class="mb-1.5 block text-xs font-medium text-slate-600">Exempt until</label>
          <input id="wt-ex-until" v-model="exUntil" type="date" :min="new Date(Date.now() + 86400000).toISOString().slice(0, 10)" :class="[ctl, 'w-full']" />
          <p class="mt-1 text-xs text-slate-500">Leave empty for 90 days.</p>
        </div>
        <p v-if="exError" class="text-sm text-red-600" role="alert">{{ exError }}</p>
        <div class="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
          <AppButton variant="secondary" class="justify-center" @click="exOpen = false">Cancel</AppButton>
          <AppButton class="justify-center" :loading="exBusy" :disabled="exReason.trim().length < 10" @click="grant">Grant exemption</AppButton>
        </div>
      </div>
    </AppModal>
  </div>
</template>
