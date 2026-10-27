<script setup>
import { ref, computed, watch, onMounted, onBeforeUnmount } from 'vue'
import axios from 'axios'
import {
  MagnifyingGlassIcon,
  CheckIcon,
  ShieldCheckIcon,
  ExclamationTriangleIcon,
  SparklesIcon,
  ChevronDownIcon,
} from '@heroicons/vue/24/outline'

/**
 * Roles & Access picker used by Create/Edit User (and reusable anywhere roles are chosen).
 *
 * - Roles are ADDITIVE: pick as many as the person actually holds.
 * - A live "effective access" panel shows exactly what the combination grants and which
 *   role grants each permission, plus warnings for risky combinations.
 * - Suggestions come from the profile (employee category) and are never applied silently.
 */
const props = defineProps({
  modelValue:  { type: Array, default: () => [] },       // selected role ids
  roles:       { type: Array, default: () => [] },       // [{ id, name, description }]
  empCategory: { type: String, default: '' },
  disabled:    { type: Boolean, default: false },
})
const emit = defineEmits(['update:modelValue'])

const search = ref('')
const preview = ref({ count: 0, is_admin: false, modules: [], warnings: [], suggestions: [] })
const loading = ref(false)
const openModules = ref(new Set())
let timer = null
let controller = null

const selected = computed(() => new Set(props.modelValue.map(Number)))
const filteredRoles = computed(() => {
  const q = search.value.trim().toLowerCase()
  return props.roles.filter((r) => !q || r.name.toLowerCase().includes(q) || (r.description ?? '').toLowerCase().includes(q))
})
const selectedRoles = computed(() => props.roles.filter((r) => selected.value.has(r.id)))
const pendingSuggestions = computed(() =>
  (preview.value.suggestions ?? []).filter((s) => !selected.value.has(s.role_id))
)

function toggle(role) {
  if (props.disabled) return
  const next = new Set(selected.value)
  next.has(role.id) ? next.delete(role.id) : next.add(role.id)
  emit('update:modelValue', [...next])
}

function applySuggestions() {
  const next = new Set(selected.value)
  pendingSuggestions.value.forEach((s) => next.add(s.role_id))
  emit('update:modelValue', [...next])
}

function toggleModule(name) {
  const next = new Set(openModules.value)
  next.has(name) ? next.delete(name) : next.add(name)
  openModules.value = next
}

async function loadPreview() {
  controller?.abort()
  controller = new AbortController()
  loading.value = true
  try {
    const { data } = await axios.post(
      '/admin/rbac/roles-preview',
      { role_ids: [...selected.value], emp_category: props.empCategory || null },
      { signal: controller.signal },
    )
    preview.value = data
  } catch (e) {
    if (!axios.isCancel(e) && e.code !== 'ERR_CANCELED') console.error(e)
  } finally {
    loading.value = false
  }
}

function schedulePreview() {
  clearTimeout(timer)
  timer = setTimeout(loadPreview, 220)
}

watch(() => [props.modelValue.join(','), props.empCategory], schedulePreview)
onMounted(loadPreview)
onBeforeUnmount(() => { clearTimeout(timer); controller?.abort() })

const roleAccent = (name) => {
  if (name === 'Administrator') return 'ring-rose-300 bg-rose-50/60'
  return 'ring-indigo-300 bg-indigo-50/60'
}
</script>

