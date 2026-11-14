import axios from 'axios'
import { promptReason, notifyError, errorMessage } from '@/Composables/useConfirm'

/**
 * "View as" for the Administrator. A target is { id, name, kind: 'employee' | 'student' }.
 * The reason is mandatory and is written to the audit trail.
 */
export async function viewAs(target) {
  const reason = await promptReason({
    title: `Proxy as ${target.name}?`,
    text: 'You will see the system exactly as they do, for up to 60 minutes. Everything you do is recorded under your name.',
    label: 'Reason',
    placeholder: 'e.g. Reproducing ERR-0199',
    confirmText: 'Start viewing',
    minLength: 5,
  })
  if (!reason) return

  const student = target.kind === 'student'
  try {
    const { data } = await axios.post(
      route(student ? 'impersonate.student.start' : 'impersonate.start'),
      { [student ? 'student_id' : 'user_id']: target.id, reason },
    )
    window.location.assign(data.redirect)
  } catch (e) {
    notifyError(errorMessage(e, 'Could not start the session.'))
  }
}

export async function leaveViewAs() {
  try {
    const { data } = await axios.post(route('impersonate.leave'))
    window.location.assign(data.redirect)
  } catch (e) {
    notifyError(errorMessage(e, 'Could not end the session. Reload the page and try again.'))
  }
}
