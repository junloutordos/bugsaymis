<script setup>
import { reactive, ref, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import EmptyState from '@/Components/EmptyState.vue'
import RaterFields from './RaterFields.vue'
import { useSubmit } from '@/Composables/useSubmit'
import { confirmAction } from '@/Composables/useConfirm.js'
import { needsReference } from '@/Utils/ratingChain.js'

const props = defineProps({ raters: { type: Array, required: true }, options: { type: Object, required: true } })

const choices = reactive({})
const errors = ref({})
const { isSubmitting, submit } = useSubmit()

watch(() => props.raters, (raters) => {
  for (const item of raters) {
    choices[item.text] ??= { rater_type: item.suggestion?.rater_type ?? '', rater_ref: item.suggestion?.rater_ref ?? '' }
  }
}, { immediate: true })

const ready = (text) => choices[text].rater_type && (!needsReference(choices[text].rater_type) || choices[text].rater_ref)

const apply = async (item) => {
  const ok = await confirmAction({ title: 'Set the rater?', text: `"${item.text}" is on ${item.unmapped} work plan(s) that need a rater. Set the chosen rater on them?`, confirmText: 'Set rater' })
  if (!ok) return
  submit(
    (o) => router.post(route('ipcr-v2.rating-chain.map-legacy'), { rated_by: item.text, ...choices[item.text] }, o),
    { preserveScroll: true, onError: (e) => { errors.value = { [item.text]: e } }, resetOnSuccess: true },
  )
}
</script>

<template>
  <div class="space-y-3">
    <p class="text-sm text-slate-500">
      Work plans name their rater in free text. Choose what each value means; nothing changes until you apply it, and the old text is kept.
    </p>
    <EmptyState v-if="!raters.length" title="No old text to map" subtitle="No work plan has a “Rated By” value." />
    <div v-for="item in raters" :key="item.text" class="rounded-lg border border-slate-200 bg-white p-4">
      <div class="flex flex-wrap items-center justify-between gap-2">
        <p class="break-words text-sm font-semibold text-slate-900">“{{ item.text }}”</p>
        <AppBadge :color="item.unmapped ? 'amber' : 'green'">{{ item.unmapped ? `${item.unmapped} of ${item.plans} to set` : 'Nothing left to set' }}</AppBadge>
      </div>
      <p v-if="item.covered" class="mt-1 text-xs text-slate-500">
        {{ item.covered }} already follow the chain (teaching, designation or committee) and are left as they are.
      </p>
      <div v-if="item.unmapped" class="mt-3 grid items-end gap-3 sm:grid-cols-[1fr_auto]">
        <RaterFields v-model:rater-type="choices[item.text].rater_type" v-model:rater-ref="choices[item.text].rater_ref" :options="options" :errors="errors[item.text]" />
        <AppButton :disabled="!ready(item.text)" :loading="isSubmitting" @click="apply(item)">Apply</AppButton>
      </div>
    </div>
  </div>
</template>
