<template>
  <Head title="Changelog — Print" />

  <div id="cl-print-root">
    <table id="cl-print-wrap">
      <thead>
        <tr><td id="cl-print-head">
          <img src="/images/report_header.jpeg" style="width:100%; display:block;" />
        </td></tr>
      </thead>

      <tfoot>
        <tr><td id="cl-print-foot">
          <img src="/images/report_footer.jpeg" style="width:100%; display:block;" />
        </td></tr>
      </tfoot>

      <tbody>
        <tr><td id="cl-print-body">

          <div style="text-align:center; margin:10px 0 16px;">
            <h2 style="font-size:13pt; font-weight:bold; letter-spacing:1px; margin:0;">CHANGELOG</h2>
            <p style="margin:4px 0 0; font-size:10pt;">
              Current version v{{ currentVersion }} — {{ versions.length }} release{{ versions.length === 1 ? '' : 's' }} on record
            </p>
          </div>

          <div v-for="entry in versions" :key="entry.version" class="cl-entry">
            <p class="cl-entry-title">v{{ entry.version }} — {{ fmtDate(entry.date) }}</p>
            <p class="cl-entry-remarks">{{ entry.remarks }}</p>
            <div v-if="entry.changes?.preview?.title" class="cl-preview">
              <p class="cl-preview-head"><span class="cl-preview-pill">{{ entry.changes.preview.label || 'Preview' }}</span> {{ entry.changes.preview.title }}</p>
              <p v-if="entry.changes.preview.note" class="cl-preview-note">{{ entry.changes.preview.note }}</p>
              <ul v-if="entry.changes.preview.details?.length" class="cl-list">
                <li v-for="(d, i) in entry.changes.preview.details" :key="i">{{ d }}</li>
              </ul>
            </div>

            <template v-for="group in CHANGE_GROUPS" :key="group.key">
              <template v-if="entry.changes?.[group.key]?.length">
                <p class="cl-group-label">{{ group.label }}</p>
                <ul class="cl-list">
                  <li v-for="(item, i) in entry.changes[group.key]" :key="i">{{ item }}</li>
                </ul>
              </template>
            </template>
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
  versions: { type: Array, default: () => [] },
})

const CHANGE_GROUPS = [
  { key: 'features', label: 'Features' },
  { key: 'fixes', label: 'Fixes' },
  { key: 'improvements', label: 'Improvements' },
]

const currentVersion = computed(() => props.versions.find((v) => v.is_current)?.version ?? props.versions[0]?.version ?? '—')

function fmtDate(d) {
  return new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })
}

onMounted(() => setTimeout(() => window.print(), 400))
</script>

<style>
* { box-sizing: border-box; }
html, body { margin: 0; padding: 0; background: #fff; }

#cl-print-root { font-family: Arial, Helvetica, sans-serif; font-size: 9.5pt; color: #000; }
#cl-print-wrap { width: 100%; border-collapse: collapse; }
#cl-print-head, #cl-print-foot { padding: 0 0.75in; }
#cl-print-body { padding: 10px 0.75in; vertical-align: top; }

.cl-entry { margin-bottom: 14px; }
.cl-entry-title { font-size: 11pt; font-weight: 700; margin: 0 0 2px; break-inside: avoid; page-break-inside: avoid; page-break-after: avoid; }
.cl-entry-remarks { font-size: 9pt; margin: 0 0 4px; color: #333; }
.cl-preview { border: 1px solid #b8860b; background: #fff8e1; padding: 4px 8px; margin: 2px 0 6px; break-inside: avoid; page-break-inside: avoid; }
.cl-preview-head { font-size: 9pt; font-weight: 700; margin: 0 0 2px; }
.cl-preview-pill { font-size: 7pt; letter-spacing: 0.5px; text-transform: uppercase; border: 1px solid #b8860b; padding: 0 4px; margin-right: 4px; }
.cl-preview-note { font-size: 9pt; margin: 0 0 2px; color: #333; }
.cl-group-label { font-size: 9pt; font-weight: 700; margin: 6px 0 2px; text-transform: uppercase; letter-spacing: 0.5px; break-inside: avoid; page-break-inside: avoid; page-break-after: avoid; }
.cl-list { margin: 0 0 4px; padding-left: 16px; list-style: disc; }
.cl-list li { font-size: 9pt; margin-bottom: 2px; break-inside: avoid; page-break-inside: avoid; }

@page { margin: 0.25in 0 0 0; }
@media print { body { margin: 0; } }
</style>
