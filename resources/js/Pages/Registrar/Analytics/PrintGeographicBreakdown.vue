<template>
  <Head title="Geographic Origin of Scholars — Print" />

  <div id="geo-print-root">
    <table id="geo-pt-wrap">

      <!-- Repeating header on every page (same official letterhead as WFH accomplishment prints) -->
      <thead>
        <tr><td id="geo-pt-head">
          <img src="/images/report_header.jpeg" style="width:100%; display:block;" />
        </td></tr>
      </thead>

      <!-- Repeating footer on every page -->
      <tfoot>
        <tr><td id="geo-pt-foot">
          <img src="/images/report_footer.jpeg" style="width:100%; display:block;" />
        </td></tr>
      </tfoot>

      <!-- Body -->
      <tbody>
        <tr><td id="geo-pt-body">

          <!-- Report title -->
          <div style="text-align:center; margin:10px 0 12px;">
            <h2 style="font-size:13pt; font-weight:bold; letter-spacing:1px; margin:0;">GEOGRAPHIC ORIGIN OF SCHOLARS</h2>
            <p style="font-size:10pt; font-weight:600; margin:4px 0 0;">S.Y. {{ schoolYearName ?? '—' }}</p>
          </div>

          <!-- Caraga Region -->
          <div style="margin:14px 0 6px;">
            <h3 style="font-size:11pt; font-weight:bold; margin:0;">CARAGA REGION</h3>
          </div>
          <table class="geo-main-table">
            <thead>
              <tr>
                <th class="geo-col-province">PROVINCE</th>
                <th class="geo-col-city">MUNICIPALITY / CITY</th>
                <th class="geo-col-count">STUDENTS</th>
              </tr>
            </thead>
            <tbody>
              <template v-for="province in breakdown.caraga" :key="province.code">
                <tr v-for="(city, idx) in province.cities" :key="city.code" class="geo-data-row">
                  <td v-if="idx === 0" :rowspan="province.cities.length + (province.unidentified_count ? 1 : 0)" class="geo-col-province geo-province-cell">
                    {{ province.name }}<br /><span class="geo-province-total">({{ province.total }})</span>
                  </td>
                  <td class="geo-col-city">{{ city.name }}</td>
                  <td class="geo-col-count">{{ city.count }}</td>
                </tr>
                <tr v-if="province.unidentified_count" class="geo-data-row">
                  <td v-if="!province.cities.length" class="geo-col-province geo-province-cell">{{ province.name }}<br /><span class="geo-province-total">({{ province.total }})</span></td>
                  <td class="geo-col-city">Unidentified city</td>
                  <td class="geo-col-count">{{ province.unidentified_count }}</td>
                </tr>
                <tr v-if="!province.cities.length && !province.unidentified_count" class="geo-data-row">
                  <td class="geo-col-province geo-province-cell">{{ province.name }}<br /><span class="geo-province-total">(0)</span></td>
                  <td class="geo-col-city" colspan="2">No municipalities/cities on record</td>
                </tr>
              </template>
            </tbody>
          </table>

          <!-- Other Provinces -->
          <template v-if="breakdown.other?.length">
            <div style="margin:14px 0 6px;">
              <h3 style="font-size:11pt; font-weight:bold; margin:0;">OTHER PROVINCES</h3>
            </div>
            <table class="geo-main-table">
              <thead>
                <tr>
                  <th class="geo-col-province">PROVINCE</th>
                  <th class="geo-col-city">MUNICIPALITY / CITY</th>
                  <th class="geo-col-count">STUDENTS</th>
                </tr>
              </thead>
              <tbody>
                <template v-for="province in breakdown.other" :key="province.code">
                  <tr v-for="(city, idx) in province.cities" :key="city.code" class="geo-data-row">
                    <td v-if="idx === 0" :rowspan="province.cities.length + (province.unidentified_count ? 1 : 0)" class="geo-col-province geo-province-cell">
                      {{ province.name }}<br /><span class="geo-province-total">({{ province.total }})</span>
                    </td>
                    <td class="geo-col-city">{{ city.name }}</td>
                    <td class="geo-col-count">{{ city.count }}</td>
                  </tr>
                  <tr v-if="province.unidentified_count" class="geo-data-row">
                    <td v-if="!province.cities.length" class="geo-col-province geo-province-cell">{{ province.name }}<br /><span class="geo-province-total">({{ province.total }})</span></td>
                    <td class="geo-col-city">Unidentified city</td>
                    <td class="geo-col-count">{{ province.unidentified_count }}</td>
                  </tr>
                </template>
              </tbody>
            </table>
          </template>

          <!-- Signatures -->
          <div class="geo-sig-row">
            <div class="geo-sig-box">
              <div class="geo-sig-line">{{ generatedBy?.toUpperCase() ?? '' }}</div>
              <div class="geo-sig-sub">Prepared by</div>
            </div>
            <div class="geo-sig-box">
              <div class="geo-sig-line"></div>
              <div class="geo-sig-sub">Noted by</div>
            </div>
          </div>

        </td></tr>
      </tbody>
    </table>
  </div>
</template>

<script setup>
import { onMounted } from 'vue'
import { Head } from '@inertiajs/vue3'

const props = defineProps({
  breakdown:      Object,
  schoolYearName: { type: String, default: null },
  generatedBy:    { type: String, default: null },
})

onMounted(() => setTimeout(() => window.print(), 400))
</script>

<style>
* { box-sizing: border-box; }
html, body { margin: 0; padding: 0; background: #fff; }

#geo-print-root {
  font-family: Arial, Helvetica, sans-serif;
  font-size: 9.5pt;
  color: #000;
}

#geo-pt-wrap {
  width: 100%;
  border-collapse: collapse;
}

#geo-pt-head,
#geo-pt-foot {
  padding: 0 0.75in;
}

#geo-pt-body {
  padding: 10px 0.75in;
  vertical-align: top;
}

/* ── Breakdown table ── */
.geo-main-table {
  width: 100%;
  border-collapse: collapse;
  margin-bottom: 4px;
}
.geo-main-table th,
.geo-main-table td {
  border: 1.5px solid #000;
  padding: 3px 6px;
  vertical-align: top;
  font-size: 9pt;
  line-height: 1.4;
}
.geo-main-table th {
  font-weight: 700;
  text-align: center;
  background: #f5f5f5;
}

.geo-col-province { width: 30%; text-align: center; }
.geo-col-city     { width: 50%; }
.geo-col-count    { width: 20%; text-align: center; }
.geo-province-cell { font-weight: 700; vertical-align: middle; text-align: center; }
.geo-province-total { font-weight: 400; font-size: 8pt; color: #555; }

/* ── Signatures ── */
.geo-sig-row  { display: flex; gap: 60px; margin-top: 24px; break-inside: avoid; page-break-inside: avoid; }
.geo-sig-box  { min-width: 220px; }
.geo-sig-line { border-bottom: 1px solid #000; min-height: 30px; text-align: center; font-weight: 700; font-size: 9pt; padding-bottom: 2px; }
.geo-sig-sub  { font-size: 8.5pt; text-align: center; margin-top: 3px; }

/* ── Print ── */
@page { margin: 0.25in 0 0 0; }

@media print {
  body          { margin: 0; }
  .geo-data-row { break-inside: avoid; page-break-inside: avoid; }
}
</style>
