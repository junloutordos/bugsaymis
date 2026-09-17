<template>
  <Head :title="`CS Report — ${report.cs_no}`" />

  <div id="gcu-sr-root">
    <table id="gcu-sr-wrap">

      <!-- Repeating header -->
      <thead>
        <tr><td id="gcu-sr-head">
          <img src="/images/report_header.jpeg" style="width:100%; display:block;" />
        </td></tr>
      </thead>

      <!-- Repeating footer -->
      <tfoot>
        <tr><td id="gcu-sr-foot">
          <img src="/images/report_footer.jpeg" style="width:100%; display:block;" />
        </td></tr>
      </tfoot>

      <!-- Body -->
      <tbody>
        <tr><td id="gcu-sr-body">

          <!-- Document title -->
          <div class="doc-title">COUNSELING SESSION REPORT</div>

          <!-- CS metadata (top-right block) -->
          <div class="meta-block">
            <div class="meta-row"><span class="meta-label">CS No.:</span><span class="meta-value">{{ report.cs_no }}</span></div>
            <div class="meta-row"><span class="meta-label">Date Filed:</span><span class="meta-value">{{ fmtDate(report.date_filed) }}</span></div>
            <div class="meta-row"><span class="meta-label">School Year:</span><span class="meta-value">{{ report.school_year }}</span></div>
          </div>

          <!-- I. Client Profile -->
          <div class="section-title">I.&nbsp;&nbsp;Client Profile</div>

          <div class="client-row">
            <div class="client-name-block">
              <span class="field-label">Name:</span>
              <span class="field-value underline">{{ report.client_name }}</span>
            </div>
            <div class="client-age-block">
              <span class="field-label">Age:</span>
              <span class="field-value underline">{{ report.client_age ?? '' }}</span>
            </div>
            <div class="client-sex-block">
              <span class="field-label">Sex:</span>
              <span class="checkbox-item">
                <span class="checkbox-box">{{ report.client_sex === 'Male' ? '✓' : '' }}</span> Male
              </span>
              <span class="checkbox-item">
                <span class="checkbox-box">{{ report.client_sex === 'Female' ? '✓' : '' }}</span> Female
              </span>
            </div>
          </div>

          <div class="client-row" style="margin-top:6px;">
            <div class="client-name-block">
              <span class="field-label">Grade &amp; Section:</span>
              <span class="field-value underline">{{ report.grade_section ?? '' }}</span>
            </div>
            <div class="client-age-block">
              <span class="field-label">Batch:</span>
              <span class="field-value underline">{{ report.batch ?? '' }}</span>
            </div>
          </div>

          <!-- II. Referral Details/Strategies -->
          <div class="section-title" style="margin-top:10px;">II.&nbsp;&nbsp;Referral Details/Strategies</div>

          <div class="strategy-row">
            <span v-for="s in strategyOptions" :key="s" class="checkbox-item">
              <span class="checkbox-box">{{ (report.referral_strategies ?? []).includes(s) ? '✓' : '' }}</span>
              {{ s }}
            </span>
          </div>

          <!-- Concern -->
          <div class="field-block">
            <div class="field-label-standalone">Concern:</div>
            <div class="field-line">{{ report.concern ?? '' }}</div>
          </div>

          <!-- Difficulties Presented -->
          <div class="field-block">
            <div class="field-label-standalone">Difficulties Presented:</div>
            <div class="field-multiline">{{ report.difficulties_presented ?? '' }}</div>
          </div>

          <!-- Counselor's Notes -->
          <div class="field-block">
            <div class="field-label-standalone">Counselor's Notes:</div>
            <div class="field-multiline large">{{ report.counselor_notes ?? '' }}</div>
          </div>

          <!-- Accomplished by -->
          <div class="sig-section">
            <div class="sig-label-text">Accomplished by:</div>
            <div class="sig-box">
              <div class="sig-name">{{ report.accomplished_by_user?.name ?? '' }}</div>
              <div class="sig-position">{{ report.accomplished_by_user?.position ?? 'GSA I/ Life Coach' }}</div>
            </div>
          </div>

          <!-- Document control code -->
          <div class="doc-code">PSHS-13-F-GCU-01-Ver01-Rev0-08/03/26</div>

          <!-- Printed at meta -->
          <div class="print-meta">Printed: {{ printedAt }}</div>

        </td></tr>
      </tbody>
    </table>
  </div>
</template>

<script setup>
import { computed, onMounted } from 'vue'
import { Head } from '@inertiajs/vue3'

const props = defineProps({
  report:  Object,
  printer: Object,
})

const strategyOptions = ['Referral', 'Called-In', 'Walk-In', 'Case Conference', 'Homevisit']

