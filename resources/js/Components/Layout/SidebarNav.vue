<script>
// In-memory fallback for browsers where sessionStorage is unavailable.
const savedScrollByUser = new Map()
</script>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { ChevronDownIcon, MagnifyingGlassIcon } from '@heroicons/vue/24/outline'
import SidebarLink from '@/Components/SidebarLink.vue'
import { useSidebarState } from '@/Composables/useSidebarState.js'
import { isReportModalRoute } from '@/Composables/useReportModals.js'

const props = defineProps({
  menu:        { type: Array, required: true },
  collapsed:   { type: Boolean, default: false },
  searching:   { type: Boolean, default: false },
  resultCount: { type: Number, default: 0 },
  isActive:    { type: Function, required: true },
  getBadge:    { type: Function, required: true },
  getGroupBadge: { type: Function, required: true },
})

const emit = defineEmits(['open-report', 'clear-search'])

const page = usePage()
const { expanded } = useSidebarState()

const nav = ref(null)

// ─── Groups ──────────────────────────────────────────────────────────────────
const isGroupOpen = (item) => props.searching || !!expanded[item.label]
const groupHasActive = (item) => item.children?.some((c) => props.isActive(c.routeName)) ?? false

// Accordion: at most one group stays open.
const openOnly = (label) => {
  Object.keys(expanded).forEach((key) => { expanded[key] = false })
  expanded[label] = true
}

const toggleGroup = (item) => {
  if (props.searching) return
  if (expanded[item.label]) expanded[item.label] = false
  else openOnly(item.label)
}

const expandActiveGroups = () => {
  const active = props.menu.find(groupHasActive)
  if (active) return openOnly(active.label)
  // No active group: collapse any extras left over in persisted state.
  const firstOpen = Object.keys(expanded).find((key) => expanded[key])
  if (firstOpen) openOnly(firstOpen)
}

const groupId = (item) => `sidebar-group-${item.label.toLowerCase().replace(/[^a-z0-9]+/g, '-')}`

// ─── Collapsed-rail flyout ───────────────────────────────────────────────────
// The rail is 68px wide, so a group's children open in a floating panel beside it.
const flyout = ref(null) // { item, top, left }
let flyoutTimer = null

const openFlyout = (item, event) => {
  clearTimeout(flyoutTimer)
  const rect = event.currentTarget.getBoundingClientRect()
  flyout.value = { item, top: Math.max(8, rect.top), left: rect.right + 8 }
}
const scheduleFlyoutClose = () => {
  clearTimeout(flyoutTimer)
  flyoutTimer = setTimeout(() => { flyout.value = null }, 150)
}
const cancelFlyoutClose = () => clearTimeout(flyoutTimer)
const closeFlyout = () => {
  clearTimeout(flyoutTimer)
  flyout.value = null
}
const toggleFlyout = (item, event) => {
  if (flyout.value?.item.label === item.label) closeFlyout()
  else openFlyout(item, event)
}

watch(() => props.collapsed, (value) => { if (!value) closeFlyout() })

const onReport = (routeName) => {
  closeFlyout()
  emit('open-report', routeName)
}

// ─── Scroll position ─────────────────────────────────────────────────────────
const userKey = page.props.auth?.user?.id ?? 'guest'
const storageKey = `atlas.sidebar.scroll.${userKey}`
let saveFrame = null

const rememberScroll = (force = false) => {
  if (!nav.value) return
  if (props.searching && !force) return

  const position = nav.value.scrollTop
  savedScrollByUser.set(userKey, position)
  try {
    window.sessionStorage.setItem(storageKey, String(position))
  } catch {
    // The module-level value still preserves position during this page session.
  }
}

const scheduleScrollSave = () => {
  if (saveFrame !== null) return
  saveFrame = window.requestAnimationFrame(() => {
    saveFrame = null
    rememberScroll()
  })
}

const ensureActiveVisible = () => {
  const el = nav.value
  const activeLink = el?.querySelector('[data-sidebar-active="true"]')
  if (!el || !activeLink) return

  const navRect = el.getBoundingClientRect()
  const linkRect = activeLink.getBoundingClientRect()
  const edge = 12

  if (linkRect.top < navRect.top + edge) {
    el.scrollTop -= navRect.top + edge - linkRect.top
  } else if (linkRect.bottom > navRect.bottom - edge) {
    el.scrollTop += linkRect.bottom - (navRect.bottom - edge)
  }
  rememberScroll()
}

