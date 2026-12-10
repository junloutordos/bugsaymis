<script setup>
import { computed } from 'vue'
import { useForm, usePage } from '@inertiajs/vue3'
import AppButton from '@/Components/AppButton.vue'
import AppCard from '@/Components/AppCard.vue'
import EmptyState from '@/Components/EmptyState.vue'
import FlashMessage from '@/Components/FlashMessage.vue'
import ChoiceList from '@/Components/Policies/ChoiceList.vue'
import PolicyProse from '@/Components/Policies/PolicyProse.vue'
import { AdjustmentsHorizontalIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  choices: { type: Object, required: true },
  history: { type: Array, default: () => [] },
  readOnly: Boolean,
  minor: Boolean,
  saveRoute: { type: String, required: true },
})

const page = usePage()
const form = useForm({ choices: Object.fromEntries(props.choices.items.map((i) => [i.purpose, i.granted])) })
const changed = computed(() => props.choices.items.some((i) => !!form.choices[i.purpose] !== i.granted))
const save = () => form.post(route(props.saveRoute), { preserveScroll: true, onSuccess: () => form.defaults() })
const fmt = (d) => new Date(d).toLocaleString('en-PH', { year: 'numeric', month: 'long', day: 'numeric', hour: 'numeric', minute: '2-digit' })
</script>

<template>
  <div class="space-y-6">
    <FlashMessage :success="page.props.flash?.success" :error="page.props.flash?.error" />

    <AppCard title="Optional choices" subtitle="Say yes only if you want to. You can change these at any time.">
      <template v-if="choices.items.length">
        <PolicyProse :html="choices.intro" class="mb-4" />
        <ChoiceList v-model="form.choices" :items="choices.items" :disabled="readOnly" />
        <div class="mt-5 flex flex-col gap-3 border-t border-slate-100 pt-4 sm:flex-row sm:items-center sm:justify-end">
          <p v-if="readOnly" class="text-xs text-slate-500 sm:mr-auto">Only the account owner can change these.</p>
          <AppButton :disabled="readOnly || !changed" :loading="form.processing" @click="save">Save my choices</AppButton>
        </div>
      </template>
      <EmptyState v-else :icon="AdjustmentsHorizontalIcon" title="Nothing to choose right now"
        :subtitle="minor ? 'For students under 18, a parent or guardian makes these choices.' : 'Optional choices appear here once the campus publishes them.'" />
    </AppCard>

    <AppCard title="What you have accepted" :padded="false">
      <ul v-if="history.length" class="divide-y divide-slate-100">
        <li v-for="(h, i) in history" :key="i" class="flex flex-col gap-0.5 px-5 py-3.5 sm:flex-row sm:items-center sm:justify-between">
          <p class="text-sm font-medium text-slate-800">{{ h.title }} <span class="font-normal text-slate-400">· version {{ h.version }}</span></p>
          <p class="text-xs tabular-nums text-slate-500">{{ fmt(h.accepted_at) }}</p>
        </li>
      </ul>
      <p v-else class="px-5 py-6 text-sm text-slate-500">Nothing yet.</p>
    </AppCard>
  </div>
</template>
