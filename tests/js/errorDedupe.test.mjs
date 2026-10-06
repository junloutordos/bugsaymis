import test from 'node:test'
import assert from 'node:assert/strict'
import { useErrorHandler } from '../../resources/js/Composables/useErrorHandler.js'

const net = () => ({ message: 'Network Error', config: {} })

test('a repeat of the same error code within the window does not replace the visible panel', () => {
  const { error, showError, clearError } = useErrorHandler()
  clearError()
  showError(net())
  const first = error.value.reference
  showError(net())
  assert.equal(error.value.reference, first)
})

test('after dismissal the same error shows again', () => {
  const { error, showError, clearError } = useErrorHandler()
  clearError()
  showError(net())
  const first = error.value.reference
  clearError()
  showError(net())
  assert.notEqual(error.value.reference, first)
})
