<script setup>
import { ref } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import axios from 'axios'
import AdminLayout from '@/Layouts/AdminLayout.vue'

defineProps({ forms: Array })

const cloning = ref(null)
const version = ref('')
const error = ref('')

async function clone() {
  error.value = ''
  try {
    const { data } = await axios.post(route('cid.teacher-evaluation-forms.clone', cloning.value.id), { version: version.value })
    router.visit(route('cid.teacher-evaluation-forms.show', data.id))
  } catch (e) {
    error.value = e.response?.data?.message ?? e.response?.data?.errors?.version?.[0] ?? 'Could not clone.'
  }
}
</script>

<template>
  <Head title="Evaluation Forms" />
  <AdminLayout title="Evaluation Forms">
    <div class="mx-auto max-w-3xl space-y-6 p-4 sm:p-6">
      <div class="flex items-end justify-between">
        <div>
          <h1 class="text-xl font-semibold text-slate-900">Evaluation forms</h1>
          <p class="mt-1 text-sm text-slate-500">Published forms are locked. Clone one to a draft to change questions.</p>
        </div>
        <Link :href="route('cid.teacher-evaluations.index')" class="text-sm text-slate-500 underline">Back to periods</Link>
      </div>
      <div class="divide-y divide-slate-100 overflow-hidden rounded-xl border border-slate-200 bg-white">
        <div v-for="f in forms" :key="f.id" class="flex items-center gap-4 p-4">
          <Link :href="route('cid.teacher-evaluation-forms.show', f.id)" class="min-w-0 flex-1">
            <p class="font-medium text-slate-900">{{ f.code }} · {{ f.version }}</p>
            <p class="text-xs text-slate-500">{{ f.status }}<span v-if="f.in_use"> · used by a period</span></p>
          </Link>
          <button class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-sm text-slate-700 hover:bg-slate-50" @click="cloning = f; version = ''">Clone to draft</button>
        </div>
      </div>
    </div>

    <div v-if="cloning" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/40 p-4" @click.self="cloning = null">
      <form class="w-full max-w-sm space-y-4 rounded-xl bg-white p-6 shadow-xl" @submit.prevent="clone">
        <h2 class="text-lg font-semibold text-slate-900">Clone {{ cloning.version }}</h2>
        <input v-model="version" required maxlength="40" placeholder="New version, e.g. Ver03 Rev0" class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
        <p v-if="error" class="text-sm text-rose-600">{{ error }}</p>
        <div class="flex justify-end gap-2">
          <button type="button" class="rounded-lg px-4 py-2 text-sm text-slate-600 hover:bg-slate-100" @click="cloning = null">Cancel</button>
          <button type="submit" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700">Clone</button>
        </div>
      </form>
    </div>
  </AdminLayout>
</template>
