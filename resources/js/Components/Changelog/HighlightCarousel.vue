<script setup>
// Swipeable screenshot carousel for a release's highlight slides. Native CSS scroll-snap does the
// swiping; this component adds dots, arrows, keyboard control and a height that follows the active slide.
// An optional `last` slot renders one extra panel after the image slides (the full bullet list).
import { computed, nextTick, onBeforeUnmount, onMounted, ref, useSlots } from 'vue'
import { ChevronLeftIcon, ChevronRightIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  slides: { type: Array, default: () => [] },
})
const emit = defineEmits(['change'])
const slots = useSlots()

const track = ref(null)
const itemEls = ref([])
const active = ref(0)
const trackHeight = ref(null)
const loaded = ref({})
const failed = ref({})

const total = computed(() => props.slides.length + (slots.last ? 1 : 0))
// Arrows sit on the screenshot, so they only show while the active slide has one.
const onImage = computed(() => active.value < props.slides.length && !failed.value[active.value])

const reducedMotion = typeof window !== 'undefined'
  && window.matchMedia?.('(prefers-reduced-motion: reduce)').matches

function goTo(i) {
  const el = track.value
  if (!el) return
  const index = Math.max(0, Math.min(total.value - 1, i))
  el.scrollTo({ left: index * el.clientWidth, behavior: reducedMotion ? 'auto' : 'smooth' })
}
function next() { goTo(active.value + 1) }
function prev() { goTo(active.value - 1) }
defineExpose({ next, prev, goTo })

function syncHeight() {
  const el = itemEls.value[active.value]
  if (el) trackHeight.value = el.offsetHeight
}

let raf = 0
function onScroll() {
  cancelAnimationFrame(raf)
  raf = requestAnimationFrame(() => {
    const el = track.value
    if (!el || !el.clientWidth) return
    const i = Math.round(el.scrollLeft / el.clientWidth)
    if (i !== active.value) {
      active.value = i
      emit('change', i)
      syncHeight()
    }
  })
}

function onKey(e) {
  if (e.key === 'ArrowRight') { e.preventDefault(); next() }
  else if (e.key === 'ArrowLeft') { e.preventDefault(); prev() }
}

let ro = null
onMounted(async () => {
  emit('change', 0)
  await nextTick()
  syncHeight()
  if (typeof ResizeObserver !== 'undefined') {
    ro = new ResizeObserver(() => syncHeight())
    itemEls.value.forEach((el) => el && ro.observe(el))
    ro.observe(track.value)
  }
})
onBeforeUnmount(() => { cancelAnimationFrame(raf); ro?.disconnect() })

function onLoad(i) { loaded.value[i] = true; syncHeight() }
function onError(i) { failed.value[i] = true; syncHeight() }
</script>

<template>
  <div class="hc" role="region" aria-roledescription="carousel" aria-label="Release highlights">
    <div class="hc-stage">
      <ul
        ref="track"
        class="hc-track"
        :style="trackHeight ? { height: `${trackHeight}px` } : null"
        tabindex="0"
        aria-live="polite"
        @scroll.passive="onScroll"
        @keydown="onKey"
      >
        <li
          v-for="(slide, i) in slides"
          :key="i"
          :ref="(el) => (itemEls[i] = el)"
          class="hc-item"
          role="group"
          aria-roledescription="slide"
          :aria-label="`${i + 1} of ${total}`"
        >
          <div v-if="!failed[i]" class="hc-frame">
            <div v-if="!loaded[i]" class="hc-skeleton" aria-hidden="true" />
            <img
              :src="slide.image"
              :alt="slide.alt || slide.title"
              :loading="i === 0 ? 'eager' : 'lazy'"
              decoding="async"
              draggable="false"
              class="hc-img"
              :class="loaded[i] ? 'opacity-100' : 'opacity-0'"
              @load="onLoad(i)"
              @error="onError(i)"
            />
          </div>
          <div class="hc-copy">
            <h3 class="font-heading text-lg font-semibold tracking-tight text-slate-900">{{ slide.title }}</h3>
            <p v-if="slide.body" class="mt-1 text-sm leading-relaxed text-slate-600">{{ slide.body }}</p>
          </div>
        </li>

        <li
          v-if="$slots.last"
          :ref="(el) => (itemEls[slides.length] = el)"
          class="hc-item"
          role="group"
          aria-roledescription="slide"
          :aria-label="`${total} of ${total}`"
        >
          <div class="hc-copy hc-last"><slot name="last" /></div>
        </li>
      </ul>

      <template v-if="total > 1">
        <button
          type="button"
          class="hc-arrow left-2"
          :class="active === 0 || !onImage ? 'hc-arrow-off' : ''"
          aria-label="Previous slide"
          :disabled="active === 0"
          @click="prev"
        ><ChevronLeftIcon class="h-5 w-5" /></button>
        <button
          type="button"
          class="hc-arrow right-2"
          :class="active >= total - 1 || !onImage ? 'hc-arrow-off' : ''"
          aria-label="Next slide"
          :disabled="active >= total - 1"
          @click="next"
        ><ChevronRightIcon class="h-5 w-5" /></button>
      </template>
    </div>

    <div v-if="total > 1" class="hc-dots" role="tablist" aria-label="Choose a slide">
      <button
        v-for="n in total"
        :key="n"
        type="button"
        role="tab"
        class="hc-dot"
        :class="n - 1 === active ? 'hc-dot-on' : ''"
        :aria-selected="n - 1 === active"
        :aria-label="`Go to slide ${n}`"
        @click="goTo(n - 1)"
      />
    </div>
  </div>
