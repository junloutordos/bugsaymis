<script setup>
import { computed } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppTabs from '@/Components/AppTabs.vue'
import AppBadge from '@/Components/AppBadge.vue'
import EmptyState from '@/Components/EmptyState.vue'
import StatusPill from '@/Components/SoftwareRequests/StatusPill.vue'
import { TYPE_META, timeAgo } from '@/Components/SoftwareRequests/meta'
import { InboxIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ tab: String, counts: Object, requests: Array })

const tabs = computed(() => [
  { key: 'review', label: `Needs review (${props.counts.review})` },
  { key: 'needs_info', label: `Waiting on requester (${props.counts.needs_info})` },
  { key: 'approved', label: `Approved (${props.counts.approved})` },
  { key: 'in_development', label: `In development (${props.counts.in_development})` },
  { key: 'closed', label: `Closed (${props.counts.closed})` },
])

const RISK = { low: 'bg-slate-300', medium: 'bg-amber-500', high: 'bg-red-500' }
const EFFORT = { S: 'Small', M: 'Medium', L: 'Large' }

function go(key) { router.get(route('software-requests.manage.queue'), { tab: key }, { preserveState: false }) }
</script>

<template>
  <Head title="Software Request Queue" />
  <AdminLayout title="Software Request Queue">
    <div class="mx-auto max-w-6xl space-y-5">
      <AppPageHeader title="Software Request Queue" subtitle="Review the analysis, edit the plan, and decide what gets built." />

      <AppTabs :tabs="tabs" :model-value="tab" @update:model-value="go">
        <div v-if="requests.length" class="overflow-hidden rounded-2xl bg-white shadow-sm ring-1 ring-slate-200/70">
          <ul class="divide-y divide-slate-100">
            <li v-for="r in requests" :key="r.id">
              <Link :href="route('software-requests.manage.review', r.id)" class="grid grid-cols-1 items-center gap-x-4 gap-y-1 px-5 py-4 transition-colors hover:bg-slate-50/70 focus:outline-none focus-visible:bg-slate-50 md:grid-cols-[minmax(0,1fr)_auto]">
                <div class="min-w-0">
                  <p class="text-xs text-slate-400">{{ r.request_no }} · {{ TYPE_META[r.type]?.label }}<template v-if="r.urgency === 'high'"> · <span class="font-medium text-red-600">Urgent</span></template></p>
                  <p class="mt-0.5 truncate text-sm font-semibold text-indigo-900">{{ r.title }}</p>
                  <p class="mt-0.5 truncate text-xs text-slate-500">{{ r.requester }}<template v-if="r.division"> · {{ r.division }}</template> · {{ timeAgo(r.created_at) }}</p>
                </div>
                <div class="flex flex-wrap items-center gap-2 md:justify-end">
                  <span v-if="['pending','running'].includes(r.triage_status) && !r.effort" class="text-xs text-slate-400">Analysing…</span>
                  <span v-else-if="r.triage_status === 'failed' && !r.effort" class="text-xs text-red-600">Analysis failed</span>
                  <template v-else>
                    <AppBadge v-if="r.effort" color="slate">{{ EFFORT[r.effort] }}</AppBadge>
                    <span v-if="r.top_risk" class="inline-flex items-center gap-1.5 text-xs text-slate-500"><span :class="['h-2 w-2 rounded-full', RISK[r.top_risk]]"></span>{{ r.top_risk }} risk</span>
                  </template>
                  <StatusPill :status="r.status" />
                </div>
              </Link>
            </li>
          </ul>
        </div>
        <div v-else class="rounded-2xl bg-white shadow-sm ring-1 ring-slate-200/70">
          <EmptyState :icon="InboxIcon" title="Nothing here" subtitle="New requests appear in Needs review once they are filed." />
        </div>
      </AppTabs>
    </div>
  </AdminLayout>
</template>
