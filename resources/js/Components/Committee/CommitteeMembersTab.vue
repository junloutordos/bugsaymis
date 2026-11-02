<script setup>
import { ref, computed } from 'vue'
import { router } from '@inertiajs/vue3'
import AppCard from '@/Components/AppCard.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import AppIconButton from '@/Components/AppIconButton.vue'
import AppSelect from '@/Components/AppSelect.vue'
import AppTable from '@/Components/AppTable.vue'
import AppModal from '@/Components/AppModal.vue'
import AppInput from '@/Components/AppInput.vue'
import EmptyState from '@/Components/EmptyState.vue'
import CommitteeTimeline from '@/Components/Committee/CommitteeTimeline.vue'
import { UsersIcon, PlusIcon, TrashIcon, CalendarDaysIcon, ChevronDownIcon } from '@heroicons/vue/24/outline'
import { useSubmit } from '@/Composables/useSubmit'
import { confirmDelete } from '@/Composables/useConfirm.js'
import { useErrorHandler } from '@/Composables/useErrorHandler'
import Swal from 'sweetalert2'
import { roleBadge, roleLabel, formatDate, initials } from '@/Composables/useCommitteeUi'
import AppActionCell from '@/Components/AppActionCell.vue'

const props = defineProps({
  committee: { type: Object, required: true },
  roster: { type: Array, default: () => [] },
  canManageRoster: { type: Boolean, default: false },
  availableUsers: { type: Array, default: () => [] },
  memberCount: { type: Number, default: 0 },
  historyItems: { type: Array, default: () => [] },
})

const { showError } = useErrorHandler()

// ── Capacity ───────────────────────────────────────────────────────────────
const maxMembers = computed(() => props.committee.max_members ?? null)
const isFull = computed(() => maxMembers.value !== null && props.memberCount >= maxMembers.value)
const capacityPct = computed(() => maxMembers.value ? Math.min(100, (props.memberCount / maxMembers.value) * 100) : 0)
const addDisabled = computed(() => isFull.value || !!props.committee.is_revoked)
const addHint = computed(() => {
  if (props.committee.is_revoked) return 'Revoked committees cannot take new members.'
  if (isFull.value) return 'The committee is full.'
  return null
})

// ── Term helpers ───────────────────────────────────────────────────────────
function daysUntil(ymd) {
  if (!ymd) return null
  const [y, m, d] = String(ymd).slice(0, 10).split('-').map(Number)
  const target = new Date(y, m - 1, d)
  const now = new Date()
  const today = new Date(now.getFullYear(), now.getMonth(), now.getDate())
  return Math.round((target - today) / 86400000)
}
function termPill(member) {
  const n = daysUntil(member.term_ends_at)
  if (n === null) return null
  if (n < 0) return { color: 'red', text: 'Ended' }
  if (n <= 30) return { color: 'amber', text: n === 0 ? 'Ends today' : `Ends in ${n} day${n === 1 ? '' : 's'}` }
  return null
}

// ── Add / Remove member ────────────────────────────────────────────────────
const { isSubmitting: isSubmittingMember, submit: submitMember } = useSubmit()

const showAddMemberModal = ref(false)
const memberSearch = ref('')
const blankAddForm = () => ({ user_id: '', role: 'member', task: '', load_units_override: '', term_starts_at: '', term_ends_at: '' })
const addMemberForm = ref(blankAddForm())

const filteredAvailableUsers = computed(() => {
  const q = memberSearch.value.toLowerCase()
  if (!q) return props.availableUsers
  return props.availableUsers.filter(u => u.name.toLowerCase().includes(q))
})

function openAddMemberModal() {
  addMemberForm.value = blankAddForm()
  memberSearch.value = ''
  showAddMemberModal.value = true
}
function closeAddMemberModal() { showAddMemberModal.value = false }

function submitAddMember() {
  const body = { ...addMemberForm.value }
  if (!body.term_starts_at) body.term_starts_at = null
  if (!body.term_ends_at) body.term_ends_at = null
  submitMember.post(route('pm-committees.members.store', props.committee.id), body, {
    onSuccess: () => { closeAddMemberModal(); Swal.fire({ icon: 'success', title: 'Member added', timer: 1200, showConfirmButton: false }) },
    onError: (err) => showError({ errors: err }),
  })
}

async function removeMember(member) {
  const ok = await confirmDelete(`Remove ${member.name} from this committee?`)
  if (!ok) return
  router.delete(route('pm-committees.members.destroy', [props.committee.id, member.user_id]), {
    onSuccess: () => Swal.fire({ icon: 'success', title: 'Member removed', timer: 1200, showConfirmButton: false }),
  })
}

// ── Edit term ──────────────────────────────────────────────────────────────
const termMember = ref(null)
const termForm = ref({ term_starts_at: '', term_ends_at: '' })
const savingTerm = ref(false)

