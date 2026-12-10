<script setup>
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import { ArrowRightIcon, DocumentTextIcon } from '@heroicons/vue/24/outline'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import StatusStepper from '@/Components/Delegation/StatusStepper.vue'
import { fmtDate, statusColor, daysLeft } from '@/Utils/delegation'

const props = defineProps({
  request: { type: Object, required: true },
  perspective: { type: String, default: 'outgoing' }, // outgoing | incoming
})
defineEmits(['respond'])

const other = computed(() => (props.perspective === 'incoming' ? props.request.delegator : props.request.delegate))
const heading = computed(() => (props.perspective === 'incoming' ? `You act for ${other.value?.name}` : `${other.value?.name} acts for the approver`))
const ending = computed(() => props.request.in_force ? daysLeft(props.request.ends_on) : null)
const needsMyAnswer = computed(() => props.perspective === 'incoming' && props.request.status === 'pending_acceptance')
</script>

<template>
  <article class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm sm:p-5" :class="request.in_force ? 'ring-1 ring-indigo-200' : ''">
    <header class="flex items-start justify-between gap-3">
      <div class="min-w-0">
        <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-500">{{ request.request_no }}</p>
        <h3 class="mt-0.5 truncate text-sm font-semibold text-slate-900 sm:text-base">{{ heading }}</h3>
        <p v-if="other?.position" class="truncate text-xs text-slate-500">{{ other.position }}</p>
      </div>
      <AppBadge :color="request.in_force ? 'indigo' : statusColor(request.status)">{{ request.in_force ? 'In force' : request.status_label }}</AppBadge>
    </header>

    <dl class="mt-4 grid grid-cols-1 gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
      <div>
        <dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Period</dt>
        <dd class="mt-0.5 text-slate-800">{{ fmtDate(request.starts_on) }} – {{ fmtDate(request.ends_on) }}
          <span v-if="ending !== null && ending <= 3" class="ml-1 text-xs font-medium text-amber-600">· ends in {{ Math.max(ending, 0) }} day{{ ending === 1 ? '' : 's' }}</span>
        </dd>
      </div>
      <div>
        <dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Special Order</dt>
        <dd class="mt-0.5 flex items-center gap-1.5 text-slate-800"><DocumentTextIcon class="h-4 w-4 shrink-0 text-indigo-600" /><span class="truncate">{{ request.so.number || '—' }}</span></dd>
      </div>
    </dl>

    <div class="mt-4"><StatusStepper :request="request" /></div>

    <footer class="mt-4 flex flex-col gap-2 border-t border-slate-100 pt-3 sm:flex-row sm:items-center sm:justify-between">
      <div v-if="needsMyAnswer" class="flex gap-2">
        <AppButton size="sm" class="flex-1 justify-center sm:flex-none" @click="$emit('respond', { request, accept: true })">Accept</AppButton>
        <AppButton size="sm" variant="secondary" class="flex-1 justify-center sm:flex-none" @click="$emit('respond', { request, accept: false })">Decline</AppButton>
      </div>
      <span v-else class="text-xs text-slate-400">Filed by {{ request.filed_by }}</span>
      <Link :href="route('delegation.requests.show', request.id)" class="inline-flex items-center justify-center gap-1 text-sm font-medium text-indigo-600 hover:text-indigo-700">
        Details <ArrowRightIcon class="h-4 w-4" />
      </Link>
    </footer>
  </article>
</template>
