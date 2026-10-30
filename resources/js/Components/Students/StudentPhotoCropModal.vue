<script setup>
// Square-crop photo uploader. Sends the crop as a base64 JSON body (Cloudflare blocks multipart).
import { ref, computed, nextTick, watch } from 'vue'
import axios from 'axios'
import AppModal from '@/Components/AppModal.vue'
import AppButton from '@/Components/AppButton.vue'

const props = defineProps({
  show: Boolean,
  studentId: { type: Number, default: null },
})
const emit = defineEmits(['close', 'uploaded'])

const FRAME = 240        // fixed crop square size in px
const CONTAINER_H = 320  // crop container height in px

const previewSrc = ref(null)
const cropImg = ref(null)
const containerRef = ref(null)
const uploading = ref(false)
const error = ref(null)

const imgScale = ref(1)   // user zoom multiplier (1 = just covers frame)
const minScale = ref(1)
const panX = ref(0)
const panY = ref(0)
const containerW = ref(400)
const isDragging = ref(false)
const dragStart = ref({ x: 0, y: 0, px: 0, py: 0 })

watch(() => props.show, (v) => {
  if (!v) return
  previewSrc.value = null
  error.value = null
  imgScale.value = 1
  panX.value = 0
  panY.value = 0
})

const effectiveScale = computed(() => minScale.value * imgScale.value)
const imgDispW = computed(() => cropImg.value ? Math.round(cropImg.value.naturalWidth * effectiveScale.value) : 0)
const imgDispH = computed(() => {
  if (!cropImg.value || !imgDispW.value) return 0
  const { naturalWidth, naturalHeight } = cropImg.value
  return naturalWidth > 0 ? Math.round(imgDispW.value * naturalHeight / naturalWidth) : 0
})
const imgLeft = computed(() => Math.round(containerW.value / 2 + panX.value - imgDispW.value / 2))
const imgTop = computed(() => Math.round(CONTAINER_H / 2 + panY.value - imgDispH.value / 2))
const frameLeft = computed(() => Math.round((containerW.value - FRAME) / 2))
const frameTop = computed(() => Math.round((CONTAINER_H - FRAME) / 2))
const maxPanX = computed(() => Math.max(0, (imgDispW.value - FRAME) / 2))
const maxPanY = computed(() => Math.max(0, (imgDispH.value - FRAME) / 2))

const clampPan = () => {
  panX.value = Math.max(-maxPanX.value, Math.min(maxPanX.value, panX.value))
  panY.value = Math.max(-maxPanY.value, Math.min(maxPanY.value, panY.value))
}

const onFileSelect = (e) => {
  const file = e.target.files[0]
  if (!file) return
  const reader = new FileReader()
  reader.onload = (ev) => { previewSrc.value = ev.target.result }
  reader.readAsDataURL(file)
}

const onImgLoad = () => {
  nextTick(() => {
    const container = containerRef.value
    const img = cropImg.value
    if (!container || !img) return
    containerW.value = container.clientWidth
    minScale.value = Math.max(FRAME / img.naturalWidth, FRAME / img.naturalHeight)
    imgScale.value = 1
    panX.value = 0
    panY.value = 0
  })
}

const onPan = (e) => {
  if (!isDragging.value) return
  if (e.cancelable) e.preventDefault()
  const clientX = e.touches?.[0]?.clientX ?? e.clientX
  const clientY = e.touches?.[0]?.clientY ?? e.clientY
  panX.value = Math.max(-maxPanX.value, Math.min(maxPanX.value, dragStart.value.px + clientX - dragStart.value.x))
  panY.value = Math.max(-maxPanY.value, Math.min(maxPanY.value, dragStart.value.py + clientY - dragStart.value.y))
}

const endPan = () => {
  isDragging.value = false
  window.removeEventListener('mousemove', onPan)
  window.removeEventListener('mouseup', endPan)
  window.removeEventListener('touchmove', onPan)
  window.removeEventListener('touchend', endPan)
}

const startPan = (e) => {
  isDragging.value = true
  const clientX = e.touches?.[0]?.clientX ?? e.clientX
  const clientY = e.touches?.[0]?.clientY ?? e.clientY
  dragStart.value = { x: clientX, y: clientY, px: panX.value, py: panY.value }
  window.addEventListener('mousemove', onPan)
  window.addEventListener('mouseup', endPan)
  window.addEventListener('touchmove', onPan, { passive: false })
  window.addEventListener('touchend', endPan)
}

