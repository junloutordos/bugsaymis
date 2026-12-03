<script setup>
// "Notices" tab of an ALP club: the coordinator posts memos, class suspensions and advisories that members read in
// the Student Portal. Published notices are corrected, archived or deleted (a deleted one keeps its record).
import { ref, computed, onMounted } from 'vue'
import axios from 'axios'
import { PlusIcon, PencilSquareIcon, ArchiveBoxIcon, TrashIcon, MegaphoneIcon } from '@heroicons/vue/24/outline'
import AppButton from '@/Components/AppButton.vue'
import AppIconButton from '@/Components/AppIconButton.vue'
import EmptyState from '@/Components/EmptyState.vue'
import AlpNoticeCard from '@/Components/ALP/AlpNoticeCard.vue'
import AlpNoticeComposer from '@/Components/ALP/AlpNoticeComposer.vue'
import { notifySuccess, promptReason } from '@/Composables/useConfirm'
import { useErrorHandler } from '@/Composables/useErrorHandler'

const { showError } = useErrorHandler()

const props = defineProps({
  cycleId: { type: Number, required: true },
  schoolYearId: { type: Number, required: true },
  clubName: { type: String, default: 'this club' },
  canPost: { type: Boolean, default: false },
})

const notices = ref([])
const loading = ref(true)
const view = ref('active') // active | archived

const shown = computed(() => notices.value.filter((n) => (view.value === 'archived' ? n.status === 'archived' : n.status !== 'archived')))
const counts = computed(() => ({
  active: notices.value.filter((n) => n.status !== 'archived').length,
  archived: notices.value.filter((n) => n.status === 'archived').length,
}))

async function load() {
  loading.value = true
  try {
    const { data } = await axios.get(`/cid/alp/cycles/${props.cycleId}/notices`)
    notices.value = data.notices
  } catch (e) {
    showError(e, { fallback: 'Could not load the notices.' })
  } finally {
    loading.value = false
  }
}
onMounted(load)

const composer = ref({ show: false, editing: null })
const openNew = () => { composer.value = { show: true, editing: null } }
const openEdit = (n) => { composer.value = { show: true, editing: n } }
const clubs = computed(() => [{ id: props.cycleId, name: props.clubName }])

async function archive(n) {
  const reason = await promptReason({
    title: 'Archive this notice?', text: 'It disappears from members’ view but stays on record for the audit.',
    label: 'Reason', placeholder: 'e.g. Superseded by Memo 113', confirmText: 'Archive', minLength: 3, destructive: true,
  })
  if (!reason) return
  try {
    await axios.post(`/cid/alp/notices/${n.id}/archive`, { reason })
    notifySuccess('Notice archived')
    await load()
  } catch (e) {
    showError(e, { fallback: 'Could not archive the notice.' })
  }
}
async function destroy(n) {
  const reason = await promptReason({
    title: 'Delete this notice?', text: 'It is removed for everyone, including members. The record is kept for the audit.',
    label: 'Reason', placeholder: 'e.g. Posted by mistake', confirmText: 'Delete', minLength: 3, destructive: true,
  })
  if (!reason) return
  try {
    await axios.delete(`/cid/alp/notices/${n.id}`, { data: { reason } })
    notifySuccess('Notice deleted')
    await load()
  } catch (e) {
    showError(e, { fallback: 'Could not delete the notice.' })
  }
}
</script>

<template>
  <div class="space-y-5">
    <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
      <div>
        <h2 class="text-base font-semibold text-slate-900">Notices</h2>
        <p class="mt-0.5 text-sm text-slate-500">Memos, class suspensions and advisories for {{ clubName }}. Members read them in their Student Portal.</p>
      </div>
      <AppButton v-if="canPost" class="w-full sm:w-auto" @click="openNew"><PlusIcon class="h-4 w-4" /> New notice</AppButton>
    </div>

    <div class="inline-flex rounded-xl bg-slate-100 p-1 text-sm" role="tablist">
      <button v-for="opt in [{ k: 'active', l: 'Active' }, { k: 'archived', l: 'Archived' }]" :key="opt.k" type="button" role="tab" :aria-selected="view === opt.k"
        :class="['rounded-lg px-4 py-1.5 font-medium transition', view === opt.k ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-500 hover:text-slate-700']" @click="view = opt.k">
        {{ opt.l }} <span class="ml-1 text-xs text-slate-400">{{ counts[opt.k] }}</span>
      </button>
    </div>

    <div v-if="loading" class="space-y-3">
      <div v-for="i in 2" :key="i" class="h-28 animate-pulse rounded-2xl bg-slate-100"></div>
    </div>
    <div v-else-if="shown.length" class="space-y-3">
      <AlpNoticeCard v-for="n in shown" :key="n.id" :notice="n" :show-clubs="true">
        <template v-if="canPost" #actions>
          <template v-if="n.status !== 'archived'">
            <AppIconButton label="Edit notice" @click="openEdit(n)"><PencilSquareIcon class="h-4 w-4" /></AppIconButton>
            <AppIconButton label="Archive notice" @click="archive(n)"><ArchiveBoxIcon class="h-4 w-4" /></AppIconButton>
          </template>
          <AppIconButton label="Delete notice" variant="danger" @click="destroy(n)"><TrashIcon class="h-4 w-4" /></AppIconButton>
        </template>
      </AlpNoticeCard>
    </div>
    <div v-else class="rounded-2xl border border-dashed border-slate-200 bg-white">
      <EmptyState :title="view === 'archived' ? 'No archived notices' : 'No notices yet'" :icon="MegaphoneIcon"
        :subtitle="view === 'archived' ? 'Archived notices stay on record here.' : canPost ? 'Post the first memo or class suspension for this club.' : 'Nothing has been posted for this club.'">
        <AppButton v-if="canPost && view === 'active'" class="mt-4" @click="openNew"><PlusIcon class="h-4 w-4" /> New notice</AppButton>
      </EmptyState>
    </div>

    <AlpNoticeComposer :show="composer.show" :editing="composer.editing" :school-year-id="schoolYearId" :clubs="clubs" :fixed-club="true" @close="composer.show = false" @saved="load" />
  </div>
</template>
