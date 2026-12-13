<script setup>
import { computed, ref } from 'vue'
import { usePage } from '@inertiajs/vue3'
import axios from 'axios'
import TopbarMenu from '@/Components/Layout/TopbarMenu.vue'
import { changeMode, syncTheme } from '@/Utils/theme.mjs'
import { CheckIcon, ComputerDesktopIcon, MoonIcon, SunIcon } from '@heroicons/vue/24/outline'

const options = [
  { value: 'light', label: 'Light', icon: SunIcon },
  { value: 'dark', label: 'Dark', icon: MoonIcon },
  { value: 'system', label: 'System', icon: ComputerDesktopIcon },
]

const page = usePage()
const appearance = computed(() => page.props.appearance)
const current = computed(() => options.find((o) => o.value === appearance.value?.mode) ?? options[0])
const failed = ref(false)

const save = (mode) => axios.put(route('profile.appearance.update'), { mode })

async function choose(mode, close) {
  failed.value = false
  // usePage() exposes the component and props as getters, which is what syncTheme reads.
  const ok = await changeMode(page, mode, save, () => syncTheme({ component: page.component, props: page.props }))
  if (ok) close()
  else failed.value = true
}
</script>

<template>
  <TopbarMenu v-if="appearance?.available" data-help="theme-menu" width-class="w-52">
    <template #trigger="{ open, toggle }">
      <button
        type="button"
        data-menu-trigger
        class="inline-flex h-9 w-9 items-center justify-center rounded-xl text-slate-500 transition-all duration-150 hover:bg-slate-100 hover:text-slate-800 active:scale-95 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
        :class="{ 'bg-slate-100 text-slate-700': open }"
        aria-haspopup="menu"
        :aria-expanded="open"
        :aria-label="`Theme: ${current.label}`"
        @click="failed = false; toggle()"
      >
        <component :is="current.icon" class="h-5 w-5" />
      </button>
    </template>

    <template #default="{ close }">
      <div class="flex items-center justify-between px-3 pb-1.5 pt-1">
        <span class="text-xs font-semibold uppercase tracking-wide text-slate-500">Theme</span>
        <span class="rounded-full bg-indigo-50 px-2 py-0.5 text-[10px] font-semibold text-indigo-700">Beta</span>
      </div>
      <button
        v-for="option in options"
        :key="option.value"
        type="button"
        role="menuitemradio"
        :aria-checked="option.value === appearance.mode"
        class="flex w-full items-center gap-3 px-3 py-2 text-left text-sm font-medium text-slate-700 transition-colors hover:bg-slate-50 focus:bg-slate-50 focus:outline-none"
        @click="choose(option.value, close)"
      >
        <component :is="option.icon" class="h-4 w-4 shrink-0 text-slate-400" />
        <span class="flex-1">{{ option.label }}</span>
        <CheckIcon v-if="option.value === appearance.mode" class="h-4 w-4 shrink-0 text-indigo-600" />
      </button>
      <p v-if="failed" role="alert" class="px-3 py-1.5 text-xs text-danger-600">Could not save your theme. Please try again.</p>
    </template>
  </TopbarMenu>
</template>
