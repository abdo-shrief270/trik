<script setup lang="ts">
/**
 * The bot check of a form (#364), above its button. Usually nothing shows: Cloudflare decides in the background, and only a
 * visitor it is unsure about gets a box to tick. Without a site key on this server the component is not there at all.
 *
 *   <BotCheck ref="check" action="register" />
 *   await check.value.send((proof) => call(useApi().POST('…', { body: { …, ...proof } })))
 *
 * `send` waits for the token, sends the request with it, and gets the next one (a token is good once). It throws the
 * same ApiError as the request, or `bot-check-first` when the box is still to be ticked. When the check can't load, the page
 * says so with a way to try again, and the request goes without a token: the API decides, not this page.
 */
const props = defineProps<{ action: BotCheckAction; /** nothing is loaded before the first `send`: for a button few people press */ lazy?: boolean }>()
const { t, locale } = useI18n()
const { theme } = useTheme()
const config = useRuntimeConfig().public

const PATIENCE = 20_000
const siteKey = ref<string | null>(null)
const state = ref<'checking' | 'ask' | 'ready' | 'failed'>('checking')
const box = ref<HTMLElement | null>(null)
const group = ref<HTMLElement | null>(null)
let api: Turnstile | null = null
let widget: string | null = null
let token = ''
let run = 0
let left = false

function drop() {
  token = ''
  if (widget) api?.remove(widget)
  widget = null
}

async function start() {
  const mine = ++run
  drop()
  state.value = 'checking'
  try {
    api = await loadTurnstile()
  } catch {
    if (mine === run) state.value = 'failed'
    return
  }
  const key = siteKey.value
  if (mine !== run || !box.value || !key) return
  // what an old widget still says is not heard: each start has its own number
  const on = (fn: (v?: unknown) => unknown) => (v?: unknown) => (mine === run ? fn(v) : undefined)
  const options = {
    sitekey: key,
    action: props.action,
    language: locale.value === 'en' ? 'en' : 'ar',
    theme: theme.value,
    size: box.value.clientWidth >= 300 ? 'flexible' : 'compact',
    appearance: 'interaction-only',
    'response-field': false,
    callback: on((v) => {
      token = String(v ?? '')
      state.value = 'ready'
    }),
    'before-interactive-callback': on(() => (state.value = 'ask')),
    // ticked: a press now waits for the token instead of asking for a tick again
    'after-interactive-callback': on(() => { if (state.value === 'ask') state.value = 'checking' }),
    'expired-callback': on(() => {
      token = ''
      state.value = 'checking'
    }),
    'timeout-callback': on(() => (state.value = 'checking')),
    'unsupported-callback': on(() => (state.value = 'failed')),
    // Turnstile tries again by itself meanwhile; `true`: handled here, no error in the console
    'error-callback': on(() => {
      token = ''
      state.value = 'failed'
      return true
    }),
  }
  try {
    widget = api.render(box.value, options) ?? null
  } catch {
    widget = null // it refuses a key it can't read, by throwing
  }
  if (!widget) state.value = 'failed'
}

async function look(again = false) {
  const key = await botCheckSiteKey(config.turnstileSiteKey, again)
  if (!key || key === siteKey.value) return
  siteKey.value = key
  await nextTick()
  if (box.value) void start()
}

/** "Try again", under the message that it didn't work. */
function again() {
  if (pageIsTooOld()) window.location.reload()
  else void start()
}

const settled = () => new Promise<void>((resolve) => {
  const done = () => {
    clearTimeout(timer)
    stop()
    resolve()
  }
  const timer = setTimeout(done, PATIENCE)
  const stop = watch(state, (s) => { if (s !== 'checking') done() }, { flush: 'sync' })
})

async function proof(): Promise<BotCheckProof> {
  await look()
  if (!siteKey.value) return {}
  if (state.value === 'failed') void start()
  if (state.value === 'checking') await settled()
  if (left) throw new ApiError({ status: 0, code: 'bot-check-first' }) // they went to another page meanwhile: nothing is sent behind their back
  if (state.value === 'ask') {
    group.value?.focus()
    throw new ApiError({ status: 422, code: 'bot-check-first' })
  }
  if (state.value === 'checking') state.value = 'failed' // a silent one: say so rather than leave the button turning
  return token ? { 'cf-turnstile-response': token } : {}
}

async function send<T>(request: (proof: BotCheckProof) => Promise<T>): Promise<T> {
  const mine = await proof()
  try {
    return await request(mine)
  } catch (e) {
    // turned on after this page was opened: the check appears, and the next press carries its token
    if (e instanceof ApiError && e.code === 'bot-check-failed' && !siteKey.value) await look(true)
    throw e
  } finally {
    if (widget && token) {
      token = ''
      state.value = 'checking'
      api?.reset(widget)
    }
  }
}

onMounted(() => { if (!props.lazy) void look() })
onBeforeUnmount(() => {
  left = true
  run++
  drop()
})
watch([locale, theme], () => { if (siteKey.value) void start() })
defineExpose<BotCheckHandle>({ send })
</script>

<template>
  <div v-if="siteKey" ref="group" data-bot-check :data-state="state" role="group" tabindex="-1" :aria-label="t('botCheck.label')" class="rounded-card outline-offset-4" :class="{ 'mb-4': state === 'ask' || state === 'failed' }">
    <p role="status" class="text-caption text-muted" :class="{ 'mb-2': state === 'ask' }">{{ state === 'ask' ? t('botCheck.ask') : '' }}</p>
    <div ref="box" />
    <UiAlert v-if="state === 'failed'" tone="warning" live="polite" :title="t('botCheck.failedTitle')">
      {{ t('botCheck.failedBody') }}
      <template #action>
        <UiButton size="sm" variant="secondary" data-bot-check-again @click="again">{{ t('ui.error.retry') }}</UiButton>
        <a :href="locale === 'en' ? `${config.siteUrl}/en` : config.siteUrl" target="_blank" rel="noopener" class="relative text-indigo hit-44 hover:underline">{{ t('botCheck.write') }}</a>
      </template>
    </UiAlert>
  </div>
</template>
