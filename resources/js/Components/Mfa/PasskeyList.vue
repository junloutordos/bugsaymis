<script setup>
/*
 * Passkeys on the Profile security card (mode "manage": list, add, rename, remove) and the optional
 * "Add a passkey" offer at the end of the setup wizard (mode "offer": just the add button).
 */
import { ref, computed } from 'vue'
import axios from 'axios'
import { ComputerDesktopIcon, DevicePhoneMobileIcon, KeyIcon, PlusIcon, CheckCircleIcon } from '@heroicons/vue/24/outline'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import AppModal from '@/Components/AppModal.vue'
import { createPasskey, passkeysSupported, suggestedPasskeyName } from '@/Composables/usePasskeys'
import { confirmAction, notifySuccess, notifyError, errorMessage } from '@/Composables/useConfirm'

const props = defineProps({
  items: { type: Array, default: () => [] },
  mode: { type: String, default: 'manage' }, // manage | offer
  optional: { type: Boolean, default: true }, // offer mode: false when a role requires a passkey
})
const emit = defineEmits(['added'])

const list = ref([...props.items])
const supported = passkeysSupported()

const TYPE = {
  synced: { label: 'Synced', color: 'indigo', icon: DevicePhoneMobileIcon },
  device: { label: 'This device only', color: 'slate', icon: ComputerDesktopIcon },
  security_key: { label: 'Security key', color: 'green', icon: KeyIcon },
}
const typeOf = (t) => TYPE[t] ?? TYPE.device

const fmt = (iso) => iso ? new Date(iso).toLocaleDateString('en-PH', { month: 'short', day: 'numeric', year: 'numeric' }) : ''

// ── add ──
const nameOpen = ref(false)
const name = ref('')
const options = ref(null)
const busy = ref(false)
const notice = ref('')
const lastAdded = ref(null)

async function startAdd() {
  if (busy.value) return
  busy.value = true
  notice.value = ''
  try {
    // May ask for a fresh code first (the global step-up prompt), then replays this request.
    const { data } = await axios.post(route('mfa.passkeys.options'))
    options.value = data
    name.value = suggestedPasskeyName()
    nameOpen.value = true
  } catch (e) {
    notifyError(errorMessage(e, "Couldn't start adding a passkey."))
  } finally {
    busy.value = false
  }
}

async function confirmAdd() {
  if (busy.value || name.value.trim() === '') return
  busy.value = true
  notice.value = ''
  try {
    const result = await createPasskey(options.value)
    if (result.status === 'cancelled') { notice.value = 'No passkey was added. You can try again.'; return }
    if (result.status === 'error') { notice.value = result.message; return }

    const { data } = await axios.post(route('mfa.passkeys.store'), { credential: result.credential, name: name.value.trim() })
    list.value.push(data.passkey)
    lastAdded.value = data.passkey
    nameOpen.value = false
    notifySuccess('Passkey added')
    emit('added', data.passkey)
  } catch (e) {
    notice.value = errorMessage(e, "That passkey couldn't be saved. Please try again.")
  } finally {
    busy.value = false
  }
}

// ── rename ──
const editingId = ref(null)
const editName = ref('')
function startRename(p) { editingId.value = p.id; editName.value = p.name }
async function saveRename(p) {
  const next = editName.value.trim()
  if (!next) return
  try {
    await axios.patch(route('mfa.passkeys.update', p.id), { name: next })
    p.name = next
    editingId.value = null
  } catch (e) { notifyError(errorMessage(e)) }
}

// ── remove ──
async function remove(p) {
  const ok = await confirmAction({
    title: `Remove “${p.name}”?`,
    text: 'You can still sign in with your authenticator app, and add a passkey again any time.',
    confirmText: 'Remove',
  })
  if (!ok) return
  try {
    await axios.delete(route('mfa.passkeys.destroy', p.id))
    list.value = list.value.filter((x) => x.id !== p.id)
    notifySuccess('Passkey removed')
  } catch (e) { notifyError(errorMessage(e)) }
}

const addLabel = computed(() => list.value.length ? 'Add another passkey' : 'Add a passkey')
</script>

