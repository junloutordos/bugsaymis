<script setup>
import { watch, onBeforeUnmount } from 'vue'
import { useEditor, EditorContent } from '@tiptap/vue-3'
import StarterKit from '@tiptap/starter-kit'
import TextAlign from '@tiptap/extension-text-align'
import { toEditorHtml } from '@/Utils/alpRichText'

// Formatted-text field for ALP controlled forms. Deliberately small: the form
// layout is fixed by the QMS, so authors can emphasise and structure text but
// not restyle it (no fonts, sizes, colours, headings or tables).
const props = defineProps({
  modelValue: { type: String, default: '' },
  disabled: Boolean,
  placeholder: { type: String, default: '' },
  invalid: Boolean,
  compact: Boolean,
})
const emit = defineEmits(['update:modelValue'])

const editor = useEditor({
  content: toEditorHtml(props.modelValue),
  editable: !props.disabled,
  extensions: [
    StarterKit.configure({
      heading: false, blockquote: false, codeBlock: false, code: false, strike: false,
      horizontalRule: false, link: false,
    }),
    TextAlign.configure({ types: ['paragraph'], alignments: ['left', 'justify'] }),
  ],
  editorProps: { attributes: { class: 'alp-rich-content', spellcheck: 'true', 'data-placeholder': props.placeholder } },
  onUpdate({ editor }) {
    emit('update:modelValue', editor.isEmpty ? '' : editor.getHTML())
  },
})

watch(() => props.modelValue, (val) => {
  const html = toEditorHtml(val)
  if (editor.value && !editor.value.isFocused && editor.value.getHTML() !== html) {
    editor.value.commands.setContent(html, false)
  }
})
watch(() => props.disabled, (val) => editor.value?.setEditable(!val))
onBeforeUnmount(() => editor.value?.destroy())

const buttons = [
  { key: 'bold', label: 'B', title: 'Bold', cls: 'font-bold', run: (e) => e.chain().focus().toggleBold().run(), active: (e) => e.isActive('bold') },
  { key: 'italic', label: 'I', title: 'Italic', cls: 'italic', run: (e) => e.chain().focus().toggleItalic().run(), active: (e) => e.isActive('italic') },
  { key: 'underline', label: 'U', title: 'Underline', cls: 'underline', run: (e) => e.chain().focus().toggleUnderline().run(), active: (e) => e.isActive('underline') },
  { key: 'bullet', label: '• List', title: 'Bulleted list', run: (e) => e.chain().focus().toggleBulletList().run(), active: (e) => e.isActive('bulletList'), gap: true },
  { key: 'ordered', label: '1. List', title: 'Numbered list', run: (e) => e.chain().focus().toggleOrderedList().run(), active: (e) => e.isActive('orderedList') },
  { key: 'left', label: 'Left', title: 'Align left', run: (e) => e.chain().focus().setTextAlign('left').run(), active: (e) => e.isActive({ textAlign: 'left' }), gap: true },
  { key: 'justify', label: 'Justify', title: 'Justify', run: (e) => e.chain().focus().setTextAlign('justify').run(), active: (e) => e.isActive({ textAlign: 'justify' }) },
  { key: 'clear', label: 'Clear', title: 'Clear formatting', run: (e) => e.chain().focus().unsetAllMarks().clearNodes().run(), active: () => false, gap: true },
]
</script>

<template>
  <div
    :class="[
      'theme-light overflow-hidden rounded-lg border bg-white transition-colors focus-within:border-indigo-500 focus-within:ring-2 focus-within:ring-indigo-500/25',
      invalid ? 'border-red-400' : 'border-slate-200 hover:border-slate-300',
      disabled ? 'bg-slate-50' : '',
    ]"
  >
    <div v-if="editor && !disabled" class="flex flex-wrap items-center gap-0.5 border-b border-slate-200 bg-slate-50 px-1.5 py-1" role="toolbar" aria-label="Text formatting">
      <template v-for="btn in buttons" :key="btn.key">
        <span v-if="btn.gap" class="mx-1 h-4 w-px bg-slate-200" aria-hidden="true" />
        <button
          type="button"
          :title="btn.title"
          :aria-label="btn.title"
          :aria-pressed="btn.active(editor)"
          :class="['rounded px-2 py-1 text-xs text-slate-600 transition-colors hover:bg-slate-200', btn.cls, btn.active(editor) ? 'bg-indigo-100 text-indigo-700' : '']"
          @mousedown.prevent
          @click="btn.run(editor)"
        >{{ btn.label }}</button>
      </template>
    </div>
    <EditorContent :editor="editor" :class="compact ? 'alp-rich-compact' : ''" />
  </div>
</template>

<style>
.alp-rich-content { min-height: 7rem; padding: 0.5rem 0.75rem; font-size: 0.875rem; line-height: 1.5; color: #0f172a; outline: none; }
.alp-rich-compact .alp-rich-content { min-height: 3.5rem; }
.alp-rich-content p { margin: 0 0 0.6em; }
.alp-rich-content p:last-child { margin-bottom: 0; }
.alp-rich-content ul, .alp-rich-content ol { margin: 0 0 0.6em; padding-left: 1.4rem; }
.alp-rich-content ul { list-style: disc; }
.alp-rich-content ol { list-style: decimal; }
.alp-rich-content li > p { margin: 0; }
.alp-rich-content p.is-editor-empty:first-child::before {
  content: attr(data-placeholder); float: left; height: 0; pointer-events: none; color: #94a3b8;
}
</style>
