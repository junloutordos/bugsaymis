<script setup>
import { computed, ref } from 'vue'
import { Head, Link } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import EmptyState from '@/Components/EmptyState.vue'
import StatusStepper from '@/Components/SoftwareRequests/StatusStepper.vue'
import StatusPill from '@/Components/SoftwareRequests/StatusPill.vue'
import { TYPE_META, timeAgo } from '@/Components/SoftwareRequests/meta'
import { PlusIcon, CodeBracketSquareIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ requests: Array })

const FILTERS = [
  { key: 'all', label: 'All' },
  { key: 'active', label: 'In progress' },
  { key: 'reply', label: 'Needs your reply' },
  { key: 'closed', label: 'Closed' },
]
const filter = ref('all')

const ACTIVE = ['submitted', 'triaged', 'approved', 'in_development', 'deferred']
const CLOSED = ['released', 'declined']

const count = (key) => props.requests.filter(r => matches(r, key)).length
function matches(r, key) {
  if (key === 'active') return ACTIVE.includes(r.status)
  if (key === 'reply') return r.status === 'needs_info'
  if (key === 'closed') return CLOSED.includes(r.status)
  return true
}
const shown = computed(() => props.requests.filter(r => matches(r, filter.value)))
</script>

<template>
  <Head title="Software Requests" />
  <AdminLayout title="Software Requests">
    <div class="mx-auto max-w-5xl space-y-6">
      <AppPageHeader title="Software Requests" subtitle="Ask for a new module, an enhancement, or a change to something that already exists.">
        <template #actions>
          <AppButton as="link" :href="route('software-requests.create')"><PlusIcon class="h-4 w-4" />New request</AppButton>
        </template>
      </AppPageHeader>

      <div v-if="$page.props.flash?.success" class="rounded-lg border border-success-100 bg-success-50 px-4 py-3 text-sm text-success-700">{{ $page.props.flash.success }}</div>

      <div v-if="requests.length" class="flex flex-wrap items-center gap-1.5" role="tablist">
        <button
          v-for="f in FILTERS"
          :key="f.key"
          type="button"
          role="tab"
          :aria-selected="filter === f.key"
          :class="['rounded-full px-3 py-1.5 text-sm font-medium transition-colors', filter === f.key ? 'bg-indigo-900 text-white' : 'text-slate-600 hover:bg-slate-100']"
          @click="filter = f.key"
        >
          {{ f.label }}
          <span :class="['ml-1 text-xs', filter === f.key ? 'text-indigo-200' : 'text-slate-400']">{{ count(f.key) }}</span>
        </button>
      </div>

      <div v-if="shown.length" class="overflow-hidden rounded-2xl bg-white shadow-sm ring-1 ring-slate-200/70">
        <ul class="divide-y divide-slate-100">
          <li v-for="r in shown" :key="r.id">
            <Link :href="route('software-requests.show', r.id)" class="block px-5 py-4 transition-colors hover:bg-slate-50/70 focus:outline-none focus-visible:bg-slate-50">
              <div class="flex flex-wrap items-start justify-between gap-x-4 gap-y-1">
                <div class="min-w-0">
                  <p class="text-xs text-slate-400">{{ r.request_no }} · {{ TYPE_META[r.type]?.label }}</p>
                  <p class="mt-0.5 truncate text-sm font-semibold text-indigo-900">{{ r.title }}</p>
                </div>
                <p class="shrink-0 text-xs text-slate-400">{{ timeAgo(r.created_at) }}</p>
              </div>
              <div class="mt-3 max-w-md">
                <StatusStepper :status="r.status" compact />
                <p v-if="['submitted','triaged','approved','in_development','released','needs_info'].includes(r.status)" class="mt-1.5"><StatusPill :status="r.status" /></p>
              </div>
            </Link>
          </li>
        </ul>
      </div>

      <div v-else class="rounded-2xl bg-white shadow-sm ring-1 ring-slate-200/70">
        <EmptyState
          :icon="CodeBracketSquareIcon"
          :title="requests.length ? 'Nothing in this view' : 'No requests yet'"
          :subtitle="requests.length ? 'Try another filter.' : 'Describe what you need and attach your flowchart. The MIS team reviews every request.'"
        >
          <AppButton v-if="!requests.length" as="link" :href="route('software-requests.create')" class="mt-4"><PlusIcon class="h-4 w-4" />New request</AppButton>
        </EmptyState>
      </div>
    </div>
  </AdminLayout>
</template>