const restoreScroll = async () => {
  await nextTick()
  if (!nav.value) return

  let position = savedScrollByUser.get(userKey) ?? 0
  try {
    const stored = window.sessionStorage.getItem(storageKey)
    if (stored !== null && Number.isFinite(Number(stored))) position = Number(stored)
  } catch {
    // Use the module-level fallback.
  }

  nav.value.scrollTop = Math.max(0, position)
  window.requestAnimationFrame(ensureActiveVisible)
}

watch(() => props.searching, async (now, was) => {
  if (!was && now) rememberScroll(true)
  await nextTick()
  if (now) {
    if (nav.value) nav.value.scrollTop = 0
  } else if (was) {
    await restoreScroll()
  }
})

watch(() => page.url, async () => {
  expandActiveGroups()
  closeFlyout()
  await nextTick()
  window.requestAnimationFrame(ensureActiveVisible)
})

expandActiveGroups()
onMounted(restoreScroll)
onBeforeUnmount(() => {
  if (saveFrame !== null) window.cancelAnimationFrame(saveFrame)
  clearTimeout(flyoutTimer)
  rememberScroll()
})

const sectionClass = computed(() => props.collapsed ? 'my-2 mx-3 h-px bg-slate-200' : '')
defineExpose({ rememberScroll })
</script>

