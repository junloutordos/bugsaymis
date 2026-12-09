<script setup>
import { ref, computed } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppCard from '@/Components/AppCard.vue'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppModal from '@/Components/AppModal.vue'
import FlashMessage from '@/Components/FlashMessage.vue'
import { PauseIcon, PlayIcon } from '@heroicons/vue/24/outline'
import axios from 'axios'

const props = defineProps({
  types: { type: Array, default: () => [] },
  blockCatalog: { type: Array, default: () => [] },
  editions: { type: Array, default: () => [] },
  roles: { type: Array, default: () => [] },
  employees: { type: Array, default: () => [] },
  paused: { type: Boolean, default: false },
  ownerEmail: { type: String, default: '' },
  canManage: { type: Boolean, default: false },
})

const drafts = ref(props.types.map(t => ({ ...t, blocks: [...t.blocks], audience_roles: [...(t.audience_roles || [])] })))
const paused = ref(props.paused)
const busy = ref('')
const message = ref('')
const error = ref('')

const labelOf = (key) => props.blockCatalog.find(b => b.key === key)?.label || key
const when = (iso) => iso ? new Date(iso).toLocaleString('en-PH', { timeZone: 'Asia/Manila', month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' }) : 'Not scheduled yet'
const statusColor = { sent: 'green', sending: 'blue', draft: 'slate', scheduled: 'slate', failed: 'red' }

function note(ok, text) { message.value = ok ? text : ''; error.value = ok ? '' : text }
function fail(e, fallback) { note(false, e.response?.data?.message || fallback) }

function toggleBlock(t, key) {
  const i = t.blocks.indexOf(key)
  i === -1 ? t.blocks.push(key) : t.blocks.splice(i, 1)
}
function move(t, i, dir) {
  const j = i + dir
  if (j < 0 || j >= t.blocks.length) return
  ;[t.blocks[i], t.blocks[j]] = [t.blocks[j], t.blocks[i]]
}
function toggleRole(t, name) {
  const i = t.audience_roles.indexOf(name)
  i === -1 ? t.audience_roles.push(name) : t.audience_roles.splice(i, 1)
}

async function save(t) {
  busy.value = `save-${t.id}`
  try {
    await axios.put(route('newsletter.types.update', t.id), {
      enabled: t.enabled, rollout_mode: t.rollout_mode, default_on: t.default_on, blocks: t.blocks, audience_roles: t.audience_roles,
    })
    note(true, `${t.name} saved.`)
  } catch (e) { fail(e, 'Could not save. Check that at least one block is selected.') } finally { busy.value = '' }
}

async function sendTest(t) {
  busy.value = `test-${t.id}`
  try {
    const { data } = await axios.post(route('newsletter.test', t.id))
    note(true, `Test sent to ${data.sent_to}. Only you received it.`)
  } catch (e) { fail(e, 'Could not send the test.') } finally { busy.value = '' }
}

async function togglePause() {
  busy.value = 'pause'
  try {
    const { data } = await axios.post(route('newsletter.pause'), { paused: !paused.value })
    paused.value = data.paused
    note(true, paused.value ? 'All digests are paused. Nothing will send until you resume.' : 'Digests resumed.')
  } catch (e) { fail(e, 'Could not change the pause setting.') } finally { busy.value = '' }
}

async function openUpcoming(t) {
  busy.value = `up-${t.id}`
  try {
    const { data } = await axios.post(route('newsletter.upcoming', t.id))
    router.visit(route('newsletter.editions.show', data.edition.id))
  } catch (e) { fail(e, 'Could not open the upcoming edition.') } finally { busy.value = '' }
}

// ── Preview as ──────────────────────────────────────────────────────────────
const previewing = ref(null)
const previewUserId = ref('')
const previewHtml = ref('')
const previewSubject = ref('')
const previewEmpty = ref(false)
const previewWidth = ref('desktop')

function openPreview(t) {
  previewing.value = t
  previewUserId.value = ''
  previewHtml.value = ''
  previewEmpty.value = false
}
async function runPreview() {
  if (!previewUserId.value) return
  busy.value = 'preview'
  try {
    const { data } = await axios.post(route('newsletter.preview', previewing.value.id), { user_id: previewUserId.value })
    previewEmpty.value = data.empty
    previewHtml.value = data.html || ''
    previewSubject.value = data.subject || ''
  } catch (e) { fail(e, 'Could not build the preview.') } finally { busy.value = '' }
}
const frameClass = computed(() => previewWidth.value === 'phone' ? 'w-[390px]' : 'w-full')
</script>

<template>
  <Head title="Newsletter Studio" />
  <AdminLayout title="Newsletter Studio">
    <AppPageHeader title="Newsletter Studio" subtitle="Atlas Digests: what goes out, to whom, and how it went">
      <template v-if="canManage" #actions>
        <AppButton :variant="paused ? 'primary' : 'secondary'" :loading="busy === 'pause'" @click="togglePause">
          <component :is="paused ? PlayIcon : PauseIcon" class="h-4 w-4 mr-1.5" />
          {{ paused ? 'Resume all digests' : 'Pause all digests' }}
        </AppButton>
      </template>
    </AppPageHeader>

    <FlashMessage />
    <p v-if="paused" class="mb-4 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
      Digests are paused. Scheduled sends are skipped until you resume.
    </p>
    <p v-if="message" class="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ message }}</p>
    <p v-if="error" class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{{ error }}</p>

    <div class="space-y-5">
      <AppCard v-for="t in drafts" :key="t.id" padding="none">
        <div class="flex flex-wrap items-start justify-between gap-3 px-5 py-4 border-b border-slate-100">
          <div class="min-w-0">
            <h3 class="font-heading text-sm font-semibold text-slate-900">{{ t.name }}</h3>
            <p class="text-xs text-slate-500 mt-0.5">Next send: {{ when(t.next_send_at) }}</p>
          </div>
          <div class="flex items-center gap-2">
            <AppBadge :color="t.rollout_mode === 'everyone' ? 'green' : 'amber'">{{ t.rollout_mode === 'everyone' ? 'Everyone' : 'Owner only' }}</AppBadge>
            <AppBadge v-if="!t.enabled" color="slate">Off</AppBadge>
          </div>
        </div>

        <div class="grid gap-5 px-5 py-4 md:grid-cols-2">
          <div>
            <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-2">Sections, in order</p>
            <ol class="space-y-1.5">
              <li v-for="(key, i) in t.blocks" :key="key" class="flex items-center gap-2 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-sm">
                <span class="flex-1 min-w-0 truncate">{{ labelOf(key) }}</span>
                <template v-if="canManage">
                  <button type="button" class="px-1.5 text-slate-400 hover:text-slate-700 disabled:opacity-30" :disabled="i === 0" :aria-label="`Move ${labelOf(key)} up`" @click="move(t, i, -1)">↑</button>
                  <button type="button" class="px-1.5 text-slate-400 hover:text-slate-700 disabled:opacity-30" :disabled="i === t.blocks.length - 1" :aria-label="`Move ${labelOf(key)} down`" @click="move(t, i, 1)">↓</button>
                </template>
              </li>
            </ol>
            <p v-if="canManage" class="text-xs font-semibold text-slate-500 uppercase tracking-wide mt-4 mb-2">Available sections</p>
            <div v-if="canManage" class="flex flex-wrap gap-2">
              <label v-for="b in blockCatalog" :key="b.key" class="inline-flex items-center gap-1.5 text-sm text-slate-700">
                <input type="checkbox" class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" :checked="t.blocks.includes(b.key)" @change="toggleBlock(t, b.key)" />
                {{ b.label }}
              </label>
            </div>
          </div>

          <div class="space-y-4">
            <div v-if="canManage" class="flex flex-wrap gap-x-6 gap-y-2 text-sm">
              <label class="inline-flex items-center gap-2"><input v-model="t.enabled" type="checkbox" class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" /> Enabled</label>
              <label class="inline-flex items-center gap-2"><span class="text-slate-500">Send to</span>
                <select v-model="t.rollout_mode" class="rounded-lg border border-slate-200 bg-white px-2 py-1 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
                  <option value="owner_only">Owner only (trial)</option>
                  <option value="everyone">Everyone eligible</option>
                </select>
              </label>
              <label class="inline-flex items-center gap-2"><input v-model="t.default_on" type="checkbox" class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" /> Subscribe staff by default</label>
            </div>
            <p v-if="canManage && t.rollout_mode === 'everyone' && !t.default_on" class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
              Staff are not subscribed by default, so only people who subscribe themselves receive this digest. Tick "Subscribe staff by default" to send it to everyone eligible. They can still unsubscribe.
            </p>
            <div v-if="canManage">
              <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-2">Limit to roles <span class="normal-case font-normal">(none selected = all staff)</span></p>
              <div class="flex flex-wrap gap-2 max-h-28 overflow-y-auto">
                <button v-for="r in roles" :key="r" type="button" class="rounded-full border px-2.5 py-1 text-xs"
                  :class="t.audience_roles.includes(r) ? 'border-indigo-600 bg-indigo-50 text-indigo-700' : 'border-slate-200 text-slate-600 hover:bg-slate-50'"
                  @click="toggleRole(t, r)">{{ r }}</button>
              </div>
            </div>
            <p v-if="t.rollout_mode === 'owner_only'" class="text-xs text-slate-500">Trial mode: only {{ ownerEmail || 'the owner' }} receives this digest.</p>
          </div>
        </div>

        <div class="flex flex-wrap gap-2 border-t border-slate-100 px-5 py-3">
          <AppButton variant="secondary" size="sm" @click="openPreview(t)">Preview as…</AppButton>
          <template v-if="canManage">
            <AppButton variant="secondary" size="sm" :loading="busy === `test-${t.id}`" @click="sendTest(t)">Send test to me</AppButton>
            <AppButton variant="secondary" size="sm" :loading="busy === `up-${t.id}`" @click="openUpcoming(t)">Editor's note for next send</AppButton>
            <AppButton size="sm" :loading="busy === `save-${t.id}`" class="ml-auto" @click="save(t)">Save changes</AppButton>
          </template>
        </div>
      </AppCard>
    </div>

    <h2 class="mt-8 mb-3 font-heading text-sm font-semibold text-slate-900">Recent editions</h2>
    <AppCard padding="none">
      <p v-if="!editions.length" class="px-5 py-6 text-sm text-slate-500">No digest has been sent yet.</p>
      <Link v-for="e in editions" :key="e.id" :href="route('newsletter.editions.show', e.id)"
        class="flex flex-wrap items-center justify-between gap-2 px-5 py-3 border-b border-slate-50 last:border-0 hover:bg-slate-50">
        <div class="min-w-0">
          <p class="text-sm font-medium text-slate-800">{{ e.type_name }} · {{ e.label }}</p>
          <p class="text-xs text-slate-500">{{ e.sent_count }} sent · {{ e.failed_count }} failed · {{ e.skipped_count }} skipped</p>
        </div>
        <AppBadge :color="statusColor[e.status] || 'slate'">{{ e.status }}</AppBadge>
      </Link>
    </AppCard>

    <AppModal :show="!!previewing" :title="previewing ? `Preview: ${previewing.name}` : ''" size="2xl" @close="previewing = null">
      <div class="space-y-3">
        <p class="text-xs text-slate-500">Choose a person to see exactly what they would receive. This is recorded in the audit log.</p>
        <div class="flex flex-wrap gap-2">
          <select v-model="previewUserId" class="min-w-0 flex-1 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
            <option value="" disabled>Select a person…</option>
            <option v-for="u in employees" :key="u.id" :value="u.id">{{ u.name }}</option>
          </select>
          <AppButton :disabled="!previewUserId" :loading="busy === 'preview'" @click="runPreview">Show</AppButton>
          <div class="inline-flex rounded-lg border border-slate-200 text-xs">
            <button type="button" class="px-3 py-2" :class="previewWidth === 'desktop' ? 'bg-slate-100 font-medium' : ''" @click="previewWidth = 'desktop'">Desktop</button>
            <button type="button" class="px-3 py-2" :class="previewWidth === 'phone' ? 'bg-slate-100 font-medium' : ''" @click="previewWidth = 'phone'">Phone</button>
          </div>
        </div>
        <p v-if="previewEmpty" class="rounded-lg bg-slate-50 px-4 py-6 text-center text-sm text-slate-600">This person would not receive this digest right now: every section is empty for them.</p>
        <template v-if="previewHtml">
          <p class="text-xs text-slate-500">Subject: <span class="font-medium text-slate-800">{{ previewSubject }}</span></p>
          <div class="overflow-x-auto rounded-lg border border-slate-200 bg-slate-100 p-2">
            <iframe :srcdoc="previewHtml" sandbox="" title="Digest preview" :class="['mx-auto h-[560px] max-w-full bg-white', frameClass]" />
          </div>
        </template>
      </div>
    </AppModal>
  </AdminLayout>
</template>
