<script setup>
import AppCard from '@/Components/AppCard.vue'

defineProps({ activity: { type: Array, default: () => [] } })

const when = (iso) => new Date(iso).toLocaleString('en-PH', { year: 'numeric', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' })
</script>

<template>
    <AppCard>
        <p class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Recent changes</p>
        <p v-if="!activity.length" class="mt-3 text-sm text-slate-500">Nothing has changed yet.</p>
        <ul v-else class="mt-3 divide-y divide-slate-100">
            <li v-for="a in activity" :key="a.id" class="flex gap-3 py-2.5">
                <span class="mt-1.5 h-2 w-2 shrink-0 rounded-full bg-indigo-500" />
                <div class="min-w-0">
                    <p class="text-sm font-medium text-slate-800">{{ a.label }}</p>
                    <p class="text-xs text-slate-500">
                        {{ when(a.at) }}<template v-if="a.device"> · {{ a.device }}</template><template v-if="a.ip"> · {{ a.ip }}</template>
                    </p>
                </div>
            </li>
        </ul>
        <p class="mt-3 text-xs text-slate-500">Don't recognise a change? Use "This wasn't me" in the email we sent, or contact an Administrator.</p>
    </AppCard>
</template>