const confirmCrop = async () => {
  if (!cropImg.value || !previewSrc.value || !props.studentId) return
  uploading.value = true
  error.value = null
  try {
    const img = cropImg.value
    const eff = effectiveScale.value
    const natCX = img.naturalWidth / 2 - panX.value / eff
    const natCY = img.naturalHeight / 2 - panY.value / eff
    const natSize = FRAME / eff
    const canvas = document.createElement('canvas')
    canvas.width = 400
    canvas.height = 400
    canvas.getContext('2d').drawImage(img, natCX - natSize / 2, natCY - natSize / 2, natSize, natSize, 0, 0, 400, 400)
    const dataUrl = canvas.toDataURL('image/jpeg', 0.85)

    const { data } = await axios.post(route('students.photo.update', { id: props.studentId }), { photo_base64: dataUrl })
    emit('uploaded', data.img)
    emit('close')
  } catch {
    error.value = 'Failed to upload photo. Please try again.'
  } finally {
    uploading.value = false
  }
}
</script>

<template>
  <AppModal :show="show" title="Update Photo" size="sm" @close="emit('close')">
    <div v-if="!previewSrc" class="flex flex-col items-center gap-4 py-6">
      <div class="w-16 h-16 bg-slate-100 rounded-full flex items-center justify-center">
        <svg xmlns="http://www.w3.org/2000/svg" class="h-7 w-7 text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z" /></svg>
      </div>
      <label class="cursor-pointer">
        <span class="inline-flex items-center gap-2 bg-indigo-600 hover:bg-indigo-700 text-white px-4 py-2 rounded-lg text-sm font-medium transition-colors shadow-sm">Choose Photo</span>
        <input type="file" accept="image/*" @change="onFileSelect" class="sr-only" />
      </label>
      <p class="text-xs text-slate-500 text-center">JPG, PNG, or WebP.</p>
    </div>

    <div v-else>
      <div
        ref="containerRef"
        class="relative overflow-hidden rounded-lg bg-slate-900 select-none"
        :class="isDragging ? 'cursor-grabbing' : 'cursor-grab'"
        :style="{ height: CONTAINER_H + 'px' }"
        @mousedown.prevent="startPan"
        @touchstart.prevent="startPan"
      >
        <img
          ref="cropImg"
          :src="previewSrc"
          @load="onImgLoad"
          class="absolute pointer-events-none"
          :style="{ width: imgDispW + 'px', maxWidth: 'none', left: imgLeft + 'px', top: imgTop + 'px' }"
          alt=""
        />
        <div
          class="absolute pointer-events-none"
          :style="{
            top: frameTop + 'px', left: frameLeft + 'px', width: FRAME + 'px', height: FRAME + 'px',
            boxShadow: '0 0 0 9999px rgba(0,0,0,0.55)', border: '2px solid rgba(255,255,255,0.75)',
          }"
        ></div>
      </div>

      <div class="mt-3 flex items-center gap-3 px-1">
        <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 shrink-0 text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
          <circle cx="11" cy="11" r="6"/><path stroke-linecap="round" d="M21 21l-4.35-4.35"/>
        </svg>
        <input type="range" v-model.number="imgScale" :min="1" :max="3" step="0.001" @input="clampPan" class="w-full h-1.5 accent-indigo-600 cursor-pointer" />
        <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5 shrink-0 text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
          <circle cx="11" cy="11" r="6"/><path stroke-linecap="round" d="M21 21l-4.35-4.35M11 8v6M8 11h6"/>
        </svg>
      </div>
      <p class="text-xs text-slate-500 mt-1.5 text-center">Drag to reposition · slider to zoom</p>
      <div v-if="error" class="mt-2 text-xs text-danger-600 text-center">{{ error }}</div>
    </div>

    <template #footer>
      <div class="flex w-full items-center justify-between gap-2">
        <AppButton v-if="previewSrc" variant="secondary" @click="previewSrc = null">Change Image</AppButton>
        <div v-else></div>
        <div class="flex gap-2">
          <AppButton variant="secondary" @click="emit('close')">Cancel</AppButton>
          <AppButton v-if="previewSrc" :loading="uploading" @click="confirmCrop">Upload Photo</AppButton>
        </div>
      </div>
    </template>
  </AppModal>
</template>
