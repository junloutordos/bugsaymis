<script setup>
import { computed, ref, watch } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import { CheckCircleIcon, ExclamationTriangleIcon, PencilSquareIcon, TrashIcon, PlusIcon } from '@heroicons/vue/24/outline'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppTabs from '@/Components/AppTabs.vue'
import AppTable from '@/Components/AppTable.vue'
import AppButton from '@/Components/AppButton.vue'
import AppIconButton from '@/Components/AppIconButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppInput from '@/Components/AppInput.vue'
import EmptyState from '@/Components/EmptyState.vue'
import PaginationControl from '@/Components/PaginationControl.vue'
import ChainTree from '@/Components/IPCRV2/RatingChain/ChainTree.vue'
import RuleModal from '@/Components/IPCRV2/RatingChain/RuleModal.vue'
import PersonCheck from '@/Components/IPCRV2/RatingChain/PersonCheck.vue'
import RowRaterSettings from '@/Components/IPCRV2/RatingChain/RowRaterSettings.vue'
import LegacyMapping from '@/Components/IPCRV2/RatingChain/LegacyMapping.vue'
import { confirmDelete } from '@/Composables/useConfirm.js'
import { buildTree, healthItems } from '@/Utils/ratingChain.js'

const props = defineProps({
  term: { type: Object, default: null },
  nodes: { type: Array, required: true },
  health: { type: Object, default: null },
  rules: { type: Array, required: true },
  options: { type: Object, required: true },
  legacyRaters: { type: Array, required: true },
  rowRaterSettings: { type: Object, required: true },
})

const tab = ref('chain')
const tabs = computed(() => [
  { key: 'chain', label: 'Chain' },
  { key: 'rules', label: 'Rules' },
  { key: 'check', label: 'Check a person' },
  { key: 'legacy', label: 'Old “Rated By” text', count: props.legacyRaters.filter((r) => r.unmapped).length || null, countTone: 'amber' },
])

const tree = computed(() => buildTree(props.nodes))
const items = computed(() => healthItems(props.health))
const selectedKey = ref('campus_director')
const selected = computed(() => props.nodes.find((n) => n.key === selectedKey.value) ?? null)
const ratedBy = computed(() => props.nodes.find((n) => n.key === selected.value?.parent_key)?.title ?? null)
// A child already named under "Rates" (e.g. Committee chairs) is not listed twice.
const directChildren = computed(() => props.nodes.filter((n) => n.parent_key === selectedKey.value && !selected.value?.rates.includes(n.title)))

const ruleSearch = ref('')
const shownRules = computed(() => {
  const term = ruleSearch.value.trim().toLowerCase()
  return term ? props.rules.filter((r) => `${r.match_label} ${r.rater_label}`.toLowerCase().includes(term)) : props.rules
})

const PER_PAGE = 15
const rulePage = ref(1)
const rulePages = computed(() => Math.max(1, Math.ceil(shownRules.value.length / PER_PAGE)))
const pagedRules = computed(() => shownRules.value.slice((rulePage.value - 1) * PER_PAGE, rulePage.value * PER_PAGE))
watch(ruleSearch, () => { rulePage.value = 1 })
// Removing the last rule of a page steps back to the one before.
watch(rulePages, (pages) => { rulePage.value = Math.min(rulePage.value, pages) })

const modalOpen = ref(false)
const editing = ref(null)
const openRule = (rule = null) => {
  editing.value = rule
  modalOpen.value = true
}
const removeRule = async (rule) => {
  if (await confirmDelete(`Remove the rule for "${rule.match_label}"? Rows it covered follow the next rule in the chain.`, { confirmText: 'Remove' })) {
    router.delete(route('ipcr-v2.rating-chain.rules.destroy', rule.id), { preserveScroll: true })
  }
}

const KINDS = {
  work_plan: 'Work plan', designation: 'Designation', designation_category: 'Category',
  teaching: 'Load', research: 'Load', committee_chair: 'Committee', committee_member: 'Committee',
}
</script>

