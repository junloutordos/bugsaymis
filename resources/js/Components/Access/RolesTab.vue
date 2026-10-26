<script setup>
import { ref, computed, onMounted } from 'vue'
import axios from 'axios'
import Swal from 'sweetalert2'
import AppButton from '@/Components/AppButton.vue'
import AppModal from '@/Components/AppModal.vue'
import EmptyState from '@/Components/EmptyState.vue'
import { PlusIcon, PencilSquareIcon, TrashIcon, DocumentDuplicateIcon, TableCellsIcon, ShieldCheckIcon, UsersIcon, MagnifyingGlassIcon } from '@heroicons/vue/24/outline'

const emit = defineEmits(['open-matrix', 'changed'])

const roles = ref([])
const totalPermissions = ref(0)
const loading = ref(true)
const search = ref('')

const showModal = ref(false)
const form = ref({ id: null, name: '', description: '' })
const saving = ref(false)
const errors = ref({})

const filtered = computed(() => {
  const q = search.value.trim().toLowerCase()
  return roles.value.filter((r) => !q || r.name.toLowerCase().includes(q) || (r.description ?? '').toLowerCase().includes(q))
})

async function load() {
  loading.value = true
  try {
    const [r, p] = await Promise.all([axios.get('/admin/rbac/roles'), axios.get('/admin/rbac/permissions-all')])
    roles.value = r.data
    totalPermissions.value = p.data.reduce((n, g) => n + g.permissions.length, 0)
  } finally {
    loading.value = false
  }
}

function openCreate() { form.value = { id: null, name: '', description: '' }; errors.value = {}; showModal.value = true }
function openEdit(r) { form.value = { id: r.id, name: r.name, description: r.description ?? '' }; errors.value = {}; showModal.value = true }

async function save() {
  saving.value = true
  errors.value = {}
  try {
    if (form.value.id) await axios.put(`/admin/rbac/roles/${form.value.id}`, form.value)
    else await axios.post('/admin/rbac/roles', form.value)
    showModal.value = false
    await load()
    emit('changed')
  } catch (e) {
    errors.value = e.response?.data?.errors ?? { name: [e.response?.data?.message ?? 'Could not save role.'] }
  } finally {
    saving.value = false
  }
}

async function clone(role) {
  const { value: name } = await Swal.fire({
    title: `Clone “${role.name}”`,
    input: 'text',
    inputLabel: 'Name for the new role',
    inputValue: `${role.name} (copy)`,
    showCancelButton: true,
    confirmButtonText: 'Clone',
    inputValidator: (v) => (!v?.trim() ? 'A name is required' : undefined),
  })
  if (!name) return
  try {
    const { data: created } = await axios.post('/admin/rbac/roles', { name: name.trim(), description: role.description })
    const { data: source } = await axios.get(`/admin/rbac/roles/${role.id}`)
    await axios.put(`/admin/rbac/roles/${created.id}/permissions`, { permission_ids: source.permissions.map((p) => p.id) })
    await load()
    emit('changed')
    Swal.fire({ icon: 'success', title: 'Role cloned', text: `${created.name} starts with ${source.permissions.length} permissions.`, timer: 1800, showConfirmButton: false })
  } catch (e) {
    Swal.fire('Could not clone role', e.response?.data?.errors?.name?.[0] ?? e.response?.data?.message ?? 'Unexpected error.', 'error')
  }
}

async function remove(role) {
  const r = await Swal.fire({ title: `Delete “${role.name}”?`, text: 'Its permission grants are removed. This cannot be undone.', icon: 'warning', showCancelButton: true, confirmButtonText: 'Delete', confirmButtonColor: '#dc2626' })
  if (!r.isConfirmed) return
  try {
    await axios.delete(`/admin/rbac/roles/${role.id}`)
    await load()
    emit('changed')
  } catch (e) {
    Swal.fire('Cannot delete role', e.response?.data?.message ?? 'Unexpected error.', 'error')
  }
}

const pct = (r) => (totalPermissions.value ? Math.round((r.permissions_count / totalPermissions.value) * 100) : 0)
onMounted(load)
</script>

