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

describe('Open Atlas button uses the logo blue', () => {
  // WCAG relative luminance / contrast against white
  const lum = (hex) => {
    const ch = (v) => { v /= 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4 }
    const n = (i) => parseInt(hex.slice(i, i + 2), 16)
    return 0.2126 * ch(n(1)) + 0.7152 * ch(n(3)) + 0.0722 * ch(n(5))
  }
  const contrastOnWhite = (hex) => 1.05 / (lum(hex) + 0.05)

  const config = read('../tailwind.config.js')
  const brand = config.match(/brand:\s*'(#[0-9A-Fa-f]{6})'/)?.[1]
  const brandDark = config.match(/'brand-dark':\s*'(#[0-9A-Fa-f]{6})'/)?.[1]

  it('defines the brand color as the logo blue, tuned only enough to keep white text readable', () => {
    expect(brand).toBe('#0077D8')
    // The logo itself is #0084F0 (3.78:1 with white, too low for button text).
    expect(contrastOnWhite('#0084F0')).toBeLessThan(4.5)
    expect(contrastOnWhite(brand)).toBeGreaterThanOrEqual(4.5)
    expect(contrastOnWhite(brandDark)).toBeGreaterThanOrEqual(4.5)
  })

  it('applies it to the Open Atlas button, with a darker hover state', () => {
    const app = read('../src/App.vue')
    const link = app.match(/<a :href="MIS_URL"[^>]*>/)[0]
    expect(link).toContain('bg-brand')
    expect(link).toContain('hover:bg-brand-dark')
    expect(link).not.toContain('bg-atlas')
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
