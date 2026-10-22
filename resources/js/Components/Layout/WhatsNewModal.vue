<script setup>
import { computed, ref, watch } from 'vue'
import { usePage } from '@inertiajs/vue3'
import axios from 'axios'
import AppButton from '@/Components/AppButton.vue'
import AppModal from '@/Components/AppModal.vue'
import { CHANGE_GROUPS } from '@/Constants/changelogGroups'
import PreviewNotice from '@/Components/Changelog/PreviewNotice.vue'
import { XMarkIcon } from '@heroicons/vue/24/outline'

const page = usePage()
const unseen = computed(() => page.props.appVersion?.unseen ?? null)

// Local copy so the modal doesn't vanish mid-animation if the shared prop
// changes underneath it (e.g. a background Inertia partial reload).
const entry = ref(null)
const show = ref(false)

watch(unseen, (value) => {
  if (value && !entry.value) {
    entry.value = value
    show.value = true
  }
}, { immediate: true })

// Full bullet lists per group (not just counts) — reuses the same icon/color
// language as the full Changelog page so a release reads identically in both
// places.
const groups = computed(() => CHANGE_GROUPS
  .map((g) => ({ ...g, items: entry.value?.changes?.[g.key] ?? [] }))
  .filter((g) => g.items.length > 0))

const detailsHref = computed(() => entry.value
  ? `${route('changelog.index')}#version-${entry.value.version}`
  : route('changelog.index'))

function fmtDate(d) {
  if (!d) return ''
  return new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })
}

// Subtle pointer parallax on the hero's background layers. Skipped for touch
// and reduced-motion users; the CSS vars simply stay at 0.
const heroEl = ref(null)
const canParallax = typeof window !== 'undefined'
  && window.matchMedia?.('(pointer: fine) and (prefers-reduced-motion: no-preference)').matches

function onHeroMove(e) {
  if (!canParallax || !heroEl.value) return
  const r = heroEl.value.getBoundingClientRect()
  heroEl.value.style.setProperty('--px', ((e.clientX - r.left) / r.width - 0.5).toFixed(3))
  heroEl.value.style.setProperty('--py', ((e.clientY - r.top) / r.height - 0.5).toFixed(3))
}

function dismiss() {
  show.value = false
  const id = entry.value?.id
  if (id) {
    axios.post(route('notices.acknowledge', { type: 'app-version', id })).catch(() => {
      // Not worth surfacing — worst case it shows again next login.
    })
  }
}
</script>