<template>
  <div class="space-y-4">
    <div class="flex flex-wrap items-center gap-3">
      <div class="relative min-w-[14rem] flex-1">
        <MagnifyingGlassIcon class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" aria-hidden="true" />
        <input v-model="search" type="search" placeholder="Search roles…" class="app-input pl-9" aria-label="Search roles" />
      </div>
      <AppButton @click="openCreate"><PlusIcon class="h-4 w-4" /> New role</AppButton>
    </div>

    <div v-if="loading" class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3" aria-busy="true">
      <div v-for="n in 6" :key="n" class="h-36 animate-pulse rounded-xl bg-slate-100" />
    </div>

    <div v-else class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
      <article v-for="role in filtered" :key="role.id" class="group flex flex-col rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70 transition-all hover:shadow-md hover:ring-indigo-200">
        <div class="flex items-start justify-between gap-3">
          <div class="min-w-0">
            <div class="flex items-center gap-2">
              <ShieldCheckIcon :class="['h-5 w-5 shrink-0', role.name === 'Administrator' ? 'text-rose-500' : 'text-indigo-500']" aria-hidden="true" />
              <h3 class="truncate font-semibold text-slate-900">{{ role.name }}</h3>
              <span v-if="role.name === 'Administrator'" class="rounded bg-rose-50 px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-rose-600">Full access</span>
            </div>
            <p class="mt-1 line-clamp-2 text-xs text-slate-500">{{ role.description || 'No description' }}</p>
          </div>
          <div class="flex shrink-0 gap-0.5 opacity-60 transition-opacity group-hover:opacity-100 group-focus-within:opacity-100">
            <button type="button" class="rounded-md p-1.5 text-slate-500 hover:bg-slate-100 hover:text-slate-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500" :aria-label="`Edit ${role.name}`" @click="openEdit(role)"><PencilSquareIcon class="h-4 w-4" /></button>
            <button type="button" class="rounded-md p-1.5 text-slate-500 hover:bg-slate-100 hover:text-slate-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500" :aria-label="`Clone ${role.name}`" @click="clone(role)"><DocumentDuplicateIcon class="h-4 w-4" /></button>
            <button type="button" class="rounded-md p-1.5 text-slate-500 hover:bg-rose-50 hover:text-rose-600 focus:outline-none focus-visible:ring-2 focus-visible:ring-rose-500 disabled:cursor-not-allowed disabled:opacity-40" :aria-label="`Delete ${role.name}`" :disabled="role.name === 'Administrator'" @click="remove(role)"><TrashIcon class="h-4 w-4" /></button>
          </div>
        </div>

        <div class="mt-4">
          <div class="mb-1 flex items-center justify-between text-xs text-slate-500">
            <span>{{ role.permissions_count }} of {{ totalPermissions }} permissions</span><span>{{ pct(role) }}%</span>
          </div>
          <div class="h-1.5 overflow-hidden rounded-full bg-slate-100" role="progressbar" :aria-valuenow="pct(role)" aria-valuemin="0" aria-valuemax="100">
            <div class="h-full rounded-full bg-gradient-to-r from-indigo-500 to-indigo-600" :style="{ width: `${role.name === 'Administrator' ? 100 : pct(role)}%` }" />
          </div>
        </div>

        <div class="mt-4 flex items-center justify-between">
          <span class="inline-flex items-center gap-1.5 text-xs text-slate-500"><UsersIcon class="h-4 w-4" aria-hidden="true" /> {{ role.users_count }} user{{ role.users_count === 1 ? '' : 's' }}</span>
          <button type="button" class="inline-flex items-center gap-1.5 text-xs font-medium text-indigo-600 hover:text-indigo-800 focus:outline-none focus-visible:underline" @click="emit('open-matrix', role.id)">
            <TableCellsIcon class="h-4 w-4" aria-hidden="true" /> Edit in matrix
          </button>
        </div>
      </article>
      <EmptyState v-if="!filtered.length" class="col-span-full" title="No roles found" />
    </div>

    <AppModal :show="showModal" :title="form.id ? 'Edit role' : 'New role'" size="md" @close="showModal = false">
      <form class="space-y-4" @submit.prevent="save">
        <div>
          <label class="app-label" for="role-name">Name</label>
          <input id="role-name" v-model="form.name" type="text" required maxlength="100" class="app-input" />
          <p v-if="errors.name" class="mt-1 text-xs text-rose-600" role="alert">{{ errors.name[0] }}</p>
        </div>
        <div>
          <label class="app-label" for="role-desc">Description</label>
          <textarea id="role-desc" v-model="form.description" rows="3" maxlength="255" class="app-input" placeholder="What is this role for?" />
        </div>
        <div class="flex justify-end gap-2">
          <AppButton type="button" variant="secondary" @click="showModal = false">Cancel</AppButton>
          <AppButton type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save role' }}</AppButton>
        </div>
      </form>
    </AppModal>
  </div>
</template>
