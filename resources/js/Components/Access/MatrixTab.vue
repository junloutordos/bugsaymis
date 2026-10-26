<script setup>
/**
 * Roles × Permissions matrix.
 *
 * Rows are permissions (grouped by module, collapsed by default), columns are roles.
 * Click a cell to grant/revoke; click a module's coverage chip to toggle the whole
 * module for that role. Edits are staged locally and applied in ONE atomic, audited
 * request after a review step. Administrator bypasses every check, so it has no column.
 */
import { ref, reactive, computed, onMounted, onBeforeUnmount, watch } from 'vue'
import axios from 'axios'
import Swal from 'sweetalert2'
import AppButton from '@/Components/AppButton.vue'
import AppModal from '@/Components/AppModal.vue'
import EmptyState from '@/Components/EmptyState.vue'
import {
  MagnifyingGlassIcon, ChevronRightIcon, CheckIcon, ArrowDownTrayIcon, ViewColumnsIcon,
  ArrowUturnLeftIcon, InformationCircleIcon, XMarkIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({ focusRoleId: { type: Number, default: null } })
const emit = defineEmits(['changed', 'clear-focus'])

const loading = ref(true)
const saving = ref(false)
const roles = ref([])
const permissions = ref([])
const selfService = ref(new Set())
const original = reactive({})   // { roleId: { permId: true } }
const working = reactive({})    // staged copy

const search = ref('')
const moduleFilter = ref('')
const hideUnused = ref(false)
const showColumns = ref(false)
const hiddenRoleIds = ref(new Set())
const open = ref(new Set())
const showReview = ref(false)
const errorMsg = ref('')

async function load() {
  loading.value = true
  try {
    const { data } = await axios.get('/admin/rbac/matrix')
    roles.value = data.roles
    permissions.value = data.permissions
    selfService.value = new Set(data.selfService)
    for (const k of Object.keys(original)) { delete original[k]; delete working[k] }
    for (const r of data.roles) {
      const map = {}
      for (const id of data.grants[r.id] ?? []) map[id] = true
      original[r.id] = map
      working[r.id] = { ...map }
    }
  } finally {
    loading.value = false
  }
}

// ── Derived structure ─────────────────────────────────────────────────────────
const adminRole = computed(() => roles.value.find((r) => r.name === 'Administrator'))
const columnRoles = computed(() => {
  let list = roles.value.filter((r) => r.name !== 'Administrator')
  if (props.focusRoleId) return list.filter((r) => r.id === props.focusRoleId)
  if (hideUnused.value) list = list.filter((r) => r.users_count > 0 || dirtyRoleIds.value.has(r.id))
  return list.filter((r) => !hiddenRoleIds.value.has(r.id))
})
const moduleNames = computed(() => [...new Set(permissions.value.map((p) => p.module || 'General'))].sort())

const filtering = computed(() => !!search.value.trim() || !!moduleFilter.value)
const groups = computed(() => {
  const q = search.value.trim().toLowerCase()
  const map = new Map()
  for (const p of permissions.value) {
    const m = p.module || 'General'
    if (moduleFilter.value && m !== moduleFilter.value) continue
    if (q && !(p.name.toLowerCase().includes(q) || (p.description ?? '').toLowerCase().includes(q) || m.toLowerCase().includes(q))) continue
    if (!map.has(m)) map.set(m, [])
    map.get(m).push(p)
  }
  return [...map.entries()].map(([module, perms]) => ({ module, perms })).sort((a, b) => a.module.localeCompare(b.module))
})
const isOpen = (m) => filtering.value || open.value.has(m)

function toggleOpen(m) { const s = new Set(open.value); s.has(m) ? s.delete(m) : s.add(m); open.value = s }
function expandAll() { open.value = new Set(groups.value.map((g) => g.module)) }
function collapseAll() { open.value = new Set() }

// ── State helpers ─────────────────────────────────────────────────────────────
const has = (roleId, permId) => !!working[roleId]?.[permId]
const was = (roleId, permId) => !!original[roleId]?.[permId]
function cellState(roleId, permId) {
  const now = has(roleId, permId), before = was(roleId, permId)
  if (now && !before) return 'added'
  if (!now && before) return 'removed'
  return now ? 'on' : 'off'
}

function toggleCell(roleId, permId) {
  if (has(roleId, permId)) delete working[roleId][permId]
  else working[roleId][permId] = true
}

function coverage(roleId, perms) {
  let n = 0
  for (const p of perms) if (working[roleId]?.[p.id]) n++
  return n
}
function toggleModule(roleId, perms) {
  const all = coverage(roleId, perms) === perms.length
  for (const p of perms) {
    if (all) delete working[roleId][p.id]
    else working[roleId][p.id] = true
  }
}
const roleTotal = (roleId) => Object.keys(working[roleId] ?? {}).length

// ── Pending changes ───────────────────────────────────────────────────────────
const permName = computed(() => Object.fromEntries(permissions.value.map((p) => [p.id, p.name])))
const changes = computed(() => {
  const out = []
  for (const r of roles.value) {
    const add = [], remove = []
    for (const p of permissions.value) {
      const now = !!working[r.id]?.[p.id], before = !!original[r.id]?.[p.id]
      if (now && !before) add.push(p.id)
      if (!now && before) remove.push(p.id)
    }
    if (add.length || remove.length) out.push({ role: r, add, remove })
  }
  return out
})
const dirtyRoleIds = computed(() => new Set(changes.value.map((c) => c.role.id)))
const changeCount = computed(() => changes.value.reduce((n, c) => n + c.add.length + c.remove.length, 0))

function discard() {
  for (const r of roles.value) working[r.id] = { ...original[r.id] }
  showReview.value = false
}

async function save() {
  saving.value = true
  errorMsg.value = ''
  try {
    await axios.put('/admin/rbac/matrix', {
      changes: changes.value.map((c) => ({ role_id: c.role.id, add: c.add, remove: c.remove })),
    })
    showReview.value = false
    await load()
    emit('changed')
    Swal.fire({ icon: 'success', title: 'Permissions updated', text: 'The change takes effect on each user\'s next request.', timer: 2200, showConfirmButton: false })
  } catch (e) {
    errorMsg.value = e.response?.data?.errors?.changes?.[0] ?? e.response?.data?.message ?? 'Could not save changes.'
  } finally {
    saving.value = false
  }
}

// ── Column picker, export, guards ─────────────────────────────────────────────
function toggleRoleVisible(id) { const s = new Set(hiddenRoleIds.value); s.has(id) ? s.delete(id) : s.add(id); hiddenRoleIds.value = s }

function exportCsv() {
  const cols = roles.value.filter((r) => r.name !== 'Administrator')
  const esc = (v) => `"${String(v ?? '').replace(/"/g, '""')}"`
  const lines = [['Module', 'Permission', 'Description', ...cols.map((r) => r.name)].map(esc).join(',')]
  for (const p of permissions.value) {
    lines.push([p.module, p.name, p.description, ...cols.map((r) => (original[r.id]?.[p.id] ? 'Y' : ''))].map(esc).join(','))
  }
  const url = URL.createObjectURL(new Blob([lines.join('\n')], { type: 'text/csv;charset=utf-8' }))
  const a = Object.assign(document.createElement('a'), { href: url, download: `roles-permissions-${new Date().toISOString().slice(0, 10)}.csv` })
  a.click()
  URL.revokeObjectURL(url)
}

const beforeUnload = (e) => { if (changeCount.value) { e.preventDefault(); e.returnValue = '' } }
onMounted(() => { load(); window.addEventListener('beforeunload', beforeUnload) })
onBeforeUnmount(() => window.removeEventListener('beforeunload', beforeUnload))
watch(() => props.focusRoleId, (id) => { if (id) { search.value = ''; moduleFilter.value = '' } })

const covTone = (n, total) => (n === 0 ? 'bg-slate-100 text-slate-400' : n === total ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-100 text-amber-700')
const focusRoleName = computed(() => roles.value.find((r) => r.id === props.focusRoleId)?.name)
</script>

<template>
  <div class="space-y-4">
    <!-- Toolbar -->
    <div class="flex flex-wrap items-center gap-3 rounded-xl bg-white p-3 shadow-sm ring-1 ring-slate-200/70">
      <div class="relative min-w-[14rem] flex-1">
        <MagnifyingGlassIcon class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" aria-hidden="true" />
        <input v-model="search" type="search" placeholder="Filter permissions or modules…" class="app-input pl-9" aria-label="Filter permissions" />
      </div>
      <select v-model="moduleFilter" class="app-input w-auto max-w-[12rem]" aria-label="Filter by module">
        <option value="">All modules</option>
        <option v-for="m in moduleNames" :key="m" :value="m">{{ m }}</option>
      </select>
      <label class="inline-flex cursor-pointer items-center gap-2 text-sm text-slate-600">
        <input v-model="hideUnused" type="checkbox" class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" /> Hide unused roles
      </label>

      <div class="relative">
        <AppButton variant="secondary" size="sm" :aria-expanded="showColumns" @click="showColumns = !showColumns"><ViewColumnsIcon class="h-4 w-4" /> Columns</AppButton>
        <div v-if="showColumns" class="absolute right-0 z-30 mt-2 max-h-80 w-64 overflow-y-auto rounded-xl bg-white p-2 shadow-xl ring-1 ring-slate-200">
          <label v-for="r in roles.filter((x) => x.name !== 'Administrator')" :key="r.id" class="flex cursor-pointer items-center gap-2 rounded-lg px-2 py-1.5 text-sm hover:bg-slate-50">
            <input type="checkbox" :checked="!hiddenRoleIds.has(r.id)" class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" @change="toggleRoleVisible(r.id)" />
            <span class="truncate">{{ r.name }}</span>
            <span class="ml-auto text-xs text-slate-400">{{ r.users_count }}</span>
          </label>
        </div>
      </div>
      <AppButton variant="secondary" size="sm" @click="expandAll">Expand</AppButton>
      <AppButton variant="secondary" size="sm" @click="collapseAll">Collapse</AppButton>
      <AppButton variant="secondary" size="sm" @click="exportCsv"><ArrowDownTrayIcon class="h-4 w-4" /> CSV</AppButton>
    </div>

    <!-- Legend / notes -->
    <div class="flex flex-wrap items-center gap-x-5 gap-y-2 text-xs text-slate-500">
      <span class="inline-flex items-center gap-1.5"><span class="flex h-4 w-4 items-center justify-center rounded bg-indigo-600 text-white"><CheckIcon class="h-3 w-3" stroke-width="3" /></span> Granted</span>
      <span class="inline-flex items-center gap-1.5"><span class="h-4 w-4 rounded border border-slate-300 bg-white" /> Not granted</span>
      <span class="inline-flex items-center gap-1.5"><span class="flex h-4 w-4 items-center justify-center rounded bg-emerald-500 text-white ring-2 ring-emerald-200"><CheckIcon class="h-3 w-3" stroke-width="3" /></span> Will be added</span>
      <span class="inline-flex items-center gap-1.5"><span class="h-4 w-4 rounded border-2 border-dashed border-rose-400 bg-rose-50" /> Will be removed</span>
      <span class="inline-flex items-center gap-1.5"><span class="rounded bg-sky-50 px-1.5 py-0.5 text-[10px] font-semibold text-sky-700">BASELINE</span> Every active employee has it regardless of role</span>
      <span class="inline-flex items-center gap-1.5"><InformationCircleIcon class="h-4 w-4" /> Administrator bypasses all checks, so it has no column.</span>
    </div>

    <div v-if="focusRoleId" class="flex items-center gap-3 rounded-lg bg-indigo-50 px-4 py-2 text-sm text-indigo-800 ring-1 ring-indigo-100">
      Showing only <strong>{{ focusRoleName }}</strong>.
      <button type="button" class="ml-auto inline-flex items-center gap-1 font-medium hover:underline" @click="emit('clear-focus')"><XMarkIcon class="h-4 w-4" /> Show all roles</button>
    </div>

    <!-- Matrix -->
    <div class="rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70">
      <div v-if="loading" class="space-y-2 p-5" aria-busy="true"><div v-for="n in 8" :key="n" class="h-9 animate-pulse rounded bg-slate-100" /></div>

      <div v-else-if="groups.length" class="max-h-[68vh] overflow-auto rounded-xl">
        <table class="min-w-full border-separate border-spacing-0 text-sm">
          <thead>
            <tr>
              <th scope="col" class="sticky left-0 top-0 z-30 min-w-[18rem] border-b border-slate-200 bg-slate-50 px-4 py-3 text-left text-[11px] font-semibold uppercase tracking-wider text-slate-500">
                Permission <span class="font-normal normal-case text-slate-400">· {{ permissions.length }} total</span>
              </th>
              <th v-for="r in columnRoles" :key="r.id" scope="col" class="sticky top-0 z-20 h-40 min-w-[3rem] border-b border-l border-slate-100 bg-slate-50 px-1 align-bottom">
                <div class="flex h-full flex-col items-center justify-end gap-1.5 pb-2">
                  <span class="text-[10px] font-medium text-slate-400" :title="`${roleTotal(r.id)} permissions`">{{ roleTotal(r.id) }}</span>
                  <span class="whitespace-nowrap text-xs font-semibold text-slate-700 [writing-mode:vertical-rl] rotate-180" :title="r.description || r.name">{{ r.name }}</span>
                  <span v-if="dirtyRoleIds.has(r.id)" class="h-1.5 w-1.5 rounded-full bg-amber-500" title="Unsaved changes" />
                </div>
              </th>
            </tr>
          </thead>

          <tbody v-for="g in groups" :key="g.module">
            <tr class="bg-slate-50/80">
              <th scope="row" class="sticky left-0 z-10 border-b border-slate-100 bg-slate-50 px-3 py-2 text-left">
                <button type="button" class="flex w-full items-center gap-2 text-left focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 rounded" :aria-expanded="isOpen(g.module)" @click="toggleOpen(g.module)">
                  <ChevronRightIcon :class="['h-4 w-4 shrink-0 text-slate-400 transition-transform', isOpen(g.module) ? 'rotate-90' : '']" aria-hidden="true" />
                  <span class="font-semibold text-slate-800">{{ g.module }}</span>
                  <span class="rounded-full bg-white px-2 py-0.5 text-[11px] font-medium text-slate-500 ring-1 ring-slate-200">{{ g.perms.length }}</span>
                </button>
              </th>
              <td v-for="r in columnRoles" :key="r.id" class="border-b border-l border-slate-100 p-1 text-center">
                <button
                  type="button"
                  :class="['w-full rounded-md px-1 py-1 text-[11px] font-semibold tabular-nums transition-colors hover:ring-2 hover:ring-indigo-300 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500', covTone(coverage(r.id, g.perms), g.perms.length)]"
                  :title="`${r.name}: ${coverage(r.id, g.perms)} of ${g.perms.length} in ${g.module} — click to ${coverage(r.id, g.perms) === g.perms.length ? 'revoke all' : 'grant all'}`"
                  :aria-label="`${r.name}, ${g.module}: ${coverage(r.id, g.perms)} of ${g.perms.length}. Toggle all.`"
                  @click="toggleModule(r.id, g.perms)"
                >{{ coverage(r.id, g.perms) }}/{{ g.perms.length }}</button>
              </td>
            </tr>

            <template v-if="isOpen(g.module)">
              <tr v-for="p in g.perms" :key="p.id" class="group">
                <th scope="row" class="sticky left-0 z-10 border-b border-slate-100 bg-white px-4 py-2 text-left font-normal group-hover:bg-slate-50">
                  <div class="flex items-center gap-2">
                    <code class="font-mono text-xs text-slate-800">{{ p.name }}</code>
                    <span v-if="selfService.has(p.name)" class="rounded bg-sky-50 px-1.5 py-0.5 text-[10px] font-semibold text-sky-700" title="Every active employee has this permission regardless of role">BASELINE</span>
                  </div>
                  <p v-if="p.description" class="mt-0.5 max-w-[17rem] truncate text-[11px] text-slate-400" :title="p.description">{{ p.description }}</p>
                </th>
                <td v-for="r in columnRoles" :key="r.id" class="border-b border-l border-slate-100 p-0 text-center group-hover:bg-slate-50">
                  <button
                    type="button"
                    :aria-pressed="has(r.id, p.id)"
                    :aria-label="`${r.name} ${has(r.id, p.id) ? 'has' : 'lacks'} ${p.name}`"
                    :title="`${r.name} → ${p.name}`"
                    class="mx-auto my-1.5 flex h-6 w-6 items-center justify-center rounded transition-all focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 focus-visible:ring-offset-1"
                    :class="{
                      'bg-indigo-600 text-white hover:bg-indigo-700': cellState(r.id, p.id) === 'on',
                      'border border-slate-300 bg-white text-transparent hover:border-indigo-400': cellState(r.id, p.id) === 'off',
                      'bg-emerald-500 text-white ring-2 ring-emerald-200': cellState(r.id, p.id) === 'added',
                      'border-2 border-dashed border-rose-400 bg-rose-50 text-transparent': cellState(r.id, p.id) === 'removed',
                    }"
                    @click="toggleCell(r.id, p.id)"
                  >
                    <CheckIcon class="h-4 w-4" stroke-width="3" aria-hidden="true" />
                  </button>
                </td>
              </tr>
            </template>
          </tbody>
        </table>
      </div>
      <EmptyState v-else title="No permissions match your filter" />
    </div>

    <!-- Sticky save bar -->
    <Transition enter-active-class="transition duration-200" enter-from-class="translate-y-4 opacity-0" leave-active-class="transition duration-150" leave-to-class="translate-y-4 opacity-0">
      <div v-if="changeCount" class="sticky bottom-4 z-30 mx-auto flex w-fit max-w-full items-center gap-4 rounded-2xl bg-slate-900 px-5 py-3 text-white shadow-2xl" role="status">
        <p class="text-sm"><strong>{{ changeCount }}</strong> unsaved change{{ changeCount === 1 ? '' : 's' }} across <strong>{{ changes.length }}</strong> role{{ changes.length === 1 ? '' : 's' }}</p>
        <button type="button" class="inline-flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-sm text-slate-300 hover:bg-white/10 hover:text-white focus:outline-none focus-visible:ring-2 focus-visible:ring-white" @click="discard"><ArrowUturnLeftIcon class="h-4 w-4" /> Discard</button>
        <button type="button" class="rounded-lg bg-indigo-500 px-4 py-1.5 text-sm font-semibold text-white hover:bg-indigo-400 focus:outline-none focus-visible:ring-2 focus-visible:ring-white" @click="showReview = true">Review &amp; save</button>
      </div>
    </Transition>

    <!-- Review -->
    <AppModal :show="showReview" title="Review permission changes" subtitle="These apply to everyone holding the role, on their next request." size="3xl" @close="showReview = false">
      <div class="max-h-[55vh] space-y-4 overflow-y-auto pr-1">
        <section v-for="c in changes" :key="c.role.id" class="rounded-xl ring-1 ring-slate-200">
          <header class="flex items-center justify-between border-b border-slate-100 bg-slate-50 px-4 py-2.5">
            <h3 class="text-sm font-semibold text-slate-800">{{ c.role.name }}</h3>
            <span class="text-xs text-slate-500">{{ c.role.users_count }} user{{ c.role.users_count === 1 ? '' : 's' }} affected</span>
          </header>
          <div class="grid gap-3 p-4 text-xs sm:grid-cols-2">
            <div>
              <p class="mb-1.5 font-semibold text-emerald-700">+ {{ c.add.length }} added</p>
              <div class="flex flex-wrap gap-1"><code v-for="id in c.add" :key="id" class="rounded bg-emerald-50 px-1.5 py-0.5 text-[11px] text-emerald-800">{{ permName[id] }}</code><span v-if="!c.add.length" class="text-slate-400">—</span></div>
            </div>
            <div>
              <p class="mb-1.5 font-semibold text-rose-700">− {{ c.remove.length }} removed</p>
              <div class="flex flex-wrap gap-1"><code v-for="id in c.remove" :key="id" class="rounded bg-rose-50 px-1.5 py-0.5 text-[11px] text-rose-800">{{ permName[id] }}</code><span v-if="!c.remove.length" class="text-slate-400">—</span></div>
            </div>
          </div>
        </section>
      </div>
      <p v-if="errorMsg" class="mt-3 rounded-lg bg-rose-50 px-3 py-2 text-sm text-rose-700 ring-1 ring-rose-200" role="alert">{{ errorMsg }}</p>
      <div class="mt-5 flex justify-end gap-2">
        <AppButton variant="secondary" :disabled="saving" @click="showReview = false">Keep editing</AppButton>
        <AppButton :disabled="saving" @click="save">{{ saving ? 'Saving…' : `Apply ${changeCount} change${changeCount === 1 ? '' : 's'}` }}</AppButton>
      </div>
    </AppModal>
  </div>
</template>
