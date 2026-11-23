import { describe, it, expect } from 'vitest'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'

// vitest runs from status-page/site
const read = (name) => readFileSync(resolve(process.cwd(), 'public', name), 'utf8')

describe('light by default', () => {
  it('does not switch to dark just because the visitor\'s device prefers it', () => {
    expect(read('../tailwind.config.js')).toMatch(/darkMode:\s*'class'/)
    expect(read('../src/App.vue')).not.toContain('prefers-color-scheme')
    expect(read('404.html')).not.toContain('prefers-color-scheme')
  })

  it('asks the browser for light form controls and scrollbars too', () => {
    expect(read('../index.html')).toContain('<meta name="color-scheme" content="light">')
  })

  it('has no feed stylesheet (Chrome is removing XSLT)', () => {
    expect(() => read('feed.xsl')).toThrow()
  })
})

describe('404.html', () => {
  const html = read('404.html')

  it('says the page does not exist and links back to the status page', () => {
    expect(html).toContain("That page doesn't exist")
    expect(html).toContain('href="/"')
  })

  it('is self-contained: no scripts and no other origins', () => {
    expect(html).not.toMatch(/<script/i)
    expect(html).not.toMatch(/https?:\/\//)
  })

  it('is mobile-ready', () => {
    expect(html).toContain('name="viewport"')
    expect(html).toContain('lang="en-PH"')
  })
})
