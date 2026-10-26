<script setup>
import { ref, computed, onMounted, watch } from 'vue'
import axios from 'axios'
import Swal from 'sweetalert2'
import AppButton from '@/Components/AppButton.vue'
import EmptyState from '@/Components/EmptyState.vue'
import PaginationControl from '@/Components/PaginationControl.vue'
import SlideOver from '@/Components/Access/SlideOver.vue'
import RoleAccessPicker from '@/Components/Access/RoleAccessPicker.vue'
import { MagnifyingGlassIcon, UserCircleIcon, ShieldExclamationIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ initialNoRole: { type: Boolean, default: false } })
const emit = defineEmits(['changed'])

const users = ref([])
const meta = ref({ current_page: 1, last_page: 1, total: 0 })
const roles = ref([])
const loading = ref(true)
const search = ref('')
const roleFilter = ref('')
const noRole = ref(props.initialNoRole)
const statusFilter = ref('active')
let timer = null

const panel = ref(false)
const target = ref(null)
const draft = ref([])
const original = ref([])
const saving = ref(false)
const formError = ref('')

const dirty = computed(() => [...draft.value].sort().join() !== [...original.value].sort().join())

async function loadRoles() {
  const { data } = await axios.get('/admin/rbac/roles')
  roles.value = data
}

async function load(page = 1) {
  loading.value = true
  try {
    const { data } = await axios.get('/admin/rbac/users', {
      params: {
        page, per_page: 15,
        search: search.value || undefined,
        role: roleFilter.value || undefined,
        no_role: noRole.value ? 1 : undefined,
        status: statusFilter.value,
      },
    })
    users.value = data.data
    meta.value = { current_page: data.current_page, last_page: data.last_page, total: data.total }
  } finally {
    loading.value = false
  }
}

watch([roleFilter, noRole, statusFilter], () => load(1))
watch(search, () => { clearTimeout(timer); timer = setTimeout(() => load(1), 300) })

function openUser(u) {
  target.value = u
  original.value = u.roles.map((r) => r.id)
  draft.value = [...original.value]
  formError.value = ''
  panel.value = true
}

async function closePanel() {
  if (dirty.value) {
    const r = await Swal.fire({ title: 'Discard changes?', text: 'This person\'s role changes have not been saved.', icon: 'warning', showCancelButton: true, confirmButtonText: 'Discard' })
    if (!r.isConfirmed) return
  }
  panel.value = false
}

async function save() {
  const removedAdmin = original.value.includes(adminId.value) && !draft.value.includes(adminId.value)
  const addedAdmin = !original.value.includes(adminId.value) && draft.value.includes(adminId.value)
  if (addedAdmin || removedAdmin) {
    const r = await Swal.fire({
      title: addedAdmin ? 'Grant Administrator?' : 'Remove Administrator?',
      text: addedAdmin ? `${target.value.name} will bypass every permission check and can change anyone's access.` : `${target.value.name} will lose full access.`,
      icon: 'warning', showCancelButton: true, confirmButtonText: addedAdmin ? 'Grant' : 'Remove',
    })
    if (!r.isConfirmed) return
  }
  saving.value = true
  formError.value = ''
  try {
    const { data } = await axios.put(`/admin/rbac/users/${target.value.id}/roles`, { role_ids: draft.value })
    const row = users.value.find((x) => x.id === target.value.id)
    if (row) row.roles = data.roles
    original.value = data.roles.map((r) => r.id)
    draft.value = [...original.value]
    panel.value = false
    emit('changed')
    Swal.fire({ icon: 'success', title: 'Access updated', text: `${target.value.name} now has ${data.roles.length} role${data.roles.length === 1 ? '' : 's'}.`, timer: 1800, showConfirmButton: false })
  } catch (e) {
    formError.value = e.response?.data?.errors?.role_ids?.[0] ?? e.response?.data?.message ?? 'Could not save changes.'
  } finally {
    saving.value = false
  }
}

const adminId = computed(() => roles.value.find((r) => r.name === 'Administrator')?.id ?? -1)
const initials = (name) => (name || '?').split(/\s+/).slice(0, 2).map((p) => p[0]).join('').toUpperCase()
const chipClass = (name) => name === 'Administrator' ? 'bg-rose-50 text-rose-700 ring-rose-200' : 'bg-indigo-50 text-indigo-700 ring-indigo-100'

onMounted(async () => { await loadRoles(); await load() })
</script>