<template>
  <Head title="Rating Chain" />
  <AdminLayout title="Rating Chain">
    <AppPageHeader title="Rating Chain" :subtitle="term ? `Who rates whom on the IPCR · ${term.label}` : 'Who rates whom on the IPCR'">
      <template #actions>
        <AppButton @click="openRule()"><PlusIcon class="h-4 w-4" /> Add rule</AppButton>
      </template>
    </AppPageHeader>

    <RowRaterSettings :settings="rowRaterSettings" />

    <AppTabs v-model="tab" :tabs="tabs">
      <template #tab-chain>
        <EmptyState v-if="!term" title="No current academic term" subtitle="Set a current term in Faculty Loading to see the chain." />
        <div v-else class="grid gap-4 lg:grid-cols-3">
          <div class="min-w-0 rounded-xl border border-slate-200 bg-white p-4 lg:col-span-2">
            <ChainTree v-if="tree" :node="tree" :selected="selectedKey" @select="selectedKey = $event" />
          </div>
          <div class="min-w-0 space-y-4">
            <div v-if="selected" class="rounded-xl border border-slate-200 bg-white p-4">
              <h2 class="break-words text-base font-semibold text-slate-900">{{ selected.title }}</h2>
              <p class="text-sm text-slate-500">
                {{ selected.key === 'supervisor' ? "Rated through each supervisor's own position" : ratedBy ? `Rated by ${ratedBy}` : 'Covered by the OPCR, not an IPCR' }}
              </p>
              <dl class="mt-3 space-y-3 text-sm">
                <div>
                  <dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Holder</dt>
                  <dd class="text-slate-800">{{ selected.holders.join(', ') || (selected.key === 'committee_chair' ? 'Each committee has its own' : selected.key === 'supervisor' ? 'Each person has their own' : 'Vacant') }}</dd>
                </div>
                <div>
                  <dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Rates</dt>
                  <dd class="mt-1 flex flex-wrap gap-1">
                    <AppBadge v-for="label in selected.rates" :key="label" color="indigo">{{ label }}</AppBadge>
                    <AppBadge v-for="child in directChildren" :key="child.key">{{ child.title }}</AppBadge>
                    <span v-if="!selected.rates.length && !directChildren.length" class="text-slate-500">No rule points here</span>
                  </dd>
                </div>
              </dl>
            </div>
            <div class="rounded-xl border border-slate-200 bg-white p-4">
              <h2 class="text-base font-semibold text-slate-900">Health check</h2>
              <ul class="mt-2 space-y-2">
                <li v-for="item in items" :key="item.text" class="text-sm">
                  <span class="flex items-start gap-2">
                    <component :is="item.level === 'ok' ? CheckCircleIcon : ExclamationTriangleIcon" class="mt-0.5 h-4 w-4 shrink-0" :class="item.level === 'ok' ? 'text-green-600' : 'text-amber-600'" />
                    <span class="text-slate-700">{{ item.text }}</span>
                  </span>
                  <span v-if="item.details.length" class="ml-6 block break-words text-xs text-slate-500">{{ item.details.join(' · ') }}</span>
                </li>
              </ul>
            </div>
          </div>
        </div>
      </template>

      <template #tab-rules>
        <div class="space-y-3">
          <AppInput v-model="ruleSearch" placeholder="Search rules" class="max-w-sm" />
          <EmptyState v-if="!shownRules.length" title="No rules found" />
          <AppTable v-else>
            <template #head>
              <tr>
                <th class="px-4 py-3 text-left">Applies to</th>
                <th class="px-4 py-3 text-left">Rated by</th>
                <th class="px-4 py-3 text-right">Actions</th>
              </tr>
            </template>
            <tr v-for="rule in pagedRules" :key="rule.id" class="border-t border-slate-100 align-top">
              <td class="px-4 py-3 text-sm">
                <span class="font-medium text-slate-900">{{ rule.match_label }}</span>
                <span class="mt-0.5 block text-xs text-slate-500">{{ KINDS[rule.match_type] }}<template v-if="rule.covers_teaching"> · also their teaching load</template></span>
              </td>
              <td class="px-4 py-3 text-sm text-slate-800">{{ rule.rater_label }}</td>
              <td class="px-4 py-3">
                <div class="flex justify-end gap-1">
                  <AppIconButton :label="`Change rule for ${rule.match_label}`" @click="openRule(rule)"><PencilSquareIcon class="h-4 w-4" /></AppIconButton>
                  <AppIconButton :label="`Remove rule for ${rule.match_label}`" @click="removeRule(rule)"><TrashIcon class="h-4 w-4" /></AppIconButton>
                </div>
              </td>
            </tr>
          </AppTable>
          <PaginationControl
            v-if="rulePages > 1"
            :current-page="rulePage" :total-pages="rulePages" :total="shownRules.length" :per-page="PER_PAGE"
            @prev="rulePage--" @next="rulePage++" @page="rulePage = $event"
          />
        </div>
      </template>

      <template #tab-check><PersonCheck :users="options.users" /></template>
      <template #tab-legacy><LegacyMapping :raters="legacyRaters" :options="options" /></template>
    </AppTabs>

    <RuleModal :show="modalOpen" :rule="editing" :options="options" @close="modalOpen = false" />
  </AdminLayout>
</template>
