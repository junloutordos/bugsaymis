<template>
  <Head :title="`Pending Approvals${activeLabel ? ' — ' + activeLabel : ''}`" />

  <div id="aip-root">
    <div class="aip-toolbar">
      <button type="button" class="aip-btn" @click="printNow">Print</button>
    </div>

    <table id="aip-wrap">
      <thead>
        <tr><td id="aip-head">
          <img src="/images/report_header.jpeg" style="width:100%; display:block;" />
        </td></tr>
      </thead>

      <tfoot>
        <tr><td id="aip-foot">
          <img src="/images/report_footer.jpeg" style="width:100%; display:block;" />
        </td></tr>
      </tfoot>

      <tbody>
        <tr><td id="aip-body">

          <div class="aip-title">
            <h2>PENDING APPROVALS<template v-if="activeLabel"> — {{ activeLabel.toUpperCase() }}</template></h2>
            <p class="aip-meta">
              Printed by <strong>{{ printedBy.name }}</strong><template v-if="printedBy.position">, {{ printedBy.position }}</template>
              · {{ printedAtLabel }}
            </p>
            <p class="aip-meta">Total pending: <strong>{{ totalCount }}</strong></p>
            <p v-if="allStages" class="aip-meta">Scope: <strong>all stages</strong> (administrator view)</p>
            <p v-else-if="stageLabel" class="aip-meta">Pending for: <strong>{{ stageLabel }}</strong></p>
          </div>

          <p v-if="tabs.length === 0" class="aip-empty">
            No pending items<template v-if="!allStages"> at your approval level</template>.
          </p>

          <section v-for="tab in tabs" :key="tab.type" class="aip-section">
            <h3>{{ tab.label }} <span>({{ tab.count }})</span></h3>
            <table class="aip-table">
              <thead>
                <tr>
                  <th class="aip-c-num">#</th>
                  <th class="aip-c-ref">Reference No.</th>
                  <th class="aip-c-req">Requester</th>
                  <th>Summary</th>
                  <th class="aip-c-det">Schedule / Details</th>
                  <th class="aip-c-date">Date Filed</th>
                  <th class="aip-c-status">Status</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="(item, i) in tab.items" :key="item.id">
                  <td class="aip-c-num">{{ i + 1 }}</td>
                  <td class="aip-c-ref">{{ item.reference_no ?? '—' }}</td>
                  <td class="aip-c-req">{{ item.requester_name ?? '—' }}</td>
                  <td>{{ item.summary || '—' }}</td>
                  <td class="aip-c-det">
                    <template v-if="item.details?.length"><div v-for="d in item.details" :key="d.label">{{ d.label }}: <strong>{{ d.value }}</strong></div></template>
                    <template v-else>—</template>
                  </td>
                  <td class="aip-c-date">{{ fmtDate(item.filed_at) }}</td>
                  <td class="aip-c-status">{{ item.status ?? '—' }}</td>
                </tr>
              </tbody>
            </table>
          </section>

        </td></tr>
      </tbody>
    </table>
  </div>
</template>

<script setup>
import { computed, onMounted } from 'vue'
import { Head } from '@inertiajs/vue3'

const props = defineProps({
  tabs:       { type: Array, default: () => [] },
  totalCount: { type: Number, default: 0 },
  activeType: { type: String, default: null },
  allStages:  { type: Boolean, default: false },
  stageLabel: { type: String, default: null },
  printedBy:  { type: Object, required: true },
  printedAt:  { type: String, required: true },
})

// A single-tab print is titled with that tab's label. When that tab has no
// items it is absent from `tabs`, so fall back to no suffix.
const activeLabel = computed(() => (props.activeType ? props.tabs[0]?.label ?? null : null))

const printedAtLabel = computed(() =>
  new Date(props.printedAt).toLocaleString('en-PH', {
    year: 'numeric', month: 'long', day: 'numeric', hour: 'numeric', minute: '2-digit',
  })
)

function fmtDate(d) {
  if (!d) return '—'
  return new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' })
}

function printNow() {
  window.print()
}

onMounted(() => setTimeout(() => window.print(), 400))
</script>

<style>
* { box-sizing: border-box; }
html, body { margin: 0; padding: 0; background: #fff; }
#aip-root {
  font-family: Arial, Helvetica, sans-serif;
  font-size: 9pt;
  color: #000;
}
.aip-toolbar { padding: 10px 0.75in 0; text-align: right; }
.aip-btn {
  background: #4f46e5; color: #fff; border: 0; border-radius: 8px;
  padding: 8px 16px; font-size: 13px; font-weight: 500; cursor: pointer;
}
.aip-btn:hover { background: #4338ca; }
#aip-wrap { width: 100%; border-collapse: collapse; }
#aip-head, #aip-foot { padding: 0 0.75in; }
#aip-body { padding: 10px 0.75in; vertical-align: top; }
.aip-title { text-align: center; margin: 10px 0 14px; }
.aip-title h2 { font-size: 13pt; font-weight: bold; letter-spacing: 1px; margin: 0 0 4px; }
.aip-meta { margin: 2px 0; font-size: 8.5pt; }
.aip-empty { text-align: center; padding: 24px; color: #777; }
.aip-section { margin-bottom: 16px; }
.aip-section h3 { font-size: 10pt; margin: 0 0 5px; text-transform: uppercase; }
.aip-section h3 span { font-weight: normal; }
.aip-table { width: 100%; border-collapse: collapse; }
.aip-table th, .aip-table td { border: 1px solid #000; padding: 3px 6px; font-size: 8.5pt; vertical-align: top; }
.aip-table th { font-weight: 700; background: #f5f5f5; text-align: center; }
.aip-c-det { width: 30%; }
.aip-c-num { width: 28px; text-align: center; }
.aip-c-ref { width: 95px; white-space: nowrap; }
.aip-c-req { width: 120px; }
.aip-c-date { width: 80px; white-space: nowrap; }
.aip-c-status { width: 105px; }
@page { size: landscape; margin: 0.25in 0 0 0; }
@media print {
  .aip-toolbar { display: none; }
  .aip-table thead { display: table-header-group; }
  tr { break-inside: avoid; page-break-inside: avoid; }
  .aip-section h3 { break-after: avoid; }
}
</style>