<template>
  <div class="space-y-4">
    <!-- Filters -->
    <div class="flex flex-wrap items-center gap-3 rounded-xl bg-white p-3 shadow-sm ring-1 ring-slate-200/70">
      <div class="relative min-w-[14rem] flex-1">
        <MagnifyingGlassIcon class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" aria-hidden="true" />
        <input v-model="search" type="search" placeholder="Search name, email or position…" class="app-input pl-9" aria-label="Search users" />
      </div>
      <select v-model="roleFilter" class="app-input w-auto" aria-label="Filter by role">
        <option value="">All roles</option>
        <option v-for="r in roles" :key="r.id" :value="r.name">{{ r.name }}</option>
      </select>
      <select v-model="statusFilter" class="app-input w-auto" aria-label="Filter by status">
        <option value="active">Active</option>
        <option value="inactive">Inactive</option>
      </select>
      <label class="inline-flex cursor-pointer items-center gap-2 text-sm text-slate-600">
        <input v-model="noRole" type="checkbox" class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
        No roles assigned
      </label>
      <span class="ml-auto text-xs text-slate-500" aria-live="polite">{{ meta.total }} user{{ meta.total === 1 ? '' : 's' }}</span>
    </div>

    <!-- List -->
    <div class="overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70">
      <div v-if="loading" class="space-y-px" aria-busy="true">
        <div v-for="n in 6" :key="n" class="flex animate-pulse items-center gap-4 px-5 py-4">
          <div class="h-10 w-10 rounded-full bg-slate-100" />
          <div class="flex-1 space-y-2"><div class="h-3 w-48 rounded bg-slate-100" /><div class="h-3 w-32 rounded bg-slate-100" /></div>
        </div>
      </div>

      <ul v-else-if="users.length" class="divide-y divide-slate-100">
        <li v-for="u in users" :key="u.id">
          <button type="button" class="flex w-full items-center gap-4 px-5 py-3.5 text-left transition-colors hover:bg-indigo-50/40 focus:outline-none focus-visible:bg-indigo-50/60" @click="openUser(u)">
            <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-gradient-to-br from-indigo-500 to-indigo-700 text-sm font-semibold text-white">{{ initials(u.name) }}</span>
            <span class="min-w-0 flex-1">
              <span class="block truncate text-sm font-medium text-slate-900">{{ u.name }}</span>
              <span class="block truncate text-xs text-slate-500">{{ u.position || u.email }}</span>
            </span>
            <span class="hidden max-w-[24rem] flex-wrap justify-end gap-1.5 sm:flex">
              <span v-for="r in u.roles.slice(0, 3)" :key="r.id" :class="['rounded-full px-2.5 py-0.5 text-xs font-medium ring-1', chipClass(r.name)]">{{ r.name }}</span>
              <span v-if="u.roles.length > 3" class="rounded-full bg-slate-100 px-2.5 py-0.5 text-xs font-medium text-slate-600">+{{ u.roles.length - 3 }}</span>
              <span v-if="!u.roles.length" class="inline-flex items-center gap-1 rounded-full bg-amber-50 px-2.5 py-0.5 text-xs font-medium text-amber-700 ring-1 ring-amber-200">
                <ShieldExclamationIcon class="h-3.5 w-3.5" aria-hidden="true" /> No roles
              </span>
            </span>
            <span class="text-xs font-medium text-indigo-600">Manage</span>
          </button>
        </li>
      </ul>

      <EmptyState v-else title="No users match these filters" :icon="UserCircleIcon" />

      <div v-if="meta.last_page > 1" class="border-t border-slate-100 px-5 py-3">
        <PaginationControl :current-page="meta.current_page" :total-pages="meta.last_page" @prev="load(meta.current_page - 1)" @next="load(meta.current_page + 1)" @page="load($event)" />
      </div>
    </div>

    <!-- Manage drawer -->
    <SlideOver :show="panel" :title="target?.name ?? ''" :subtitle="target ? (target.position || target.email) : ''" @close="closePanel">
      <RoleAccessPicker v-if="panel" v-model="draft" :roles="roles" :emp-category="target?.emp_category ?? ''" />
      <template #footer>
        <p v-if="formError" class="mb-3 rounded-lg bg-rose-50 px-3 py-2 text-sm text-rose-700 ring-1 ring-rose-200" role="alert">{{ formError }}</p>
        <div class="flex items-center justify-between gap-3">
          <p class="text-xs text-slate-500">{{ dirty ? 'Unsaved changes' : 'No changes' }} · recorded in the audit log</p>
          <div class="flex gap-2">
            <AppButton variant="secondary" :disabled="saving" @click="closePanel">Cancel</AppButton>
            <AppButton :disabled="!dirty || saving" @click="save">{{ saving ? 'Saving…' : 'Save access' }}</AppButton>
          </div>
        </div>
      </template>
    </SlideOver>
  </div>
</template>
