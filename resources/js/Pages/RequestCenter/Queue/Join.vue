<!-- Reached by scanning the QR on the waiting-room screen. -->
<script setup>
import { computed } from 'vue'
import { Head, useForm } from '@inertiajs/vue3'
import AppButton from '@/Components/AppButton.vue'
import QueueShell from '../Components/QueueShell.vue'
import { armSound } from '../Components/queueAlert'

const props = defineProps({ code: String, expired: Boolean, lines: Array })

const open = computed(() => props.lines.filter((l) => l.open))
const form = useForm({ line_id: props.lines.find((l) => l.open)?.id ?? null, priority: false })
const submit = () => {
  armSound()
  form.post(route('request-center.public.queue.store', props.code))
}
</script>

<template>
  <Head title="Get your number" />
  <QueueShell>
    <div v-if="expired || !open.length" class="rounded-2xl border border-slate-200 bg-white p-6 text-center">
      <h1 class="text-lg font-semibold text-slate-900">{{ expired ? 'This code has expired' : 'The line is closed' }}</h1>
      <p class="mt-1 text-sm text-slate-500">{{ expired ? 'Scan the code shown on the screen again.' : 'Please ask at the window.' }}</p>
    </div>

    <form v-else class="flex flex-1 flex-col gap-3" @submit.prevent="submit">
      <div>
        <h1 class="text-xl font-semibold text-slate-900">Get your number</h1>
        <p class="text-sm text-slate-500">Choose what you came for.</p>
      </div>
      <label
        v-for="l in lines"
        :key="l.id"
        :class="['flex items-center justify-between gap-3 rounded-2xl border p-4 focus-within:ring-2 focus-within:ring-indigo-500', form.line_id === l.id ? 'border-indigo-600 bg-indigo-50' : 'border-slate-200 bg-white', l.open ? 'cursor-pointer' : 'opacity-50']"
      >
        <input v-model="form.line_id" type="radio" name="line" :value="l.id" :disabled="!l.open" class="sr-only" />
        <span class="min-w-0">
          <span class="block text-base font-semibold text-slate-900">{{ l.name }}</span>
          <span class="block text-xs text-slate-500">{{ l.description }}</span>
        </span>
        <span class="shrink-0 rounded-full bg-slate-100 px-3 py-1 text-xs font-semibold text-slate-600">{{ !l.open ? 'Closed' : l.waiting ? `${l.waiting} waiting` : 'No wait' }}</span>
      </label>
      <label class="mt-1 flex items-start gap-3 text-sm">
        <input v-model="form.priority" type="checkbox" class="mt-0.5 h-5 w-5 rounded border-slate-300 text-indigo-600" />
        <span>Priority lane: senior citizen, person with disability or pregnant<span class="block text-xs text-slate-500">Staff confirm this before you move ahead.</span></span>
      </label>
      <p v-if="form.errors.line_id" class="text-sm text-danger-600" role="alert">{{ form.errors.line_id }}</p>
      <div class="mt-auto space-y-2 pt-4">
        <AppButton type="submit" size="lg" block :loading="form.processing" :disabled="!form.line_id">Get my number</AppButton>
        <p class="text-center text-xs text-slate-500">No name or account needed.</p>
      </div>
    </form>
  </QueueShell>
</template>
