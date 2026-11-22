<template>
  <Head title="Software Requests Log" />

  <div id="swr-log-root">
    <table id="swr-log-wrap">
      <thead>
        <tr><td id="swr-log-head"><img src="/images/report_header.jpeg" style="width:100%; display:block;" /></td></tr>
      </thead>
      <tfoot>
        <tr><td id="swr-log-foot"><img src="/images/report_footer.jpeg" style="width:100%; display:block;" /></td></tr>
      </tfoot>
      <tbody>
        <tr><td id="swr-log-body">
          <div style="text-align:center; margin:10px 0 12px;">
            <h2 style="font-size:13pt; font-weight:bold; letter-spacing:1px; margin:0;">SOFTWARE REQUESTS LOG</h2>
            <p style="margin:4px 0 0; font-size:10pt;">{{ periodLabel }}</p>
            <p v-if="filtersLabel" style="margin:2px 0 0; font-size:8.5pt; color:#555;">{{ filtersLabel }}</p>
          </div>

          <table class="sl-table">
            <thead>
              <tr>
                <th class="sl-no">Request No</th>
                <th class="sl-title">Title</th>
                <th>Type</th>
                <th>Requester</th>
                <th>Urgency</th>
                <th>Effort</th>
                <th>Risk</th>
                <th>Status</th>
                <th class="sl-date">Filed</th>
                <th class="sl-date">Decided</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="r in requests" :key="r.id" class="sl-row">
                <td class="sl-no">{{ r.request_no }}</td>
                <td class="sl-title">{{ r.title }}</td>
                <td>{{ TYPE_META[r.type]?.label ?? r.type }}</td>
                <td>{{ r.requester ?? '—' }}<template v-if="r.division"><br /><span class="sl-sub">{{ r.division }}</span></template></td>
                <td>{{ URGENCY_META[r.urgency]?.label ?? r.urgency }}</td>
                <td>{{ EFFORT[r.effort] ?? '—' }}</td>
                <td>{{ r.top_risk ? cap(r.top_risk) : '—' }}</td>
                <td>{{ STATUS_META[r.status]?.label ?? r.status }}</td>
                <td class="sl-date">{{ formatDate(r.created_at) }}</td>
                <td class="sl-date">{{ formatDate(r.decided_at) }}</td>
              </tr>
              <tr v-if="!requests.length"><td colspan="10" class="sl-none">No software requests match this filter.</td></tr>
            </tbody>
            <tfoot>
              <tr class="sl-total"><td colspan="9" style="text-align:right; padding-right:6px;">Total Requests:</td><td>{{ requests.length }}</td></tr>
            </tfoot>
          </table>

          <p class="sl-printed">Printed {{ printedOn }}<template v-if="printed_by"> by {{ printed_by }}</template></p>

          <div class="sl-sig-row">
            <div class="sl-sig-box"><div class="sl-sig-line"></div><div class="sl-sig-sub">Prepared by (MIS)</div></div>
            <div class="sl-sig-box"><div class="sl-sig-line"></div><div class="sl-sig-sub">Reviewed by (MIS Head)</div></div>
          </div>
        </td></tr>
      </tbody>
    </table>
  </div>
</template>

<script setup>
import { computed, onMounted } from 'vue'
import { Head } from '@inertiajs/vue3'
import { TYPE_META, URGENCY_META, STATUS_META, formatDate } from '@/Components/SoftwareRequests/meta'

const props = defineProps({
  requests: { type: Array, default: () => [] },
  filters: { type: Object, default: () => ({}) },
  divisions: { type: Object, default: () => ({}) },
  printed_by: { type: String, default: null },
})

const EFFORT = { S: 'Small', M: 'Medium', L: 'Large' }
const TABS = { review: 'Needs review', needs_info: 'Waiting on requester', approved: 'Approved', in_development: 'In development', closed: 'Closed', all: 'All requests' }
const cap = (s) => s.charAt(0).toUpperCase() + s.slice(1)
const printedOn = new Date().toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })

const periodLabel = computed(() => (props.filters.date_from || props.filters.date_to)
  ? `${props.filters.date_from ? formatDate(props.filters.date_from) : 'Start'} – ${props.filters.date_to ? formatDate(props.filters.date_to) : 'Today'}`
  : 'All Time')

const filtersLabel = computed(() => {
  const f = props.filters
  const parts = [`Queue: ${TABS[f.tab] ?? 'Needs review'}`]
  if (f.type) parts.push(`Type: ${TYPE_META[f.type]?.label ?? f.type}`)
  if (f.urgency) parts.push(`Urgency: ${URGENCY_META[f.urgency]?.label ?? f.urgency}`)
  if (f.status) parts.push(`Status: ${STATUS_META[f.status]?.label ?? f.status}`)
  if (f.effort) parts.push(`Effort: ${EFFORT[f.effort]}`)
  if (f.risk) parts.push(`Risk: ${f.risk === 'none' ? 'none noted' : f.risk}`)
  if (f.triage_status) parts.push(`Analysis: ${f.triage_status}`)
  if (f.division) parts.push(`Division: ${props.divisions[f.division] ?? f.division}`)
  if (f.search) parts.push(`Search: "${f.search}"`)
  return parts.join(' · ')
})

onMounted(() => setTimeout(() => window.print(), 400))
</script>

<style>
* { box-sizing: border-box; }
html, body { margin: 0; padding: 0; background: #fff; }
#swr-log-root { font-family: Arial, Helvetica, sans-serif; font-size: 9.5pt; color: #000; }
#swr-log-wrap { width: 100%; border-collapse: collapse; }
#swr-log-head, #swr-log-foot { padding: 0 0.5in; }
#swr-log-body { padding: 10px 0.5in; vertical-align: top; }
.sl-table { width: 100%; border-collapse: collapse; margin-bottom: 6px; }
.sl-table th, .sl-table td { border: 1.5px solid #000; padding: 3px 5px; text-align: center; font-size: 8pt; line-height: 1.3; }
.sl-table th { font-weight: 700; background: #f0f0f0; }
.sl-no { width: 80px; }
.sl-title { text-align: left !important; }
.sl-date { width: 70px; }
.sl-sub { color: #666; font-size: 7.5pt; }
.sl-total td { font-weight: 700; border-top: 2px solid #000; }
.sl-none { color: #aaa; padding: 14px !important; }
.sl-printed { font-size: 8pt; color: #555; margin: 6px 0 0; }
.sl-sig-row { display: flex; gap: 60px; margin-top: 24px; }
.sl-sig-box { min-width: 220px; }
.sl-sig-line { border-bottom: 1px solid #000; min-height: 30px; }
.sl-sig-sub { font-size: 8.5pt; text-align: center; margin-top: 3px; }
@page { size: A4 landscape; margin: 0.25in 0 0 0; }
@media print { body { margin: 0; } .sl-row { break-inside: avoid; page-break-inside: avoid; } }
</style>