<template>
  <!-- Wizard offer -->
  <div v-if="mode === 'offer'">
    <div v-if="lastAdded" class="flex items-start gap-2.5 rounded-xl bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
      <CheckCircleIcon class="mt-0.5 h-5 w-5 shrink-0" />
      <span><span class="font-medium">{{ lastAdded.name }}</span> was added. Next time, tap it instead of typing a code.</span>
    </div>
    <div v-else-if="supported" class="rounded-xl border border-slate-200 px-4 py-4">
      <p class="text-sm font-medium text-slate-900">Add a passkey <span v-if="optional" class="font-normal text-slate-500">(optional)</span></p>
      <p class="mt-1 text-xs leading-relaxed text-slate-500">Use your fingerprint, face or screen lock instead of typing a code. It only works on the real Atlas site.</p>
      <AppButton variant="secondary" size="sm" class="mt-3 w-full justify-center sm:w-auto" :loading="busy" @click="startAdd"><PlusIcon class="h-4 w-4" />Add a passkey</AppButton>
      <p v-if="notice" class="mt-2 text-xs text-slate-500" role="status">{{ notice }}</p>
    </div>
  </div>

  <!-- Profile list -->
  <div v-else>
    <div class="flex items-center justify-between gap-3">
      <p class="text-sm font-medium text-slate-800">Passkeys</p>
      <AppButton v-if="supported" variant="secondary" size="sm" :loading="busy" @click="startAdd"><PlusIcon class="h-4 w-4" />{{ addLabel }}</AppButton>
    </div>

    <p v-if="!supported" class="mt-2 text-xs text-slate-500">This browser can't use passkeys. Open Atlas in an up-to-date browser, or on your phone, to add one.</p>
    <p v-else-if="!list.length" class="mt-2 text-xs text-slate-500">Sign in with your fingerprint, face or screen lock instead of typing a code. Passkeys only work on the real Atlas site, which makes them much harder to phish.</p>

    <ul v-if="list.length" class="mt-3 divide-y divide-slate-100 rounded-lg border border-slate-200">
      <li v-for="p in list" :key="p.id" class="flex flex-wrap items-center gap-x-3 gap-y-1 px-3.5 py-3">
        <component :is="typeOf(p.device_type).icon" class="h-5 w-5 shrink-0 text-slate-400" />
        <div class="min-w-0 flex-1">
          <form v-if="editingId === p.id" class="flex flex-wrap items-center gap-2" @submit.prevent="saveRename(p)">
            <input v-model="editName" maxlength="100" aria-label="Passkey name" class="min-w-0 flex-1 rounded-lg border border-slate-200 bg-white px-2.5 py-1.5 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
            <button type="submit" class="text-xs font-medium text-indigo-600">Save</button>
            <button type="button" class="text-xs font-medium text-slate-500" @click="editingId = null">Cancel</button>
          </form>
          <template v-else>
            <p class="flex flex-wrap items-center gap-x-2 gap-y-1 text-sm font-medium text-slate-800">
              <span class="break-words">{{ p.name }}</span>
              <AppBadge :color="typeOf(p.device_type).color">{{ typeOf(p.device_type).label }}</AppBadge>
            </p>
            <p class="text-xs text-slate-500">{{ p.last_used_at ? `Last used ${fmt(p.last_used_at)}` : 'Not used yet' }} · added {{ fmt(p.created_at) }}</p>
          </template>
        </div>
        <div v-if="editingId !== p.id" class="flex w-full shrink-0 items-center gap-0.5 pl-8 sm:w-auto sm:pl-0">
          <button type="button" class="rounded-md px-2 py-1.5 text-xs font-medium text-slate-600 hover:bg-slate-100" @click="startRename(p)">Rename</button>
          <button type="button" class="rounded-md px-2 py-1.5 text-xs font-medium text-slate-600 hover:bg-slate-100 hover:text-red-600" @click="remove(p)">Remove</button>
        </div>
      </li>
    </ul>
    <p v-if="notice && !nameOpen" class="mt-2 text-xs text-slate-500" role="status">{{ notice }}</p>
  </div>

  <AppModal :show="nameOpen" title="Name this passkey" size="sm" :close-on-backdrop="!busy" @close="nameOpen = false">
    <p class="text-sm text-slate-600">A name helps you recognise it later, for example “Work laptop”.</p>
    <form class="mt-4" @submit.prevent="confirmAdd">
      <input v-model="name" maxlength="100" autofocus aria-label="Passkey name" class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
      <p v-if="notice" class="mt-3 text-sm text-slate-600" role="status">{{ notice }}</p>
      <div class="mt-5 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
        <AppButton variant="secondary" class="justify-center" type="button" @click="nameOpen = false">Cancel</AppButton>
        <AppButton class="justify-center" type="submit" :loading="busy" :disabled="name.trim() === ''">Continue</AppButton>
      </div>
      <p class="mt-3 text-xs text-slate-500">Your device will ask for your fingerprint, face or screen lock.</p>
    </form>
  </AppModal>
</template>
