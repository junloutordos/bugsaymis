<script setup>
import { ref } from 'vue'

// Copies the Atom feed address for people who use a feed reader. A raw feed opens as plain XML in a browser,
// which looks broken to most visitors, so the primary action is "copy the address", not "open the file".
const message = ref('')
const manual = ref(false)
let timer

const address = () => `${window.location.origin}/feed.xml`

function legacyCopy(text) {
  try {
    const el = document.createElement('textarea')
    el.value = text
    el.setAttribute('readonly', '')
    el.style.position = 'fixed'
    el.style.opacity = '0'
    document.body.appendChild(el)
    el.select()
    const ok = document.execCommand('copy')
    document.body.removeChild(el)
    return ok
  } catch {
    return false
  }
}

async function copy() {
  const text = address()
  let ok = false
  try {
    if (navigator.clipboard?.writeText) {
      await navigator.clipboard.writeText(text)
      ok = true
    }
  } catch {
    ok = false
  }
  if (!ok) ok = legacyCopy(text)

  clearTimeout(timer)
  if (ok) {
    manual.value = false
    message.value = 'Feed address copied.'
    timer = setTimeout(() => { message.value = '' }, 3000)
  } else {
    // Clipboard blocked (some in-app browsers): show the address so it can be copied by hand.
    manual.value = true
    message.value = "Couldn't copy automatically. Copy this address instead:"
  }
}
</script>

<template>
  <span class="inline">
    Follow updates in a feed reader:
    <button
      type="button"
      class="ml-1 inline-flex min-h-[44px] items-center rounded px-1 font-medium text-atlas underline outline-none hover:text-[#1A43A3] focus-visible:ring-2 focus-visible:ring-atlas sm:min-h-0 sm:px-0"
      @click="copy"
    >Copy feed address</button>
    <a href="/feed.xml" class="ml-2 inline-flex min-h-[44px] items-center rounded px-1 text-atlas underline outline-none focus-visible:ring-2 focus-visible:ring-atlas sm:min-h-0 sm:px-0">Open feed</a>
    <span role="status" class="mt-1 block text-slate-600">
      <template v-if="message">{{ message }}</template>
      <template v-if="manual"> <code class="select-all break-all rounded bg-slate-100 px-1.5 py-0.5 text-slate-800">{{ address() }}</code></template>
    </span>
  </span>
</template>
