<script setup>
import { ref } from 'vue'
import { Head, Link, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import { PlusIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ periods: Array, terms: Array, forms: Array })

const showCreate = ref(false)
const form = useForm({
  name: '', academic_term_id: props.terms[0]?.id ?? '', form_id: props.forms[0]?.id ?? '', opens_on: '', closes_on: '',
})

const STATUS = {
  draft: 'bg-slate-100 text-slate-600',
  open: 'bg-emerald-50 text-emerald-700',
  closed: 'bg-amber-50 text-amber-700',
  finalized: 'bg-sky-50 text-sky-700',
}
const pct = (p) => (p.total ? Math.round((p.done / p.total) * 100) : 0)
const fmt = (d) => (d ? new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' }) : '—')

function submit() {
  form.post(route('cid.teacher-evaluations.store'), {
    preserveScroll: true,
    onSuccess: () => { showCreate.value = false; form.reset('name', 'opens_on', 'closes_on') },
  })
}
</script>

<template>
  <Head title="Teacher Evaluations" />
  <AdminLayout title="Teacher Evaluations">
    <div class="mx-auto max-w-5xl space-y-6 p-4 sm:p-6">
      <div class="flex items-end justify-between gap-4">
        <div>
          <h1 class="text-xl font-semibold text-slate-900">Student Evaluation of Teaching Performance</h1>
          <p class="mt-1 text-sm text-slate-500">Schedule evaluation periods, monitor completion, and release results to teachers.</p>
        </div>
        <div class="flex gap-2">
          <Link :href="route('cid.teacher-evaluation-forms.index')" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">Forms</Link>
          <button class="inline-flex items-center gap-2 rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700" @click="showCreate = true">
            <PlusIcon class="h-4 w-4" /> New period
          </button>
        </div>
      </div>

      <div class="divide-y divide-slate-100 overflow-hidden rounded-xl border border-slate-200 bg-white">
        <Link v-for="p in periods" :key="p.id" :href="route('cid.teacher-evaluations.show', p.id)" class="flex items-center gap-4 p-4 hover:bg-slate-50">
          <div class="min-w-0 flex-1">
            <div class="flex items-center gap-2">
              <span class="truncate font-medium text-slate-900">{{ p.name }}</span>
              <span class="rounded-full px-2 py-0.5 text-xs font-medium capitalize" :class="STATUS[p.status]">{{ p.status }}</span>
            </div>
            <div class="mt-0.5 text-xs text-slate-500">{{ p.school_year }} · {{ p.term }} · {{ fmt(p.opens_on) }} – {{ fmt(p.closes_on) }}</div>
          </div>
          <div class="w-40 shrink-0">
            <div class="flex justify-between text-xs text-slate-500"><span>Completion</span><span>{{ pct(p) }}%</span></div>
            <div class="mt-1 h-1.5 rounded-full bg-slate-100"><div class="h-1.5 rounded-full bg-indigo-600" :style="{ width: pct(p) + '%' }" /></div>
          </div>
        </Link>
        <p v-if="!periods.length" class="p-8 text-center text-sm text-slate-500">No evaluation periods yet. Create the first one.</p>
      </div>
    </div>

    <div v-if="showCreate" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/40 p-4" @click.self="showCreate = false">
      <form class="w-full max-w-md space-y-4 rounded-xl bg-white p-6 shadow-xl" @submit.prevent="submit">
        <h2 class="text-lg font-semibold text-slate-900">New evaluation period</h2>
        <label class="block text-xs font-semibold uppercase tracking-wide text-slate-500">Name
          <input v-model="form.name" required maxlength="120" placeholder="2nd Semester SY 2025-2026" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm normal-case tracking-normal text-slate-800 focus:outline-none focus:ring-2 focus:ring-indigo-500" />
        </label>
        <label class="block text-xs font-semibold uppercase tracking-wide text-slate-500">Term
          <select v-model="form.academic_term_id" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm normal-case tracking-normal text-slate-800 focus:outline-none focus:ring-2 focus:ring-indigo-500">
            <option v-for="t in terms" :key="t.id" :value="t.id">{{ t.label }}</option>
          </select>
        </label>
        <label class="block text-xs font-semibold uppercase tracking-wide text-slate-500">Evaluation form
          <select v-model="form.form_id" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm normal-case tracking-normal text-slate-800 focus:outline-none focus:ring-2 focus:ring-indigo-500">
            <option v-for="f in forms" :key="f.id" :value="f.id">{{ f.label }}</option>
          </select>
        </label>
        <div class="grid grid-cols-2 gap-3">
          <label class="block text-xs font-semibold uppercase tracking-wide text-slate-500">Scheduled start
            <input v-model="form.opens_on" type="date" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-800 focus:outline-none focus:ring-2 focus:ring-indigo-500" />
          </label>
          <label class="block text-xs font-semibold uppercase tracking-wide text-slate-500">Scheduled end
            <input v-model="form.closes_on" type="date" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-800 focus:outline-none focus:ring-2 focus:ring-indigo-500" />
          </label>
        </div>
        <p v-if="form.errors.form_id || form.errors.closes_on" class="text-sm text-rose-600">{{ form.errors.form_id || form.errors.closes_on }}</p>
        <div class="flex justify-end gap-2">
          <button type="button" class="rounded-lg px-4 py-2 text-sm text-slate-600 hover:bg-slate-100" @click="showCreate = false">Cancel</button>
          <button type="submit" :disabled="form.processing" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-60">Create</button>
        </div>
      </form>
    </div>
  </AdminLayout>
</template>