</template>

<style scoped>
.hc { container-type: inline-size; }
.hc-stage { position: relative; }
.hc-track {
  display: flex;
  align-items: flex-start;
  overflow-x: auto;
  overflow-y: hidden;
  scroll-snap-type: x mandatory;
  scrollbar-width: none;
  overscroll-behavior-x: contain;
  transition: height 220ms ease;
  outline: none;
}
.hc-track::-webkit-scrollbar { display: none; }
.hc-track:focus-visible { box-shadow: inset 0 0 0 2px #0088F0; }
.hc-item {
  flex: 0 0 100%;
  min-width: 0;
  scroll-snap-align: start;
  scroll-snap-stop: always;
}

.hc-frame {
  position: relative;
  /* 2:1 of the carousel width, capped by the viewport so the title, copy and dots stay on screen. */
  width: 100%;
  height: min(50cqw, 42vh);
  height: min(50cqw, 42dvh);
  background: #EFF8FF;
  overflow: hidden;
  border-bottom: 1px solid #E2E8F0;
}
.hc-skeleton {
  position: absolute;
  inset: 0;
  background: linear-gradient(100deg, #EFF8FF 30%, #DCEEFF 50%, #EFF8FF 70%);
  background-size: 200% 100%;
  animation: hc-shimmer 1.4s linear infinite;
}
@keyframes hc-shimmer { to { background-position: -200% 0; } }
.hc-img {
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  object-fit: cover;
  object-position: top left;
  transition: opacity 250ms ease;
  user-select: none;
}
.hc-copy { padding: 16px 20px 6px; }
.hc-last { padding-top: 18px; }

.hc-arrow {
  position: absolute;
  top: calc(min(50cqw, 42dvh) / 2 - 20px);
  display: none;
  height: 40px;
  width: 40px;
  align-items: center;
  justify-content: center;
  border-radius: 999px;
  background: rgba(255, 255, 255, .94);
  color: #0F2A4D;
  box-shadow: 0 1px 3px rgba(15, 42, 77, .25);
  transition: opacity 150ms, transform 150ms;
}
.hc-arrow:hover { transform: scale(1.06); }
.hc-arrow-off { opacity: 0; pointer-events: none; }
@media (min-width: 640px) { .hc-arrow { display: inline-flex; } }

.hc-dots {
  display: flex;
  justify-content: center;
  gap: 2px;
  padding: 8px 0 2px;
}
.hc-dot {
  position: relative;
  height: 24px;
  width: 24px;
}
.hc-dot::after {
  content: '';
  position: absolute;
  top: 50%;
  left: 50%;
  height: 8px;
  width: 8px;
  border-radius: 999px;
  background: #CBD5E1;
  transform: translate(-50%, -50%);
  transition: width 200ms ease, background-color 200ms ease;
}
.hc-dot-on::after { width: 22px; background: #0088F0; }

@media (prefers-reduced-motion: reduce) {
  .hc-track { transition: none; }
  .hc-skeleton { animation: none; }
  .hc-img, .hc-dot::after, .hc-arrow { transition: none; }
}
</style>

<style>
/* Dark theme */
@media screen {
  :root.dark .hc-frame { background: #162036; border-bottom-color: #27344F; }
  :root.dark .hc-skeleton { background-image: linear-gradient(100deg, #162036 30%, #1C2740 50%, #162036 70%); }
  :root.dark .hc-arrow { background: rgba(28, 39, 64, .94); color: #E2E9F4; }
  :root.dark .hc-dot:not(.hc-dot-on)::after { background: #34446A; }
}
</style>
