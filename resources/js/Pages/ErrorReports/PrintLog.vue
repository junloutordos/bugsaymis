<template>
  <Head title="Error Reports Log" />

  <div id="err-log-root">
    <table id="err-log-wrap">
      <thead>
        <tr><td id="err-log-head">
          <img src="/images/report_header.jpeg" style="width:100%; display:block;" />
        </td></tr>
      </thead>

      <tfoot>
        <tr><td id="err-log-foot">
          <img src="/images/report_footer.jpeg" style="width:100%; display:block;" />
        </td></tr>
      </tfoot>

      <tbody>
        <tr><td id="err-log-body">

          <div style="text-align:center; margin:10px 0 12px;">
            <h2 style="font-size:13pt; font-weight:bold; letter-spacing:1px; margin:0;">ERROR REPORTS LOG</h2>
            <p style="margin:4px 0 0; font-size:10pt;">{{ periodLabel }}</p>
            <p v-if="activeFiltersLabel" style="margin:2px 0 0; font-size:8.5pt; color:#555;">{{ activeFiltersLabel }}</p>
          </div>

          <table class="el-table">
            <thead>
              <tr>
                <th class="el-col-no">Report No</th>
                <th class="el-col-title">Title</th>
                <th class="el-col-reporter">Reporter</th>
                <th class="el-col-reporter">Assigned to</th>
                <th class="el-col-priority">Priority</th>
                <th class="el-col-status">Status</th>
                <th class="el-col-date">Filed</th>
                <th class="el-col-date">Resolved</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="r in reports" :key="r.id" class="el-data-row">
                <td class="el-col-no">{{ r.report_no }}</td>
                <td class="el-col-title">{{ r.title }}</td>
                <td class="el-col-reporter">{{ r.reporter?.name ?? '—' }}</td>
                <td class="el-col-reporter">{{ r.assignee_name ?? '—' }}</td>
                <td class="el-col-priority">{{ r.priority.toUpperCase() }}</td>
                <td class="el-col-status">{{ statusLabel(r.status) }}</td>
                <td class="el-col-date">{{ fmtDate(r.created_at) }}</td>
                <td class="el-col-date">{{ r.resolved_at ? fmtDate(r.resolved_at) : '—' }}</td>
              </tr>
              <tr v-if="!reports.length">
                <td colspan="8" class="el-no-data">No error reports match this filter.</td>
              </tr>
            </tbody>
            <tfoot>
              <tr class="el-total-row">
                <td colspan="7" style="text-align:right; padding-right:6px;">Total Reports:</td>
                <td>{{ reports.length }}</td>
              </tr>
            </tfoot>
          </table>

          <div class="el-sig-row">
            <div class="el-sig-box">
              <div class="el-sig-line"></div>
              <div class="el-sig-sub">Prepared by (MIS)</div>
            </div>
            <div class="el-sig-box">
              <div class="el-sig-line"></div>
              <div class="el-sig-sub">Reviewed by (MIS Head)</div>
            </div>
          </div>

        </td></tr>
      </tbody>
    </table>
  </div>
</template>

<script setup>
import { computed, onMounted } from 'vue'
import { Head } from '@inertiajs/vue3'

const props = defineProps({
  reports: { type: Array, default: () => [] },
  filters: { type: Object, default: () => ({}) },
})

const periodLabel = computed(() => {
  if (props.filters.date_from || props.filters.date_to) {
    return `${props.filters.date_from ? fmtDate(props.filters.date_from) : 'Start'} – ${props.filters.date_to ? fmtDate(props.filters.date_to) : 'Today'}`
  }
  return 'All Time'
})

const activeFiltersLabel = computed(() => {
  const parts = []
  if (props.filters.status)   parts.push(`Status: ${statusLabel(props.filters.status)}`)
  if (props.filters.priority) parts.push(`Priority: ${props.filters.priority[0].toUpperCase()}${props.filters.priority.slice(1)}`)
  if (props.filters.kind)     parts.push(props.filters.kind === 'help_request' ? 'Help requests' : 'Bugs')
  if (props.filters.evidence) parts.push(`Evidence: ${props.filters.evidence.replace(/_/g, ' ')}`)
  if (props.filters.classification) parts.push(`Class: ${props.filters.classification.replace(/_/g, ' ')}`)
  if (props.filters.assignee) parts.push(props.filters.assignee === 'unassigned' ? 'Unassigned' : 'Assigned filter on')
  if (props.filters.search)   parts.push(`Search: "${props.filters.search}"`)
  return parts.join(' · ')
})

function statusLabel(s) {
  return { open: 'Open', in_progress: 'In Progress', resolved: 'Resolved' }[s] ?? s
}

function fmtDate(iso) {
  if (!iso) return '—'
  return new Date(iso).toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' })
}

onMounted(() => setTimeout(() => window.print(), 400))
</script>

<style>
* { box-sizing: border-box; }
html, body { margin: 0; padding: 0; background: #fff; }

#err-log-root { font-family: Arial, Helvetica, sans-serif; font-size: 9.5pt; color: #000; }
#err-log-wrap { width: 100%; border-collapse: collapse; }
#err-log-head, #err-log-foot { padding: 0 0.75in; }
#err-log-body { padding: 10px 0.75in; vertical-align: top; }

.el-table { width: 100%; border-collapse: collapse; margin-bottom: 6px; }
.el-table th, .el-table td { border: 1.5px solid #000; padding: 3px 5px; text-align: center; font-size: 8.5pt; line-height: 1.3; }
.el-table th { font-weight: 700; background: #f0f0f0; }

.el-col-no       { width: 90px; }
.el-col-title    { width: auto; text-align: left !important; }
.el-col-reporter { width: 110px; }
.el-col-priority { width: 60px; }
.el-col-status   { width: 75px; }
.el-col-date     { width: 75px; }

.el-total-row td { font-weight: 700; font-size: 8.5pt; border-top: 2px solid #000; }
.el-no-data { color: #aaa; padding: 14px !important; }

.el-sig-row { display: flex; gap: 60px; margin-top: 24px; }
.el-sig-box { min-width: 220px; }
.el-sig-line { border-bottom: 1px solid #000; min-height: 30px; }
.el-sig-sub { font-size: 8.5pt; text-align: center; margin-top: 3px; }

@page { margin: 0.25in 0 0 0; }
@media print {
  body { margin: 0; }
  .el-data-row { break-inside: avoid; page-break-inside: avoid; }
}
</style>