<template>
  <!-- Lays out by the space it is given (drawer or modal), not the screen: side by side when there is room, stacked when not. -->
  <div class="flex flex-wrap gap-5">
    <!-- Role chooser -->
    <section class="min-w-0 flex-[3_1_24rem] space-y-3" aria-label="Choose roles">
      <div v-if="pendingSuggestions.length" class="flex flex-wrap items-center gap-3 rounded-xl border border-indigo-100 bg-gradient-to-r from-indigo-50 to-white px-4 py-3">
        <SparklesIcon class="h-5 w-5 text-indigo-500 shrink-0" aria-hidden="true" />
        <p class="text-sm text-slate-700 flex-1 min-w-[12rem]">
          Suggested for this profile:
          <strong v-for="(s, i) in pendingSuggestions" :key="s.role_id" class="font-semibold text-slate-900">{{ i ? ', ' : '' }}{{ s.name }}</strong>
          <span class="text-slate-500"> — {{ pendingSuggestions[0].reason }}</span>
        </p>
        <button type="button" class="text-sm font-medium text-indigo-600 hover:text-indigo-700 focus:outline-none focus-visible:underline" @click="applySuggestions">Apply</button>
      </div>

      <!-- Sticky header. -top-6/pt-6 let it cover the host's top padding while stuck, so cards never peek out above it. -->
      <div :class="['sticky -top-6 z-10 -mx-1 space-y-3 bg-white px-1 pb-2 pt-6', pendingSuggestions.length ? '' : '-mt-6']">
      <div class="relative">
        <MagnifyingGlassIcon class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" aria-hidden="true" />
        <input v-model="search" type="search" placeholder="Search roles…" class="app-input pl-9" aria-label="Search roles" />
      </div>

      <div v-if="selectedRoles.length" class="flex flex-wrap gap-1.5" aria-live="polite">
        <span v-for="r in selectedRoles" :key="r.id" class="inline-flex items-center gap-1 rounded-full bg-indigo-600 px-2.5 py-1 text-xs font-medium text-white">
          {{ r.name }}
          <button type="button" class="-mr-0.5 rounded-full p-0.5 hover:bg-indigo-500 focus:outline-none focus-visible:ring-2 focus-visible:ring-white" :aria-label="`Remove ${r.name}`" :disabled="disabled" @click="toggle(r)">
            <svg class="h-3 w-3" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M6.28 5.22a.75.75 0 0 0-1.06 1.06L8.94 10l-3.72 3.72a.75.75 0 1 0 1.06 1.06L10 11.06l3.72 3.72a.75.75 0 1 0 1.06-1.06L11.06 10l3.72-3.72a.75.75 0 0 0-1.06-1.06L10 8.94 6.28 5.22Z" /></svg>
          </button>
        </span>
      </div>
      <p v-else class="text-xs text-slate-500">No roles selected. Every active employee can still file and track their own requests.</p>
      </div>

      <!-- No inner scroll box: the drawer/modal is the only scroller, so card outlines and focus rings are never clipped. -->
      <ul class="grid grid-cols-[repeat(auto-fill,minmax(12rem,1fr))] gap-2" role="listbox" aria-label="Roles" aria-multiselectable="true">
        <li v-for="role in filteredRoles" :key="role.id" role="presentation">
          <button
            type="button"
            role="option"
            :aria-selected="selected.has(role.id)"
            :title="role.description || undefined"
            :disabled="disabled"
            :class="[
              'group flex h-full w-full items-start gap-3 rounded-xl p-3 text-left ring-1 transition-all focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500',
              selected.has(role.id) ? roleAccent(role.name) + ' shadow-sm' : 'ring-slate-200 bg-white hover:ring-slate-300 hover:bg-slate-50',
              disabled ? 'opacity-60 cursor-not-allowed' : '',
            ]"
            @click="toggle(role)"
          >
            <span :class="['mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-md border transition-colors', selected.has(role.id) ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-slate-300 bg-white text-transparent group-hover:border-slate-400']">
              <CheckIcon class="h-3.5 w-3.5" stroke-width="3" aria-hidden="true" />
            </span>
            <span class="min-w-0">
              <span class="block break-words text-sm font-medium leading-snug text-slate-900">{{ role.name }}</span>
              <span class="mt-0.5 line-clamp-2 block text-xs text-slate-500">{{ role.description || 'No description' }}</span>
            </span>
          </button>
        </li>
        <li v-if="!filteredRoles.length" role="presentation" class="col-span-full rounded-xl border border-dashed border-slate-200 py-8 text-center text-sm text-slate-400">No roles match “{{ search }}”.</li>
      </ul>
    </section>

    <!-- Effective access -->
    <aside class="min-w-0 flex-[2_1_16rem] space-y-3" aria-label="Effective access preview">
      <!-- The summary stays in view while the role list scrolls (same top-padding cover as the header on the left) -->
      <div class="sticky -top-6 z-10 -mt-6 bg-white pb-1 pt-6">
      <div class="rounded-xl border border-slate-200 bg-slate-50 p-4 shadow-sm">
        <div class="flex items-center gap-3">
          <span class="flex h-10 w-10 items-center justify-center rounded-lg bg-white shadow-sm ring-1 ring-slate-200">
            <ShieldCheckIcon class="h-5 w-5 text-indigo-600" aria-hidden="true" />
          </span>
          <div>
            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Effective access</p>
            <p class="text-sm font-semibold text-slate-900" aria-live="polite">
              <template v-if="preview.is_admin">Full access (Administrator)</template>
              <template v-else>{{ preview.count }} permission{{ preview.count === 1 ? '' : 's' }} from {{ selectedRoles.length }} role{{ selectedRoles.length === 1 ? '' : 's' }}</template>
              <span v-if="loading" class="ml-2 text-xs font-normal text-slate-400">updating…</span>
            </p>
          </div>
        </div>

        <ul v-if="preview.warnings?.length" class="mt-3 space-y-2">
          <li v-for="w in preview.warnings" :key="w" class="flex gap-2 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800 ring-1 ring-amber-200">
            <ExclamationTriangleIcon class="h-4 w-4 shrink-0 text-amber-500" aria-hidden="true" />
            <span>{{ w }}</span>
          </li>
        </ul>
      </div>
      </div>

      <div class="space-y-1.5">
        <div v-for="m in preview.modules" :key="m.module" class="rounded-lg border border-slate-200 bg-white">
          <button type="button" class="flex w-full items-center justify-between gap-2 px-3 py-2 text-left focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 rounded-lg" :aria-expanded="openModules.has(m.module)" @click="toggleModule(m.module)">
            <span class="truncate text-sm font-medium text-slate-800">{{ m.module }}</span>
            <span class="flex items-center gap-2">
              <span class="rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-medium text-slate-600">{{ m.permissions.length }}</span>
              <ChevronDownIcon :class="['h-4 w-4 text-slate-400 transition-transform', openModules.has(m.module) ? 'rotate-180' : '']" aria-hidden="true" />
            </span>
          </button>
          <ul v-if="openModules.has(m.module)" class="space-y-1 border-t border-slate-100 px-3 py-2">
            <li v-for="p in m.permissions" :key="p.name" class="flex items-start justify-between gap-2 text-xs">
              <span class="min-w-0">
                <code class="break-all font-mono text-[11px] text-slate-700">{{ p.name }}</code>
              </span>
              <span class="flex shrink-0 flex-wrap justify-end gap-1">
                <span v-for="v in p.via" :key="v" class="rounded bg-indigo-50 px-1.5 py-0.5 text-[10px] font-medium text-indigo-700">{{ v }}</span>
              </span>
            </li>
          </ul>
        </div>
        <p v-if="!preview.modules?.length && !loading" class="rounded-lg border border-dashed border-slate-200 py-6 text-center text-xs text-slate-400">Select a role to preview what it grants.</p>
      </div>
    </aside>
  </div>
</template>