<template>
  <AppModal
    :show="show"
    size="xl"
    :show-close-button="false"
    body-class=""
    panel-class="overflow-hidden"
    @close="dismiss"
  >
    <!-- Hero: same navy/dot-grid system as the login page. Scene is
         release-specific: a route climbs through past waypoints to the
         newly-reached marker. Plays a one-shot ~1.6s reveal, then settles
         into a single ambient light sweep + ring pulse. -->
    <div ref="heroEl" class="wn-hero" @pointermove="onHeroMove">
      <div class="wn-hero-dotgrid" aria-hidden="true" />

      <svg class="wn-scene" viewBox="0 0 560 150" preserveAspectRatio="xMidYMid slice" aria-hidden="true">
        <defs>
          <linearGradient id="wn-route-grad" x1="0" y1="0" x2="1" y2="0">
            <stop offset="0" stop-color="#92CBFC" stop-opacity=".15" />
            <stop offset="1" stop-color="#92CBFC" stop-opacity=".95" />
          </linearGradient>
          <radialGradient id="wn-bloom" cx=".5" cy=".5" r=".5">
            <stop offset="0" stop-color="#0088F0" stop-opacity=".55" />
            <stop offset="1" stop-color="#0088F0" stop-opacity="0" />
          </radialGradient>
        </defs>

        <!-- contour layer (parallax, far) -->
        <g class="wn-contours">
          <path d="M-20,138 C90,128 170,132 260,112 S420,84 580,92" />
          <path d="M-20,118 C80,108 190,114 280,92 S430,62 580,70" />
          <path d="M-20,98 C100,90 200,94 300,72 S440,44 580,50" />
        </g>

        <!-- route (parallax, near) -->
        <g class="wn-near">
          <path class="wn-route-base" d="M30,122 C90,122 110,96 160,92 S250,80 300,66 S400,40 470,34" />
          <path class="wn-route-draw" pathLength="1" d="M30,122 C90,122 110,96 160,92 S250,80 300,66 S400,40 470,34" />
          <circle class="wn-spark" r="3" />

          <circle class="wn-waypoint wn-wp-0" cx="30" cy="122" r="3.5" />
          <circle class="wn-waypoint wn-wp-1" cx="160" cy="92" r="3.5" />
          <circle class="wn-waypoint wn-wp-2" cx="300" cy="66" r="3.5" />

          <g class="wn-marker">
            <circle class="wn-bloom" cx="470" cy="34" r="46" fill="url(#wn-bloom)" />
            <circle class="wn-pulse-ring" cx="470" cy="34" r="11" />
            <circle class="wn-pulse-ring wn-pulse-ring-delay" cx="470" cy="34" r="11" />
            <circle class="wn-node-outer" cx="470" cy="34" r="11" />
            <circle class="wn-node-inner" cx="470" cy="34" r="4.5" />
          </g>
        </g>
      </svg>

      <button type="button" class="wn-close" aria-label="Close" title="Close" @click="dismiss">
        <XMarkIcon class="h-4 w-4" />
      </button>

      <div class="wn-hero-text">
        <p class="wn-kicker wn-in" style="--d: 1.2s"><span class="wn-kicker-dot" />New release</p>
        <p class="wn-version font-heading wn-in" style="--d: 1.05s">v{{ entry?.version }}</p>
        <p class="wn-date wn-in" style="--d: 1.35s">{{ fmtDate(entry?.date) }}</p>

        <div v-if="groups.length" class="wn-chips">
          <span
            v-for="(g, i) in groups"
            :key="g.key"
            class="wn-chip wn-in"
            :style="{ '--d': `${1.5 + i * 0.1}s` }"
          >
            <component :is="g.icon" class="h-3.5 w-3.5" />
            {{ g.items.length }} {{ g.label }}
          </span>
        </div>
      </div>
    </div>

    <div class="px-6 py-5">
      <p class="text-base font-medium leading-relaxed text-slate-800">{{ entry?.remarks }}</p>

      <PreviewNotice class="mt-4" :preview="entry?.changes?.preview" />

      <div v-for="(g, gi) in groups" :key="g.key" class="wn-rise mt-5" :style="{ '--d': `${1.7 + gi * 0.12}s` }">
        <p class="flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wide text-slate-500">
          <component :is="g.icon" class="h-3.5 w-3.5" /> {{ g.label }}
        </p>
        <ul class="mt-2 space-y-1.5">
          <li v-for="(item, i) in g.items" :key="i" class="flex items-start gap-2 text-sm text-slate-600">
            <span class="mt-1.5 h-1.5 w-1.5 shrink-0 rounded-full" :class="g.dot" />
            <span>{{ item }}</span>
          </li>
        </ul>
      </div>
    </div>

    <template #footer>
      <AppButton variant="secondary" @click="dismiss">Maybe later</AppButton>
      <AppButton as="link" :href="detailsHref" @click="dismiss">See full changelog</AppButton>
    </template>
  </AppModal>
</template>

