<template>
  <div class="atlas-loader" :class="size === 'lg' ? 'atlas-loader-lg' : ''">
    <div class="atlas-loader-stage" aria-hidden="true">
      <!-- Orbiting arc around the mark -->
      <svg viewBox="0 0 100 100" class="atlas-loader-ring">
        <defs>
          <linearGradient :id="`${uid}-spark`" x1="0" y1="0" x2="1" y2="1">
            <stop offset="0%" stop-color="#6FD0FF" />
            <stop offset="100%" stop-color="#0068D6" />
          </linearGradient>
        </defs>
        <circle cx="50" cy="50" r="46" pathLength="100" class="atlas-loader-outline" />
        <circle cx="50" cy="50" r="46" pathLength="100" class="atlas-loader-tail" :stroke="`url(#${uid}-spark)`" />
        <circle cx="50" cy="50" r="46" pathLength="100" class="atlas-loader-orbit" :stroke="`url(#${uid}-spark)`" />
      </svg>
      <!-- Ripple that leaves the mark on each beat -->
      <span class="atlas-loader-ripple" />
      <!-- Soft glow copy behind the mark, breathing with the heartbeat -->
      <img src="/images/atlas-mark.png?v=2" alt="" class="atlas-loader-glow" />
      <!-- The mark, softly beating -->
      <img src="/images/atlas-mark.png?v=2" alt="" class="atlas-loader-fill" />
    </div>
    <p v-if="caption" class="atlas-loader-caption">{{ caption }}<span class="atlas-loader-dots" /></p>
  </div>
</template>

<script setup>
import { useId } from 'vue'

defineProps({
  /** Caption under the mark (animated ellipsis appended). Omit for mark only. */
  caption: { type: String, default: '' },
  size: { type: String, default: 'md' }, // 'md' | 'lg'
})

const uid = `atlas-loader-${useId()}`
</script>

<style>
.atlas-loader {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 0.875rem;
  animation: atlas-loader-enter 0.16s ease-out both;
}

@keyframes atlas-loader-enter {
  from { opacity: 0; transform: scale(0.96); }
  to { opacity: 1; transform: scale(1); }
}

/* Even pixel sizes so 58% / 21% land on whole pixels (no half-pixel blur) */
.atlas-loader-stage {
  position: relative;
  width: 72px;
  height: 72px;
  --mark: 42px;
  --mark-inset: 15px;
}

.atlas-loader-lg .atlas-loader-stage {
  width: 96px;
  height: 96px;
  --mark: 56px;
  --mark-inset: 20px;
}

.atlas-loader-ring {
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  overflow: visible;
}

.atlas-loader-glow,
.atlas-loader-fill {
  position: absolute;
  /* ~58% of the stage keeps the squared corner clear of the ring. */
  inset: var(--mark-inset);
  width: var(--mark);
  height: var(--mark);
  object-fit: contain;
}

/* The squared corner + flange put the mark's centre of mass 4.2% of its width
   right of its bounding box (measured on the PNG: centroid 54.2%). Shift it
   left by that amount so the visual weight, not the bbox, sits at the ring
   centre. translate (not transform) so the beat's scale is unaffected. */
.atlas-loader-glow,
.atlas-loader-fill {
  translate: -4.2% 0;
  transform-origin: 50% 50%;
  animation: atlas-loader-beat 1.6s ease-in-out infinite;
}

.atlas-loader-glow {
  filter: blur(10px);
  opacity: 0.45;
  animation-name: atlas-loader-beat, atlas-loader-breathe;
  animation-duration: 1.6s, 1.6s;
}

.atlas-loader-outline {
  fill: none;
  stroke: #0088f0;
  stroke-width: 2;
  stroke-linecap: round;
  opacity: 0.25;
}

.atlas-loader-ripple {
  position: absolute;
  inset: var(--mark-inset);
  border: 1.5px solid #0088f0;
  border-radius: 50%;
  opacity: 0;
  pointer-events: none;
  animation: atlas-loader-ripple 1.6s ease-out infinite;
}

@keyframes atlas-loader-ripple {
  0%, 10% { transform: scale(1); opacity: 0; }
  12% { transform: scale(1); opacity: 0.45; }
  60% { transform: scale(1.38); opacity: 0; }
  100% { transform: scale(1.38); opacity: 0; }
}

/* Fainter, thinner arc trailing just behind the bright one */
.atlas-loader-tail {
  fill: none;
  stroke-width: 2.5;
  stroke-linecap: round;
  stroke-dasharray: 24 76;
  opacity: 0.35;
  animation: atlas-loader-tail 1.9s linear infinite;
}

@keyframes atlas-loader-tail {
  from { stroke-dashoffset: 24; }
  to { stroke-dashoffset: -76; }
}

.atlas-loader-orbit {
  fill: none;
  stroke-width: 3.5;
  stroke-linecap: round;
  stroke-dasharray: 26 74;
  filter: drop-shadow(0 0 5px rgba(0, 136, 240, 0.8));
  animation: atlas-loader-orbit 1.9s linear infinite;
}

/* lub-dub heartbeat */
@keyframes atlas-loader-beat {
  0%, 60%, 100% { transform: scale(1); }
  12% { transform: scale(1.055); }
  24% { transform: scale(1.005); }
  36% { transform: scale(1.04); }
}

@keyframes atlas-loader-breathe {
  0%, 60%, 100% { opacity: 0.35; }
  12% { opacity: 0.65; }
  36% { opacity: 0.55; }
}

@keyframes atlas-loader-orbit {
  to { stroke-dashoffset: -100; }
}

.atlas-loader-caption {
  position: relative;
  margin: 0;
  /* cancel the trailing letter-spacing so the text is truly centred */
  padding-left: 0.14em;
  font-size: 0.75rem;
  font-weight: 600;
  letter-spacing: 0.14em;
  text-transform: uppercase;
  color: #64748b;
}

/* dots hang off the right edge so they never shift the centred text */
.atlas-loader-dots {
  position: absolute;
  left: 100%;
  top: 0;
  white-space: nowrap;
}

.atlas-loader-dots::after {
  content: '';
  animation: atlas-loader-dots 1.6s steps(4, end) infinite;
}

@keyframes atlas-loader-dots {
  0% { content: ''; }
  25% { content: '.'; }
  50% { content: '..'; }
  75% { content: '...'; }
}

@media (prefers-reduced-motion: reduce) {
  .atlas-loader-glow,
  .atlas-loader-fill,
  .atlas-loader-dots::after {
    animation: none;
  }
  .atlas-loader-fill { animation: atlas-loader-breathe 2s ease-in-out infinite; }
  .atlas-loader-orbit,
  .atlas-loader-tail,
  .atlas-loader-ripple { display: none; }
  .atlas-loader { animation: none; }
}
</style>
