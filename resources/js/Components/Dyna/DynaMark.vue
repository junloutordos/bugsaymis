<script setup>
import { computed } from 'vue'

/*
 * The constellation from the Atlas mark (four connected circles with their small satellites), drawn as vector so it
 * can move. It is Dyna's icon everywhere and the heart of the voice orb.
 *   state: idle (satellites drift) | listening (nodes swell with `level`) | thinking (a pulse chases along the chain)
 *          | speaking (a wave runs through the nodes, scaled by `level`) | off (muted/error: still and dim)
 *   variant: white (on the blue orb or chip) | blue (on white) | mono (inherits the text colour, for toolbar icons)
 * With reduced motion the animations are off and the shape is simply still.
 */
const props = defineProps({
  state: { type: String, default: 'idle' },
  level: { type: Number, default: 0 },
  variant: { type: String, default: 'blue' },
})

const colors = computed(() => ({
  white: { node: '#ffffff', soft: '#cfe9ff' },
  blue: { node: '#0088f0', soft: '#8ccbff' },
  mono: { node: 'currentColor', soft: 'currentColor' },
})[props.variant])

const style = computed(() => ({
  '--l': String(Math.max(0, Math.min(1, props.level))),
  '--node': colors.value.node,
  '--soft': colors.value.soft,
}))
</script>

<template>
  <svg viewBox="82 118 380 236" :class="['dyna-mark', `is-${state}`, `v-${variant}`]" :style="style" aria-hidden="true" focusable="false">
    <!-- the links and the bridges between the big nodes -->
    <g class="soft" fill="none" stroke="var(--soft)" stroke-linecap="round">
      <path class="bridge" d="M135 299 L222 211 L311 299 L398 211" stroke-width="30" opacity="0.32" />
      <path class="link l1" d="M157 214 L178 211" stroke-width="3.5" />
      <path class="link l2" d="M227 293 L265 297" stroke-width="3.5" />
      <path class="link l3" d="M324 199 L352 211" stroke-width="3.5" />
      <path class="link l4" d="M316 185 L336 166" stroke-width="3.5" />
    </g>
    <!-- satellites -->
    <g fill="var(--soft)">
      <circle class="sat s1" cx="148" cy="217" r="9" />
      <circle class="sat s2" cx="221" cy="292" r="6" />
      <circle class="sat s3" cx="311" cy="197" r="13" />
      <circle class="sat s4" cx="342" cy="148" r="21" />
    </g>
    <!-- the four big nodes -->
    <g fill="var(--node)">
      <circle class="node n1" cx="135" cy="299" r="46" />
      <circle class="node n2" cx="222" cy="211" r="46" />
      <circle class="node n3" cx="311" cy="299" r="46" />
      <circle class="node n4" cx="398" cy="211" r="46" />
    </g>
  </svg>
</template>

<style scoped>
.dyna-mark { display: block; overflow: visible; }
.dyna-mark .node, .dyna-mark .sat { transform-box: fill-box; transform-origin: center; }
.dyna-mark .link { stroke-dasharray: 60; stroke-dashoffset: 0; }

/* idle: satellites drift very slowly */
.is-idle .s1 { animation: mk-drift 7s ease-in-out infinite; }
.is-idle .s2 { animation: mk-drift 6s ease-in-out -2s infinite; }
.is-idle .s3 { animation: mk-drift 8s ease-in-out -4s infinite; }
.is-idle .s4 { animation: mk-drift 9s ease-in-out -1s infinite; }

/* listening: the nodes swell with the microphone level */
.is-listening .node { transform: scale(calc(1 + var(--l) * 0.22)); transition: transform 90ms linear; }
.is-listening .n2, .is-listening .n3 { transform: scale(calc(1 + var(--l) * 0.3)); }
.is-listening .sat { animation: mk-drift 4s ease-in-out infinite; }

/* thinking: a pulse chases A -> B -> C -> D, and the links shimmer */
.is-thinking .node { animation: mk-chase 1.3s ease-in-out infinite; }
.is-thinking .n2 { animation-delay: 0.22s; }
.is-thinking .n3 { animation-delay: 0.44s; }
.is-thinking .n4 { animation-delay: 0.66s; }
.is-thinking .link { animation: mk-shimmer 1.3s linear infinite; }
.is-thinking .sat { animation: mk-drift 2.2s ease-in-out infinite; }

/* speaking: a wave runs through the nodes; louder voice, taller wave */
.is-speaking .node { animation: mk-wave 0.8s ease-in-out infinite; }
.is-speaking .n2 { animation-delay: 0.1s; }
.is-speaking .n3 { animation-delay: 0.2s; }
.is-speaking .n4 { animation-delay: 0.3s; }
.is-speaking .sat { animation: mk-wave 0.8s ease-in-out -0.15s infinite; }
.is-speaking .link { stroke-width: 5; }

/* off: still and dim */
.is-off { opacity: 0.5; }

@keyframes mk-drift { 0%, 100% { transform: translate(0, 0); } 50% { transform: translate(3px, -4px); } }
@keyframes mk-chase { 0%, 100% { transform: scale(1); opacity: 1; } 35% { transform: scale(1.16); opacity: 1; } 70% { transform: scale(0.94); opacity: 0.8; } }
@keyframes mk-shimmer { to { stroke-dashoffset: -120; } }
@keyframes mk-wave { 0%, 100% { transform: scale(1); } 50% { transform: scale(calc(1.08 + var(--l) * 0.4)); } }

@media (prefers-reduced-motion: reduce) {
  .dyna-mark *, .dyna-mark { animation: none !important; transition: none !important; }
}
</style>
