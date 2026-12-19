<script setup>
import { computed } from 'vue'

/**
 * Spot illustrations for the error and maintenance pages. Flat shapes in the Atlas palette, drawn as inline SVG so
 * they cost no request, follow night mode through the CSS variables below, and stay still under reduced motion.
 */
const props = defineProps({ code: { type: String, default: 'request_failed' } })

const kind = computed(() => (
  ['forbidden', 'not_found', 'session_expired', 'too_many_requests', 'network', 'invalid', 'unavailable', 'maintenance'].includes(props.code)
    ? props.code : 'server_error'
))

const LABELS = {
  forbidden: 'A padlock in front of an access card',
  not_found: 'A magnifying glass over an empty web page',
  session_expired: 'An hourglass running out of sand',
  too_many_requests: 'A speedometer at its limit',
  network: 'A cloud with the connection cut',
  invalid: 'A form with a flagged field',
  unavailable: 'Gears turning on a web page',
  maintenance: 'Gears turning on a web page being serviced',
  server_error: 'A server with a warning light',
}
const label = computed(() => LABELS[kind.value])
</script>

<template>
  <svg viewBox="0 0 400 300" class="scene" role="img" :aria-label="label" xmlns="http://www.w3.org/2000/svg">
    <defs>
      <pattern id="scene-dots" width="16" height="16" patternUnits="userSpaceOnUse"><circle cx="2" cy="2" r="1.1" class="f-dot" /></pattern>
    </defs>
    <rect width="400" height="300" rx="20" class="f-tint" />
    <rect width="400" height="300" rx="20" fill="url(#scene-dots)" />
    <ellipse cx="200" cy="262" rx="124" ry="9" class="f-tint2" />

    <!-- 404: empty page, magnifier hunting for it -->
    <g v-if="kind === 'not_found'">
      <g class="win">
        <rect x="64" y="52" width="272" height="176" rx="12" class="f-paper s-line" />
        <path d="M64 64a12 12 0 0112-12h248a12 12 0 0112 12v18H64z" class="f-tint2" />
        <circle cx="84" cy="67" r="4" class="f-muted" /><circle cx="98" cy="67" r="4" class="f-muted" /><circle cx="112" cy="67" r="4" class="f-muted" />
        <rect x="132" y="60" width="156" height="14" rx="7" class="f-paper" />
        <rect x="88" y="104" width="96" height="9" rx="4.5" class="f-line" /><rect x="88" y="124" width="124" height="9" rx="4.5" class="f-line" />
        <rect x="88" y="144" width="74" height="9" rx="4.5" class="f-line" /><rect x="88" y="164" width="108" height="9" rx="4.5" class="f-line" />
      </g>
      <g class="bob">
        <path d="M282 178l30 30" class="s-ink s-thick" />
        <circle cx="258" cy="154" r="38" class="f-paper s-ink s-mid" />
        <circle cx="258" cy="154" r="30" class="f-tint" />
        <path d="M247 144c0-7 5-12 12-12s12 5 12 11c0 5-3 7-7 10-3 2-5 4-5 9" class="s-brand s-mid fill-none" />
        <circle cx="259" cy="176" r="3.2" class="f-brand" />
      </g>
    </g>

    <!-- 403: access card behind a padlock -->
    <g v-else-if="kind === 'forbidden'">
      <g class="win">
        <rect x="86" y="70" width="168" height="124" rx="12" class="f-paper s-line" />
        <circle cx="126" cy="116" r="18" class="f-tint2" /><path d="M110 150a16 16 0 0132 0" class="f-tint2" />
        <rect x="158" y="102" width="74" height="9" rx="4.5" class="f-line" /><rect x="158" y="122" width="52" height="9" rx="4.5" class="f-line" />
        <rect x="104" y="170" width="132" height="8" rx="4" class="f-tint2" />
      </g>
      <g class="bob">
        <path d="M232 156v-18a32 32 0 0164 0v18" class="s-ink s-thick fill-none" />
        <rect x="216" y="152" width="96" height="78" rx="14" class="f-brand" />
        <circle cx="264" cy="184" r="9" class="f-paper" /><rect x="260.5" y="188" width="7" height="20" rx="3.5" class="f-paper" />
      </g>
    </g>

    <!-- 419: hourglass -->
    <g v-else-if="kind === 'session_expired'">
      <g class="win">
        <circle cx="318" cy="98" r="28" class="f-paper s-line" />
        <path d="M318 82v16l11 7" class="s-ink s-mid fill-none" /><circle cx="318" cy="98" r="2.6" class="f-ink" />
      </g>
      <rect x="148" y="58" width="104" height="11" rx="5.5" class="f-ink" /><rect x="148" y="232" width="104" height="11" rx="5.5" class="f-ink" />
      <path d="M160 69h80c0 40-30 54-40 76 10 22 40 36 40 76h-80c0-40 30-54 40-76-10-22-40-36-40-76z" class="f-paper s-ink s-mid" />
      <path d="M174 78h52c-2 14-12 24-26 38-14-14-24-24-26-38z" class="f-brand" />
      <path d="M166 221c6-22 20-32 34-32s28 10 34 32z" class="f-brand" />
      <path d="M200 120v62" class="s-brand s-mid fall" />
    </g>

    <!-- 429: speedometer at its limit -->
    <g v-else-if="kind === 'too_many_requests'">
      <path d="M104 204a96 96 0 01192 0" class="s-line s-gauge fill-none" />
      <path d="M104 204a96 96 0 01192 0" class="s-brand s-gauge fill-none arc" pathLength="100" />
      <path d="M118 150l8 6M154 118l5 8M200 108v9M246 118l-5 8M282 150l-8 6" class="s-ink s-thin fill-none" />
      <g class="needle"><path d="M200 204l56-46" class="s-ink s-thick" /></g>
      <circle cx="200" cy="204" r="12" class="f-ink" /><circle cx="200" cy="204" r="4.5" class="f-paper" />
      <rect x="116" y="230" width="168" height="14" rx="7" class="f-paper s-line" /><rect x="116" y="230" width="150" height="14" rx="7" class="f-brand" />
    </g>

    <!-- offline: cloud with the link cut -->
    <g v-else-if="kind === 'network'">
      <g class="bob">
        <path d="M122 214a40 40 0 01-2-80 62 62 0 01118-14 46 46 0 0118 94z" class="f-paper s-line" />
        <path d="M170 168a42 42 0 0160 0M184 184a24 24 0 0132 0" class="s-brand s-mid fill-none" /><circle cx="200" cy="198" r="4.5" class="f-brand" />
        <path d="M150 112l100 112" class="s-ink s-thick" />
      </g>
    </g>

    <!-- 422: form with a flagged field -->
    <g v-else-if="kind === 'invalid'">
      <g class="win">
        <rect x="110" y="46" width="180" height="200" rx="12" class="f-paper s-line" />
        <rect x="130" y="72" width="60" height="8" rx="4" class="f-line" /><rect x="130" y="88" width="140" height="22" rx="6" class="f-tint s-line" />
        <rect x="130" y="126" width="72" height="8" rx="4" class="f-line" /><rect x="130" y="142" width="140" height="22" rx="6" class="f-tint s-brand" />
        <rect x="130" y="180" width="54" height="8" rx="4" class="f-line" /><rect x="130" y="196" width="140" height="22" rx="6" class="f-tint s-line" />
      </g>
      <g class="bob"><circle cx="276" cy="153" r="19" class="f-brand" /><path d="M276 143v12" class="s-paper s-mid" /><circle cx="276" cy="163" r="2.4" class="f-paper" /></g>
    </g>

    <!-- 503 / maintenance: gears and a wrench on a page being serviced -->
    <g v-else-if="kind === 'unavailable' || kind === 'maintenance'">
      <g class="win">
        <rect x="64" y="52" width="272" height="176" rx="12" class="f-paper s-line" />
        <path d="M64 64a12 12 0 0112-12h248a12 12 0 0112 12v18H64z" class="f-tint2" />
        <circle cx="84" cy="67" r="4" class="f-muted" /><circle cx="98" cy="67" r="4" class="f-muted" /><circle cx="112" cy="67" r="4" class="f-muted" />
        <rect x="132" y="60" width="156" height="14" rx="7" class="f-paper" />
        <rect x="92" y="198" width="216" height="10" rx="5" class="f-tint2" /><rect x="92" y="198" width="132" height="10" rx="5" class="f-brand bar" />
      </g>
      <g transform="translate(-30 -28) scale(1.2)">
        <g class="spin-a" transform-origin="162 138">
          <circle cx="162" cy="138" r="30" class="f-ink" />
          <g class="f-ink"><rect x="156" y="98" width="12" height="16" rx="3" /><rect x="156" y="162" width="12" height="16" rx="3" /><rect x="122" y="132" width="16" height="12" rx="3" /><rect x="186" y="132" width="16" height="12" rx="3" />
            <rect x="156" y="98" width="12" height="16" rx="3" transform="rotate(45 162 138)" /><rect x="156" y="162" width="12" height="16" rx="3" transform="rotate(45 162 138)" />
            <rect x="122" y="132" width="16" height="12" rx="3" transform="rotate(45 162 138)" /><rect x="186" y="132" width="16" height="12" rx="3" transform="rotate(45 162 138)" /></g>
          <circle cx="162" cy="138" r="12" class="f-paper" />
        </g>
        <g class="spin-b" transform-origin="232 146">
          <circle cx="232" cy="146" r="22" class="f-brand" />
          <g class="f-brand"><rect x="227" y="115" width="10" height="13" rx="2.5" /><rect x="227" y="164" width="10" height="13" rx="2.5" /><rect x="201" y="141" width="13" height="10" rx="2.5" /><rect x="250" y="141" width="13" height="10" rx="2.5" /></g>
          <circle cx="232" cy="146" r="8.5" class="f-paper" />
        </g>
      </g>
    </g>

    <!-- 5xx: a server with a warning light -->
    <g v-else>
      <g class="win">
        <rect x="104" y="56" width="192" height="52" rx="10" class="f-paper s-line" />
        <rect x="104" y="116" width="192" height="52" rx="10" class="f-paper s-line" />
        <rect x="104" y="176" width="192" height="52" rx="10" class="f-paper s-line" />
        <rect x="122" y="76" width="70" height="9" rx="4.5" class="f-line" /><circle cx="274" cy="82" r="6" class="f-brand" /><circle cx="256" cy="82" r="6" class="f-muted" />
        <rect x="122" y="136" width="94" height="9" rx="4.5" class="f-line" /><circle cx="274" cy="142" r="6" class="f-danger pulse" /><circle cx="256" cy="142" r="6" class="f-muted" />
        <rect x="122" y="196" width="58" height="9" rx="4.5" class="f-line" /><circle cx="274" cy="202" r="6" class="f-brand" /><circle cx="256" cy="202" r="6" class="f-muted" />
      </g>
      <g class="bob">
        <path d="M316 112l24 42h-48z" class="f-warn s-warn" />
        <path d="M316 128v12" class="s-ink s-mid" /><circle cx="316" cy="148" r="2.8" class="f-ink" />
      </g>
    </g>
  </svg>
