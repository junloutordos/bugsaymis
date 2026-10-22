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
        <circle cx="50" cy="50" r="46" pathLength="100" class="atlas-loader-orbit" :stroke="`url(#${uid}-spark)`" />
      </svg>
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
}

.atlas-loader-stage {
  position: relative;
  width: 4.5rem;
  height: 4.5rem;
}

.atlas-loader-lg .atlas-loader-stage {
  width: 5.75rem;
  height: 5.75rem;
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
  inset: 17%;
  width: 66%;
  height: 66%;
  object-fit: contain;
}

.atlas-loader-glow,
.atlas-loader-fill {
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
  margin: 0;
  font-size: 0.75rem;
  font-weight: 600;
  letter-spacing: 0.14em;
  text-transform: uppercase;
  color: #64748b;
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
  .atlas-loader-orbit { display: none; }
}
</style>
