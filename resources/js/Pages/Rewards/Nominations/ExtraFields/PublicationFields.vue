<script setup>
const props = defineProps({ modelValue: Object })
const emit = defineEmits(['update:modelValue'])
function update(field, value) {
  emit('update:modelValue', { ...props.modelValue, [field]: value })
}
</script>

<template>
  <div class="space-y-4 border-t border-slate-200 pt-4">
    <h3 class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Publication Details</h3>
    <div class="grid grid-cols-2 gap-3">
      <div>
        <label class="text-sm font-medium text-slate-700">Journal Title</label>
        <input :value="modelValue.journal_title" @input="update('journal_title', $event.target.value)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
      </div>
      <div>
        <label class="text-sm font-medium text-slate-700">Publisher</label>
        <input :value="modelValue.publisher" @input="update('publisher', $event.target.value)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
      </div>
      <div>
        <label class="text-sm font-medium text-slate-700">ISSN</label>
        <input :value="modelValue.issn" @input="update('issn', $event.target.value)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
      </div>
      <div>
        <label class="text-sm font-medium text-slate-700">Journal Website</label>
        <input :value="modelValue.journal_website" @input="update('journal_website', $event.target.value)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
      </div>
      <div>
        <label class="text-sm font-medium text-slate-700">Year</label>
        <input type="number" :value="modelValue.year" @input="update('year', Number($event.target.value))" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
      </div>
      <div>
        <label class="text-sm font-medium text-slate-700">Authorship Role</label>
        <select :value="modelValue.authorship_role" @change="update('authorship_role', $event.target.value)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1">
          <option value="" disabled>Select role</option>
          <option value="lead">Lead Author</option>
          <option value="co-author">Co-Author</option>
          <option value="senior">Senior Author</option>
        </select>
      </div>
      <div>
        <label class="text-sm font-medium text-slate-700">Volume</label>
        <input :value="modelValue.volume" @input="update('volume', $event.target.value)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
      </div>
      <div>
        <label class="text-sm font-medium text-slate-700">Number</label>
        <input :value="modelValue.number" @input="update('number', $event.target.value)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
      </div>
      <div>
        <label class="text-sm font-medium text-slate-700">Pagination</label>
        <input :value="modelValue.pagination" @input="update('pagination', $event.target.value)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
      </div>
      <div>
        <label class="text-sm font-medium text-slate-700">DOI</label>
        <input :value="modelValue.doi" @input="update('doi', $event.target.value)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
      </div>
      <div>
        <label class="text-sm font-medium text-slate-700">Impact Factor</label>
        <input type="number" step="0.001" :value="modelValue.impact_factor" @input="update('impact_factor', Number($event.target.value))" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
      </div>
      <div>
        <label class="text-sm font-medium text-slate-700">Quartile</label>
        <input :value="modelValue.quartile" @input="update('quartile', $event.target.value)" placeholder="Q1 / Q2 / Q3 / Q4" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
      </div>
    </div>
    <div>
      <label class="text-sm font-medium text-slate-700">Indexed In</label>
      <input :value="modelValue.indexed_in" @input="update('indexed_in', $event.target.value)" placeholder="e.g. Web of Science, Scopus" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
    </div>
    <div>
      <label class="text-sm font-medium text-slate-700">Abstract</label>
      <textarea :value="modelValue.abstract" @input="update('abstract', $event.target.value)" rows="4" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1"></textarea>
    </div>
  </div>
</template>
