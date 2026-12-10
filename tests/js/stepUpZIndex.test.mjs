import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync, readdirSync, statSync } from 'node:fs'
import { join, relative } from 'node:path'

/*
 * The "Confirm it's you" box (step-up) must sit above every other overlay. The 428 it answers can arrive while a
 * modal, a slide-over or a SweetAlert loader (z-index 1060, not dismissable) is open; if anything covers the box the
 * request hangs on "loading" forever. Only the session-expired overlay and the global error panel may be higher.
 */
const ROOT = new URL('../../resources/js/', import.meta.url).pathname
const SWEETALERT_Z = 1060
const MAY_COVER_STEP_UP = ['Components/Layout/SessionExpiredOverlay.vue', 'Components/Errors/ErrorPanel.vue']

function files(dir) {
  return readdirSync(dir).flatMap((name) => {
    const p = join(dir, name)
    return statSync(p).isDirectory() ? files(p) : /\.(vue|js)$/.test(name) ? [p] : []
  })
}

const zOf = (src) => [...src.matchAll(/(?<![\w-])z-(?:\[(\d+)\]|(\d+))(?![\w-])/g)].map((m) => Number(m[1] ?? m[2]))

test('the step-up box is above SweetAlert and above every overlay except the session-expired and error panels', () => {
  const stepUp = zOf(readFileSync(join(ROOT, 'Components/Mfa/StepUpModal.vue'), 'utf8'))
  assert.equal(stepUp.length, 1, 'StepUpModal.vue should declare exactly one z-index class')
  const stepUpZ = stepUp[0]

  assert.ok(stepUpZ > SWEETALERT_Z, `step-up z-${stepUpZ} must be above SweetAlert (${SWEETALERT_Z})`)

  const covering = []
  for (const f of files(ROOT)) {
    const rel = relative(ROOT, f)
    if (rel === 'Components/Mfa/StepUpModal.vue' || MAY_COVER_STEP_UP.includes(rel)) continue
    for (const z of zOf(readFileSync(f, 'utf8'))) if (z >= stepUpZ) covering.push(`${rel}: z-${z}`)
  }
  assert.deepEqual(covering, [], `these would sit over the step-up box:\n${covering.join('\n')}`)
})
