<script setup>
import { ref } from 'vue'
import { Link, useForm } from '@inertiajs/vue3'
import HazardShell from './Partials/HazardShell.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import EmptyState from '@/Components/EmptyState.vue'
import { ArrowTopRightOnSquareIcon, LinkIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  linked: Object,
  roster: Array,
  candidates: Array,
  fallback: Array,
  can_link: Boolean,
})

const form = useForm({ committee_id: props.linked?.id ?? '' })
const save = () => form.transform((d) => ({ committee_id: d.committee_id || null })).put(route('hazard.committee.link'), { preserveScroll: true })

const ROLE = {
  chairperson: ['Chairperson', 'indigo'],
  co_chair:    ['Co-chair', 'blue'],
  member:      ['Member', 'slate'],
  secretary:   ['Secretary', 'purple'],
}
const fmt = (v) => (v ? new Date(`${v}T00:00:00`).toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' }) : 'No end date')
</script>

<template>
  <HazardShell title="Hazard Allowance Committee" subtitle="The committee is managed in Committee Assignment; this page reads it live." active="committee">
    <section class="rounded-xl border border-slate-200 bg-white px-5 py-4">
      <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
          <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Linked committee</p>
          <template v-if="linked">
            <p class="mt-1 text-lg font-semibold text-slate-900">{{ linked.name }}</p>
            <p class="mt-0.5 text-sm text-slate-500">
              <span v-if="linked.so_number">SO {{ linked.so_number }} · </span><span v-if="linked.issuance_code">{{ linked.issuance_code }} · </span>Chair: {{ linked.head ?? 'not set' }}
            </p>
            <AppBadge v-if="linked.revoked" color="red" class="mt-2">Revoked</AppBadge>
          </template>
          <p v-else class="mt-1 text-sm text-slate-500">None yet. Until one is linked, the report PDF prints the signatories HR entered before this module existed, and no one gets access through a committee seat.</p>
        </div>
        <Link v-if="linked" :href="linked.url" class="inline-flex items-center gap-1 text-sm font-medium text-indigo-600 hover:text-indigo-800">
          Manage in Committee Assignment <ArrowTopRightOnSquareIcon class="h-4 w-4" />
        </Link>
      </div>

      <form v-if="can_link" class="mt-4 flex flex-wrap items-end gap-3 border-t border-slate-100 pt-4" @submit.prevent="save">
        <div class="min-w-[18rem] flex-1">
          <label class="app-label" for="committee-pick">Hazard Allowance Committee</label>
          <select id="committee-pick" v-model="form.committee_id" class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-400">
            <option value="">— None —</option>
            <option v-for="c in candidates" :key="c.id" :value="c.id">{{ c.name }}{{ c.so_number ? ` (SO ${c.so_number})` : '' }}</option>
          </select>
          <p v-if="form.errors.committee_id" class="mt-1 text-xs text-red-500">{{ form.errors.committee_id }}</p>
        </div>
        <AppButton type="submit" :loading="form.processing" :disabled="(form.committee_id || null) === (linked?.id ?? null)">
          <LinkIcon class="h-4 w-4" /> Save link
        </AppButton>
      </form>
    </section>

    <section class="overflow-hidden rounded-xl border border-slate-200 bg-white">
      <header class="flex items-center justify-between border-b border-slate-100 px-5 py-3.5">
        <div>
          <h2 class="text-sm font-semibold text-slate-900">Members</h2>
          <p class="text-xs text-slate-500">Every member can work in this module and must endorse each period before it is final.</p>
        </div>
        <span class="text-xs tabular-nums text-slate-500">{{ roster.length }}</span>
      </header>
      <ul v-if="roster.length" class="divide-y divide-slate-100">
        <li v-for="m in roster" :key="m.user_id" class="flex flex-wrap items-center justify-between gap-2 px-5 py-3">
          <div>
            <p class="text-sm font-medium text-slate-900">{{ m.name }}</p>
            <p class="text-xs text-slate-500">{{ m.position }}</p>
          </div>
          <div class="flex items-center gap-3">
            <span v-if="m.committee_role !== 'chairperson'" class="text-xs text-slate-400">Term: {{ m.term_ends_at ? 'until ' + fmt(m.term_ends_at) : 'no end date' }}</span>
            <AppBadge :color="ROLE[m.committee_role][1]">{{ ROLE[m.committee_role][0] }}</AppBadge>
          </div>
        </li>
      </ul>
      <template v-else-if="fallback.length">
        <p class="border-b border-amber-100 bg-amber-50 px-5 py-2.5 text-xs text-amber-900">Signatories on file from before the link (print only — they do not have access):</p>
        <ul class="divide-y divide-slate-100">
          <li v-for="m in fallback" :key="m.user_id" class="flex items-center justify-between px-5 py-3">
            <div><p class="text-sm font-medium text-slate-900">{{ m.name }}</p><p class="text-xs text-slate-500">{{ m.position }}</p></div>
            <AppBadge color="slate">{{ m.role === 'chair' ? 'Chair' : m.role === 'secretariat' ? 'Secretariat' : 'Member' }}</AppBadge>
          </li>
        </ul>
      </template>
      <EmptyState v-else title="No members" subtitle="Link a committee that has active members." />
    </section>
  </HazardShell>
</template>
