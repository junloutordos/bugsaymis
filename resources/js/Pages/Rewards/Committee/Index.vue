<script setup>
import { ref } from 'vue'
import { Head, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import { PlusIcon, TrashIcon } from '@heroicons/vue/24/outline'
import { confirmDelete } from '@/Composables/useConfirm.js'
import AppActionCell from '@/Components/AppActionCell.vue'
import AppIconButton from '@/Components/AppIconButton.vue'

const props = defineProps({ members: Array, employees: Array })

const showModal = ref(false)
const form = useForm({
  user_id: '',
  level: 'campus',
  seat: '',
  is_chairperson: false,
  is_secretariat: false,
  active_from: new Date().toISOString().slice(0, 10),
  active_until: '',
})

function openModal() {
  form.reset()
  showModal.value = true
}

function submit() {
  form.post(route('rewards.committee.store'), {
    preserveScroll: true,
    onSuccess: () => { showModal.value = false },
  })
}

async function remove(member) {
  if (await confirmDelete(`Remove ${member.user.name} from the ${member.seat} seat?`, { title: 'Remove member?', confirmText: 'Remove' })) {
    useForm({}).delete(route('rewards.committee.destroy', member.id), { preserveScroll: true })
  }
}
</script>

<template>
  <Head title="PRAISE Committee" />
  <AdminLayout title="PRAISE Committee">
    <div class="max-w-5xl mx-auto">
      <div class="flex items-center justify-between mb-6">
        <h1 class="font-heading text-xl sm:text-2xl font-semibold text-slate-900 tracking-tight">PRAISE Committee Membership</h1>
        <button @click="openModal" class="bg-indigo-600 hover:bg-indigo-700 text-white px-4 py-2 rounded-lg text-sm font-medium flex items-center gap-1">
          <PlusIcon class="w-4 h-4" /> Add Member
        </button>
      </div>

      <div class="bg-white rounded-xl ring-1 ring-slate-200/70 overflow-hidden shadow-sm">
        <div class="max-sm:overflow-x-auto"><table v-stack-table class="w-full text-sm">
          <thead class="bg-slate-50 text-xs font-semibold text-slate-500 uppercase tracking-wide">
            <tr>
              <th class="px-4 py-2 text-left">Name</th>
              <th class="px-4 py-2 text-left">Seat</th>
              <th class="px-4 py-2 text-left">Level</th>
              <th class="px-4 py-2 text-left">Role</th>
              <th class="px-4 py-2 text-left">Active From</th>
              <th class="px-4 py-2"></th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="m in members" :key="m.id" class="border-t border-slate-100">
              <td class="px-4 py-2">{{ m.user?.name }}</td>
              <td class="px-4 py-2">{{ m.seat }}</td>
              <td class="px-4 py-2 capitalize">{{ m.level }}</td>
              <td class="px-4 py-2">
                <span v-if="m.is_chairperson" class="text-xs font-medium text-indigo-700">Chairperson</span>
                <span v-else-if="m.is_secretariat" class="text-xs font-medium text-slate-500">Secretariat</span>
                <span v-else class="text-xs text-slate-400">Member</span>
              </td>
              <td class="px-4 py-2">{{ m.active_from }}</td>
              <td class="px-4 py-2 text-right">
                <AppActionCell>
                  <AppIconButton intent="delete" @click="remove(m)" />
                </AppActionCell>
              </td>
            </tr>
          </tbody>
        </table></div>
      </div>

      <div v-if="showModal" class="fixed inset-0 bg-slate-900/50 backdrop-blur-sm flex items-center justify-center z-50" @click.self="showModal = false">
        <div class="bg-white rounded-lg p-6 w-full max-w-md">
          <h2 class="text-lg font-semibold mb-4">Add Committee Member</h2>
          <form @submit.prevent="submit" class="space-y-3">
            <select v-model="form.user_id" required class="app-input">
              <option value="" disabled>Select employee</option>
              <option v-for="e in employees" :key="e.id" :value="e.id">{{ e.name }}</option>
            </select>
            <input v-model="form.seat" required placeholder="Seat (e.g. Campus Director)" class="app-input" />
            <select v-model="form.level" class="app-input">
              <option value="campus">Campus</option>
              <option value="system">System</option>
            </select>
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" v-model="form.is_chairperson" /> Chairperson</label>
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" v-model="form.is_secretariat" /> Secretariat</label>
            <input v-model="form.active_from" type="date" required class="app-input" />
            <input v-model="form.active_until" type="date" class="app-input" placeholder="Active until (optional)" />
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
