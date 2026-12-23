<script setup lang="ts">
import { plainName } from '../utils/bidi'
import { fileReady, fileSize, fileWaiting, type MediaFile } from '../utils/attachments'

/**
 * The file a message carries. A photo or sticker shows in the bubble once it is near the screen; anything else is a
 * row that opens it. The link is asked for only then (it lives five minutes) and a file that is still being scanned,
 * or was stopped, says so in words. A photo is read as a blob, so no new image origin is allowed by the page.
 */
const props = defineProps<{ file: MediaFile }>()
const { t, locale } = useI18n()
const toast = useToast()
const file = ref<MediaFile>(props.file)
watch(() => props.file, (f) => {
  file.value = f
  // the refresh of the chat says the scan is over: the photo of a bubble already on screen shows now
  if (near.value) void showPicture()
})

const picture = computed(() => file.value.kind === 'image' || file.value.kind === 'sticker')
const src = ref<string | null>(null)
const opening = ref(false)
const root = ref<HTMLElement | null>(null)
let alive = true
const near = useInView(root, { once: true })

async function link() {
  return (await call(useApi().GET('/media/{media}/url', { params: { ...inWorkspace(), path: { media: file.value.id! } } }))).data.url
}
let fetching = false
async function showPicture() {
  if (!picture.value || src.value || fetching || !fileReady(file.value)) return
  fetching = true
  try {
    const res = await fetch(await link(), { credentials: 'omit' })
    if (!res.ok) return
    const blob = await res.blob()
    if (alive && blob.type.startsWith('image/')) src.value = URL.createObjectURL(blob)
  } catch {
    // the row with "Open" stays
  } finally {
    fetching = false
  }
}
/** The tab is opened inside the click (a later one would be blocked), then sent to the short-lived link. */
async function openFile() {
  if (opening.value) return
  opening.value = true
  const tab = window.open('about:blank', '_blank')
  if (tab) tab.opener = null
  try {
    const url = safeUrl(await link())
    if (!url) throw new Error('unsafe link')
    if (tab) tab.location.href = url
    else window.location.assign(url)
  } catch {
    tab?.close()
    toast.error(t('inbox.file.failed'))
  } finally {
    opening.value = false
  }
}

// a file still being scanned: ask again a few times, slower each time
let timer: ReturnType<typeof setTimeout> | undefined
function again(tries = 0) {
  if (!alive || tries > 5 || !file.value.id || !fileWaiting(file.value)) return
  timer = setTimeout(async () => {
    try {
      file.value = (await call(useApi().GET('/media/{media}', { params: { ...inWorkspace(), path: { media: file.value.id! } } }))).data
    } catch { /* the next refresh of the chat brings it */ }
    if (fileReady(file.value)) void showPicture()
    else again(tries + 1)
  }, 3_000 * 2 ** tries)
}
watch(near, (v) => {
  if (!v) return
  void showPicture()
  again()
}, { immediate: true })
onBeforeUnmount(() => {
  alive = false
  clearTimeout(timer)
  if (src.value) URL.revokeObjectURL(src.value)
})
const kind = computed(() => t(`inbox.kind.${file.value.kind}`))
const size = computed(() => fileSize(file.value.size, (n) => formatNumber(n, locale.value)))
</script>

<template>
  <div ref="root" class="mb-1" data-attachment>
    <button v-if="src" type="button" class="block overflow-hidden rounded-control" :aria-label="`${kind}: ${t('inbox.file.open')}`" @click="openFile">
      <img :src="src" alt="" class="max-h-64 max-w-full object-contain" :class="file.kind === 'sticker' ? 'size-32' : ''">
    </button>
    <div v-else class="flex min-h-11 items-center gap-2.5 rounded-control border border-line bg-surface px-2.5 py-1.5">
      <UiIcon :name="file.kind === 'audio' ? 'megaphone' : file.kind === 'document' ? 'note' : 'clip'" :size="16" class="shrink-0 text-muted" />
      <span class="min-w-0 flex-1">
        <bdi class="block truncate font-medium">{{ file.kind === 'document' ? plainName(file.filename) || kind : kind }}</bdi>
        <span class="block text-caption text-muted">{{ fileReady(file) ? size : t(`inbox.file.status.${file.status}`) }}</span>
      </span>
      <UiButton v-if="fileReady(file)" size="sm" variant="secondary" :loading="opening" @click="openFile">{{ t(file.kind === 'document' ? 'inbox.file.download' : 'inbox.file.open') }}</UiButton>
    </div>
  </div>
</template>
