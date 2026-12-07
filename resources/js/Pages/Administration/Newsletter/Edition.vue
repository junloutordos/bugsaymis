<script setup>
import { ref } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppCard from '@/Components/AppCard.vue'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import FlashMessage from '@/Components/FlashMessage.vue'
import axios from 'axios'

const props = defineProps({
  edition: { type: Object, required: true },
  deliveries: { type: Array, default: () => [] },
  editable: { type: Boolean, default: false },
  canManage: { type: Boolean, default: false },
})

const note = ref(props.edition.editors_note || '')
const saving = ref(false)
const message = ref('')
const error = ref('')
const filter = ref('all')

const color = { sent: 'green', queued: 'blue', failed: 'red', skipped: 'slate' }
const reasons = {
  no_email: 'No email address', suspended: 'Account suspended', not_in_audience: 'Not in the audience',
  owner_only: 'Trial mode', unsubscribed: 'Unsubscribed', empty: 'Nothing to report',
}
const when = (iso) => iso ? new Date(iso).toLocaleString('en-PH', { timeZone: 'Asia/Manila', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }) : ''
const shown = () => props.deliveries.filter(d => filter.value === 'all' || d.status === filter.value)

async function saveNote() {
  saving.value = true
  message.value = ''
  error.value = ''
  try {
    await axios.put(route('newsletter.editions.update', props.edition.id), { editors_note: note.value })
    message.value = 'Editor\'s note saved. It will appear at the top of this edition when it goes out.'
  } catch (e) {
    error.value = e.response?.data?.message || e.response?.data?.errors?.editors_note?.[0] || 'Could not save the note.'
  } finally { saving.value = false }
}
const resend = () => router.post(route('newsletter.editions.resend-failed', props.edition.id), {}, { preserveScroll: true })
</script>

<template>
  <Head :title="`${edition.type_name} · ${edition.label}`" />
  <AdminLayout title="Newsletter Studio">
    <AppPageHeader :title="`${edition.type_name} · ${edition.label}`" subtitle="Edition details and delivery log">
      <template #actions>
        <Link :href="route('newsletter.index')" class="text-sm text-indigo-600 hover:text-indigo-700">← Newsletter Studio</Link>
      </template>
    </AppPageHeader>
    <FlashMessage />

    <div class="grid grid-cols-2 gap-3 sm:grid-cols-4 mb-5">
      <AppCard v-for="s in [['Status', edition.status], ['Sent', edition.sent_count], ['Failed', edition.failed_count], ['Skipped', edition.skipped_count]]" :key="s[0]">
        <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide">{{ s[0] }}</p>
        <p class="mt-1 text-xl font-semibold text-slate-900 capitalize">{{ s[1] }}</p>
      </AppCard>
    </div>

    <AppCard v-if="canManage" class="mb-5">
      <h3 class="font-heading text-sm font-semibold text-slate-900">Editor's note</h3>
      <p class="mt-1 text-xs text-slate-500">A short message shown at the top of this edition. Plain text, up to 1,000 characters.</p>
      <p v-if="!editable" class="mt-3 rounded-lg bg-slate-50 px-3 py-2 text-sm text-slate-600">This edition has already gone out, so its note can no longer be changed.</p>
      <template v-else>
        <textarea v-model="note" rows="3" maxlength="1000" class="mt-3 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" placeholder="Optional" />
        <div class="mt-2 flex items-center gap-3">
          <AppButton :loading="saving" @click="saveNote">Save note</AppButton>
          <span v-if="message" class="text-sm text-emerald-700">{{ message }}</span>
          <span v-if="error" class="text-sm text-red-600">{{ error }}</span>
        </div>
      </template>
    </AppCard>

    <AppCard padding="none">
      <div class="flex flex-wrap items-center justify-between gap-2 px-5 py-3 border-b border-slate-100">
        <div class="flex gap-1.5">
          <button v-for="f in ['all', 'sent', 'queued', 'failed', 'skipped']" :key="f" type="button" class="rounded-full px-3 py-1 text-xs capitalize"
            :class="filter === f ? 'bg-indigo-600 text-white' : 'bg-slate-100 text-slate-600 hover:bg-slate-200'" @click="filter = f">{{ f }}</button>
        </div>
        <AppButton v-if="canManage && edition.failed_count > 0" variant="secondary" size="sm" @click="resend">Re-send failed ({{ edition.failed_count }})</AppButton>
      </div>
      <p v-if="!deliveries.length" class="px-5 py-6 text-sm text-slate-500">No deliveries yet. They appear once this edition is sent.</p>
      <div v-for="d in shown()" :key="d.id" class="flex flex-wrap items-center justify-between gap-2 px-5 py-2.5 border-b border-slate-50 last:border-0">
        <div class="min-w-0">
          <p class="text-sm text-slate-800 truncate">{{ d.name }}</p>
          <p class="text-xs text-slate-400 truncate">{{ d.email }}</p>
          <p v-if="d.error" class="text-xs text-red-600">{{ d.error }}</p>
        </div>
        <div class="flex items-center gap-2 text-xs text-slate-500">
          <span v-if="d.skip_reason">{{ reasons[d.skip_reason] || d.skip_reason }}</span>
          <span v-if="d.sent_at">{{ when(d.sent_at) }}</span>
          <AppBadge :color="color[d.status] || 'slate'">{{ d.status }}</AppBadge>
        </div>
      </div>
    </AppCard>
  </AdminLayout>
</template>
