import test from 'node:test'
import assert from 'node:assert/strict'
import { canCaptureTabAudio, mixStreams, tabMessage } from '../../resources/js/Composables/meetings/captureMix.js'

const nav = (ua, api = true) => ({ userAgent: ua, mediaDevices: api ? { getDisplayMedia() {} } : {} })
const CHROME = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36'
const EDGE = `${CHROME} Edg/130.0.0.0`
const FIREFOX = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10.15; rv:130.0) Gecko/20100101 Firefox/130.0'
const SAFARI = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.4 Safari/605.1.15'
const ANDROID = 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Mobile Safari/537.36'
const IOS_CHROME = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/130.0 Mobile/15E148 Safari/604.1'

test('only desktop Chromium browsers with getDisplayMedia can capture tab audio', () => {
  assert.equal(canCaptureTabAudio(nav(CHROME)), true)
  assert.equal(canCaptureTabAudio(nav(EDGE)), true)
  assert.equal(canCaptureTabAudio(nav(FIREFOX)), false)
  assert.equal(canCaptureTabAudio(nav(SAFARI)), false)
  assert.equal(canCaptureTabAudio(nav(ANDROID)), false)
  assert.equal(canCaptureTabAudio(nav(IOS_CHROME)), false)
  assert.equal(canCaptureTabAudio(nav(CHROME, false)), false)
})

test('mixStreams feeds both sources into one mono destination', () => {
  const connections = []
  const node = (name) => ({ name, connect: (to) => connections.push([name, to.name]), gain: { value: 0 } })
  const dest = { name: 'dest', stream: { id: 'mixed' }, channelCount: 2, channelCountMode: 'max' }
  const ctx = {
    createMediaStreamDestination: () => dest,
    createMediaStreamSource: (s) => node(`src:${s.id}`),
    createGain: () => node('gain'),
  }
  const out = mixStreams(ctx, { id: 'mic' }, { id: 'tab' })
  assert.equal(out.id, 'mixed')
  assert.equal(dest.channelCount, 1)
  assert.equal(dest.channelCountMode, 'explicit')
  assert.deepEqual(connections.filter(([a]) => a.startsWith('src')).map(([a]) => a), ['src:mic', 'src:tab'])
  assert.equal(connections.filter(([, b]) => b === 'dest').length, 2)
})

test('tabMessage explains a cancelled or blocked share', () => {
  assert.match(tabMessage({ name: 'NotAllowedError' }), /cancel|allow/i)
  assert.match(tabMessage({}), /could not/i)
})
