<script setup>
import { useForm } from '@inertiajs/vue3'
import AppButton from '@/Components/AppButton.vue'

const props = defineProps({ settings: { type: Object, required: true } })
const form = useForm({ ...props.settings })

const SWITCHES = [
  ['enabled', 'Each row is rated by its own rater', 'Applies to IPCRs submitted for rating from now on. Ones already submitted keep the old method.'],
  ['require_all_rows', 'Every row must be resolved before Submit to PMT', 'Rated, or confirmed as not applicable.'],
  ['allow_na', 'Raters may mark not applicable', 'For one column or a whole row. A whole row also needs the Division Chief’s confirmation.'],
]

const save = () => form.put(route('ipcr-v2.rating-chain.settings'), { preserveScroll: true })
</script>

<template>
  <section class="mb-4 rounded-xl border border-slate-200 bg-white p-4">
    <h2 class="text-sm font-semibold text-slate-900">Row raters</h2>
    <p class="mt-1 text-sm text-slate-600">Check the chain below before switching this on: from then on it decides who scores what.</p>
    <div class="mt-3 space-y-3">
      <label v-for="[key, title, help] in SWITCHES" :key="key" class="flex items-start gap-3">
        <input v-model="form[key]" type="checkbox" class="mt-0.5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
        <span class="min-w-0"><span class="block text-sm font-medium text-slate-800">{{ title }}</span><span class="block text-xs text-slate-500">{{ help }}</span></span>
      </label>
      <label class="flex flex-wrap items-center gap-2 text-sm text-slate-800">
        Remind raters every
        <input v-model.number="form.reminder_days" type="number" min="0" max="30" class="w-20 rounded-lg border border-slate-200 bg-white px-2 py-1 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
        days <span class="text-xs text-slate-500">(0 turns reminders off)</span>
      </label>
      <p v-for="(message, key) in form.errors" :key="key" class="text-xs text-red-600">{{ message }}</p>
    </div>
    <div class="mt-3 flex justify-end">
      <AppButton :disabled="form.processing || !form.isDirty" @click="save">Save settings</AppButton>
    </div>
  </section>
</template>
