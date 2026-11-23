import { test } from 'node:test'
import assert from 'node:assert/strict'
import { buildAtom } from '../src/feed.js'

const NOW = new Date('2026-11-23T04:00:00.000Z')
const BASE = 'https://status.example.test'

const incident = (n, over = {}) => ({
  id: String(n),
  title: `Incident ${n}`,
  status: 'resolved',
  impact: 'minor',
  componentIds: ['web'],
  startedAt: new Date(NOW.getTime() - n * 3600000).toISOString(),
  resolvedAt: new Date(NOW.getTime() - n * 3600000 + 600000).toISOString(),
  auto: false,
  updates: [
    { status: 'resolved', body: `Fixed ${n}.`, at: new Date(NOW.getTime() - n * 3600000 + 600000).toISOString() },
    { status: 'investigating', body: `Looking at ${n}.`, at: new Date(NOW.getTime() - n * 3600000).toISOString() },
  ],
  ...over,
})

test('is an Atom feed with id, title, updated and a self link', () => {
  const xml = buildAtom([incident(1)], { now: NOW, baseUrl: BASE })
  assert.match(xml, /^<\?xml version="1.0" encoding="utf-8"\?>/)
  assert.match(xml, /<feed xmlns="http:\/\/www\.w3\.org\/2005\/Atom">/)
  assert.match(xml, /<title>Atlas status<\/title>/)
  assert.match(xml, /<updated>2026-11-23T04:00:00\.000Z<\/updated>/)
  assert.match(xml, new RegExp(`<link rel="self" href="${BASE}/feed.xml"`))
  assert.match(xml, /<entry>/)
})

test('has no XSLT stylesheet reference: Chrome is removing XSLT and shows visitors a warning banner for it', () => {
  const xml = buildAtom([incident(1)], { now: NOW, baseUrl: BASE })
  assert.ok(!xml.includes('xml-stylesheet'))
  assert.equal(xml.split('\n')[0], '<?xml version="1.0" encoding="utf-8"?>')
  assert.equal(xml.split('\n')[1], '<feed xmlns="http://www.w3.org/2005/Atom">')
})

test('includes only the latest 20 incidents, newest first', () => {
  const many = Array.from({ length: 25 }, (_, i) => incident(i + 1))
  const xml = buildAtom(many, { now: NOW, baseUrl: BASE })
  assert.equal((xml.match(/<entry>/g) ?? []).length, 20)
  assert.ok(xml.indexOf('Incident 1<') < xml.indexOf('Incident 2<'))
  assert.ok(!xml.includes('Incident 21<'))
})

test('escapes XML special characters in titles and bodies', () => {
  const evil = incident(1, {
    title: 'A <script>alert("x")</script> & B',
    updates: [{ status: 'investigating', body: "1 < 2 && 3 > 2 'q'", at: NOW.toISOString() }],
  })
  const xml = buildAtom([evil], { now: NOW, baseUrl: BASE })
  assert.ok(!xml.includes('<script>'))
  assert.ok(xml.includes('A &lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt; &amp; B'))
  assert.ok(xml.includes('1 &lt; 2 &amp;&amp; 3 &gt; 2 &apos;q&apos;'))
})

test('an empty incident list is still a valid feed with no entries', () => {
  const xml = buildAtom([], { now: NOW, baseUrl: BASE })
  assert.match(xml, /<feed /)
  assert.ok(!xml.includes('<entry>'))
  assert.match(xml, /<\/feed>\s*$/)
})

test('each entry has a stable id, the latest update time and a link to the page', () => {
  const xml = buildAtom([incident(7)], { now: NOW, baseUrl: BASE })
  assert.match(xml, /<id>tag:status\.example\.test,2026:incident-7<\/id>/)
  assert.match(xml, new RegExp(`<link rel="alternate" href="${BASE}/#incident-7"`))
  assert.match(xml, /<updated>2026-11-22T21:10:00\.000Z<\/updated>/)
})

test('the entry content lists the updates with their status, newest first', () => {
  const xml = buildAtom([incident(2)], { now: NOW, baseUrl: BASE })
  assert.ok(xml.indexOf('Resolved: Fixed 2.') < xml.indexOf('Investigating: Looking at 2.'))
})

test('characters that are invalid in XML are stripped so one odd paste cannot break the whole feed', () => {
  const odd = incident(1, { title: 'Bell\u0007 and null\u0000 ok', updates: [{ status: 'investigating', body: 'tab\there\u001b', at: NOW.toISOString() }] })
  const xml = buildAtom([odd], { now: NOW, baseUrl: BASE })
  assert.ok(!/[\u0000-\u0008\u000B\u000C\u000E-\u001F]/.test(xml))
  assert.ok(xml.includes('Bell and null ok'))
  assert.ok(xml.includes('tab\there'))
})
