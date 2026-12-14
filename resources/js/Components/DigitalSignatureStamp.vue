<script setup>
import { computed } from 'vue'
import { formatSignedAt } from '@/Utils/signatureDate'

// Compact "Digitally signed" stamp for form-faithful printed documents. The signature image stays on
// the form's own line; this only replaces the old green pill / plain text. Print-safe (pt units).
const props = defineProps({
  signedAt:   { type: String, default: null },
  name:       { type: String, default: null },
  historical: { type: Boolean, default: false },
  // one line ("✓ Digitally signed · date") for tight spots such as beside a form label
  inline:     { type: Boolean, default: false },
  // a size step down for dense forms
  small:      { type: Boolean, default: false },
})

const label = computed(() => (props.historical ? 'Recorded signature' : 'Digitally signed'))
const when = computed(() => formatSignedAt(props.signedAt))
</script>

<template>
  <span class="dsig-stamp" :class="{ 'dsig-inline': inline, 'dsig-small': small }">
    <span class="dsig-label">&#10003; {{ label }}<template v-if="name"> &middot; {{ name }}</template></span>
    <span v-if="when" class="dsig-when">{{ inline ? ` · ${when}` : when }}</span>
  </span>
</template>

<style scoped>
.dsig-stamp {
  display: inline-block;
  padding: 0.2mm 1.6mm;
  border-left: 0.5mm solid #475569;
  text-align: left;
  line-height: 1.25;
  white-space: nowrap;
}
.dsig-label { display: block; font-size: 6.5pt; font-weight: 700; letter-spacing: 0.2pt; color: #475569; }
.dsig-when  { display: block; font-size: 6pt; color: #64748b; font-variant-numeric: tabular-nums; }
.dsig-small .dsig-label { font-size: 5.5pt; }
.dsig-small .dsig-when  { font-size: 5pt; }
.dsig-inline { border-left: 0; padding: 0; }
.dsig-inline .dsig-label, .dsig-inline .dsig-when { display: inline; }
</style>

<style>
/* Dark theme */
@media screen {
  :root.dark .dsig-stamp:not(.theme-light *) { border-left-color: #9A9FA8; }
  :root.dark .dsig-label:not(.theme-light *) { color: #D2D5DA; }
  :root.dark .dsig-when:not(.theme-light *) { color: #9A9FA8; }
}
</style>
