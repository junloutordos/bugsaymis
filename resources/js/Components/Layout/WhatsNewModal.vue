<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { router, usePage } from '@inertiajs/vue3'
import axios from 'axios'
import AppButton from '@/Components/AppButton.vue'
import AppModal from '@/Components/AppModal.vue'
import { CHANGE_GROUPS } from '@/Constants/changelogGroups'
import PreviewNotice from '@/Components/Changelog/PreviewNotice.vue'
import ChangeGroupList from '@/Components/Changelog/ChangeGroupList.vue'
import HighlightCarousel from '@/Components/Changelog/HighlightCarousel.vue'
import { buildShowMeUrl, stashSpotlight } from '@/Composables/useWhatsNewSpotlight'
import { XMarkIcon } from '@heroicons/vue/24/outline'

const emit = defineEmits(['dismissed'])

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

// Screenshot slides (already filtered for this user on the server). A release without any keeps the
// plain bullet layout.
const slides = computed(() => entry.value?.highlights ?? [])
const hasSlides = computed(() => slides.value.length > 0)
const carousel = ref(null)
const activeIdx = ref(0)
const currentSlide = computed(() => slides.value[activeIdx.value] ?? null)
const onLastPanel = computed(() => activeIdx.value >= slides.value.length)

// The gift-box intro plays once, then the hero folds into a compact header so the screenshots get the room.
const compact = ref(false)
const skipIntro = typeof window !== 'undefined'
  && window.matchMedia?.('(prefers-reduced-motion: reduce), (max-width: 639px)').matches
let compactTimer = null
onBeforeUnmount(() => clearTimeout(compactTimer))
watch(hasSlides, (has) => {
  clearTimeout(compactTimer)
  compact.value = false
  if (!has) return
  if (skipIntro) compact.value = true
  else compactTimer = setTimeout(() => { compact.value = true }, 2600)
}, { immediate: true })

async function onShowMe(slide) {
  const version = entry.value?.version
  const url = buildShowMeUrl(slide, version)
  if (url) stashSpotlight(slide, version)
  // Wait for the acknowledgement so the next page doesn't open this modal again.
  await dismiss()
  if (url) router.visit(url)
}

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

// Returns the acknowledgement request so "Show me" can wait for it before navigating.
function dismiss() {
  show.value = false
  emit('dismissed')
  const id = entry.value?.id
  if (!id) return Promise.resolve()
  return axios.post(route('notices.acknowledge', { type: 'app-version', id }), null, { timeout: 2500 }).catch(() => {
    // Not worth surfacing — worst case it shows again next login.
  })
}
</script>

