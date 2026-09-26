<script setup>
const props = defineProps({ modelValue: Object })
const emit = defineEmits(['update:modelValue'])
function update(field, value) {
  emit('update:modelValue', { ...props.modelValue, [field]: value })
}
function updateLeader(field, value) {
  update('project_leader', { ...(props.modelValue.project_leader || {}), [field]: value })
}
function addRow(field) {
  const rows = [...(props.modelValue[field] || []), field === 'funding_institutions' ? { name: '', amount: '' } : { name: '', role: '' }]
  update(field, rows)
}
function updateRow(field, index, key, value) {
  const rows = [...(props.modelValue[field] || [])]
  rows[index] = { ...rows[index], [key]: value }
  update(field, rows)
}
function removeRow(field, index) {
  const rows = [...(props.modelValue[field] || [])]
  rows.splice(index, 1)
  update(field, rows)
}
</script>

<template>
  <div class="space-y-4 border-t border-slate-200 pt-4">
    <h3 class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Community Impact Project Details</h3>

    <div>
      <label class="text-sm font-medium text-slate-700">Project Title</label>
      <input :value="modelValue.project_title" @input="update('project_title', $event.target.value)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
    </div>
    <div>
      <label class="text-sm font-medium text-slate-700">Rationale</label>
      <textarea :value="modelValue.rationale" @input="update('rationale', $event.target.value)" rows="3" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1"></textarea>
    </div>
    <div>
      <label class="text-sm font-medium text-slate-700">Major Outputs</label>
      <textarea :value="modelValue.major_outputs" @input="update('major_outputs', $event.target.value)" rows="3" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1"></textarea>
    </div>
    <div>
      <label class="text-sm font-medium text-slate-700">Beneficiaries</label>
      <textarea :value="modelValue.beneficiaries_description" @input="update('beneficiaries_description', $event.target.value)" rows="2" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1"></textarea>
    </div>
    <div>
      <label class="text-sm font-medium text-slate-700">Alignment to PSHS Mission</label>
      <textarea :value="modelValue.alignment_to_mission" @input="update('alignment_to_mission', $event.target.value)" rows="2" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1"></textarea>
    </div>

    <div class="grid grid-cols-2 gap-3">
      <div>
        <label class="text-sm font-medium text-slate-700">Duration Start</label>
        <input type="date" :value="modelValue.duration_start" @input="update('duration_start', $event.target.value)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
      </div>
      <div>
        <label class="text-sm font-medium text-slate-700">Duration End</label>
        <input type="date" :disabled="modelValue.is_ongoing" :value="modelValue.duration_end" @input="update('duration_end', $event.target.value)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1 disabled:bg-slate-100" />
      </div>
    </div>
    <label class="flex items-center gap-2 text-sm">
      <input type="checkbox" :checked="modelValue.is_ongoing" @change="update('is_ongoing', $event.target.checked)" /> Project is ongoing
    </label>

    <div class="border-t border-slate-100 pt-3">
      <label class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Project Leader</label>
      <div class="grid grid-cols-2 gap-3 mt-1">
        <input :value="modelValue.project_leader?.name" @input="updateLeader('name', $event.target.value)" placeholder="Name" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full" />
        <input :value="modelValue.project_leader?.role" @input="updateLeader('role', $event.target.value)" placeholder="Role" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full" />
      </div>
    </div>

    <div v-for="field in ['funding_institutions', 'collaborators', 'project_members']" :key="field" class="border-t border-slate-100 pt-3">
      <label class="text-xs font-semibold text-slate-500 uppercase tracking-wide capitalize">{{ field.replace('_', ' ') }}</label>
      <div v-for="(row, i) in (modelValue[field] || [])" :key="i" class="flex gap-2 mt-1">
        <input
          :value="row.name"
          @input="updateRow(field, i, 'name', $event.target.value)"
          placeholder="Name"
          class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm flex-1"
        />
        <input
          v-if="field === 'funding_institutions'"
          type="number" min="0"
          :value="row.amount"
          @input="updateRow(field, i, 'amount', Number($event.target.value))"
          placeholder="Amount"
          class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-32"
        />
        <input
          v-else
          :value="row.role"
          @input="updateRow(field, i, 'role', $event.target.value)"
          placeholder="Role"
          class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-40"
        />
        <button type="button" @click="removeRow(field, i)" class="text-slate-400 hover:text-red-600 px-2">×</button>
      </div>
      <button type="button" @click="addRow(field)" class="text-xs text-indigo-600 hover:text-indigo-700 font-medium mt-1">+ Add</button>
    </div>

    <div>
      <label class="text-sm font-medium text-slate-700">Expenses Incurred</label>
      <textarea :value="modelValue.expenses_incurred" @input="update('expenses_incurred', $event.target.value)" rows="2" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1"></textarea>
    </div>
    <div>
      <label class="text-sm font-medium text-slate-700">Ethical Considerations</label>
      <textarea :value="modelValue.ethical_considerations" @input="update('ethical_considerations', $event.target.value)" rows="2" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1"></textarea>
    </div>
    <div>
      <label class="text-sm font-medium text-slate-700">Risk Mitigation</label>
      <textarea :value="modelValue.risk_mitigation" @input="update('risk_mitigation', $event.target.value)" rows="2" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1"></textarea>
    </div>
  </div>
</template>
