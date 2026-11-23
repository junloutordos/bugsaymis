import { describe, it, expect, vi, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import FeedCopy from '../src/components/FeedCopy.vue'

afterEach(() => vi.unstubAllGlobals())

const feedUrl = () => `${window.location.origin}/feed.xml`

describe('FeedCopy', () => {
  it('copies the full feed address and says so', async () => {
    const writeText = vi.fn().mockResolvedValue()
    vi.stubGlobal('navigator', { clipboard: { writeText } })
    const w = mount(FeedCopy)
    await w.find('button').trigger('click')
    await flushPromises()
    expect(writeText).toHaveBeenCalledWith(feedUrl())
    expect(w.text()).toContain('Feed address copied')
  })

  it('when the clipboard is blocked, shows the address so it can still be copied by hand', async () => {
    const writeText = vi.fn().mockRejectedValue(new Error('denied'))
    vi.stubGlobal('navigator', { clipboard: { writeText } })
    const w = mount(FeedCopy)
    await w.find('button').trigger('click')
    await flushPromises()
    expect(w.text()).not.toContain('Feed address copied')
    expect(w.text()).toContain("Couldn't copy automatically")
    expect(w.text()).toContain(feedUrl())
  })

  it('works even where the clipboard API does not exist', async () => {
    vi.stubGlobal('navigator', {})
    const w = mount(FeedCopy)
    await w.find('button').trigger('click')
    await flushPromises()
    expect(w.text()).toContain(feedUrl())
  })

  it('has phone-sized tap targets (44px minimum height) for both the button and the link', () => {
    const w = mount(FeedCopy)
    expect(w.find('button').classes()).toContain('min-h-[44px]')
    expect(w.find('a[href="/feed.xml"]').classes()).toContain('min-h-[44px]')
  })

  it('keeps a plain link to open the raw feed, and announces results politely for screen readers', () => {
    const w = mount(FeedCopy)
    expect(w.find('a[href="/feed.xml"]').exists()).toBe(true)
    expect(w.find('[role="status"]').exists()).toBe(true)
    expect(w.find('button').text()).toBe('Copy feed address')
  })
})