<template>
  <AppModal
    :show="show"
    :size="hasSlides ? '4xl' : '2xl'"
    :show-close-button="false"
    body-class=""
    panel-class="overflow-hidden max-sm:bg-[linear-gradient(#0088F0_0_3rem,#fff_3rem)]"
    @close="dismiss"
  >
    <!-- Hero: Atlas Blue with the login page's dot grid. The scene is a gift box
         that opens for the new release: it drops in, the bow unties, the lid
         lifts off, rays burst out and the release card rises. One-shot ~1.7s,
         then a gentle idle (card bob, ray pulse, sparkles). -->
    <div ref="heroEl" class="wn-hero" :class="{ 'wn-hero--compact': compact }" @pointermove="onHeroMove">
      <div class="wn-hero-dotgrid" aria-hidden="true" />

      <svg class="wn-scene" viewBox="0 0 560 150" preserveAspectRatio="xMidYMid slice" aria-hidden="true">
        <g class="wn-near">
          <!-- rays burst from the opening -->
          <g class="wn-rays">
            <path d="M280,90 L236,8 L262,4 Z" />
            <path d="M280,90 L270,0 L290,0 Z" />
            <path d="M280,90 L298,4 L324,8 Z" />
            <path d="M280,90 L206,30 L226,16 Z" />
            <path d="M280,90 L334,16 L354,30 Z" />
          </g>

          <g class="wn-sparkles">
            <circle class="wn-sp wn-sp-1" cx="236" cy="52" r="2.5" />
            <circle class="wn-sp wn-sp-2" cx="328" cy="44" r="3" />
            <circle class="wn-sp wn-sp-3" cx="214" cy="84" r="2" />
            <circle class="wn-sp wn-sp-4" cx="350" cy="78" r="2" />
            <circle class="wn-sp wn-sp-5" cx="292" cy="22" r="2" />
          </g>

          <g class="wn-box">
            <!-- release card, rises out from behind the box front -->
            <g class="wn-card">
              <rect x="262" y="96" width="36" height="36" rx="3" />
              <rect class="wn-card-line" x="268" y="104" width="24" height="3" rx="1.5" />
              <rect class="wn-card-line" x="268" y="111" width="18" height="3" rx="1.5" />
              <rect class="wn-card-line" x="268" y="118" width="21" height="3" rx="1.5" />
            </g>

            <rect class="wn-box-inside" x="244" y="86" width="72" height="8" rx="2" />
            <rect class="wn-box-body" x="244" y="90" width="72" height="44" rx="4" />
            <rect class="wn-box-shade" x="244" y="90" width="72" height="9" />
            <rect class="wn-ribbon" x="274" y="90" width="12" height="44" />

            <g class="wn-lid">
              <rect class="wn-lid-top" x="238" y="74" width="84" height="17" rx="3" />
              <rect class="wn-ribbon" x="274" y="74" width="12" height="17" />
              <g class="wn-bow">
                <ellipse class="wn-ribbon" cx="270" cy="69" rx="10" ry="6" transform="rotate(-18 270 69)" />
                <ellipse class="wn-ribbon" cx="290" cy="69" rx="10" ry="6" transform="rotate(18 290 69)" />
                <circle class="wn-bow-knot" cx="280" cy="71" r="4" />
              </g>
            </g>
          </g>
        </g>
      </svg>

      <button type="button" class="wn-close absolute" aria-label="Close" title="Close" @click="dismiss">
        <XMarkIcon class="h-5 w-5" />
      </button>

      <div class="wn-hero-text">
        <div class="wn-title">
          <p class="wn-kicker wn-in" style="--d: 1.35s"><span class="wn-kicker-dot" />New release</p>
          <p class="wn-version font-heading wn-in" style="--d: 1.2s">v{{ entry?.version }}</p>
          <p class="wn-date wn-in" style="--d: 1.5s">{{ fmtDate(entry?.date) }}</p>
        </div>

        <div v-if="groups.length" class="wn-chips">
          <span
            v-for="(g, i) in groups"
            :key="g.key"
            class="wn-chip wn-in"
            :style="{ '--d': `${1.65 + i * 0.1}s` }"
          >
            <component :is="g.icon" class="h-3.5 w-3.5" />
            {{ g.items.length }} {{ g.label }}
          </span>
        </div>
      </div>
    </div>

    <div v-if="hasSlides" class="min-w-0 bg-white pb-1 pt-4">
      <p class="break-words px-4 text-[15px] font-medium leading-relaxed text-slate-800 sm:px-6 sm:text-base">{{ entry?.remarks }}</p>
      <HighlightCarousel ref="carousel" class="mt-4" :slides="slides" @change="(i) => (activeIdx = i)">
        <template #last>
          <p class="mb-1 font-heading text-lg font-semibold tracking-tight text-slate-900">Everything in this release</p>
          <PreviewNotice class="mt-3" :preview="entry?.changes?.preview" />
          <ChangeGroupList v-for="g in groups" :key="g.key" :group="g" class="mt-4" />
        </template>
      </HighlightCarousel>
    </div>

    <div v-else class="min-w-0 bg-white px-4 py-5 sm:px-6">
      <p class="break-words text-[15px] font-medium leading-relaxed text-slate-800 sm:text-base">{{ entry?.remarks }}</p>

      <PreviewNotice class="mt-4" :preview="entry?.changes?.preview" />

      <ChangeGroupList
        v-for="(g, gi) in groups"
        :key="g.key"
        :group="g"
        class="wn-rise mt-5"
        :style="{ '--d': `${1.85 + gi * 0.12}s` }"
      />
    </div>

    <template #footer>
      <AppButton variant="ghost" @click="dismiss">{{ hasSlides ? 'Skip' : 'Maybe later' }}</AppButton>
      <template v-if="hasSlides && !onLastPanel">
        <AppButton v-if="currentSlide?.route" @click="onShowMe(currentSlide)">{{ currentSlide.cta || 'Show me' }}</AppButton>
        <AppButton v-else @click="carousel?.next()">Next</AppButton>
      </template>
      <AppButton v-else as="link" :href="detailsHref" @click="dismiss">See full changelog</AppButton>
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
  background: linear-gradient(172deg, #0088F0 0%, #0068D6 78%);
  animation: wn-hero-in 500ms ease-out both;
}
.wn-hero::after {
  content: '';
  position: absolute;
  left: 0;
  right: 0;
  bottom: 0;
  height: 1px;
  background: linear-gradient(90deg, transparent, rgba(255, 255, 255, .4), transparent);
}
@keyframes wn-hero-in { from { opacity: 0; } to { opacity: 1; } }

/* After the intro the hero folds into a compact header (one-shot, only when the release has slides). */
.wn-hero { transition: padding 520ms cubic-bezier(.3, .9, .35, 1), min-height 520ms cubic-bezier(.3, .9, .35, 1); }
.wn-hero--compact { min-height: 0; padding-top: 26px; padding-bottom: 18px; }
.wn-hero--compact .wn-scene { opacity: 0; transition: opacity 260ms ease; pointer-events: none; }
.wn-hero--compact .wn-version { font-size: 26px; }
@media (max-width: 639px) { .wn-hero--compact .wn-chips { display: none; } }
@media (min-width: 640px) {
  .wn-hero--compact { padding: 18px 64px 16px 28px; text-align: left; }
  .wn-hero--compact .wn-hero-text { display: flex; align-items: center; justify-content: space-between; gap: 16px; }
  .wn-hero--compact .wn-chips { margin-top: 0; justify-content: flex-end; }
}
@media (prefers-reduced-motion: reduce) { .wn-hero { transition: none; } }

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
.wn-near {
  transition: transform 300ms ease-out;
  transform: translate(calc(var(--px) * 8px), calc(var(--py) * 5px));
}

