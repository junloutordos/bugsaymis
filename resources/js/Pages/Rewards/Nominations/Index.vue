<script setup>
import { Head, Link, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'

const props = defineProps({ nominations: Object, awardTypes: Array, filters: Object })

const statusColors = {
  submitted: 'bg-slate-100 text-slate-700',
  screened_pass: 'bg-blue-100 text-blue-700',
  screened_fail: 'bg-red-100 text-red-700',
  under_evaluation: 'bg-amber-100 text-amber-700',
  evaluated: 'bg-indigo-100 text-indigo-700',
  approved: 'bg-green-100 text-green-700',
  rejected: 'bg-red-100 text-red-700',
  awarded: 'bg-emerald-100 text-emerald-700',
}

function filterBy(field, value) {
  router.get(route('rewards.nominations.index'), { ...props.filters, [field]: value }, { preserveState: true })
}
</script>

<template>
  <Head title="PRAISE Nominations" />
  <AdminLayout title="PRAISE Nominations">
    <div class="max-w-5xl mx-auto">
      <div class="flex items-center justify-between mb-4">
        <h1 class="font-heading text-xl sm:text-2xl font-semibold text-slate-900 tracking-tight">Nominations</h1>
        <Link :href="route('rewards.nominations.create')" class="bg-indigo-600 hover:bg-indigo-700 text-white px-4 py-2 rounded-lg text-sm font-medium">
          New Nomination
        </Link>
      </div>

      <select :value="filters.award_type_id" @change="filterBy('award_type_id', $event.target.value)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm mb-4">
        <option value="">All award types</option>
        <option v-for="t in awardTypes" :key="t.id" :value="t.id">{{ t.name }}</option>
      </select>

      <div class="bg-white rounded-xl ring-1 ring-slate-200/70 overflow-hidden shadow-sm">
        <div class="max-sm:overflow-x-auto"><table v-stack-table class="w-full text-sm">
          <thead class="bg-slate-50 text-xs font-semibold text-slate-500 uppercase tracking-wide">
            <tr>
              <th class="px-4 py-2 text-left">Nominee</th>
              <th class="px-4 py-2 text-left">Award</th>
              <th class="px-4 py-2 text-left">Status</th>
              <th class="px-4 py-2 text-left">Submitted</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="n in nominations.data" :key="n.id" class="border-t border-slate-100 hover:bg-slate-50 cursor-pointer" @click="router.visit(route('rewards.nominations.show', n.id))">
              <td class="px-4 py-2">{{ n.nominee?.name || (n.team_members || []).join(', ') }}</td>
              <td class="px-4 py-2">{{ n.award_type.name }}</td>
              <td class="px-4 py-2"><span :class="statusColors[n.status]" class="px-2 py-0.5 rounded text-xs font-medium">{{ n.status.replace('_', ' ') }}</span></td>
              <td class="px-4 py-2 text-slate-500">{{ new Date(n.created_at).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' }) }}</td>
            </tr>
          </tbody>
        </table></div>
      </div>
    </div>
  </AdminLayout>
</template>
