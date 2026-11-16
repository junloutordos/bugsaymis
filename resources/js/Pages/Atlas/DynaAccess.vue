<script setup>
import { computed, reactive, ref, watch } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import AppModal from '@/Components/AppModal.vue'
import AppSelect from '@/Components/AppSelect.vue'
import AppSwitch from '@/Components/AppSwitch.vue'
import EmptyState from '@/Components/EmptyState.vue'
import SearchInput from '@/Components/SearchInput.vue'
import PaginationControl from '@/Components/PaginationControl.vue'
import { confirmThen } from '@/Composables/useConfirm'
import { UserGroupIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  employees: { type: Array, default: () => [] },
  roles: { type: Array, default: () => [] },
  settings: { type: Object, default: () => ({}) },
  stats: { type: Object, default: () => ({}) },
  voices: { type: Object, default: () => ({}) },
})

const PER_PAGE = 15
const n = (v) => Number(v || 0).toLocaleString('en-PH')
const initials = (name) => String(name || '?').replace(/[^\p{L}\s]/gu, ' ').trim().split(/\s+/).slice(0, 2).map((w) => w[0]?.toUpperCase()).join('') || '?'
const fmtDate = (d) => (d ? new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' }) : '')

// Tomorrow in the browser's own calendar (not UTC, which is still "today" before 8 AM in Manila).
const tomorrow = (() => { const d = new Date(); d.setDate(d.getDate() + 1); return d.toLocaleDateString('en-CA') })()

const inputCls = 'rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500 w-full'
const thCls = 'px-4 py-2.5 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide'

// ── Master settings ─────────────────────────────────────────────────────────
const global = reactive({ ...props.settings })
watch(() => props.settings, (s) => Object.assign(global, s), { deep: true })
const globalDirty = computed(() => JSON.stringify(global) !== JSON.stringify(props.settings))

const saveGlobal = () => {
  const run = () => router.patch(route('dyna-access.global.update'), {
    enabled: global.enabled,
    default_daily_cap: Number(global.default_daily_cap),
    default_voice_enabled: global.default_voice_enabled,
    voice_max_session_minutes: Number(global.voice_max_session_minutes),
    default_voice_id: global.default_voice_id,
  }, { preserveScroll: true })

  if (props.settings.enabled && !global.enabled) {
    confirmThen({ title: 'Switch Dyna off for everyone?', text: 'Nobody, including administrators, will be able to chat with Dyna until you switch it back on.', confirmText: 'Switch off', destructive: true }, run)
  } else {
    run()
  }
}

// ── Roles ───────────────────────────────────────────────────────────────────
const toggleRole = (role) => {
  const granted = !role.granted
  confirmThen({
    title: granted ? `Turn Dyna on for ${role.name}?` : `Turn Dyna off for ${role.name}?`,
    text: granted ? 'Everyone holding this role gets access, unless blocked individually.' : 'Everyone holding this role loses access unless granted individually.',
    confirmText: granted ? 'Turn on' : 'Turn off',
    destructive: !granted,
  }, () => router.post(route('dyna-access.roles.toggle', role.id), { granted }, { preserveScroll: true }))
}

// ── People list ─────────────────────────────────────────────────────────────
const q = ref('')
const filter = ref('all')
const page = ref(1)
const selected = ref(new Set())

const filtered = computed(() => {
  const term = q.value.trim().toLowerCase()
  return props.employees.filter((e) => {
    if (filter.value === 'has' && !e.access.allowed) return false
    if (filter.value === 'none' && (e.access.allowed || e.access.reason === 'denied')) return false
    if (filter.value === 'blocked' && e.access.reason !== 'denied') return false
    if (!term) return true
    return [e.name, e.email, e.division, ...(e.roles || [])].some((v) => String(v || '').toLowerCase().includes(term))
  })
})
const totalPages = computed(() => Math.max(1, Math.ceil(filtered.value.length / PER_PAGE)))
const displayed = computed(() => filtered.value.slice((page.value - 1) * PER_PAGE, page.value * PER_PAGE))
watch([q, filter], () => { page.value = 1 })

const pageAllSelected = computed(() => displayed.value.length > 0 && displayed.value.every((e) => selected.value.has(e.id)))
const toggleOne = (id) => {
  const next = new Set(selected.value)
  next.has(id) ? next.delete(id) : next.add(id)
  selected.value = next
}
const togglePage = () => {
  const next = new Set(selected.value)
  displayed.value.forEach((e) => (pageAllSelected.value ? next.delete(e.id) : next.add(e.id)))
  selected.value = next
}

const pill = (e) => {
  const r = e.access.reason
  if (r === 'admin') return { color: 'blue', label: 'Administrator' }
  if (r === 'role') return { color: 'green', label: 'Via role' }
  if (r === 'allowed') return { color: 'green', label: e.override?.expires_at ? `Granted until ${fmtDate(e.override.expires_at)}` : 'Individual grant' }
  if (r === 'denied') return { color: 'red', label: 'Blocked' }
  if (r === 'disabled') return { color: 'amber', label: 'Switched off' }
  return { color: 'slate', label: e.override && !e.override.active ? 'Grant expired' : 'No access' }
}

// ── Grant / block modal (single or bulk) ────────────────────────────────────
const grantModal = reactive({ show: false, ids: [], names: '', mode: 'allow', expires_at: '', note: '', busy: false })
const openGrant = (ids, mode) => {
  const people = props.employees.filter((e) => ids.includes(e.id))
  Object.assign(grantModal, {
    show: true, ids, mode, expires_at: '', note: '', busy: false,
    names: people.length === 1 ? people[0].name : `${people.length} employees`,
  })
}
const submitGrant = () => {
  grantModal.busy = true
  const payload = { mode: grantModal.mode, expires_at: grantModal.expires_at || null, note: grantModal.note || null }
  const done = { preserveScroll: true, onFinish: () => { grantModal.busy = false }, onSuccess: () => { grantModal.show = false; selected.value = new Set() } }
  if (grantModal.ids.length === 1) router.post(route('dyna-access.access.set', grantModal.ids[0]), payload, done)
  else router.post(route('dyna-access.access.bulk'), { ...payload, user_ids: grantModal.ids }, done)
}
const clearOverride = (e) => confirmThen(
  { title: `Remove the exception for ${e.name}?`, text: 'They will fall back to whatever their role gives them.', confirmText: 'Remove' },
  () => router.post(route('dyna-access.access.set', e.id), { mode: 'clear' }, { preserveScroll: true }),
)

const actions = (e) => [
  e.access.reason !== 'admin' && { key: 'grant', label: 'Grant', cls: 'text-indigo-600 hover:text-indigo-800', run: () => openGrant([e.id], 'allow') },
  e.access.reason !== 'admin' && e.access.reason !== 'denied' && { key: 'block', label: 'Block', cls: 'text-slate-600 hover:text-slate-800', run: () => openGrant([e.id], 'deny') },
  e.override && { key: 'clear', label: 'Remove exception', cls: 'text-slate-600 hover:text-slate-800', run: () => clearOverride(e) },
  { key: 'limits', label: 'Limits', cls: 'text-slate-600 hover:text-slate-800', run: () => openLimits(e) },
].filter(Boolean)

// ── Limits modal ────────────────────────────────────────────────────────────
const limits = reactive({ show: false, id: null, name: '', daily_cap: '', voice: '', voice_id: '', confirm_mode: 'tap', busy: false })
const openLimits = (e) => Object.assign(limits, {
  show: true, id: e.id, name: e.name, busy: false,
  daily_cap: e.settings.daily_cap ?? '',
  voice: e.settings.voice_enabled === null ? '' : e.settings.voice_enabled ? '1' : '0',
  voice_id: e.settings.voice_id ?? '',
  confirm_mode: e.settings.confirm_mode,
})
const submitLimits = () => {
  limits.busy = true
  router.patch(route('dyna-access.settings.update', limits.id), {
    daily_cap: limits.daily_cap === '' ? null : Number(limits.daily_cap),
    voice_enabled: limits.voice === '' ? null : limits.voice === '1',
    voice_id: limits.voice_id || null,
    confirm_mode: limits.confirm_mode,
  }, { preserveScroll: true, onFinish: () => { limits.busy = false }, onSuccess: () => { limits.show = false } })
}
</script>

<template>
  <Head title="Dyna Access" />
  <AdminLayout title="Dyna Access">
    <AppPageHeader title="Dyna Access" subtitle="Choose who can use Dyna, and how much. New employees have no access until you grant it." />

    <!-- Master settings -->
    <section class="mb-5 overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70" aria-labelledby="master-title">
      <header class="flex items-start justify-between gap-4 border-b border-slate-100 px-5 py-4 sm:px-6">
        <div class="min-w-0">
          <h2 id="master-title" class="font-heading text-base font-semibold text-indigo-900">Master settings</h2>
          <p class="mt-0.5 text-sm text-slate-500">These apply to everyone. Limits set for a person below override the defaults.</p>
        </div>
        <span :class="['inline-flex shrink-0 items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-medium', global.enabled ? 'bg-success-50 text-success-700' : 'bg-danger-50 text-danger-600']" role="status">
          <span :class="['h-1.5 w-1.5 rounded-full', global.enabled ? 'bg-success-500' : 'bg-danger-500']" aria-hidden="true" />
          {{ global.enabled ? 'Dyna is on' : 'Dyna is off' }}
        </span>
      </header>

      <div class="divide-y divide-slate-100 px-5 sm:px-6">
        <!-- Availability -->
        <div class="py-2">
          <h3 class="pt-3 text-xs font-semibold uppercase tracking-wide text-slate-500">Availability</h3>
          <div class="flex flex-col gap-3 py-4 sm:flex-row sm:items-center sm:justify-between sm:gap-8">
            <div class="min-w-0">
              <p class="text-sm font-medium text-slate-900">Dyna is on</p>
              <p class="mt-0.5 text-sm text-slate-500">Turning this off stops Dyna for everyone, including administrators.</p>
            </div>
            <AppSwitch v-model="global.enabled" label="Dyna is on" />
          </div>
          <div class="flex flex-col gap-3 border-t border-slate-50 py-4 sm:flex-row sm:items-center sm:justify-between sm:gap-8">
            <div class="min-w-0">
              <label for="default-cap" class="text-sm font-medium text-slate-900">Questions per day</label>
              <p class="mt-0.5 text-sm text-slate-500">The default for everyone with access. 0 stops them from asking.</p>
            </div>
            <input id="default-cap" v-model="global.default_daily_cap" type="number" min="0" max="1000" :class="[inputCls, 'sm:!w-28']" />
          </div>
        </div>

        <!-- Voice -->
        <div class="py-2">
          <h3 class="pt-3 text-xs font-semibold uppercase tracking-wide text-slate-500">Voice</h3>
          <div class="flex flex-col gap-3 py-4 sm:flex-row sm:items-center sm:justify-between sm:gap-8">
            <div class="min-w-0">
              <p class="text-sm font-medium text-slate-900">Voice for new access</p>
              <p class="mt-0.5 text-sm text-slate-500">Whether people can talk to Dyna by default. You can change it for each person.</p>
            </div>
            <AppSwitch v-model="global.default_voice_enabled" label="Voice by default" />
          </div>
          <div class="flex flex-col gap-3 border-t border-slate-50 py-4 sm:flex-row sm:items-center sm:justify-between sm:gap-8">
            <div class="min-w-0">
              <label for="default-voice" class="text-sm font-medium text-slate-900">Dyna's voice</label>
              <p class="mt-0.5 text-sm text-slate-500">Everyone hears this unless they, or you, choose another.</p>
            </div>
            <select id="default-voice" v-model="global.default_voice_id" :class="[inputCls, 'sm:!w-80']">
              <option v-for="(label, id) in voices" :key="id" :value="id">{{ label }}</option>
            </select>
          </div>
          <div class="flex flex-col gap-3 border-t border-slate-50 py-4 sm:flex-row sm:items-center sm:justify-between sm:gap-8">
            <div class="min-w-0">
              <label for="voice-minutes" class="text-sm font-medium text-slate-900">Longest voice chat</label>
              <p class="mt-0.5 text-sm text-slate-500">A voice conversation ends after this many minutes.</p>
            </div>
            <div class="flex items-center gap-2">
              <input id="voice-minutes" v-model="global.voice_max_session_minutes" type="number" min="1" max="60" :class="[inputCls, 'sm:!w-24']" />
              <span class="text-sm text-slate-500">minutes</span>
            </div>
          </div>
        </div>
      </div>

      <footer v-if="globalDirty" class="flex items-center justify-between gap-3 border-t border-slate-100 bg-slate-50/70 px-5 py-3 sm:px-6">
        <p class="text-sm text-slate-600" role="status">You have unsaved changes.</p>
        <div class="flex items-center gap-2">
          <AppButton variant="secondary" size="sm" @click="Object.assign(global, props.settings)">Discard</AppButton>
          <AppButton size="sm" @click="saveGlobal">Save changes</AppButton>
        </div>
      </footer>
    </section>

    <!-- Stats -->
    <dl class="mb-5 grid grid-cols-1 gap-3 sm:grid-cols-3">
      <div v-for="s in [['With access', stats.allowed, 'people who can use Dyna'], ['Active employees', stats.employees, 'across the campus'], ['Questions, last 7 days', stats.questions_7d, 'asked of Dyna']]" :key="s[0]" class="rounded-xl bg-white px-5 py-4 shadow-sm ring-1 ring-slate-200/70">
        <dt class="text-xs font-medium text-slate-500">{{ s[0] }}</dt>
        <dd class="mt-1 font-heading text-3xl font-semibold tabular-nums tracking-tight text-slate-900">{{ n(s[1]) }}</dd>
        <p class="mt-0.5 text-xs text-slate-400">{{ s[2] }}</p>
      </div>
    </dl>

    <!-- Roles -->
    <section class="mb-5 rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70 sm:p-6" aria-labelledby="roles-title">
      <h2 id="roles-title" class="font-heading text-base font-semibold text-indigo-900">Access by role</h2>
      <p class="mb-4 mt-0.5 text-sm text-slate-500">Turning a role on gives Dyna to everyone who holds it.</p>
      <div class="flex flex-wrap gap-2">
        <button
          v-for="r in roles" :key="r.id" type="button" :aria-pressed="r.granted"
          :class="['rounded-full border px-3 py-1.5 text-sm transition-colors focus:outline-none focus:ring-2 focus:ring-indigo-500',
            r.granted ? 'border-indigo-300 bg-indigo-50 font-medium text-indigo-700 shadow-sm' : 'border-slate-200 bg-white text-slate-600 hover:border-slate-300 hover:bg-slate-50']"
          @click="toggleRole(r)"
        >{{ r.name }}</button>
      </div>
    </section>

    <!-- People -->
    <section class="rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70" aria-labelledby="people-title">
      <div class="flex flex-col gap-3 border-b border-slate-100 p-4 sm:flex-row sm:items-center sm:justify-between sm:p-5">
        <h2 id="people-title" class="font-heading text-base font-semibold text-indigo-900">People</h2>
        <div class="flex flex-col gap-2 sm:flex-row sm:items-center">
          <SearchInput v-model="q" placeholder="Search people…" class="sm:w-80" />
          <AppSelect v-model="filter" :show-blank="false" class="sm:w-44">
            <option value="all">Everyone</option>
            <option value="has">Has access</option>
            <option value="none">No access</option>
            <option value="blocked">Blocked</option>
          </AppSelect>
        </div>
      </div>

      <div v-if="selected.size" class="flex flex-wrap items-center gap-2 border-b border-indigo-100 bg-indigo-50/60 px-4 py-2.5 text-sm sm:px-5">
        <span class="font-medium text-indigo-900">{{ selected.size }} selected</span>
        <AppButton size="sm" @click="openGrant([...selected], 'allow')">Grant access</AppButton>
        <AppButton size="sm" variant="secondary" @click="openGrant([...selected], 'deny')">Block</AppButton>
        <button type="button" class="ml-auto text-xs text-slate-500 hover:text-slate-700" @click="selected = new Set()">Clear selection</button>
      </div>

      <EmptyState v-if="!filtered.length" :icon="UserGroupIcon" title="No one matches" subtitle="Try a different search or filter." class="py-12" />

      <div v-else class="overflow-x-auto">
        <table class="min-w-full divide-y divide-slate-100">
          <thead>
            <tr>
              <th class="w-10 px-4 py-2.5"><input type="checkbox" :checked="pageAllSelected" aria-label="Select this page" class="h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" @change="togglePage" /></th>
              <th :class="thCls">Person</th>
              <th :class="[thCls, 'hidden md:table-cell']">Access</th>
              <th :class="[thCls, 'hidden md:table-cell']">Asked today / 7 days</th>
              <th :class="[thCls, 'hidden text-right md:table-cell']"><span class="sr-only">Actions</span></th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-50">
            <tr v-for="e in displayed" :key="e.id" class="hover:bg-slate-50/60">
              <td class="px-4 py-3"><input type="checkbox" :checked="selected.has(e.id)" :aria-label="`Select ${e.name}`" class="h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" @change="toggleOne(e.id)" /></td>
              <td class="px-4 py-3">
                <div class="flex items-center gap-3">
                  <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-indigo-50 text-xs font-semibold text-indigo-700" aria-hidden="true">{{ initials(e.name) }}</span>
                  <div class="min-w-0 max-w-[11.5rem] sm:max-w-sm md:max-w-md">
                    <p class="truncate text-sm font-medium text-slate-900">{{ e.name }}</p>
                    <p class="truncate text-xs text-slate-500">{{ [e.division, e.roles.join(', ')].filter(Boolean).join(' · ') || e.email }}</p>
                  </div>
                </div>
                <div class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1.5 pl-11 text-sm md:hidden">
                  <AppBadge :color="pill(e).color">{{ pill(e).label }}</AppBadge>
                  <button v-for="a in actions(e)" :key="a.key" type="button" :class="['font-medium', a.cls]" @click="a.run">{{ a.label }}</button>
                </div>
              </td>
              <td class="hidden px-4 py-3 md:table-cell">
                <AppBadge :color="pill(e).color">{{ pill(e).label }}</AppBadge>
                <p v-if="e.override?.note" class="mt-1 max-w-[16rem] truncate text-xs text-slate-500">{{ e.override.note }}</p>
              </td>
              <td class="hidden px-4 py-3 text-sm tabular-nums text-slate-600 md:table-cell">{{ n(e.usage.today) }} / {{ n(e.usage.week) }}</td>
              <td class="hidden whitespace-nowrap px-4 py-3 text-right text-sm md:table-cell">
                <button v-for="a in actions(e)" :key="a.key" type="button" :class="['ml-3 font-medium', a.cls]" @click="a.run">{{ a.label }}</button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <div v-if="filtered.length > PER_PAGE" class="border-t border-slate-100 px-4 py-3 sm:px-5">
        <PaginationControl :current-page="page" :total-pages="totalPages" :total="filtered.length" @prev="page--" @next="page++" @page="page = $event" />
      </div>
    </section>

    <!-- Grant / block -->
    <AppModal :show="grantModal.show" :title="grantModal.mode === 'allow' ? 'Grant Dyna access' : 'Block from Dyna'" :subtitle="grantModal.names" size="md" @close="grantModal.show = false">
      <form class="space-y-4" @submit.prevent="submitGrant">
        <p class="text-sm text-slate-600">
          {{ grantModal.mode === 'allow'
            ? 'They can use Dyna regardless of their role until the date below, if you set one.'
            : 'They cannot use Dyna even if their role allows it, until the date below, if you set one.' }}
        </p>
        <div>
          <label for="g-expiry" class="mb-1.5 block text-xs font-medium text-slate-600">Until (optional)</label>
          <input id="g-expiry" v-model="grantModal.expires_at" type="date" :min="tomorrow" :class="inputCls" />
        </div>
        <div>
          <label for="g-note" class="mb-1.5 block text-xs font-medium text-slate-600">Note (optional)</label>
          <input id="g-note" v-model="grantModal.note" type="text" maxlength="255" placeholder="For example, pilot group" :class="inputCls" />
        </div>
        <div class="flex justify-end gap-2 pt-2">
          <AppButton variant="secondary" type="button" @click="grantModal.show = false">Cancel</AppButton>
          <AppButton type="submit" :disabled="grantModal.busy">{{ grantModal.mode === 'allow' ? 'Grant access' : 'Block' }}</AppButton>
        </div>
      </form>
    </AppModal>

    <!-- Limits -->
    <AppModal :show="limits.show" title="Dyna limits" :subtitle="limits.name" size="md" @close="limits.show = false">
      <form class="space-y-4" @submit.prevent="submitLimits">
        <div>
          <label for="l-cap" class="mb-1.5 block text-xs font-medium text-slate-600">Questions per day</label>
          <input id="l-cap" v-model="limits.daily_cap" type="number" min="0" max="1000" :placeholder="`Default (${global.default_daily_cap})`" :class="inputCls" />
          <p class="mt-1 text-xs text-slate-500">Leave empty to use the default. 0 stops them from asking.</p>
        </div>
        <AppSelect v-model="limits.voice" label="Can use voice" :show-blank="false">
          <option value="">Default ({{ global.default_voice_enabled ? 'on' : 'off' }})</option>
          <option value="1">On</option>
          <option value="0">Off</option>
        </AppSelect>
        <AppSelect v-model="limits.voice_id" label="Dyna's voice for this person" :show-blank="false">
          <option value="">Default ({{ voices[global.default_voice_id] || 'calm female' }})</option>
          <option v-for="(label, id) in voices" :key="id" :value="id">{{ label }}</option>
        </AppSelect>
        <div>
          <AppSelect v-model="limits.confirm_mode" label="How Dyna confirms actions" :show-blank="false">
            <option value="tap">Ask them to tap Confirm (recommended)</option>
            <option value="voice">Also accept a spoken yes</option>
            <option value="auto">Run low-risk actions without asking</option>
          </AppSelect>
          <p class="mt-1 text-xs text-slate-500">Approvals, money and signature steps always need a tap, whatever you choose.</p>
        </div>
        <div class="flex justify-end gap-2 pt-2">
          <AppButton variant="secondary" type="button" @click="limits.show = false">Cancel</AppButton>
          <AppButton type="submit" :disabled="limits.busy">Save</AppButton>
        </div>
      </form>
    </AppModal>
  </AdminLayout>
</template>
