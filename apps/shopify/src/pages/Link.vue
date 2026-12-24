<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue'
import { api, ApiError } from '../api'
import { number, t, type Word } from '../i18n'
import PageTop from '../parts/PageTop.vue'
import Step from '../parts/Step.vue'
import WhatsAppExample from '../parts/WhatsAppExample.vue'

/**
 * The first opening from the App Store or an install link: this shop has no Trik workspace yet. Trik opens in a new tab
 * (its session never enters this frame), the person agrees there and types the digits it shows back here.
 */
defineProps<{ shop: string }>()
const emit = defineEmits<{ linked: [] }>()

const url = ref('')
const opened = ref(false)
const digits = ref('')
const problem = ref<Word | null>(null)
const busy = ref(false)
let timer: ReturnType<typeof setTimeout> | undefined

/** The address is ready before the click, so the browser never takes the new tab for a pop-up; renewed before it ends. */
async function prepare() {
  clearTimeout(timer)
  try {
    const link = await api.startLink()
    url.value = link.url
    timer = setTimeout(() => { if (!opened.value) void prepare() }, Math.max(60_000, Date.parse(link.expires_at) - Date.now() - 300_000))
  } catch (e) {
    if (e instanceof ApiError && e.code === 'already-linked') emit('linked')
    else timer = setTimeout(prepare, 15_000)
  }
}

const WHY: Record<string, Word> = { 'wrong-digits': 'linkWrong', 'link-not-found': 'linkExpired', 'store-connected-elsewhere': 'linkElsewhere', 'not-allowed': 'linkNotAllowed', 'rate-limited': 'tooMany' }
async function finish() {
  problem.value = null
  busy.value = true
  try {
    await api.finishLink(digits.value.replace(/\D/g, ''))
    shopify.toast.show(t('linked'))
    emit('linked')
  } catch (e) {
    const code = e instanceof ApiError ? e.code : ''
    problem.value = WHY[code] ?? 'retry'
    if (code === 'link-not-found' || code === 'not-allowed') {
      opened.value = false
      digits.value = ''
      void prepare()
    }
  } finally {
    busy.value = false
  }
}
onMounted(prepare)
onBeforeUnmount(() => clearTimeout(timer))
</script>

<template>
  <s-page :heading="t('welcome')">
    <PageTop :text="t('welcomeSub')" />
    <s-section :heading="t('getStarted')">
      <s-text slot="supplemental">{{ t('done', { n: number(0) }) }}</s-text>
      <Step :n="1" :title="t('linkTitle')" :text="t('linkSub')" :done="false">
        <s-button :variant="opened ? 'secondary' : 'primary'" :href="url" target="_blank" :disabled="!url" @click="opened = true">{{ t('linkOpen') }}</s-button>
      </Step>
      <s-banner v-if="problem && !opened" tone="warning">{{ t(problem) }}</s-banner>
      <s-grid v-if="opened" gridTemplateColumns="1fr auto" gap="base" alignItems="start">
        <s-text-field :label="t('linkDigits')" :details="t('linkDigitsHelp')" autocomplete="one-time-code" maxLength="6" :error="problem ? t(problem) : ''" :value="digits" @input="digits = ($event.currentTarget as HTMLInputElement).value" />
        <s-box paddingBlockStart="large"><s-button variant="primary" :loading="busy" :disabled="digits.replace(/\D/g, '').length !== 6" @click="finish">{{ t('linkFinish') }}</s-button></s-box>
      </s-grid>
      <s-divider />
      <Step :n="2" :title="t('stepNumber')" :text="t('stepNumberSub')" :done="false" />
      <s-divider />
      <Step :n="3" :title="t('stepMessage')" :text="t('stepMessageSub')" :done="false" />
      <s-divider />
      <Step :n="4" :title="t('stepTest')" :text="t('stepTestSub')" :done="false" />
    </s-section>
    <s-section slot="aside" :heading="t('customerSees')"><WhatsAppExample :shop="shop" /></s-section>
  </s-page>
</template>