<style scoped>
.wn-hero {
  --px: 0;
  --py: 0;
  position: relative;
  overflow: hidden;
  min-height: 236px;
  padding: 150px 24px 24px;
  text-align: center;
  background: linear-gradient(155deg, #061A3D 0%, #0A2A5E 45%, #073E85 78%, #0068D6 130%);
  animation: wn-hero-in 500ms ease-out both;
}
.wn-hero::after {
  content: '';
  position: absolute;
  left: 0;
  right: 0;
  bottom: 0;
  height: 1px;
  background: linear-gradient(90deg, transparent, rgba(146, 203, 252, .45), transparent);
}
@keyframes wn-hero-in { from { opacity: 0; } to { opacity: 1; } }

.wn-hero-dotgrid {
  position: absolute;
  inset: 0;
  background-image: radial-gradient(circle, rgba(255, 255, 255, .12) 1.4px, transparent 1.4px);
  background-size: 16px 16px;
  -webkit-mask-image: radial-gradient(ellipse 70% 60% at 50% 30%, #000 30%, transparent 80%);
  mask-image: radial-gradient(ellipse 70% 60% at 50% 30%, #000 30%, transparent 80%);
  transform: translate(calc(var(--px) * -4px), calc(var(--py) * -4px));
}

.wn-scene {
  position: absolute;
  top: 0;
  left: 0;
  width: 100%;
  height: 150px;
}
.wn-contours,
.wn-near {
  transition: transform 300ms ease-out;
}
.wn-contours { transform: translate(calc(var(--px) * -8px), calc(var(--py) * -5px)); }
.wn-near     { transform: translate(calc(var(--px) * 10px), calc(var(--py) * 6px)); }

.wn-contours path {
  fill: none;
  stroke: rgba(146, 203, 252, .16);
  stroke-width: 1;
}
.wn-contours path:nth-child(2) { stroke: rgba(146, 203, 252, .11); }
.wn-contours path:nth-child(3) { stroke: rgba(146, 203, 252, .07); }

.wn-route-base {
  fill: none;
  stroke: rgba(255, 255, 255, .16);
  stroke-width: 1.5;
  stroke-dasharray: 3 6;
  stroke-linecap: round;
}
.wn-route-draw {
  fill: none;
  stroke: url(#wn-route-grad);
  stroke-width: 2;
  stroke-linecap: round;
  stroke-dasharray: 1;
  stroke-dashoffset: 1;
  animation: wn-draw 1000ms cubic-bezier(.45, .05, .25, 1) 200ms forwards;
}
@keyframes wn-draw { to { stroke-dashoffset: 0; } }

.wn-waypoint {
  fill: #0A2A5E;
  stroke: rgba(255, 255, 255, .6);
  stroke-width: 1.5;
  opacity: 0;
  transform-box: fill-box;
  transform-origin: center;
  animation: wn-pop 380ms cubic-bezier(.3, 1.5, .5, 1) forwards;
}
.wn-wp-0 { animation-delay: 200ms; }
.wn-wp-1 { animation-delay: 520ms; }
.wn-wp-2 { animation-delay: 820ms; }
@keyframes wn-pop {
  from { opacity: 0; transform: scale(0); }
  to   { opacity: 1; transform: scale(1); }
}

.wn-marker {
  opacity: 0;
  transform-box: fill-box;
  transform-origin: center;
  animation: wn-land 600ms cubic-bezier(.3, 1.6, .5, 1) 1000ms forwards;
}
@keyframes wn-land {
  from { opacity: 0; transform: scale(.3) translateY(-10px); }
  to   { opacity: 1; transform: scale(1) translateY(0); }
}
.wn-node-outer { fill: #0068D6; stroke: #92CBFC; stroke-width: 2; }
.wn-node-inner { fill: #fff; }

/* One ring ripple on landing, then the slow ambient pulse. */
.wn-pulse-ring {
  fill: none;
  stroke: #0088F0;
  stroke-width: 1.5;
  opacity: 0;
  transform-box: fill-box;
  transform-origin: center;
  animation: wn-pulse 2.8s ease-out 1.3s infinite;
}
.wn-pulse-ring-delay { animation-delay: 2.7s; }
@keyframes wn-pulse {
  0%   { transform: scale(.7); opacity: .65; }
  80%  { transform: scale(2.2); opacity: 0; }
  100% { transform: scale(2.2); opacity: 0; }
}

/* Slow light sweep travelling the route. */
.wn-spark {
  fill: #fff;
  opacity: 0;
  offset-path: path('M30,122 C90,122 110,96 160,92 S250,80 300,66 S400,40 470,34');
  offset-rotate: 0deg;
  filter: drop-shadow(0 0 6px #92CBFC);
  animation: wn-sweep 4.5s ease-in-out 2.4s infinite;
}
@keyframes wn-sweep {
  0%   { offset-distance: 0%;   opacity: 0; }
  10%  { opacity: .9; }
  80%  { opacity: .9; }
  100% { offset-distance: 100%; opacity: 0; }
}

.wn-close {
  position: absolute;
  top: 12px;
  right: 12px;
  z-index: 2;
  display: inline-flex;
  height: 28px;
  width: 28px;
  align-items: center;
  justify-content: center;
  border-radius: 8px;
  color: rgba(255, 255, 255, .7);
  transition: color 150ms, background-color 150ms;
}
.wn-close:hover {
  color: #fff;
  background: rgba(255, 255, 255, .12);
}

.wn-hero-text {
  position: relative;
  z-index: 1;
}
.wn-in,
.wn-rise {
  opacity: 0;
  animation: wn-fade-up 480ms cubic-bezier(.2, .8, .3, 1) var(--d, 0s) forwards;
}
@keyframes wn-fade-up {
  from { opacity: 0; transform: translateY(8px); }
  to   { opacity: 1; transform: translateY(0); }
}
.wn-kicker {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 12px;
  color: rgba(255, 255, 255, .75);
}
.wn-kicker-dot {
  height: 6px;
  width: 6px;
  border-radius: 999px;
  background: #0088F0;
}
.wn-version {
  margin-top: 2px;
  font-size: 32px;
  line-height: 1.1;
  font-weight: 700;
  letter-spacing: -0.02em;
  color: #fff;
}
.wn-date {
  margin-top: 4px;
  font-size: 12px;
  color: rgba(255, 255, 255, .55);
}
.wn-chips {
  display: flex;
  flex-wrap: wrap;
  justify-content: center;
  gap: 8px;
  margin-top: 14px;
}
.wn-chip {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 4px 10px;
  border-radius: 999px;
  font-size: 12px;
  font-weight: 500;
  color: rgba(255, 255, 255, .85);
  border: 1px solid rgba(146, 203, 252, .3);
}

@media (max-width: 480px) {
  .wn-hero { padding-top: 130px; }
  .wn-scene { height: 130px; }
}

@media (prefers-reduced-motion: reduce) {
  .wn-hero,
  .wn-route-draw,
  .wn-waypoint,
  .wn-marker,
  .wn-in,
  .wn-rise { animation: none; opacity: 1; }
  .wn-route-draw { stroke-dashoffset: 0; }
  .wn-pulse-ring { animation: none; opacity: .3; }
  .wn-spark { animation: none; opacity: 0; }
}
</style>