</template>

<style scoped>
.scene {
  --ink: #0a2a5e; --brand: #0088f0; --tint: #eff8ff; --tint2: #d9eeff; --paper: #ffffff; --muted: #94a3b8; --line: #cbd5e1; --dot: #d9eeff;
  --danger: #dc2626; --warn: #fbbf24;
  display: block; width: 100%; height: auto;
}
.f-tint { fill: var(--tint); } .f-tint2 { fill: var(--tint2); } .f-paper { fill: var(--paper); } .f-ink { fill: var(--ink); }
.f-brand { fill: var(--brand); } .f-muted { fill: var(--muted); } .f-line { fill: var(--line); } .f-dot { fill: var(--dot); }
.f-danger { fill: var(--danger); } .f-warn { fill: var(--warn); }
.s-warn { stroke: var(--warn); stroke-width: 9; stroke-linejoin: round; }
.s-line { stroke: var(--line); stroke-width: 1.5; } .s-ink { stroke: var(--ink); } .s-brand { stroke: var(--brand); } .s-paper { stroke: var(--paper); }
.s-thin { stroke-width: 3; stroke-linecap: round; } .s-mid { stroke-width: 5; stroke-linecap: round; stroke-linejoin: round; }
.s-thick { stroke-width: 9; stroke-linecap: round; } .s-wrench { stroke-width: 12; stroke-linecap: round; } .s-gauge { stroke-width: 16; stroke-linecap: round; }
.arc { stroke-dasharray: 78 100; }
.fill-none { fill: none; }

