import { ref } from 'vue'
import axios from 'axios'
import { router } from '@inertiajs/vue3'

/**
 * Actions for the per-quarter approval flow. Every action POSTs JSON, refreshes the page's
 * `panel` + `classRecord` props on success and resolves to the server payload (or null on failure,
 * with `error` holding a message fit to show next to the PIN/reason field).
 * Returns refs — callers must use `.value`.
 */
export function useQuarterApproval(classRecordId) {
  const busy = ref(false)
  const error = ref('')

  async function run(routeName, params, payload, fallback) {
    busy.value = true
    error.value = ''
    try {
      const { data } = await axios.post(route(routeName, params), payload)
      router.reload({ only: ['panel', 'classRecord'] })
      return data
    } catch (err) {
      const e = err.response?.data
      error.value = e?.errors?.pin?.[0] ?? e?.errors?.reason?.[0] ?? e?.message ?? fallback
      return null
    } finally {
      busy.value = false
    }
  }

  const submit = (q, pin) =>
    run('class-records.quarters.approval.submit', { classRecord: classRecordId, q }, { pin }, 'Could not submit this quarter.')
  const coSign = (q, pin) =>
    run('class-records.quarters.approval.co-sign', { classRecord: classRecordId, q }, { pin }, 'Could not sign this quarter.')
  const approve = (approvalId, pin) =>
    run('class-records.quarters.approval.approve', { approval: approvalId }, { pin }, 'Could not sign this approval.')
  const returnTo = (approvalId, reason) =>
    run('class-records.quarters.approval.return', { approval: approvalId }, { reason }, 'Could not return this to the teacher.')
  const cancel = (approvalId) =>
    run('class-records.quarters.approval.cancel', { approval: approvalId }, {}, 'Could not withdraw this submission.')
  const requestUnlock = (q, reason, pin) =>
    run('class-records.quarters.approval.request-unlock', { classRecord: classRecordId, q }, { reason, pin }, 'Could not file the unlock request.')
  const emergencyUnlock = (q, reason, pin) =>
    run('class-records.quarters.approval.emergency-unlock', { classRecord: classRecordId, q }, { reason, pin }, 'Could not unlock this quarter.')

  const reassign = (approvalId, stage, userId) =>
    run('class-records.quarters.approval.reassign', { approval: approvalId }, { stage, user_id: userId }, 'Could not reassign the approver.')

  return { busy, error, submit, coSign, approve, returnTo, cancel, requestUnlock, emergencyUnlock, reassign }
}
