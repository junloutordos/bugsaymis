<script setup>
import { computed, nextTick, ref } from 'vue'
import { MagnifyingGlassIcon, PencilIcon, TrashIcon } from '@heroicons/vue/24/outline'
import { confirmThen } from '@/Composables/useConfirm'
import { useDynaChat } from '@/Composables/useDynaChat'

const emit = defineEmits(['picked'])
const chat = useDynaChat()
const { conversations, conversationId } = chat

const q = ref('')
const renaming = ref(null)
const draft = ref('')
const renameInput = ref(null)

const day = (iso) => {
  const d = new Date(iso)
  const start = new Date(); start.setHours(0, 0, 0, 0)
  const diff = Math.floor((start - new Date(d.getFullYear(), d.getMonth(), d.getDate())) / 86400000)
  return diff <= 0 ? 'Today' : diff === 1 ? 'Yesterday' : diff <= 7 ? 'Previous 7 days' : 'Older'
}
const groups = computed(() => {
  const term = q.value.trim().toLowerCase()
  const order = ['Today', 'Yesterday', 'Previous 7 days', 'Older']
  const map = {}
  for (const c of conversations.value) {
    if (term && !(c.title || 'New chat').toLowerCase().includes(term)) continue
    ;(map[day(c.updated_at)] ||= []).push(c)
  }
  return order.filter((g) => map[g]).map((g) => ({ label: g, items: map[g] }))
})

const pick = async (c) => { await chat.openConversation(c.id); emit('picked') }
const startRename = (c) => { renaming.value = c.id; draft.value = c.title || ''; nextTick(() => renameInput.value?.[0]?.focus?.()) }
const saveRename = async (c) => {
  const title = draft.value.trim()
  renaming.value = null
  if (title && title !== c.title) await chat.renameConversation(c.id, title)
}
const remove = (c) => confirmThen(
  { title: 'Delete this chat?', text: `"${c.title || 'New chat'}" will be removed from your history. This cannot be undone.`, confirmText: 'Delete', destructive: true },
  () => chat.deleteConversation(c.id),
)
</script>

<template>
  <div class="flex min-h-0 flex-1 flex-col">
    <div class="relative px-3 pb-2">
      <MagnifyingGlassIcon class="pointer-events-none absolute left-6 top-2.5 h-4 w-4 text-slate-400" aria-hidden="true" />
      <input v-model="q" type="search" placeholder="Search chats" aria-label="Search chats" class="w-full rounded-lg border border-slate-200 bg-white py-2 pl-9 pr-3 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
    </div>
    <div class="min-h-0 flex-1 overflow-y-auto px-2 pb-3">
      <p v-if="!groups.length" class="px-3 py-6 text-center text-sm text-slate-400">{{ q ? 'No chats match.' : 'Your chats will appear here.' }}</p>
      <section v-for="g in groups" :key="g.label" class="mb-3">
        <h3 class="px-3 pb-1 pt-2 text-xs font-semibold uppercase tracking-wide text-slate-500">{{ g.label }}</h3>
        <ul>
          <li v-for="c in g.items" :key="c.id" class="group relative">
            <input v-if="renaming === c.id" ref="renameInput" v-model="draft" maxlength="120" class="w-full rounded-lg border border-indigo-300 px-3 py-1.5 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" aria-label="Chat title" @keydown.enter.prevent="saveRename(c)" @keydown.esc="renaming = null" @blur="saveRename(c)" />
            <template v-else>
              <button type="button" :class="['w-full truncate rounded-lg px-3 py-3 pr-20 text-left text-sm sm:py-2 sm:pr-16 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500', c.id === conversationId ? 'bg-indigo-50 font-medium text-indigo-800' : 'text-slate-700 hover:bg-slate-100']" @click="pick(c)">{{ c.title || 'New chat' }}</button>
              <span class="absolute right-1 top-1/2 flex -translate-y-1/2 gap-0.5 sm:opacity-0 sm:group-hover:opacity-100 sm:group-focus-within:opacity-100">
                <button type="button" class="flex h-9 w-9 items-center justify-center rounded-md text-slate-400 hover:bg-slate-200 hover:text-slate-600 sm:h-7 sm:w-7" aria-label="Rename chat" @click="startRename(c)"><PencilIcon class="h-4 w-4" /></button>
                <button type="button" class="flex h-9 w-9 items-center justify-center rounded-md text-slate-400 hover:bg-slate-200 hover:text-red-600 sm:h-7 sm:w-7" aria-label="Delete chat" @click="remove(c)"><TrashIcon class="h-4 w-4" /></button>
              </span>
            </template>
          </li>
        </ul>
      </section>
    </div>
  </div>
</template>
