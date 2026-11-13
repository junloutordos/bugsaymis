import axios from 'axios'
import { router, usePage } from '@inertiajs/vue3'
import { createBuffer, sanitizeRequest, sanitizeClick, sanitizeJsError, statusFromInertia, isBenignError } from '../Utils/errors/activityBuffer.js'

// Module-level so every caller (app.js, the help drawer) shares one buffer.
const buffer = createBuffer(20)
let started = false

const record = (evt) => buffer.push(evt)

// Same source app.js uses for the error panel: the flashed payload carries the real status of a failed mutation.
const inertiaStatus = (detail) => statusFromInertia({
  flashed: usePage().props.flash?.error_payload ?? detail?.page?.props?.flash?.error_payload,
  errors: detail?.errors,
})

function wireAxios() {
  axios.interceptors.request.use((config) => {
    config.__activityStart = performance.now()
    return config
  })
  axios.interceptors.response.use(
    (response) => {
      record(sanitizeRequest({
        method: response.config?.method, url: response.config?.url, status: response.status,
        ms: performance.now() - (response.config?.__activityStart ?? performance.now()),
        requestId: response.headers?.['x-request-id'],
      }))
      return response
    },
    (error) => {
      // A request the page itself cancelled is not a failure.
      if (axios.isCancel(error)) return Promise.reject(error)
      record(sanitizeRequest({
        method: error.config?.method, url: error.config?.url, status: error.response?.status ?? 0,
        ms: performance.now() - (error.config?.__activityStart ?? performance.now()),
        requestId: error.response?.headers?.['x-request-id'], data: error.response?.data,
      }))
      return Promise.reject(error)
    },
  )
}

function wireInertia() {
  const started = new Map()
  // Inertia's success/error/invalid/exception events carry no `visit` (only start/finish do), so remember the
  // one in flight; reading e.detail.visit there threw after every visit and logged errors as "GET /undefined".
  let current = null
  router.on('start', (e) => { current = e.detail.visit; started.set(current, performance.now()) })
  const finish = (e, status, errors) => {
    const visit = e.detail.visit ?? current
    record(sanitizeRequest({
      method: visit?.method, url: visit?.url?.pathname ?? visit?.url, status,
      ms: performance.now() - (started.get(visit) ?? performance.now()),
      data: errors ? { errors } : undefined,
    }))
    started.delete(visit)
  }
  router.on('success', (e) => {
    const status = inertiaStatus(e.detail)
    if (status !== 200 || (e.detail.visit ?? current)?.method !== 'get') finish(e, status)
  })
  router.on('error', (e) => finish(e, inertiaStatus(e.detail), e.detail.errors))
  router.on('invalid', (e) => finish(e, e.detail.response.status))
  router.on('exception', (e) => finish(e, 0))
  router.on('navigate', (e) => {
    record({ t: 'route', path: e.detail.page.url?.split('?')[0] ?? '' })
    // A server-rendered error screen is an Inertia page whose props carry the real status.
    if (e.detail.page.component === 'Errors/ErrorScreen' && e.detail.page.props?.error?.status) {
      record(sanitizeRequest({ method: 'GET', url: e.detail.page.url, status: e.detail.page.props.error.status }))
    }
  })
}

function wireBrowser() {
  document.addEventListener('click', (e) => { if (e.target instanceof Element) record(sanitizeClick(e.target)) }, true)
  window.addEventListener('error', (e) => { if (!isBenignError(e.error ?? e.message)) record(sanitizeJsError(e.error ?? e.message)) })
  window.addEventListener('unhandledrejection', (e) => { if (!isBenignError(e.reason)) record(sanitizeJsError(e.reason)) })
  window.addEventListener('offline', () => record({ t: 'offline' }))
  window.addEventListener('online', () => buffer.drop((e) => e.t === 'offline'))
  if (navigator.onLine === false) record({ t: 'offline' })
}

export function useActivityRecorder() {
  const start = () => {
    if (started) return
    started = true
    wireAxios()
    wireInertia()
    wireBrowser()
  }
  /** Called by the Vue errorHandler in app.js. */
  const recordVueError = (err) => record(sanitizeJsError(err))
  return { start, getActivity: () => buffer.snapshot(), recordVueError }
}
