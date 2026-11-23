import { describe, it, expect, vi, afterEach } from 'vitest'
import { loadAll } from '../src/data/load.js'

const ok = (body) => ({ ok: true, status: 200, json: async () => body })
const notFound = { ok: false, status: 404, json: async () => ({}) }

function stubFetch(map) {
  const fn = vi.fn(async (url) => {
    const key = Object.keys(map).find(k => url.includes(k))
    const r = map[key]
    if (r instanceof Error) throw r
    return r ?? notFound
  })
  vi.stubGlobal('fetch', fn)
  return fn
}

afterEach(() => vi.unstubAllGlobals())

describe('loadAll', () => {
  it('returns the three documents and bypasses the browser cache', async () => {
    const f = stubFetch({ 'status.json': ok({ a: 1 }), 'incidents.json': ok({ b: 2 }), 'override.json': ok({ c: 3 }) })
    const r = await loadAll()
    expect(r).toEqual({ status: { a: 1 }, incidents: { b: 2 }, override: { c: 3 } })
    expect(f.mock.calls.every(([, opts]) => opts.cache === 'no-store')).toBe(true)
  })

  it('treats a missing override.json as no override', async () => {
    stubFetch({ 'status.json': ok({}), 'incidents.json': ok({}) })
    expect((await loadAll()).override).toBeNull()
  })

  it('an unreachable incidents.json yields null without failing the others', async () => {
    stubFetch({ 'status.json': ok({ a: 1 }), 'incidents.json': new Error('network') })
    const r = await loadAll()
    expect(r.status).toEqual({ a: 1 })
    expect(r.incidents).toBeNull()
  })

  it('an unreachable status.json yields null', async () => {
    stubFetch({ 'status.json': new Error('network'), 'incidents.json': ok({}) })
    expect((await loadAll()).status).toBeNull()
  })

  it('malformed JSON is treated as unavailable, not a crash', async () => {
    stubFetch({ 'status.json': { ok: true, status: 200, json: async () => { throw new SyntaxError('bad') } } })
    expect((await loadAll()).status).toBeNull()
  })
})
