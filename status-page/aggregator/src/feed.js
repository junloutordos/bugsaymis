// Atom feed of the latest incidents. Pure: all user text is XML-escaped here.
const MAX_ENTRIES = 20

// Control characters other than tab/newline/carriage return are illegal in XML 1.0 and would make the whole feed invalid.
const INVALID_XML = /[\u0000-\u0008\u000B\u000C\u000E-\u001F]/g

const esc = (s) => String(s)
  .replace(INVALID_XML, '')
  .replace(/&/g, '&amp;')
  .replace(/</g, '&lt;')
  .replace(/>/g, '&gt;')
  .replace(/"/g, '&quot;')
  .replace(/'/g, '&apos;')

const label = (s) => s.charAt(0).toUpperCase() + s.slice(1)
const latest = (updates, fallback) => updates.reduce((a, u) => (Date.parse(u.at) > Date.parse(a) ? u.at : a), fallback)

export function buildAtom(incidents, { now, baseUrl }) {
  const host = new URL(baseUrl).hostname
  const entries = [...incidents]
    .sort((a, b) => Date.parse(b.startedAt) - Date.parse(a.startedAt))
    .slice(0, MAX_ENTRIES)
    .map((i) => {
      const updates = [...i.updates].sort((a, b) => Date.parse(b.at) - Date.parse(a.at))
      const content = updates.map(u => `${label(u.status)}: ${u.body}`).join('\n\n')
      const year = new Date(i.startedAt).getUTCFullYear()
      return [
        '  <entry>',
        `    <id>tag:${esc(host)},${year}:incident-${esc(i.id)}</id>`,
        `    <title>${esc(i.title)}</title>`,
        `    <link rel="alternate" href="${esc(baseUrl)}/#incident-${esc(i.id)}"/>`,
        `    <published>${esc(i.startedAt)}</published>`,
        `    <updated>${esc(latest(i.updates, i.startedAt))}</updated>`,
        `    <content type="text">${esc(content)}</content>`,
        '  </entry>',
      ].join('\n')
    })

  return [
    '<?xml version="1.0" encoding="utf-8"?>',
    '<feed xmlns="http://www.w3.org/2005/Atom">',
    `  <id>tag:${esc(host)},2026:feed</id>`,
    '  <title>Atlas status</title>',
    `  <link rel="self" href="${esc(baseUrl)}/feed.xml"/>`,
    `  <link rel="alternate" href="${esc(baseUrl)}/"/>`,
    `  <updated>${now.toISOString()}</updated>`,
    ...entries,
    '</feed>',
    '',
  ].join('\n')
}
