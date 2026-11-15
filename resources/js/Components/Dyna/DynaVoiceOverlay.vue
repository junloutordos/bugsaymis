<script setup>
import { computed, ref } from 'vue'
import { usePage } from '@inertiajs/vue3'
import axios from 'axios'
import { ChatBubbleLeftEllipsisIcon, MicrophoneIcon, StopIcon, XMarkIcon, SpeakerWaveIcon } from '@heroicons/vue/24/outline'
import { useDynaVoice } from '@/Composables/useDynaVoice'
import { useDynaChat } from '@/Composables/useDynaChat'
import DynaOrb from './DynaOrb.vue'
import DynaActionCard from './DynaActionCard.vue'

const emit = defineEmits(['close'])
const voice = useDynaVoice()
const chat = useDynaChat()
const { state, shown, micLevel, outLevel, muted, captionsOn, liveCaption, label, error } = voice

const pending = computed(() => [...chat.messages.value].reverse().find((m) => m.action && ['pending', 'working'].includes(m.action.state)))
const confirm = async (m) => { await chat.confirmAction(m, 'tap'); voice.resolveAction() }
const cancel = async (m) => { await chat.cancelAction(m); voice.resolveAction() }
const end = () => { voice.stop(); emit('close') }
const toText = () => { voice.stop(); emit('close') }

// Each person can pick the voice they like; it applies from the next voice session.
const dyna = computed(() => usePage().props.dyna || {})
const voiceId = ref(dyna.value.voice_id)
const voiceSaved = ref(false)
const changeVoice = async () => {
  voiceSaved.value = false
  try {
    await axios.patch(route('dyna.web.preferences'), { voice_id: voiceId.value })
    voiceSaved.value = true
  } catch { voiceId.value = dyna.value.voice_id }
}

const btn = 'inline-flex h-11 w-11 items-center justify-center rounded-full border border-slate-200 bg-white text-slate-600 hover:bg-slate-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 disabled:opacity-40'
</script>

<template>
  <div class="absolute inset-0 z-10 flex flex-col bg-white" role="region" aria-label="Voice conversation with Dyna">
    <div class="flex flex-1 flex-col items-center justify-center gap-5 overflow-y-auto px-6 py-6">
      <DynaOrb :state="shown" :mic-level="micLevel" :out-level="outLevel" />

      <p class="text-sm font-medium text-slate-700" role="status" aria-live="polite">{{ label }}</p>

      <p v-if="captionsOn && liveCaption.text" :class="['max-w-sm text-center text-sm', liveCaption.role === 'user' ? 'text-slate-500' : 'text-slate-900']">
        {{ liveCaption.text }}
      </p>

      <div v-if="dyna.voices" class="flex flex-col items-center gap-1">
        <label for="dyna-voice" class="text-xs font-medium text-slate-500">Voice</label>
        <select id="dyna-voice" v-model="voiceId" class="max-w-[16rem] rounded-lg border border-slate-200 bg-white px-2.5 py-1.5 text-xs text-slate-700 focus:outline-none focus:ring-2 focus:ring-indigo-500" @change="changeVoice">
          <option v-for="(label, id) in dyna.voices" :key="id" :value="id">{{ label }}</option>
        </select>
        <p v-if="voiceSaved" class="text-xs text-slate-500" role="status">Saved. You will hear it the next time you start a voice chat.</p>
      </div>

      <p v-if="state === 'error'" class="max-w-sm text-center text-sm text-red-600" role="alert">{{ error }}</p>

      <div v-if="pending" class="w-full max-w-sm">
        <DynaActionCard :action="pending.action" @confirm="confirm(pending)" @cancel="cancel(pending)" />
        <p class="mt-1.5 text-center text-xs text-slate-500">Tap Confirm on the card. Saying yes is not enough.</p>
      </div>
    </div>

    <div class="flex items-center justify-center gap-3 border-t border-slate-100 px-4 py-4">
      <button type="button" :class="[btn, muted ? 'border-slate-900 bg-slate-900 text-white hover:bg-slate-800' : '']" :aria-pressed="muted" :aria-label="muted ? 'Unmute microphone' : 'Mute microphone'" :disabled="state === 'error'" @click="voice.toggleMute()">
        <MicrophoneIcon class="h-5 w-5" />
      </button>
      <button type="button" :class="btn" aria-label="Stop speaking" :disabled="state !== 'speaking'" @click="voice.interrupt()"><StopIcon class="h-5 w-5" /></button>
      <button type="button" :class="[btn, captionsOn ? 'text-indigo-600' : '']" :aria-pressed="captionsOn" aria-label="Show captions" @click="captionsOn = !captionsOn"><SpeakerWaveIcon class="h-5 w-5" /></button>
      <button type="button" :class="btn" aria-label="Switch to text" @click="toText"><ChatBubbleLeftEllipsisIcon class="h-5 w-5" /></button>
      <button type="button" class="inline-flex h-11 w-11 items-center justify-center rounded-full bg-red-600 text-white hover:bg-red-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-red-500 focus-visible:ring-offset-2" aria-label="End voice" @click="end"><XMarkIcon class="h-5 w-5" /></button>
    </div>
  </div>
</template>
