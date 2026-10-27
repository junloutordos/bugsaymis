import test from 'node:test'
import assert from 'node:assert/strict'
import { audioConstraints, listMicrophones, needsPermissionForLabels } from '../../resources/js/Composables/meetings/micDevices.js'

const dev = (kind, deviceId, label = '') => ({ kind, deviceId, label })

test('no device chosen → system default with the voice-friendly processing flags', () => {
  const c = audioConstraints('')
  assert.equal(c.audio.deviceId, undefined)
  assert.equal(c.audio.channelCount, 1)
  assert.equal(c.audio.echoCancellation, true)
})

test('a chosen device is requested EXACTLY (so a missing device fails loudly instead of silently recording another mic)', () => {
  const c = audioConstraints('abc123')
  assert.deepEqual(c.audio.deviceId, { exact: 'abc123' })
  assert.equal(c.audio.noiseSuppression, true)
})

test('listMicrophones keeps only audio inputs, drops the "communications" alias and duplicates', () => {
  const out = listMicrophones([
    dev('videoinput', 'cam', 'Webcam'),
    dev('audiooutput', 'spk', 'Speakers'),
    dev('audioinput', 'default', 'Default - MacBook Pro Microphone'),
    dev('audioinput', 'communications', 'Communications - Headset'),
    dev('audioinput', 'a1', 'Blue Yeti'),
    dev('audioinput', 'a1', 'Blue Yeti'),
  ])
  assert.deepEqual(out.map((m) => m.id), ['default', 'a1'])
  assert.equal(out[1].label, 'Blue Yeti')
})

test('unlabelled devices (permission not granted yet) get numbered fallback names', () => {
  const out = listMicrophones([dev('audioinput', 'x1'), dev('audioinput', 'x2')])
  assert.deepEqual(out.map((m) => m.label), ['Microphone 1', 'Microphone 2'])
})

test('labels are hidden until permission is granted — detect that so the dialog can ask once', () => {
  assert.equal(needsPermissionForLabels([dev('audioinput', 'x1'), dev('audioinput', 'x2')]), true)
  assert.equal(needsPermissionForLabels([dev('audioinput', 'x1', 'Blue Yeti')]), false)
  assert.equal(needsPermissionForLabels([]), false)
})

test('micBlockedByPolicy is true only when the policy disallows the microphone', async () => {
  const { micBlockedByPolicy } = await import('../../resources/js/Composables/meetings/micDevices.js')
  assert.equal(micBlockedByPolicy({ permissionsPolicy: { allowsFeature: () => false } }), true)
  assert.equal(micBlockedByPolicy({ permissionsPolicy: { allowsFeature: () => true } }), false)
  assert.equal(micBlockedByPolicy({}), false)
  assert.equal(micBlockedByPolicy(undefined), false)
})
