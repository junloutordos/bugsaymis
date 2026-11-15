import { ref, computed } from 'vue'
import axios from 'axios'
import { router, usePage } from '@inertiajs/vue3'

/*
 * Shared Dyna chat state. Everything lives at module level so the side panel and the full /dyna page show
 * the same conversation, and it survives Inertia page changes (the layout re-mounts on every visit).
 * Returns refs (not plain values) so components stay reactive.
 */
const messages = ref([])
const conversationId = ref(null)
const conversations = ref([])
const sending = ref(false)
const error = ref('')
const loadingHistory = ref(false)
// The daily briefing: `unseen` drives the launcher dot (server-side, once per day); `signals` stay for this page session so
// opening the panel does not make the card vanish under the reader.
const briefing = ref({ unseen: false, enabled: true, greeting: '', signals: [] })
let briefingPromise = null
let controller = null

const cookie = (name) => {
  const m = document.cookie.match(new RegExp('(?:^|; )' + name + '=([^;]*)'))
  return m ? decodeURIComponent(m[1]) : ''
}

const newStep = (name) => ({ name, done: false })

// A stable id for each message so the list never mixes up edit state when messages are added or removed.
let keySeq = 0
export const messageKey = () => ++keySeq

export function useDynaChat() {
  const page = usePage()
  const streaming = computed(() => page.props.dyna?.streaming !== false)
  const canStop = computed(() => sending.value)

  const pageContext = () => {
    let route = ''
    try { route = window.route ? (window.route().current() || '') : '' } catch { route = '' }
    return { route, title: document.title.replace(/\s*[-|–].*$/, '').slice(0, 150), facts: page.props.dynaContext || {} }
  }

  const refreshHistory = async () => {
    try {
      const { data } = await axios.get(route('dyna.web.conversations'))
      conversations.value = data
    } catch { /* history is a convenience; the chat still works */ }
  }

  const handleEvent = (assistant, event, data) => {
    if (event === 'conversation') { conversationId.value = data.id; assistant.started = true }
    else if (event === 'token') assistant.content += data.text
    else if (event === 'tool_start') assistant.steps.push(newStep(data.name))
    else if (event === 'tool_end') {
      const step = [...assistant.steps].reverse().find((s) => s.name === data.name && !s.done)
      if (step) step.done = true
    } else if (event === 'action') assistant.action = { ...data, state: 'pending' }
    else if (event === 'block') assistant.blocks.push(data)
    else if (event === 'navigate') assistant.links.push(data)
    else if (event === 'done') assistant.id = data.message_id
    else if (event === 'error') { assistant.error = true; assistant.content = assistant.content || data.message; error.value = data.message }
  }

  const readStream = async (response, assistant) => {
    const reader = response.body.getReader()
    const decoder = new TextDecoder()
    let buffer = ''
    for (;;) {
      const { value, done } = await reader.read()
      if (done) break
      buffer += decoder.decode(value, { stream: true })
      let cut
      while ((cut = buffer.indexOf('\n\n')) !== -1) {
        const block = buffer.slice(0, cut)
        buffer = buffer.slice(cut + 2)
        const event = /^event: (.+)$/m.exec(block)?.[1]
        const raw = /^data: (.+)$/m.exec(block)?.[1]
        if (event && raw) handleEvent(assistant, event, JSON.parse(raw))
      }
    }
  }

  const send = async (text, { keepUser = false } = {}) => {
    const message = (text || '').trim()
    if (!message || sending.value) return
    error.value = ''
    sending.value = true

    if (!keepUser) messages.value.push({ key: messageKey(), role: 'user', content: message })
    messages.value.push({ key: messageKey(), role: 'assistant', content: '', steps: [], links: [], action: null, blocks: [], streaming: true, error: false, stopped: false, feedback: null, id: null })
    const live = messages.value[messages.value.length - 1] // the reactive proxy, so every mutation re-renders
    const body = { conversation_id: conversationId.value, message, page_context: pageContext() }
    controller = new AbortController()

    try {
      if (streaming.value) {
        const response = await fetch(route('dyna.web.stream'), {
          method: 'POST',
          signal: controller.signal,
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream', 'X-XSRF-TOKEN': cookie('XSRF-TOKEN'), 'X-Requested-With': 'XMLHttpRequest' },
          body: JSON.stringify(body),
        })
        if (response.status === 429 || response.status === 403 || response.status === 422) {
          const data = await response.json().catch(() => ({}))
          throw new Error(data.message || 'Dyna could not take that question.')
        }
        // A validation failure or a redirect comes back as JSON/HTML, not as a stream: do not read that as an empty answer.
        if (!response.ok || !response.body || !(response.headers.get('content-type') || '').includes('text/event-stream')) throw new Error('stream-unavailable')
        await readStream(response, live)
      } else {
        const { data } = await axios.post(route('dyna.web.chat'), body, { signal: controller.signal })
        conversationId.value = data.conversation_id
        live.content = data.answer
      }
    } catch (e) {
      if (controller.signal.aborted) {
        live.stopped = true
      } else if (live.started) {
        // The answer was already underway when the connection dropped: asking again would store the question twice.
        live.error = true
        live.content = live.content || 'The connection dropped before Dyna finished. Try asking again.'
        error.value = live.content
      } else if (e.message === 'stream-unavailable' || e instanceof TypeError) {
        // Streaming did not get through (proxy buffering, old browser): fall back to a one-shot answer.
        try {
          const { data } = await axios.post(route('dyna.web.chat'), body)
          conversationId.value = data.conversation_id
          live.content = data.answer
        } catch (err) {
          live.error = true
          live.content = err.response?.data?.message || "Dyna couldn't answer right now. Please try again."
          error.value = live.content
        }
      } else {
        live.error = true
        live.content = e.response?.data?.message || e.message || "Dyna couldn't answer right now. Please try again."
        error.value = live.content
      }
    } finally {
      live.streaming = false
      live.steps.forEach((s) => { s.done = true })
      sending.value = false
      controller = null
      refreshHistory()
    }
  }

  const stop = () => { controller?.abort() }

  const regenerate = () => {
    if (sending.value) return
    const lastUser = [...messages.value].reverse().find((m) => m.role === 'user')
    if (!lastUser) return
    // Drop the last answer, keep the question, ask again.
    while (messages.value.length && messages.value[messages.value.length - 1].role === 'assistant') messages.value.pop()
    send(lastUser.content, { keepUser: true })
  }

  const editAndResend = (index, text) => {
    if (sending.value) return
    messages.value.splice(index)
    send(text)
  }

  const newChat = () => {
    if (sending.value) stop()
    messages.value = []
    conversationId.value = null
    error.value = ''
  }

  const openConversation = async (id) => {
    if (sending.value) stop()
    loadingHistory.value = true
    try {
      const { data } = await axios.get(route('dyna.web.conversations.show', id))
      conversationId.value = data.id
      messages.value = data.messages.map((m) => ({
        key: messageKey(), id: m.id, role: m.role, content: m.content, steps: (m.steps || []).map((name) => ({ name, done: true })),
        links: [], action: null, blocks: m.blocks || [], streaming: false, error: false, stopped: false, feedback: null,
      }))
    } finally {
      loadingHistory.value = false
    }
  }

  const renameConversation = async (id, title) => {
    await axios.patch(route('dyna.web.conversations.rename', id), { title })
    await refreshHistory()
  }

  const deleteConversation = async (id) => {
    await axios.delete(route('dyna.web.conversations.destroy', id))
    if (conversationId.value === id) newChat()
    await refreshHistory()
  }

  const rate = async (message, rating) => {
    if (!message.id) return
    message.feedback = message.feedback === rating ? null : rating
    if (message.feedback) await axios.post(route('dyna.web.feedback', message.id), { rating })
  }

  const confirmAction = async (message, via = 'tap') => {
    const action = message.action
    if (!action || action.state !== 'pending') return
    action.state = 'working'
    try {
      const { data } = await axios.post(route('dyna.web.actions.confirm', action.pending_action_id), { via })
      action.state = data.status === 'confirmed' ? 'done' : data.status === 'failed' ? 'failed' : data.status
      action.result = data.result || null
      action.error = data.error || null
    } catch (e) {
      action.state = 'pending'
      action.error = e.response?.data?.message || 'That could not be confirmed. Please try again.'
    }
  }

  const cancelAction = async (message) => {
    const action = message.action
    if (!action || action.state !== 'pending') return
    action.state = 'working'
    try {
      await axios.post(route('dyna.web.actions.cancel', action.pending_action_id))
      action.state = 'cancelled'
    } catch {
      action.state = 'pending'
    }
  }

  // Loaded once per page load; every caller gets the same promise, so "mark seen" can wait for it.
  const loadBriefing = () => (briefingPromise ||= (async () => {
    try {
      const { data } = await axios.get(route('dyna.web.briefing'))
      briefing.value = { unseen: data.visible, enabled: data.enabled !== false, greeting: data.greeting, signals: data.signals || [] }
    } catch { /* a briefing is a nicety; the assistant works without it */ }
  })())

  const markBriefingSeen = async () => {
    if (!briefing.value.unseen) return
    briefing.value.unseen = false
    try { await axios.post(route('dyna.web.briefing.seen')) } catch { /* it will simply show once more */ }
  }

  const turnOffBriefing = async () => {
    briefing.value = { unseen: false, enabled: false, greeting: '', signals: [] }
    try { await axios.patch(route('dyna.web.preferences'), { briefing_enabled: false }) } catch { /* ignore */ }
  }

  const turnOnBriefing = async () => {
    try {
      await axios.patch(route('dyna.web.preferences'), { briefing_enabled: true })
      briefingPromise = null
      await loadBriefing()
    } catch { /* ignore */ }
  }

  const open = (url) => router.visit(url)

  return {
    messages, conversationId, conversations, sending, error, loadingHistory, canStop, streaming, briefing,
    send, stop, regenerate, editAndResend, newChat, openConversation, renameConversation, deleteConversation,
    refreshHistory, rate, confirmAction, cancelAction, open, loadBriefing, markBriefingSeen, turnOffBriefing, turnOnBriefing,
  }
}
