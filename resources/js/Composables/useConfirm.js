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

export function useConfirm() {
  return { confirmAction, confirmDelete, confirmThen }
}
