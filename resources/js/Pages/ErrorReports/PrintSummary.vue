<template>
  <Head title="Error Reports Summary" />

  <div id="err-sum-root">
    <table id="err-sum-wrap">
      <thead>
        <tr><td id="err-sum-head">
          <img src="/images/report_header.jpeg" style="width:100%; display:block;" />
        </td></tr>
      </thead>

      <tfoot>
        <tr><td id="err-sum-foot">
          <img src="/images/report_footer.jpeg" style="width:100%; display:block;" />
        </td></tr>
      </tfoot>

      <tbody>
        <tr><td id="err-sum-body">

          <div style="text-align:center; margin:10px 0 12px;">
            <h2 style="font-size:13pt; font-weight:bold; letter-spacing:1px; margin:0;">ERROR REPORTS SUMMARY</h2>
            <p style="margin:4px 0 0; font-size:10pt;">{{ periodLabel }}</p>
          </div>

          <table class="es-table">
            <tbody>
              <tr><td class="es-label">Total Reports</td><td class="es-value">{{ stats.summary.total }}</td></tr>
              <tr><td class="es-label">Open</td><td class="es-value">{{ stats.summary.open }}</td></tr>
              <tr><td class="es-label">In Progress</td><td class="es-value">{{ stats.summary.in_progress }}</td></tr>
              <tr><td class="es-label">Resolved</td><td class="es-value">{{ stats.summary.resolved }}</td></tr>
              <tr><td class="es-label">Critical/High Still Open</td><td class="es-value">{{ stats.summary.critical_or_high_open }}</td></tr>
              <tr><td class="es-label">Average Resolution Time</td><td class="es-value">{{ stats.summary.avg_resolution_hours !== null ? stats.summary.avg_resolution_hours + ' hours' : '—' }}</td></tr>
            </tbody>
          </table>

          <p class="es-heading">By Priority</p>
          <table class="es-table">
            <tbody>
              <tr><td class="es-label">Low</td><td class="es-value">{{ stats.by_priority.low }}</td></tr>
              <tr><td class="es-label">Medium</td><td class="es-value">{{ stats.by_priority.medium }}</td></tr>
              <tr><td class="es-label">High</td><td class="es-value">{{ stats.by_priority.high }}</td></tr>
              <tr><td class="es-label">Critical</td><td class="es-value">{{ stats.by_priority.critical }}</td></tr>
            </tbody>
          </table>

          <p class="es-heading">Top Reported Pages</p>
          <table class="es-table">
            <tbody>
              <tr v-for="p in stats.top_pages" :key="p.page_url">
                <td class="es-label" style="text-align:left;">{{ p.page_url }}</td>
                <td class="es-value">{{ p.count }}</td>
              </tr>
              <tr v-if="!stats.top_pages.length"><td colspan="2" class="es-label" style="text-align:center; color:#aaa;">No page data yet.</td></tr>
            </tbody>
          </table>

        </td></tr>
      </tbody>
    </table>
  </div>
</template>

<script setup>
import { computed, onMounted } from 'vue'
import { Head } from '@inertiajs/vue3'

const props = defineProps({
  stats: { type: Object, required: true },
})

const periodLabel = computed(() => {
  if (props.stats.range === 'all') return 'All Time'
  return `${fmtDate(props.stats.date_from)} – ${fmtDate(props.stats.date_to)}`
})

function fmtDate(d) {
  if (!d) return '—'
  return new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' })
}

onMounted(() => setTimeout(() => window.print(), 400))
</script>

<style>
* { box-sizing: border-box; }
html, body { margin: 0; padding: 0; background: #fff; }

#err-sum-root { font-family: Arial, Helvetica, sans-serif; font-size: 9.5pt; color: #000; }
#err-sum-wrap { width: 100%; border-collapse: collapse; }
#err-sum-head, #err-sum-foot { padding: 0 0.75in; }
#err-sum-body { padding: 10px 0.75in; vertical-align: top; }

.es-heading { font-size: 10pt; font-weight: 700; margin: 16px 0 6px; }

.es-table { width: 100%; border-collapse: collapse; margin-bottom: 6px; }
.es-table td { border: 1.5px solid #000; padding: 4px 8px; font-size: 9pt; }
.es-label { font-weight: 600; }
.es-value { text-align: right; width: 100px; font-weight: 700; }

@page { margin: 0.25in 0 0 0; }
@media print { body { margin: 0; } }
</style>
