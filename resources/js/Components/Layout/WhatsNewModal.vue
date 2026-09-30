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
    <!-- Hero: same navy/dot-grid illustration system as the login page, so a
         release announcement reads as one consistent Atlas visual identity.
         The scene is release-specific (not reused from login): a route
         crossing past waypoints to a newly-reached, pulsing marker. -->
    <div class="wn-hero">
      <div class="wn-hero-dotgrid" aria-hidden="true" />
      <div class="wn-hero-glow" aria-hidden="true" />

      <button type="button" class="wn-close" aria-label="Close" title="Close" @click="dismiss">
        <XMarkIcon class="h-4 w-4" />
      </button>

      <svg class="wn-illustration" viewBox="0 0 300 120" aria-hidden="true">
        <path class="wn-route" d="M20,96 C58,96 66,68 108,64 S168,36 202,28" />
        <circle class="wn-waypoint" cx="58" cy="90" r="3" />
        <circle class="wn-waypoint" cx="116" cy="57" r="3" />
        <circle class="wn-pulse-ring" cx="222" cy="17" r="8" />
        <circle class="wn-pulse-ring wn-pulse-ring-delay" cx="222" cy="17" r="8" />
        <path class="wn-pin" transform="translate(210, 8)" d="M12 2C8.13 2 5 5.13 5 9c0 5.25 7 13 7 13s7-7.75 7-13c0-3.87-3.13-7-7-7zm0 9.5A2.5 2.5 0 1112 6a2.5 2.5 0 010 5.5z" />
      </svg>

      <div class="wn-hero-text">
        <p class="wn-kicker"><span class="wn-kicker-dot" />New release</p>
        <p class="wn-version font-heading">v{{ entry?.version }}</p>
        <p class="wn-date">{{ fmtDate(entry?.date) }}</p>
      </div>
    </div>

    <div class="px-6 py-5">
      <p class="text-base font-medium leading-relaxed text-slate-800">{{ entry?.remarks }}</p>

      <PreviewNotice class="mt-4" :preview="entry?.changes?.preview" />

      <div v-if="groups.length" class="mt-4 flex flex-wrap gap-2">
        <span
          v-for="g in groups"
          :key="g.key"
          class="inline-flex items-center gap-1.5 rounded-full bg-slate-50 px-2.5 py-1 text-xs font-medium text-slate-600 ring-1 ring-inset ring-slate-200"
        >
          <span class="h-1.5 w-1.5 rounded-full" :class="g.dot" />
          {{ g.items.length }} {{ g.label }}
        </span>
      </div>

      <div v-for="g in groups" :key="g.key" class="mt-5">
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
  position: relative;
  overflow: hidden;
  padding: 28px 24px 22px;
  text-align: center;
  background: linear-gradient(155deg, #061A3D 0%, #0A2A5E 45%, #073E85 78%, #0867DB 130%);
}
.wn-hero-dotgrid {
  position: absolute;
  inset: 0;
  background-image: radial-gradient(circle, rgba(255, 255, 255, .12) 1.4px, transparent 1.4px);
  background-size: 16px 16px;
  -webkit-mask-image: radial-gradient(ellipse 70% 60% at 50% 30%, #000 30%, transparent 80%);
  mask-image: radial-gradient(ellipse 70% 60% at 50% 30%, #000 30%, transparent 80%);
}
.wn-hero-glow {
  position: absolute;
  inset: 0;
  background: radial-gradient(ellipse 60% 46% at 68% 20%, rgba(1, 159, 230, .18), transparent 70%);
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

.wn-illustration {
  position: relative;
  z-index: 1;
  width: 220px;
  height: 88px;
  margin: 0 auto;
}
.wn-route {
  fill: none;
  stroke: rgba(255, 255, 255, .35);
  stroke-width: 1.5;
  stroke-linecap: round;
  stroke-dasharray: 4 5;
}
.wn-waypoint {
  fill: none;
  stroke: rgba(255, 255, 255, .45);
  stroke-width: 1.5;
}
.wn-pin {
  fill: #92CBFC;
}
/* The pulsing ring around the newly-reached marker is this hero's one
   deliberate ambient motion — mirrors the login page's single-orbit rule. */
.wn-pulse-ring {
  fill: none;
  stroke: #019FE6;
  stroke-width: 1.5;
  opacity: 0;
  transform-box: fill-box;
  transform-origin: center;
  animation: wn-pulse 2.6s ease-out infinite;
}
.wn-pulse-ring-delay {
  animation-delay: 1.3s;
}
@keyframes wn-pulse {
  0%   { transform: scale(.5); opacity: .7; }
  80%  { transform: scale(1.9); opacity: 0; }
  100% { transform: scale(1.9); opacity: 0; }
}
@media (prefers-reduced-motion: reduce) {
  .wn-pulse-ring { animation: none; opacity: .35; }
}

.wn-hero-text {
  position: relative;
  z-index: 1;
  margin-top: 10px;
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
  background: #019FE6;
}
.wn-version {
  margin-top: 4px;
  font-size: 22px;
  font-weight: 700;
  color: #fff;
}
.wn-date {
  margin-top: 2px;
  font-size: 12px;
  color: rgba(255, 255, 255, .55);
}
</style>
