<script setup>
import { useForm } from '@inertiajs/vue3'
import { Head } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'

const props = defineProps({ forwards: Array })

const forms = {}
function formFor(id) {
  if (!forms[id]) forms[id] = useForm({ decision: 'approved', remarks: '' })
  return forms[id]
}
function decide(id, decision) {
  formFor(id).decision = decision
  formFor(id).post(route('rewards.system-forwards.decide', id), { preserveScroll: true })
}
</script>

<template>
  <Head title="System-Level Review" />
  <AdminLayout title="System-Level Review">
    <div class="max-w-3xl mx-auto py-6 px-4 space-y-4">
      <h1 class="text-xl font-semibold text-slate-800 mb-2">System-Level Review</h1>

      <div v-for="f in forwards" :key="f.id" class="bg-white rounded-lg border border-slate-200 p-5">
        <div class="font-medium text-slate-800">{{ f.nomination.nominee?.name || 'Team nomination' }} — {{ f.nomination.award_type.name }}</div>
        <div class="text-xs text-slate-500 mb-3">Forwarded by {{ f.forwarded_by?.name }}</div>
        <textarea v-model="formFor(f.id).remarks" placeholder="Remarks (optional)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mb-2"></textarea>
        <div class="flex gap-2">
          <button @click="decide(f.id, 'approved')" class="bg-green-600 hover:bg-green-700 text-white px-4 py-2 rounded-lg text-sm font-medium">Approve</button>
          <button @click="decide(f.id, 'rejected')" class="bg-red-600 hover:bg-red-700 text-white px-4 py-2 rounded-lg text-sm font-medium">Reject</button>
          <button @click="decide(f.id, 'deferred')" class="bg-slate-200 hover:bg-slate-300 text-slate-700 px-4 py-2 rounded-lg text-sm font-medium">Defer</button>
        </div>
      </div>

      <p v-if="!forwards.length" class="text-sm text-slate-500">No forwarded nominations awaiting review.</p>
    </div>
  </AdminLayout>
</template>
