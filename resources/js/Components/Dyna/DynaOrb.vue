<script setup>
import { computed } from 'vue'
import DynaMark from './DynaMark.vue'

/*
 * The voice orb. One calm circle in the Atlas blue; the motion always means something:
 * idle = slow breathing, listening = swells with the microphone, thinking = steady with a turning arc,
 * speaking = pulses with Dyna's voice, confirming = dimmed, muted/error = still. With reduced motion the orb is a
 * static ring and the text label below it carries the state.
 */
const props = defineProps({
  state: { type: String, default: 'idle' },
  micLevel: { type: Number, default: 0 },
  outLevel: { type: Number, default: 0 },
  size: { type: Number, default: 168 },
})

const level = computed(() => (props.state === 'listening' ? props.micLevel : props.state === 'speaking' ? props.outLevel : 0))
const scale = computed(() => 1 + Math.min(1, level.value) * (props.state === 'speaking' ? 0.22 : 0.18))
const calm = computed(() => ['muted', 'error', 'confirming', 'connecting', 'reconnecting'].includes(props.state))
// What the constellation inside the orb is doing.
const markState = computed(() => ({ listening: 'listening', thinking: 'thinking', speaking: 'speaking', idle: 'idle' })[props.state] ?? (calm.value ? 'off' : 'idle'))
const ringOpacity = computed(() => (calm.value ? 0.25 : 0.18 + Math.min(1, level.value) * 0.5))
</script>

<template>
  <div class="relative flex items-center justify-center" :style="{ width: `${size}px`, height: `${size}px` }" aria-hidden="true">
    <!-- outer ring that breathes or follows the voice -->
    <span
      :class="['orb-ring absolute inset-0 rounded-full border-2 border-blue-500', state === 'idle' ? 'orb-breathe' : '']"
      :style="{ opacity: ringOpacity, transform: `scale(${1.08 + level * 0.18})` }"
    />
    <!-- the orb: the Atlas blue with the constellation from the Atlas mark in the middle -->
    <span
      :class="['orb-core relative flex items-center justify-center rounded-full transition-colors duration-300', calm ? 'orb-calm' : 'orb-blue', state === 'idle' ? 'orb-breathe' : '']"
      :style="{ width: `${size * 0.66}px`, height: `${size * 0.66}px`, transform: `scale(${scale})`, opacity: state === 'confirming' ? 0.55 : 1 }"
    >
      <DynaMark class="w-[78%]" variant="white" :state="markState" :level="level" />
    </span>
    <!-- thinking arc -->
    <svg v-if="state === 'thinking'" class="orb-spin absolute inset-0" :viewBox="`0 0 ${size} ${size}`">
      <circle :cx="size / 2" :cy="size / 2" :r="size / 2 - 4" fill="none" stroke="#0068d6" stroke-width="3" stroke-linecap="round" :stroke-dasharray="`${size * 0.5} ${size * 2}`" />
    </svg>
  </div>
</template>

<style scoped>
.orb-core { transition: transform 90ms linear; box-shadow: 0 0 0 6px rgba(0, 136, 240, 0.12); }
.orb-blue { background: linear-gradient(180deg, #0088f0 0%, #00a6fa 100%); }
.orb-calm { background: #cbd5e1; box-shadow: 0 0 0 6px rgba(148, 163, 184, 0.15); }
.orb-ring { transition: transform 90ms linear, opacity 120ms linear; }
.orb-breathe { animation: orb-breathe 4s ease-in-out infinite; }
.orb-spin { animation: orb-spin 1.4s linear infinite; }
@keyframes orb-breathe { 0%, 100% { transform: scale(1); } 50% { transform: scale(1.06); } }
@keyframes orb-spin { to { transform: rotate(360deg); } }
@media (prefers-reduced-motion: reduce) {
  .orb-breathe, .orb-spin { animation: none; }
  .orb-core, .orb-ring { transition: none; }
}
</style>
