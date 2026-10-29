<script setup>
import { ref, computed } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import axios from 'axios'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import { TrashIcon, PlusIcon } from '@heroicons/vue/24/outline'
import { confirmAction, confirmDelete } from '@/Composables/useConfirm.js'

const props = defineProps({ form: Object, sections: Array })
const editable = computed(() => props.form.status === 'draft')
const error = ref('')
const adding = ref({}) // sectionId -> text

async function call(fn) {
  error.value = ''
  try { await fn(); router.reload({ preserveScroll: true }) }
  catch (e) { error.value = e.response?.data?.message ?? 'Something went wrong.' }
}
const saveSection = (s, e) => e.target.value.trim() !== s.title && call(() => axios.put(route('cid.teacher-evaluation-forms.section', [props.form.id, s.id]), { title: e.target.value }))
const saveItem = (i, e) => e.target.value.trim() !== i.text && call(() => axios.put(route('cid.teacher-evaluation-forms.item.update', [props.form.id, i.id]), { text: e.target.value }))
const removeItem = async (i) => (await confirmDelete(`Remove "${i.text}" from this form?`, { title: 'Remove item?', confirmText: 'Remove' })) && call(() => axios.delete(route('cid.teacher-evaluation-forms.item.remove', [props.form.id, i.id])))
const addItem = (s) => call(async () => {
  await axios.post(route('cid.teacher-evaluation-forms.item.add', [props.form.id, s.id]), { text: adding.value[s.id] })
  adding.value[s.id] = ''
})
const publish = async () => (await confirmAction({ title: 'Publish this form?', text: 'Once published, the form can no longer be edited.', confirmText: 'Publish' })) && call(() => axios.post(route('cid.teacher-evaluation-forms.publish', props.form.id)))
</script>

<template>
  <Head :title="`${form.code} ${form.version}`" />
  <AdminLayout title="Evaluation Forms">
    <div class="mx-auto max-w-3xl space-y-6">
      <Link :href="route('cid.teacher-evaluation-forms.index')" class="text-sm text-slate-500 underline">All forms</Link>
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 class="font-heading text-xl sm:text-2xl font-semibold text-slate-900 tracking-tight">{{ form.code }} · {{ form.version }}</h1>
          <p class="text-sm text-slate-500">{{ editable ? 'Draft — editable. Section weight equals its number of items.' : 'Published — locked.' }}</p>
        </div>
        <button v-if="editable" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700" @click="publish">Publish form</button>
      </div>
      <p v-if="error" class="rounded-lg bg-rose-50 px-4 py-3 text-sm text-rose-700">{{ error }}</p>

      <div v-for="s in sections" :key="s.id" class="overflow-hidden rounded-xl ring-1 ring-slate-200/70 bg-white shadow-sm">
        <div class="flex items-center gap-3 bg-slate-50 px-4 py-2.5">
          <span class="text-xs font-semibold uppercase tracking-wide text-slate-500">Section {{ s.number }}</span>
          <input v-if="editable" :value="s.title" class="flex-1 rounded border border-transparent bg-transparent px-2 py-1 text-sm font-medium text-slate-800 hover:border-slate-200 focus:border-indigo-400 focus:outline-none" @change="saveSection(s, $event)" />
          <span v-else class="flex-1 text-sm font-medium text-slate-800">{{ s.title }}</span>
          <span class="text-xs text-slate-500">weight {{ s.weight }}</span>
        </div>
        <ul class="divide-y divide-slate-100">
          <li v-for="i in s.items" :key="i.id" class="flex items-center gap-3 px-4 py-2 text-sm">
            <span class="w-6 text-slate-400">{{ i.number }}.</span>
            <input v-if="editable" :value="i.text" class="flex-1 rounded border border-transparent px-2 py-1 text-slate-700 hover:border-slate-200 focus:border-indigo-400 focus:outline-none" @change="saveItem(i, $event)" />
            <span v-else class="flex-1 text-slate-700">{{ i.text }}</span>
            <button v-if="editable" class="rounded p-1 text-slate-400 hover:bg-slate-100 hover:text-rose-600" title="Remove item" @click="removeItem(i)"><TrashIcon class="h-4 w-4" /></button>
          </li>
        </ul>
        <form v-if="editable" class="flex items-center gap-2 border-t border-slate-100 px-4 py-2" @submit.prevent="addItem(s)">
          <input v-model="adding[s.id]" placeholder="Add an item to this section…" class="flex-1 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
          <button type="submit" :disabled="!adding[s.id]" class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-sm text-slate-700 hover:bg-slate-50 disabled:opacity-50"><PlusIcon class="h-4 w-4" /> Add</button>
        </form>
      </div>
    </div>
  </AdminLayout>
</template>
