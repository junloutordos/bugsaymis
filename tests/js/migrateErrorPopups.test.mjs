import test from 'node:test'
import assert from 'node:assert/strict'
import { migrateSource } from '../../scripts/migrate-error-popups.mjs'

const vue = (body, imports = "import { ref } from 'vue'\nimport Swal from 'sweetalert2'") =>
  `<script setup>\n${imports}\n\nconst x = ref(0)\n${body}\n</script>\n<template><div /></template>\n`

test('rewrites the ?? catch pattern keeping the fallback wording', () => {
  const src = vue("async function save() {\n  try { await axios.post('/x') } catch (err) {\n    Swal.fire('Error', err.response?.data?.message ?? 'Failed to save attendance.', 'error')\n  }\n}")
  const { output, changes, manual } = migrateSource(src)
  assert.equal(changes, 1)
  assert.deepEqual(manual, [])
  assert.match(output, /showError\(err, \{ fallback: 'Failed to save attendance\.' \}\)/)
  assert.doesNotMatch(output, /Swal\.fire\('Error'/)
})

test('rewrites the || catch pattern', () => {
  const { output, changes } = migrateSource(vue("try {} catch (e) {\n  Swal.fire('Error', e.response?.data?.message || 'Reset failed.', 'error')\n}"))
  assert.equal(changes, 1)
  assert.match(output, /showError\(e, \{ fallback: 'Reset failed\.' \}\)/)
})

test('rewrites the Inertia onError bag pattern', () => {
  const { output, changes } = migrateSource(vue("form.post('/x', { onError: (e) => Swal.fire('Error', Object.values(e)[0], 'error'), })"))
  assert.equal(changes, 1)
  assert.match(output, /onError: \(e\) => showError\(\{ errors: e \}\),/)
})

test('injects import and composable once, after the last import', () => {
  const { output } = migrateSource(vue("try {} catch (err) {\n  Swal.fire('Error', err.response?.data?.message ?? 'A.', 'error')\n  Swal.fire('Error', err.response?.data?.message ?? 'B.', 'error')\n}"))
  assert.equal((output.match(/import \{ useErrorHandler \}/g) || []).length, 1)
  assert.equal((output.match(/const \{ showError \} = useErrorHandler\(\)/g) || []).length, 1)
  assert.ok(output.indexOf("import { useErrorHandler }") < output.indexOf('const { showError }'))
  assert.ok(output.indexOf('const { showError }') < output.indexOf('const x = ref(0)'))
})

test('keeps the Swal import when other Swal uses remain', () => {
  const { output } = migrateSource(vue("Swal.fire('Saved', 'ok', 'success')\ntry {} catch (err) {\n  Swal.fire('Error', err.response?.data?.message ?? 'A.', 'error')\n}"))
  assert.match(output, /import Swal from 'sweetalert2'/)
})

test('removes the Swal import when no Swal use remains', () => {
  const { output } = migrateSource(vue("try {} catch (err) {\n  Swal.fire('Error', err.response?.data?.message ?? 'A.', 'error')\n}"))
  assert.doesNotMatch(output, /sweetalert2/)
})

test('unmatched Error popups are reported as manual and left untouched', () => {
  const src = vue("Swal.fire('Error', msg, 'error')")
  const { output, changes, manual } = migrateSource(src)
  assert.equal(changes, 0)
  assert.equal(output, src)
  assert.equal(manual.length, 1)
  assert.match(manual[0], /line \d+/)
})

test('files without <script setup> are reported manual, not rewritten', () => {
  const src = "export default { methods: { f() { try {} catch (err) { Swal.fire('Error', err.response?.data?.message ?? 'A.', 'error') } } } }\n"
  const { output, changes, manual } = migrateSource(src)
  assert.equal(changes, 0)
  assert.equal(output, src)
  assert.equal(manual.length, 1)
})

test('a file already using showError is reported manual to avoid a name clash', () => {
  const src = vue("const showError = () => {}\ntry {} catch (err) {\n  Swal.fire('Error', err.response?.data?.message ?? 'A.', 'error')\n}")
  const { changes, manual } = migrateSource(src)
  assert.equal(changes, 0)
  assert.equal(manual.length, 1)
})

test('a file with no matches is returned byte-identical', () => {
  const src = vue("Swal.fire('Saved', 'ok', 'success')")
  const r = migrateSource(src)
  assert.equal(r.output, src)
  assert.equal(r.changes, 0)
  assert.deepEqual(r.manual, [])
})