const printedAt = computed(() => {
  const n = new Date(), p = v => String(v).padStart(2, '0')
  return `${n.getFullYear()}-${p(n.getMonth()+1)}-${p(n.getDate())} ${p(n.getHours())}:${p(n.getMinutes())}:${p(n.getSeconds())}`
})

function fmtDate(d) {
  if (!d) return '—'
  const [y, m, day] = String(d).slice(0, 10).split('-').map(Number)
  return new Date(y, m - 1, day).toLocaleDateString('en-PH', { month: 'long', day: 'numeric', year: 'numeric' })
}

onMounted(() => setTimeout(() => window.print(), 400))
</script>

<style>
* { box-sizing: border-box; margin: 0; padding: 0; }
html, body { background: #fff; }

#gcu-sr-root {
  font-family: Arial, Helvetica, sans-serif;
  font-size: 9.5px;
  color: #000;
}

#gcu-sr-wrap {
  width: 100%;
  border-collapse: collapse;
}

#gcu-sr-head,
#gcu-sr-foot {
  padding: 0 12mm;
}

#gcu-sr-body {
  padding: 10px 12mm;
  vertical-align: top;
}

/* ── Document title ─────────────────────────────────────────── */
.doc-title {
  text-align: center;
  font-size: 13px;
  font-weight: 900;
  text-decoration: underline;
  letter-spacing: .5px;
  margin-bottom: 10px;
}

/* ── CS metadata block (top-right) ─────────────────────────── */
.meta-block {
  float: right;
  border: 1px solid #999;
  padding: 4px 8px;
  margin: -6px 0 6px 12px;
  min-width: 160px;
}
.meta-row { display: flex; gap: 4px; margin-bottom: 2px; font-size: 9px; }
.meta-label { font-weight: 700; white-space: nowrap; }
.meta-value {
  flex: 1;
  border-bottom: 1px solid #000;
  min-width: 90px;
  padding-bottom: 1px;
}

/* ── Section titles ─────────────────────────────────────────── */
.section-title {
  font-weight: 700;
  font-size: 10px;
  margin: 8px 0 5px;
  clear: both;
}

/* ── Client profile ─────────────────────────────────────────── */
.client-row {
  display: flex;
  align-items: baseline;
  gap: 12px;
  flex-wrap: wrap;
}
.client-name-block { flex: 2; display: flex; align-items: baseline; gap: 4px; }
.client-age-block  { flex: 0 0 70px; display: flex; align-items: baseline; gap: 4px; }
.client-sex-block  { flex: 0 0 auto; display: flex; align-items: center; gap: 6px; }

.field-label { font-weight: 700; white-space: nowrap; font-size: 9.5px; }
.field-value { flex: 1; border-bottom: 1px solid #000; min-width: 60px; padding-bottom: 1px; font-size: 9.5px; }
.field-value.underline { border-bottom: 1px solid #000; }

/* ── Checkboxes ─────────────────────────────────────────────── */
.checkbox-item { display: inline-flex; align-items: center; gap: 3px; font-size: 9px; margin-right: 4px; }
.checkbox-box  {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 10px;
  height: 10px;
  border: 1px solid #000;
  font-size: 9px;
  line-height: 1;
}

/* ── Strategy row ───────────────────────────────────────────── */
.strategy-row { display: flex; flex-wrap: wrap; gap: 10px; margin-bottom: 8px; }

/* ── Field blocks ───────────────────────────────────────────── */
.field-block { margin-top: 6px; }
.field-label-standalone { font-weight: 700; font-size: 9.5px; margin-bottom: 2px; }
.field-line {
  border-bottom: 1px solid #000;
  min-height: 14px;
  padding-bottom: 2px;
  font-size: 9.5px;
}
.field-multiline {
  border: 1px solid #ccc;
  min-height: 40px;
  padding: 4px 6px;
  font-size: 9.5px;
  line-height: 1.5;
  white-space: pre-wrap;
  word-break: break-word;
}
.field-multiline.large { min-height: 80px; }

/* ── Signature section ──────────────────────────────────────── */
.sig-section { margin-top: 14px; }
.sig-label-text { font-size: 9.5px; margin-bottom: 4px; }
.sig-box {
  display: inline-block;
  width: 50%;
  text-align: center;
}
.sig-name {
  border-bottom: 1px solid #000;
  font-weight: 700;
  font-size: 9.5px;
  text-decoration: underline;
  text-transform: uppercase;
  min-height: 20px;
  padding-bottom: 2px;
}
.sig-position { font-size: 8.5px; margin-top: 2px; }

/* ── Document control code ────────────────────────────────────── */
.doc-code { font-size: 7px; color: #666; margin-top: 6px; }

.print-meta { font-size: 7px; color: #aaa; text-align: right; margin-top: 4px; }

/* ── Print media ────────────────────────────────────────────── */
@page { margin: 0.25in 0 0 0; }

@media print {
  html, body { margin: 0; padding: 0; }
}
</style>
