<script setup>
import { Head } from '@inertiajs/vue3'
import VerifyShell from '@/Components/Verify/VerifyShell.vue'

const props = defineProps({
  activity: Object,
  name:     String,
  verified: Boolean,
})

function formatDate(d) {
  if (!d) return '—'
  return new Date(d + 'T00:00:00').toLocaleDateString('en-PH', {
    year: 'numeric', month: 'long', day: 'numeric',
  })
}
</script>

<template>
  <Head title="Certificate Verification" />

  <VerifyShell title="Certificate Verification" headline="Certificate Verified" sub="This certificate is authentic and system-generated.">
    <section class="rounded-2xl border border-[#DFE8F4] bg-white p-5 shadow-[0_10px_30px_rgba(10,42,94,.10)] break-words">
      <div class="space-y-3 text-sm">
        <div>
          <span class="text-xs text-slate-500 uppercase tracking-wide block">Awardee</span>
          <span class="font-semibold text-slate-800">{{ name }}</span>
        </div>
        <div>
          <span class="text-xs text-slate-500 uppercase tracking-wide block">Activity</span>
          <span class="font-medium text-slate-700">{{ activity.title }}</span>
        </div>
        <div v-if="activity.venue">
          <span class="text-xs text-slate-500 uppercase tracking-wide block">Venue</span>
          <span class="text-slate-700">{{ activity.venue }}</span>
        </div>
        <div>
          <span class="text-xs text-slate-500 uppercase tracking-wide block">Date</span>
          <span class="text-slate-700">
            {{ formatDate(activity.start_date) }}
            <span v-if="activity.end_date && activity.end_date !== activity.start_date">
              – {{ formatDate(activity.end_date) }}
            </span>
          </span>
        </div>
      </div>
    </section>
  </VerifyShell>
</template>
