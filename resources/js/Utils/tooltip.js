/**
 * v-tip — the Atlas tooltip. One floating label shared by the whole app, positioned on the
 * page itself (not inside the element) so scrolling table wrappers and sticky columns can't clip it.
 *   <button v-tip="'Edit'">
 * Shows on hover (after a short delay) and on keyboard focus; hidden on touch devices.
 */
let tipEl = null
let timer = null
let current = null
const canHover = () => typeof window !== 'undefined' && window.matchMedia?.('(hover: hover)').matches

const ensure = () => {
  if (tipEl) return tipEl
  tipEl = document.createElement('div')
  tipEl.setAttribute('role', 'tooltip')
  tipEl.className = 'atlas-tip'
  document.body.appendChild(tipEl)
  return tipEl
}

const hide = () => {
  clearTimeout(timer)
  current = null
  if (tipEl) tipEl.classList.remove('is-visible')
}

const show = (el, text) => {
  if (!text) return
  const tip = ensure()
  tip.textContent = text
  tip.style.left = '0px'
  tip.style.top = '0px'
  tip.classList.remove('is-below')
  const r = el.getBoundingClientRect()
  const t = tip.getBoundingClientRect()
  let top = r.top - t.height - 8
  let below = false
  if (top < 6) { top = r.bottom + 8; below = true }
  let left = r.left + r.width / 2 - t.width / 2
  left = Math.max(6, Math.min(left, window.innerWidth - t.width - 6))
  tip.style.left = `${Math.round(left)}px`
  tip.style.top = `${Math.round(top)}px`
  tip.classList.toggle('is-below', below)
  tip.classList.add('is-visible')
  current = el
}

export const vTip = {
  mounted(el, binding) {
    el.__tip = binding.value
    el.__tipEnter = () => {
      if (!canHover()) return
      clearTimeout(timer)
      timer = setTimeout(() => show(el, el.__tip), 140)
    }
    el.__tipFocus = () => {
      if (el.matches(':focus-visible')) show(el, el.__tip)
    }
    el.addEventListener('mouseenter', el.__tipEnter)
    el.addEventListener('mouseleave', hide)
    el.addEventListener('focus', el.__tipFocus)
    el.addEventListener('blur', hide)
    el.addEventListener('click', hide)
  },
  updated(el, binding) {
    el.__tip = binding.value
    if (current === el && tipEl) tipEl.textContent = binding.value
  },
  unmounted(el) {
    el.removeEventListener('mouseenter', el.__tipEnter)
    el.removeEventListener('mouseleave', hide)
    el.removeEventListener('focus', el.__tipFocus)
    el.removeEventListener('blur', hide)
    el.removeEventListener('click', hide)
    if (current === el) hide()
  },
}

if (typeof window !== 'undefined') {
  window.addEventListener('scroll', hide, { passive: true, capture: true })
  window.addEventListener('resize', hide)
}