/* Everything animates on transform/opacity only. */
.wn-box {
  transform-box: fill-box;
  transform-origin: center bottom;
  opacity: 0;
  animation: wn-drop 520ms cubic-bezier(.3, 1.4, .5, 1) 80ms forwards;
}
@keyframes wn-drop {
  from { opacity: 0; transform: translateY(-34px); }
  to   { opacity: 1; transform: translateY(0); }
}
.wn-box-body, .wn-lid-top { fill: #fff; }
.wn-box-shade { fill: #BADFFE; }
.wn-box-inside { fill: #0A2A5E; }
.wn-ribbon { fill: #0068D6; }
.wn-bow-knot { fill: #0054B0; }

.wn-bow {
  transform-box: fill-box;
  transform-origin: center;
  animation: wn-untie 360ms ease-in 650ms forwards;
}
@keyframes wn-untie {
  to { opacity: 0; transform: translateY(-10px) scale(.4) rotate(40deg); }
}

.wn-lid {
  transform-box: fill-box;
  transform-origin: left bottom;
  animation: wn-lid-off 620ms cubic-bezier(.3, .9, .35, 1) 900ms forwards;
}
@keyframes wn-lid-off {
  to { transform: translate(-70px, -16px) rotate(-26deg); }
}

.wn-card rect:first-child { fill: #EFF8FF; }
.wn-card-line { fill: #84C8FB; }
.wn-card {
  animation:
    wn-card-up 640ms cubic-bezier(.25, 1.3, .45, 1) 1150ms forwards,
    wn-card-bob 3.2s ease-in-out 1.9s infinite;
}
@keyframes wn-card-up { to { transform: translateY(-44px); } }
@keyframes wn-card-bob {
  0%, 100% { transform: translateY(-44px); }
  50%      { transform: translateY(-48px); }
}

.wn-rays {
  fill: rgba(255, 255, 255, .22);
  transform-box: view-box;
  transform-origin: 280px 90px;
  opacity: 0;
  transform: scale(.2);
  animation:
    wn-rays-in 600ms ease-out 1000ms forwards,
    wn-rays-pulse 3.6s ease-in-out 1.7s infinite;
}
@keyframes wn-rays-in { to { opacity: 1; transform: scale(1); } }
@keyframes wn-rays-pulse {
  0%, 100% { opacity: 1; }
  50%      { opacity: .55; }
}

.wn-sp {
  fill: #fff;
  opacity: 0;
  transform-box: fill-box;
  transform-origin: center;
  animation: wn-sparkle 2.8s ease-out infinite;
}
.wn-sp-1 { animation-delay: 1.2s; }
.wn-sp-2 { animation-delay: 1.5s; }
.wn-sp-3 { animation-delay: 1.9s; }
.wn-sp-4 { animation-delay: 2.3s; }
.wn-sp-5 { animation-delay: 2.6s; }
@keyframes wn-sparkle {
  0%   { opacity: 0; transform: translateY(14px) scale(.4); }
  25%  { opacity: .95; }
  100% { opacity: 0; transform: translateY(-16px) scale(1); }
}

.wn-close {
  position: absolute;
  top: 8px;
  right: 8px;
  z-index: 2;
  display: inline-flex;
  height: 44px;
  width: 44px;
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
  color: rgba(255, 255, 255, .92);
}
.wn-kicker-dot {
  height: 6px;
  width: 6px;
  border-radius: 999px;
  background: #fff;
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
  color: rgba(255, 255, 255, .85);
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
  color: #fff;
  border: 1px solid rgba(255, 255, 255, .4);
}

/* Phones: the gift-box scene is decoration that costs ~40% of the screen and
   gets cropped by the sheet — drop it and let the release notes lead. */
@media (max-width: 639px) {
  .wn-hero { min-height: 0; padding: 28px 56px 18px 20px; text-align: left; }
  .wn-scene { display: none; }
  .wn-version { font-size: 28px; }
  .wn-chips { justify-content: flex-start; margin-top: 12px; gap: 6px; }
  .wn-chip { padding: 3px 9px; }
  .wn-in { animation-delay: calc(var(--d, 0s) - 1.1s); }
  .wn-rise { animation-delay: calc(var(--d, 0s) - 1.5s); }
}

@media (prefers-reduced-motion: reduce) {
  .wn-hero,
  .wn-box,
  .wn-in,
  .wn-rise,
  .wn-rays,
  .wn-sp { animation: none; opacity: 1; }
  .wn-rays { transform: none; }
  .wn-sp { opacity: 0; }
  .wn-bow { animation: none; opacity: 0; }
  .wn-lid { animation: none; transform: translate(-70px, -16px) rotate(-26deg); }
  .wn-card { animation: none; transform: translateY(-44px); }
}
</style>
