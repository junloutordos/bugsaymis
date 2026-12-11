<script setup>
// Shown instead of a DTR while the employee has unreturned gate passes inside the period.
import { computed } from 'vue'
import { Head, Link, useForm } from '@inertiajs/vue3'
import { LockClosedIcon } from '@heroicons/vue/24/outline'
import AppButton from '@/Components/AppButton.vue'
import { fmtDate, plural } from '@/Components/GatePass/returnFormat'

const props = defineProps({
  employee: { type: Object, required: true },
  passes: { type: Array, required: true },
  dateFrom: { type: String, required: true },
  dateTo: { type: String, required: true },
  isSelf: { type: Boolean, default: false },
  canRelease: { type: Boolean, default: false },
})

const period = computed(() => `${fmtDate(props.dateFrom)} to ${fmtDate(props.dateTo)}`)
const form = useForm({ user_id: props.employee.id, reason: '' })
const release = () => form.post(route('gatepass.returns.release'))
</script>

<template>
  <Head title="DTR held" />
  <main class="flex min-h-screen items-start justify-center bg-slate-100 p-4 sm:items-center">
    <div class="w-full max-w-lg overflow-hidden rounded-2xl bg-white shadow-xl ring-1 ring-slate-200/70">
      <div class="h-1.5 bg-amber-500" aria-hidden="true"></div>
      <div class="p-5 sm:p-8">
        <span class="inline-flex rounded-xl bg-amber-50 p-3 text-amber-600"><LockClosedIcon class="h-6 w-6" aria-hidden="true" /></span>
        <h1 class="mt-4 font-heading text-xl font-semibold text-slate-900">This DTR cannot be printed yet</h1>
        <p class="mt-1 text-sm text-slate-600">
          <template v-if="isSelf">You have</template><template v-else>{{ employee.name }} has</template>
          {{ plural(passes.length, 'gate pass', 'gate passes') }} not returned to HR for {{ period }}.
        </p>

        <ul class="mt-4 divide-y divide-slate-100 rounded-xl ring-1 ring-slate-200/70">
          <li v-for="p in passes" :key="p.gatepass_id" class="px-4 py-3">
            <p class="text-sm font-medium text-slate-800">{{ fmtDate(p.date, { weekday: 'long', month: 'long', day: 'numeric' }) }}</p>
            <p class="text-xs text-slate-500"><span class="font-mono">{{ p.controlno }}</span> · {{ p.type || 'Gate pass' }} · {{ p.destination || '—' }}</p>
          </li>
        </ul>

        <p class="mt-4 rounded-lg bg-slate-50 px-4 py-3 text-sm text-slate-600">
          {{ isSelf ? 'Return the signed slip to HR. Once the actual time out is recorded, print your DTR again.'
                    : 'Once HR records the actual time out (or marks the pass not used or waived), print again.' }}
        </p>

        <form v-if="canRelease" class="mt-5 border-t border-slate-100 pt-5" @submit.prevent="release">
          <label class="block">
            <span class="app-label">Print anyway: reason for releasing</span>
            <textarea v-model="form.reason" rows="2" maxlength="500" class="app-input" placeholder="For example: payroll cut-off, slip to follow"></textarea>
            <span v-if="form.errors.reason" class="mt-1 block text-xs text-rose-600">{{ form.errors.reason }}</span>
          </label>
          <AppButton type="submit" variant="secondary" class="mt-2" :loading="form.processing" :disabled="!form.reason">Release and print</AppButton>
        </form>

        <div class="mt-6 flex flex-wrap gap-2">
          <AppButton as="link" :href="route('gatepass.index')">Open gate passes</AppButton>
          <AppButton as="link" variant="secondary" :href="isSelf ? route('hr.my-dtr.index') : route('hr.dtr.index')">Back to DTR</AppButton>
        </div>
      </div>
    </div>
  </main>
</template>