.bob { animation: scene-bob 4s ease-in-out infinite; }
.needle { transform-origin: 200px 204px; animation: scene-needle 3.2s ease-in-out infinite; }
.spin-a { transform-box: view-box; animation: scene-spin 14s linear infinite; }
.spin-b { transform-box: view-box; animation: scene-spin 9s linear infinite reverse; }
.fall { stroke-dasharray: 6 8; animation: scene-fall 1.2s linear infinite; }
.pulse { animation: scene-pulse 1.8s ease-in-out infinite; }
.bar { animation: scene-bar 3.6s ease-in-out infinite; }
@keyframes scene-bob { 50% { transform: translateY(-5px); } }
@keyframes scene-needle { 0%, 100% { transform: rotate(-5deg); } 50% { transform: rotate(5deg); } }
@keyframes scene-spin { to { transform: rotate(360deg); } }
@keyframes scene-fall { to { stroke-dashoffset: -28; } }
@keyframes scene-pulse { 50% { opacity: .35; } }
@keyframes scene-bar { 0%, 100% { width: 110px; } 50% { width: 150px; } }
@media (prefers-reduced-motion: reduce) {
  .bob, .needle, .spin-a, .spin-b, .fall, .pulse, .bar { animation: none; }
}
</style>

<!-- Night mode: not scoped, because the dark class lives on the root element, outside this component. -->
<style>
:root.dark .scene {
  --ink: #e6e8eb; --brand: #3fa8f6; --tint: #17191c; --tint2: #22252a; --paper: #1d2024; --muted: #5c616b; --line: #36393f; --dot: #22252a;
  --danger: #f87171; --warn: #f59e0b;
}
</style>
