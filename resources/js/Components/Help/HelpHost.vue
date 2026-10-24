<script setup>
// Mounted once in app.js. Owns the guide panel, the "?" shortcut, the floating fallback button
// for pages without a layout button, and the docked layout (page content shifts left on wide screens).
import { computed, defineAsyncComponent, onBeforeUnmount, onMounted, ref, watch, watchEffect } from 'vue'
import { usePage } from '@inertiajs/vue3'
import HelpInfoButton from '@/Components/Help/HelpInfoButton.vue'
import { guide, inlineTriggers, retargetGuide, toggleGuide } from '@/Composables/useHelpGuide'

const HelpDrawer = defineAsyncComponent(() => import('@/Components/Help/HelpDrawer.vue'))

const page = usePage()
const ctx = computed(() => page.props.help)

// Wide screens dock the panel beside the page; narrower ones overlay it.
const query = typeof window !== 'undefined' ? window.matchMedia('(min-width: 1280px)') : null
const docked = ref(query?.matches ?? false)
const onQuery = (e) => { docked.value = e.matches }

const everOpened = ref(false)
watch(() => guide.open, (v) => { if (v) everOpened.value = true })

watchEffect(() => {
  document.body.classList.toggle('help-open', guide.open)
  document.body.classList.toggle('help-docked', guide.open && docked.value)
})

// Follow navigation: update or close the panel when the user moves to another page.
watch(ctx, (next) => retargetGuide(next), { deep: false })

function isTyping(el) {
  if (!el) return false
  const tag = el.tagName
  return tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || el.isContentEditable
}
function onKey(e) {
  if (e.key !== '?' || e.ctrlKey || e.metaKey || e.altKey) return
  if (isTyping(e.target) || !ctx.value) return
  e.preventDefault()
  toggleGuide(ctx.value)
}

onMounted(() => {
  query?.addEventListener('change', onQuery)
  window.addEventListener('keydown', onKey)
})
onBeforeUnmount(() => {
  query?.removeEventListener('change', onQuery)
  window.removeEventListener('keydown', onKey)
  document.body.classList.remove('help-docked', 'help-open')
})
</script>

<template>
  <HelpInfoButton v-if="ctx && inlineTriggers === 0 && !guide.open" variant="floating" />
  <HelpDrawer v-if="everOpened" :docked="docked" />
</template>