<template>
  <nav
    ref="nav"
    aria-label="Main navigation"
    class="sidebar-nav flex-1 space-y-0.5 overflow-y-auto px-2 py-3"
    @scroll.passive="scheduleScrollSave"
  >
    <template v-for="item in menu" :key="item.label">
      <!-- Section label -->
      <div
        v-if="item.type === 'section' && !collapsed"
        class="flex items-center gap-2 px-3 pb-1.5 pt-5"
      >
        <span class="shrink-0 text-xs font-semibold text-slate-500">{{ item.label }}</span>
        <span class="h-px flex-1 bg-slate-100"></span>
      </div>
      <div v-else-if="item.type === 'section' && collapsed" :class="sectionClass" role="separator" />

      <!-- Single link -->
      <SidebarLink
        v-else-if="!item.children"
        :href="item.href"
        :target="item.target"
        :icon="item.icon"
        :label="item.label"
        :collapsed="collapsed"
        :active="isActive(item.routeName)"
        :badge="getBadge(item)"
        :tag="item.tag"
      />

      <!-- Group with children -->
      <div v-else :data-help="item.helpAnchor || null">
        <button
          type="button"
          :aria-expanded="collapsed ? flyout?.item.label === item.label : isGroupOpen(item)"
          :aria-controls="collapsed ? null : groupId(item)"
          :aria-haspopup="collapsed ? 'true' : null"
          :title="collapsed ? item.label : null"
          class="group relative flex w-full items-center rounded-lg px-3 py-2.5 text-sm font-medium transition-colors duration-150 hover:bg-slate-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-indigo-500 md:py-2"
          :class="groupHasActive(item) ? 'font-semibold text-slate-900' : 'text-slate-600 hover:text-slate-900'"
          @click="collapsed ? toggleFlyout(item, $event) : toggleGroup(item)"
          @mouseenter="collapsed && openFlyout(item, $event)"
          @mouseleave="collapsed && scheduleFlyoutClose()"
          @keydown.esc="closeFlyout"
        >
          <component
            v-if="item.icon"
            :is="item.icon"
            class="h-[18px] w-[18px] shrink-0 transition-colors"
            :class="[
              collapsed ? 'mx-auto' : 'mr-3',
              groupHasActive(item) ? 'text-indigo-600' : 'text-slate-400 group-hover:text-slate-600',
            ]"
          />
          <span v-if="!collapsed" class="flex-1 truncate text-left">{{ item.label }}</span>
          <span v-else class="sr-only">{{ item.label }}</span>
          <span
            v-if="!collapsed && !isGroupOpen(item) && getGroupBadge(item) > 0"
            class="ml-1 inline-flex shrink-0 items-center justify-center rounded-full bg-amber-400 px-1.5 py-0.5 text-[11px] font-bold leading-none tabular-nums text-ink"
          >{{ getGroupBadge(item) }}<span class="sr-only"> pending</span></span>
          <span
            v-else-if="collapsed && getGroupBadge(item) > 0"
            class="absolute right-1 top-1 h-1.5 w-1.5 rounded-full bg-amber-400"
            aria-hidden="true"
          />
          <ChevronDownIcon
            v-if="!collapsed"
            class="ml-1 h-3.5 w-3.5 shrink-0 text-slate-400 transition-transform duration-200"
            :class="{ 'rotate-180': isGroupOpen(item) }"
          />
        </button>

        <!-- Inline children (full-width sidebar only) -->
        <div v-if="!collapsed" :id="groupId(item)" class="sidebar-group" :class="{ 'sidebar-group-open': isGroupOpen(item) }">
          <div
            class="sidebar-group-inner ml-4 mt-0.5 space-y-0.5 border-l pl-3"
            :class="groupHasActive(item) ? 'border-indigo-100' : 'border-slate-200'"
            :inert="isGroupOpen(item) ? null : ''"
          >
            <template v-for="child in item.children" :key="child.label">
              <SidebarLink
                v-if="!isReportModalRoute(child.routeName)"
                :href="child.href"
                :target="child.target"
                :label="child.label"
                :icon="child.icon"
                :active="isActive(child.routeName)"
                :badge="getBadge(child)"
                :tag="child.tag"
              />
              <SidebarLink
                v-else
                as-button
                :label="child.label"
                :icon="child.icon"
                @click="onReport(child.routeName)"
              />
            </template>
          </div>
        </div>
      </div>
    </template>

    <div
      v-if="searching && resultCount === 0"
      class="flex flex-col items-center px-4 py-10 text-center"
    >
      <MagnifyingGlassIcon class="h-8 w-8 text-slate-300" />
      <p class="mt-3 text-sm font-medium text-slate-600">No modules found</p>
      <p class="mt-1 text-xs text-slate-400">Try a different module or sidebar entry.</p>
      <button
        type="button"
        class="mt-3 rounded text-xs font-medium text-indigo-600 hover:text-indigo-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
        @click="emit('clear-search')"
      >
        Clear search
      </button>
    </div>
  </nav>

  <!-- Collapsed-rail flyout. Teleported: the sidebar clips overflow and is a transform container. -->
  <Teleport to="body">
    <div
      v-if="collapsed && flyout"
      class="fixed z-50 w-60 overflow-y-auto rounded-xl bg-white p-2 shadow-lg ring-1 ring-slate-200"
      :style="{ top: `${flyout.top}px`, left: `${flyout.left}px`, maxHeight: `calc(100vh - ${flyout.top + 16}px)` }"
      role="group"
      :aria-label="flyout.item.label"
      @mouseenter="cancelFlyoutClose"
      @mouseleave="scheduleFlyoutClose"
      @keydown.esc="closeFlyout"
    >
      <p class="px-3 pb-1.5 pt-1 font-heading text-xs font-semibold text-slate-500">{{ flyout.item.label }}</p>
      <div class="space-y-0.5">
        <template v-for="child in flyout.item.children" :key="child.label">
          <SidebarLink
            v-if="!isReportModalRoute(child.routeName)"
            :href="child.href"
            :target="child.target"
            :label="child.label"
            :icon="child.icon"
            :active="isActive(child.routeName)"
            :badge="getBadge(child)"
                :tag="child.tag"
          />
          <SidebarLink
            v-else
            as-button
            :label="child.label"
            :icon="child.icon"
            @click="onReport(child.routeName)"
          />
        </template>
      </div>
    </div>
  </Teleport>
</template>

<style scoped>
/* Smooth expand/collapse for sidebar groups (grid-rows 0fr -> 1fr) */
.sidebar-group {
  display: grid;
  grid-template-rows: 0fr;
  transition: grid-template-rows 200ms ease;
}
.sidebar-group-open {
  grid-template-rows: 1fr;
}
.sidebar-group-inner {
  overflow: hidden;
  min-height: 0;
}

/* Thin scrollbar — transparent until the nav is hovered */
.sidebar-nav {
  scrollbar-width: thin;
  scrollbar-color: transparent transparent;
}
.sidebar-nav:hover {
  scrollbar-color: #cbd5e1 transparent; /* slate-300 */
}
.sidebar-nav::-webkit-scrollbar {
  width: 6px;
}
.sidebar-nav::-webkit-scrollbar-thumb {
  background: transparent;
  border-radius: 9999px;
}
.sidebar-nav:hover::-webkit-scrollbar-thumb {
  background: #cbd5e1;
}
@media (prefers-reduced-motion: reduce) {
  .sidebar-group {
    transition: none;
  }
}
</style>

<style>
/* Dark theme */
@media screen {
  :root.dark .sidebar-nav:hover::-webkit-scrollbar-thumb { background: #44474E; }
}
</style>