function openTermModal(member) {
  termMember.value = member
  termForm.value = {
    term_starts_at: member.term_starts_at ?? '',
    term_ends_at: member.term_ends_at ?? '',
  }
}
function closeTermModal() { termMember.value = null }
function saveTerm() {
  const member = termMember.value
  if (!member) return
  savingTerm.value = true
  router.put(route('pm-committees.members.term', [props.committee.id, member.user_id]), {
    term_starts_at: termForm.value.term_starts_at || null,
    term_ends_at: termForm.value.term_ends_at || null,
  }, {
    preserveScroll: true,
    onSuccess: () => closeTermModal(),
    onError: (err) => showError({ errors: err }),
    onFinish: () => { savingTerm.value = false },
  })
}

// ── Roster history ─────────────────────────────────────────────────────────
const showHistory = ref(false)
</script>

<template>
  <div class="space-y-6">
    <div v-if="maxMembers" class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-slate-200/70">
      <div class="flex items-center justify-between text-sm">
        <span class="font-medium text-slate-700">Capacity</span>
        <span class="tabular-nums text-slate-500">{{ memberCount }} / {{ maxMembers }} members</span>
      </div>
      <div class="mt-2 h-2 w-full overflow-hidden rounded-full bg-slate-100" role="progressbar"
        :aria-valuenow="memberCount" aria-valuemin="0" :aria-valuemax="maxMembers" aria-label="Committee capacity">
        <div :class="['h-full rounded-full transition-all', isFull ? 'bg-warning-500' : 'bg-indigo-500']" :style="{ width: capacityPct + '%' }"></div>
      </div>
    </div>

    <AppCard :padded="false">
      <div v-if="canManageRoster" class="flex items-center justify-end gap-3 border-b border-slate-100 p-3">
        <span v-if="addHint" class="text-xs text-slate-500">{{ addHint }}</span>
        <AppButton size="sm" :disabled="addDisabled" @click="openAddMemberModal">
          <PlusIcon class="h-4 w-4" /> Add Member
        </AppButton>
      </div>
      <AppTable :is-empty="!roster?.length">
        <template #head>
          <tr>
            <th class="px-4 py-3 text-left text-[11px] font-semibold uppercase tracking-wider text-slate-500">Name</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold uppercase tracking-wider text-slate-500">Role</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold uppercase tracking-wider text-slate-500">Task</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold uppercase tracking-wider text-slate-500">Term</th>
            <th class="px-3 py-3 text-center text-[11px] font-semibold uppercase tracking-wider text-slate-500">Load Units</th>
            <th class="px-3 py-3 text-center text-[11px] font-semibold uppercase tracking-wider text-slate-500">This Term</th>
            <th v-if="canManageRoster" class="w-24 px-3 py-3 text-center text-[11px] font-semibold uppercase tracking-wider text-slate-500">Action</th>
          </tr>
        </template>

        <tr v-for="member in roster" :key="member.user_id" class="transition-colors hover:bg-indigo-50/40">
          <td class="px-4 py-3">
            <div class="flex items-center gap-3">
              <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-indigo-50 text-xs font-semibold text-indigo-700">{{ initials(member.name) }}</span>
              <div class="min-w-0">
                <p class="font-medium text-slate-800">{{ member.name }}</p>
                <p v-if="member.position" class="text-xs text-slate-400">{{ member.position }}</p>
              </div>
            </div>
          </td>
          <td class="px-4 py-3">
            <AppBadge :color="roleBadge(member.is_head ? 'chairperson' : member.role)">
              {{ member.is_head ? 'Chairperson' : roleLabel(member.role) }}
            </AppBadge>
          </td>
          <td class="px-4 py-3 text-xs text-slate-700">{{ member.task || '—' }}</td>
          <td class="px-4 py-3 text-xs">
            <template v-if="member.term_starts_at || member.term_ends_at">
              <p class="tabular-nums text-slate-700">
                {{ member.term_starts_at ? formatDate(member.term_starts_at) : '—' }} → {{ member.term_ends_at ? formatDate(member.term_ends_at) : 'open' }}
              </p>
              <AppBadge v-if="termPill(member)" :color="termPill(member).color" class="mt-1">{{ termPill(member).text }}</AppBadge>
            </template>
            <span v-else class="text-slate-400">—</span>
          </td>
          <td class="px-3 py-3 text-center text-sm tabular-nums text-slate-700">
            {{ member.effective_load_units }}
            <span v-if="member.load_units_override !== null" class="ml-1 text-xs text-indigo-500" title="Override">*</span>
          </td>
          <td class="px-3 py-3 text-center">
            <AppBadge :color="member.term_status === 'active' ? 'green' : 'slate'">{{ member.term_status }}</AppBadge>
          </td>
          <td v-if="canManageRoster" class="px-3 py-3 text-center">
            <AppActionCell>
              <AppIconButton :label="`Edit term for ${member.name}`" @click="openTermModal(member)">
                <CalendarDaysIcon class="h-4 w-4" />
              </AppIconButton>
              <AppIconButton :label="`Remove ${member.name}`" variant="danger" @click="removeMember(member)">
                <TrashIcon class="h-4 w-4" />
              </AppIconButton>
            </AppActionCell>
          </td>
        </tr>

        <template #empty>
          <EmptyState title="No members in this committee yet." :icon="UsersIcon" />
        </template>
      </AppTable>
    </AppCard>

    <section class="rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70">
      <button type="button" class="flex w-full items-center justify-between px-5 py-4 text-left"
        :aria-expanded="showHistory" @click="showHistory = !showHistory">
        <span class="font-heading text-base font-semibold text-slate-900">
          Roster history <span class="ml-1 text-xs font-normal tabular-nums text-slate-400">({{ historyItems.length }})</span>
        </span>
        <ChevronDownIcon :class="['h-5 w-5 text-slate-400 transition-transform', showHistory ? 'rotate-180' : '']" />
      </button>
      <div v-if="showHistory" class="border-t border-slate-100 px-5 py-5">
        <CommitteeTimeline :items="historyItems" empty-text="No roster changes recorded yet." />
      </div>
    </section>

    <!-- Add Member Modal -->
    <AppModal :show="showAddMemberModal" title="Add Member" :subtitle="committee.name" size="md" @close="closeAddMemberModal">
      <form class="space-y-4" @submit.prevent="submitAddMember">
        <div>
          <label class="app-label">Member <span class="text-red-500">*</span></label>
          <AppInput v-model="memberSearch" placeholder="Search users…" class="mb-2" />
          <div class="max-h-48 overflow-y-auto rounded-lg border border-slate-200">
            <button v-for="u in filteredAvailableUsers" :key="u.id" type="button"
              class="flex w-full items-center justify-between px-3 py-2 text-left text-sm hover:bg-slate-50"
              :class="{ 'bg-indigo-50': addMemberForm.user_id === u.id }"
              @click="addMemberForm.user_id = u.id">
              <span>{{ u.name }}<span v-if="u.position" class="text-slate-400"> ({{ u.position }})</span></span>
              <span v-if="addMemberForm.user_id === u.id" class="text-xs font-medium text-indigo-600">Selected</span>
            </button>
            <p v-if="!filteredAvailableUsers.length" class="px-3 py-3 text-xs text-slate-400">No users match.</p>
          </div>
        </div>

        <AppSelect v-model="addMemberForm.role" label="Role">
          <option value="member">Member</option>
          <option value="secretary">Secretary</option>
          <option value="co_chair">Co-Chairperson</option>
        </AppSelect>

        <AppInput v-model="addMemberForm.task" label="Task" placeholder="e.g. Documentation, Logistics…" />

        <AppInput v-model.number="addMemberForm.load_units_override" type="number" step="0.25" min="0" max="5"
          label="Load Units Override (optional)" placeholder="Uses committee default if left blank" />

        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
          <AppInput v-model="addMemberForm.term_starts_at" type="date" label="Term start (optional)" />
          <AppInput v-model="addMemberForm.term_ends_at" type="date" label="Term end (optional)" />
        </div>

        <div class="flex justify-end gap-2 border-t border-slate-100 pt-2">
          <AppButton type="button" variant="secondary" @click="closeAddMemberModal">Cancel</AppButton>
          <AppButton type="submit" :loading="isSubmittingMember" :disabled="isSubmittingMember || !addMemberForm.user_id">
            {{ isSubmittingMember ? 'Saving…' : 'Add Member' }}
          </AppButton>
        </div>
      </form>
    </AppModal>

    <!-- Edit Term Modal -->
    <AppModal :show="!!termMember" :title="'Edit term — ' + (termMember?.name ?? '')" :subtitle="committee.name" size="sm" @close="closeTermModal">
      <form class="space-y-4" @submit.prevent="saveTerm">
        <AppInput v-model="termForm.term_starts_at" type="date" label="Term start" />
        <AppInput v-model="termForm.term_ends_at" type="date" label="Term end" />
        <div class="flex justify-end gap-2 border-t border-slate-100 pt-2">
          <AppButton type="button" variant="secondary" @click="closeTermModal">Cancel</AppButton>
          <AppButton type="submit" :loading="savingTerm" :disabled="savingTerm">{{ savingTerm ? 'Saving…' : 'Save' }}</AppButton>
        </div>
      </form>
    </AppModal>
  </div>
</template>
