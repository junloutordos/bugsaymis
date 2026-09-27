<script setup>
import { useForm, Head } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'

const props = defineProps({ appeals: Array })

const forms = {}
function formFor(id) {
  if (!forms[id]) forms[id] = useForm({ decision: 'denied', remarks: '' })
  return forms[id]
}
function decide(id, decision) {
  formFor(id).decision = decision
  formFor(id).post(route('rewards.appeals.decide', id), { preserveScroll: true })
}
</script>

<template>
  <Head title="Appeals" />
  <AdminLayout title="PRAISE Appeals">
    <div class="max-w-3xl mx-auto py-6 px-4 space-y-4">
      <h1 class="text-xl font-semibold text-slate-800 mb-2">Pending Appeals</h1>

      <div v-for="a in appeals" :key="a.id" class="bg-white rounded-lg border border-slate-200 p-5">
        <div class="font-medium text-slate-800">{{ a.nomination.nominee?.name || 'Team nomination' }} — {{ a.nomination.award_type.name }}</div>
        <div class="text-xs text-slate-500 mb-2">Filed by {{ a.filed_by?.name }} · {{ a.scope }} level</div>
        <p class="text-sm text-slate-600 mb-3">{{ a.reason }}</p>
        <textarea v-model="formFor(a.id).remarks" placeholder="Decision remarks (optional)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mb-2"></textarea>
        <div class="flex gap-2">
          <button @click="decide(a.id, 'granted')" class="bg-green-600 hover:bg-green-700 text-white px-4 py-2 rounded-lg text-sm font-medium">Grant (Reopen)</button>
          <button @click="decide(a.id, 'denied')" class="bg-slate-200 hover:bg-slate-300 text-slate-700 px-4 py-2 rounded-lg text-sm font-medium">Deny</button>
        </div>
      </div>

      <p v-if="!appeals.length" class="text-sm text-slate-500">No pending appeals.</p>
    </div>
  </AdminLayout>
</template>
