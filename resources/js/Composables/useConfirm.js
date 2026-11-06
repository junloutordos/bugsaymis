import Swal from 'sweetalert2'

/**
 * Shared confirm-dialog helpers so pages stop hand-configuring SweetAlert2 per call site.
 * Both resolve to a boolean — true only if the user pressed the confirm button.
 */

const DANGER = '#DC2626'

export async function confirmAction({ title, text, confirmText = 'Confirm', icon = 'question' } = {}) {
  const result = await Swal.fire({
    title,
    text,
    icon,
    showCancelButton: true,
    confirmButtonText: confirmText,
    cancelButtonText: 'Cancel',
    reverseButtons: true,
  })
  return result.isConfirmed
}

export async function confirmDelete(text = 'This action cannot be undone.', { title = 'Are you sure?', confirmText = 'Delete' } = {}) {
  const result = await Swal.fire({
    title,
    text,
    icon: 'warning',
    showCancelButton: true,
    confirmButtonText: confirmText,
    cancelButtonText: 'Cancel',
    confirmButtonColor: DANGER,
    reverseButtons: true,
  })
  return result.isConfirmed
}

/**
 * Ask first, then run `fn` — `fn` is never called if the user cancels.
 * Pass `destructive: true` for delete/remove/cancel/revoke actions (red confirm button).
 * Name the record in `text`, e.g. `Delete "${quiz.title}"? This cannot be undone.`
 */
export async function confirmThen({ title, text, confirmText, destructive = false } = {}, fn) {
  const ok = destructive
    ? await confirmDelete(text, { title, confirmText })
    : await confirmAction({ title, text, confirmText })
  if (ok) return fn()
}

/**
 * Notices and prompts. These replace the browser's alert() / prompt(), which block the page, cannot be styled
 * and look out of place next to every other dialog in the app.
 *
 * notifyError / notifyWarning / notifyInfo show a dialog the user must dismiss (use for things they have to read).
 * notifySuccess is a corner toast that dismisses itself.
 * promptReason asks for text and resolves to the trimmed string, or null if the user cancelled.
 */

// Newlines in a message (e.g. several validation errors joined with "\n") should render as lines.
const MULTILINE = { htmlContainer: 'whitespace-pre-line' }

const toast = Swal.mixin({ toast: true, position: 'bottom-start', showConfirmButton: false, timer: 2500, timerProgressBar: true })

export function notifySuccess(title) {
  return toast.fire({ icon: 'success', title })
}

export function notifyError(text, title = 'Something went wrong') {
  return Swal.fire({ icon: 'error', title, text: String(text ?? ''), confirmButtonText: 'OK', customClass: MULTILINE })
}

export function notifyWarning(text, title = 'Please check') {
  return Swal.fire({ icon: 'warning', title, text: String(text ?? ''), confirmButtonText: 'OK', customClass: MULTILINE })
}

export function notifyInfo(text, title = '') {
  return Swal.fire({ icon: 'info', title, text: String(text ?? ''), confirmButtonText: 'OK', customClass: MULTILINE })
}

/**
 * Best human-readable message from a failed axios/fetch result: the server's message, else its
 * validation errors joined one per line, else `fallback`.
 */
export function errorMessage(err, fallback = 'Something went wrong. Please try again.') {
  const data = err?.response?.data ?? err?.data ?? err
  const errors = data?.errors
  if (errors && typeof errors === 'object') {
    const lines = Object.values(errors).flat().filter(Boolean)
    if (lines.length) return lines.join('\n')
  }
  return data?.message || err?.message || fallback
}

export async function promptReason({
  title,
  text,
  label = 'Reason',
  placeholder = '',
  confirmText = 'Submit',
  required = true,
  minLength = 0,
  destructive = false,
  value = '',
} = {}) {
  const result = await Swal.fire({
    title,
    text,
    input: 'textarea',
    inputLabel: label,
    inputPlaceholder: placeholder,
    inputValue: value,
    inputAttributes: { 'aria-label': label },
    showCancelButton: true,
    confirmButtonText: confirmText,
    cancelButtonText: 'Cancel',
    confirmButtonColor: destructive ? DANGER : undefined,
    reverseButtons: true,
    customClass: MULTILINE,
    inputValidator: (v) => {
      const t = (v ?? '').trim()
      if (required && !t) return `${label} is required.`
      if (minLength && t.length < minLength) return `Enter at least ${minLength} characters.`
      return undefined
    },
  })
  return result.isConfirmed ? (result.value ?? '').trim() : null
}

export function useConfirm() {
  return { confirmAction, confirmDelete, confirmThen, notifySuccess, notifyError, notifyWarning, notifyInfo, errorMessage, promptReason }
}
