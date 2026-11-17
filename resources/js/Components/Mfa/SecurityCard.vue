<script setup>
/*
 * Profile → Two-step sign-in. Shows status, recovery-code count, and trusted browsers.
 * There is deliberately no "turn off": MFA is mandatory and only an administrator can reset it.
 */
import { ref, computed } from 'vue'
import axios from 'axios'
import { router } from '@inertiajs/vue3'
import { ShieldCheckIcon, KeyIcon, ComputerDesktopIcon, DevicePhoneMobileIcon } from '@heroicons/vue/24/outline'
import AppCard from '@/Components/AppCard.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import AppModal from '@/Components/AppModal.vue'
import CodeInput from '@/Components/Mfa/CodeInput.vue'
import RecoveryCodesPanel from '@/Components/Mfa/RecoveryCodesPanel.vue'
import PasskeyList from '@/Components/Mfa/PasskeyList.vue'
import { confirmAction, notifySuccess, notifyError, errorMessage } from '@/Composables/useConfirm'

const props = defineProps({ mfa: { type: Object, required: true } })

const devices = ref([...(props.mfa.devices ?? [])])
const recoveryRemaining = ref(props.mfa.recoveryRemaining)

const fmtDate = (iso) => iso ? new Date(iso).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' }) : ''
const fmtDateTime = (iso) => iso ? new Date(iso).toLocaleString('en-PH', { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }) : 'never'

const statusLine = computed(() => {
  if (props.mfa.enabled) return `On since ${fmtDate(props.mfa.confirmedAt)}`
  if (props.mfa.exemptUntil) return `Exempt until ${fmtDate(props.mfa.exemptUntil)}`
  if (props.mfa.state === 'enforced') return 'Required now'
  if (props.mfa.state === 'announced') return `Required from ${fmtDate(props.mfa.enforceAt)}`
  return 'Not set up yet'
})

// ── Regenerate recovery codes ──────────────────────────────────────────────
const regenOpen = ref(false)
const regenCode = ref('')
const regenError = ref('')
const regenBusy = ref(false)
const newCodes = ref(null)
const savedAck = ref(false)

function openRegen() { regenOpen.value = true; regenCode.value = ''; regenError.value = ''; newCodes.value = null; savedAck.value = false }
function closeRegen() { if (newCodes.value && !savedAck.value) return; regenOpen.value = false }

async function regenerate() {
  if (regenCode.value.length !== 6 || regenBusy.value) return
  regenBusy.value = true
  regenError.value = ''
  try {
    const { data } = await axios.post(route('mfa.recovery.regenerate'), { code: regenCode.value })
    newCodes.value = data.recovery_codes
    recoveryRemaining.value = data.recovery_codes.length
  } catch (e) {
    regenError.value = e.response?.data?.message || 'That code did not work.'
    regenCode.value = ''
  } finally {
    regenBusy.value = false
  }
}

// ── Trusted devices ────────────────────────────────────────────────────────
async function revoke(device) {
  const ok = await confirmAction({
    title: 'Remove this browser?',
    text: `${device.label} will ask for a code again the next time it signs in.`,
    confirmText: 'Remove',
  })
  if (!ok) return
  try {
    await axios.delete(route('mfa.devices.destroy', device.id))
    devices.value = devices.value.filter((d) => d.id !== device.id)
    notifySuccess('Browser removed')
  } catch (e) { notifyError(errorMessage(e)) }
}

async function revokeAll() {
  const ok = await confirmAction({
    title: 'Remove all trusted browsers?',
    text: 'Every browser, including this one, will ask for a code the next time it signs in.',
    confirmText: 'Remove all',
  })
  if (!ok) return
  try {
    await axios.post(route('mfa.devices.revoke-all'))
    devices.value = []
    notifySuccess('All trusted browsers removed')
  } catch (e) { notifyError(errorMessage(e)) }
}

const deviceIcon = (label) => /Android|iOS/.test(label) ? DevicePhoneMobileIcon : ComputerDesktopIcon
</script>

