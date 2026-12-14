<!-- File and follow requests when the person is already identified (student portal and employees). -->
<script setup>
import { computed, reactive, ref } from 'vue'
import { useForm, usePage } from '@inertiajs/vue3'
import AppButton from '@/Components/AppButton.vue'
import AppModal from '@/Components/AppModal.vue'
import DocumentPicker from './DocumentPicker.vue'
import Requirements from './Requirements.vue'
import RequestCard from './RequestCard.vue'
import { input, label, peso, day } from './format'

const props = defineProps({
  documents: { type: Array, default: () => [] },
  requests: { type: Array, default: () => [] },
  claimLocation: { type: String, default: '' },
  routes: { type: String, required: true }, // route name prefix
  needsFiles: { type: Boolean, default: true },
  emptyText: { type: String, default: 'You have no requests yet.' },
})

const open = ref(false)
const viewing = ref(null)
const form = useForm({ purpose: '', documents: [], pages: reactive({}), attachments: [] })
const current = computed(() => props.requests.find((r) => r.id === viewing.value))
const needed = computed(() => {
  const all = props.documents.filter((d) => form.documents.includes(d.id)).flatMap((d) => d.requirements)
  return [...new Map(all.map((r) => [r.key, r])).values()]
})

const submit = () => form.post(route(`${props.routes}.store`), { preserveScroll: true, onSuccess: () => { open.value = false; form.reset() } })
</script>

<template>
  <div class="space-y-4">
    <div v-if="usePage().props.flash?.success" class="rounded-lg border border-success-100 bg-success-50 px-4 py-3 text-sm text-success-700">{{ usePage().props.flash.success }}</div>
    <div data-help="rc-mine-new"><AppButton v-if="documents.length" @click="open = true">New request</AppButton>
    <p v-else class="text-sm text-slate-500">No documents are offered to you here yet.</p></div>

    <div data-help="rc-mine-list" class="space-y-4">
    <div v-if="!requests.length" class="rounded-2xl border border-dashed border-slate-300 p-8 text-center text-sm text-slate-500">{{ emptyText }}</div>
    <button
      v-for="r in requests"
      :key="r.id"
      type="button"
      class="flex w-full flex-wrap items-center justify-between gap-2 rounded-2xl border border-slate-200 bg-white p-4 text-left hover:border-indigo-300"
      @click="viewing = r.id"
    >
      <span class="min-w-0">
        <span class="block text-sm font-bold text-slate-900 tabular-nums">{{ r.number }}</span>
        <span class="block text-sm text-slate-600">{{ r.documents.join(', ') }}</span>
        <span class="block text-xs text-slate-400">Filed {{ day(r.submitted_at) }}, {{ peso(r.total_fee) }}</span>
      </span>
      <span class="text-sm font-semibold text-indigo-600">{{ r.status_label }}</span>
    </button>
    </div>

    <AppModal :show="open" title="New request" size="xl" @close="open = false">
      <div class="space-y-4">
        <DocumentPicker v-model="form.documents" :documents="documents" :pages="form.pages" />
        <p v-if="form.errors.documents" class="text-sm text-danger-600">{{ form.errors.documents }}</p>
        <label class="block"><span :class="label">Purpose</span><input v-model="form.purpose" :class="input" maxlength="500" /></label>
        <p v-if="form.errors.purpose" class="text-sm text-danger-600">{{ form.errors.purpose }}</p>
        <Requirements v-if="needsFiles && needed.length" v-model="form.attachments" :items="needed" />
        <p v-if="form.errors.attachments" class="text-sm text-danger-600">{{ form.errors.attachments }}</p>
      </div>
      <template #footer>
        <AppButton variant="secondary" @click="open = false">Close</AppButton>
        <AppButton :loading="form.processing" :disabled="!form.documents.length || !form.purpose" @click="submit">Submit request</AppButton>
      </template>
    </AppModal>

    <AppModal :show="!!current" :title="current?.number ?? ''" size="2xl" @close="viewing = null">
      <RequestCard
        v-if="current"
        :request="current"
        :claim-location="claimLocation"
        :resubmit-url="route(`${routes}.resubmit`, current.id)"
        :cancel-url="route(`${routes}.cancel`, current.id)"
        :slip-url="route(`${routes}.slip`, current.id)"
        :order-url="route(`${routes}.order`, current.id)"
        :survey-url="route(`${routes}.survey`, current.id)"
      />
    </AppModal>
  </div>
</template>
