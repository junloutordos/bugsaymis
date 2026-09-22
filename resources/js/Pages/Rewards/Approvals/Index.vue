<script setup>
import { reactive } from 'vue'
import { Head, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'

const props = defineProps({ nominations: Array })

const forms = reactive({})
function formFor(id) {
  if (!forms[id]) {
    forms[id] = useForm({ decision: 'approved', remarks: '' })
  }
  return forms[id]
}

function decide(nomination, decision) {
  const form = formFor(nomination.id)
  form.decision = decision
  form.post(route('rewards.approvals.decide', nomination.id), { preserveScroll: true })
}
</script>

<template>
  <Head title="PRAISE Approvals" />
  <AdminLayout title="PRAISE Approvals">
    <div class="max-w-4xl mx-auto py-6 px-4 space-y-4">
      <h1 class="text-xl font-semibold text-slate-800 mb-2">Awaiting Chairperson Decision</h1>

      <div v-for="n in nominations" :key="n.id" class="bg-white rounded-lg border border-slate-200 p-5">
        <div class="font-medium text-slate-800">{{ n.nominee?.name || 'Team nomination' }} — {{ n.award_type.name }}</div>
        <div class="text-xs text-slate-500 mb-3">Nominated by {{ n.nominator?.name }}</div>

        <textarea v-model="formFor(n.id).remarks" placeholder="Remarks (optional)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mb-2"></textarea>
        <div class="flex gap-2">
          <button @click="decide(n, 'approved')" class="bg-green-600 hover:bg-green-700 text-white px-4 py-2 rounded-lg text-sm font-medium">Approve</button>
          <button @click="decide(n, 'rejected')" class="bg-red-600 hover:bg-red-700 text-white px-4 py-2 rounded-lg text-sm font-medium">Reject</button>
        </div>
      </div>

      <p v-if="!nominations.length" class="text-sm text-slate-500">No nominations awaiting a decision.</p>
    </div>
  </AdminLayout>
</template>