<template>
  <AppCard>
    <div class="flex items-start justify-between gap-3">
      <div class="min-w-0">
        <h3 class="font-heading text-sm font-semibold text-slate-900 flex items-center gap-2">
          <ShieldCheckIcon class="h-4 w-4 text-indigo-500" />
          Two-step sign-in
        </h3>
        <p class="mt-1 text-xs text-slate-500">{{ statusLine }}</p>
      </div>
      <AppBadge :color="mfa.enabled ? 'green' : (mfa.state === 'enforced' && !mfa.exemptUntil ? 'red' : 'amber')">
        {{ mfa.enabled ? 'On' : mfa.exemptUntil ? 'Exempt' : 'Off' }}
      </AppBadge>
    </div>

    <!-- Not enrolled -->
    <div v-if="!mfa.enabled" class="mt-4">
      <p class="text-sm text-slate-600">A code from your phone is asked for each time you sign in, so a stolen Google session alone can't open Atlas.</p>
      <AppButton as="link" class="mt-4 w-full sm:w-auto justify-center" :href="route('mfa.setup')">Set up now</AppButton>
    </div>

    <!-- Enrolled -->
    <template v-else>
      <div class="mt-5 flex flex-col gap-3 rounded-lg bg-slate-50 px-4 py-3.5 sm:flex-row sm:items-center sm:justify-between">
        <div class="flex items-start gap-3">
          <KeyIcon class="mt-0.5 h-4 w-4 shrink-0 text-slate-400" />
          <div>
            <p class="text-sm font-medium text-slate-800">Recovery codes</p>
            <p class="text-xs text-slate-500"><span :class="recoveryRemaining <= 2 ? 'font-semibold text-amber-700' : ''">{{ recoveryRemaining }} of 10</span> left. Each works once if you lose your phone.</p>
          </div>
        </div>
        <AppButton variant="secondary" size="sm" class="justify-center" @click="openRegen">Get new codes</AppButton>
      </div>

      <div v-if="mfa.passkeys" class="mt-5"><PasskeyList :items="mfa.passkeys.items" /></div>

      <div class="mt-5">
        <div class="flex items-center justify-between gap-3">
          <p class="text-sm font-medium text-slate-800">Trusted browsers <span class="font-normal text-slate-400">({{ mfa.trustDays }} days)</span></p>
          <button v-if="devices.length" type="button" class="text-xs font-medium text-red-600 hover:text-red-700" @click="revokeAll">Remove all</button>
        </div>

        <p v-if="!devices.length" class="mt-2 text-xs text-slate-500">None. You'll be asked for a code every time you sign in.</p>
        <ul v-else class="mt-2 divide-y divide-slate-100 rounded-lg border border-slate-200">
          <li v-for="d in devices" :key="d.id" class="flex items-center gap-3 px-3.5 py-3">
            <component :is="deviceIcon(d.label)" class="h-5 w-5 shrink-0 text-slate-400" />
            <div class="min-w-0 flex-1">
              <p class="flex flex-wrap items-center gap-x-2 gap-y-1 text-sm font-medium text-slate-800">
                {{ d.label }}
                <AppBadge v-if="d.is_current" color="indigo">This device</AppBadge>
              </p>
              <p class="text-xs text-slate-500">Last used {{ fmtDateTime(d.last_used_at) }}</p>
              <p class="text-xs text-slate-400">Trusted until {{ fmtDate(d.expires_at) }}</p>
            </div>
            <button type="button" class="shrink-0 rounded-md px-2 py-1.5 text-xs font-medium text-slate-600 hover:bg-slate-100 hover:text-red-600" @click="revoke(d)">Remove</button>
          </li>
        </ul>
      </div>
    </template>
  </AppCard>

  <AppModal :show="regenOpen" :title="newCodes ? 'Your new recovery codes' : 'Get new recovery codes'" size="md" :close-on-backdrop="!newCodes" @close="closeRegen">
    <template v-if="!newCodes">
      <p class="text-sm text-slate-600">Enter a code from your authenticator app. Your current recovery codes stop working as soon as new ones are made.</p>
      <div class="mt-5"><CodeInput v-model="regenCode" :error="regenError" :disabled="regenBusy" @complete="regenerate" /></div>
      <div class="mt-6 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
        <AppButton variant="secondary" class="justify-center" @click="regenOpen = false">Cancel</AppButton>
        <AppButton class="justify-center" :loading="regenBusy" :disabled="regenCode.length !== 6" @click="regenerate">Make new codes</AppButton>
      </div>
    </template>
    <template v-else>
      <p class="mb-4 text-sm text-slate-600">Save these now. They are shown only once.</p>
      <RecoveryCodesPanel :codes="newCodes" @acknowledged="savedAck = $event" />
      <div class="mt-6 flex justify-end">
        <AppButton class="w-full justify-center sm:w-auto" :disabled="!savedAck" @click="regenOpen = false">Done</AppButton>
      </div>
    </template>
  </AppModal>
</template>
