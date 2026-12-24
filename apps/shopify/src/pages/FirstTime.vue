<script setup lang="ts">
import { computed, ref } from 'vue'
import { api, ApiError, type Summary } from '../api'
import { number, t } from '../i18n'
import PageTop from '../parts/PageTop.vue'
import Step from '../parts/Step.vue'
import WhatsAppExample from '../parts/WhatsAppExample.vue'

/** SH3: what is left before the first order is confirmed. Only the next step has a button. */
const props = defineProps<{ summary: Summary; shop: string }>()
const emit = defineEmits<{ changed: [] }>()

const setup = computed(() => props.summary.setup)
const done = computed(() => Object.values(setup.value).filter(Boolean).length)
const next = computed(() => (!setup.value.whatsapp ? 'whatsapp' : !setup.value.message ? 'message' : 'test'))

const phone = ref('')
const problem = ref('')
const sending = ref(false)
let key = crypto.randomUUID()
async function sendTest() {
  problem.value = ''
  sending.value = true
  try {
    await api.sendTest(phone.value.trim(), key)
    shopify.toast.show(t('testSent'))
    key = crypto.randomUUID()
    emit('changed')
  } catch (e) {
    if (e instanceof ApiError && e.status !== 0) key = crypto.randomUUID() // no answer at all: it may have gone out, so the next try is the same message
    problem.value = t(!(e instanceof ApiError) ? 'notSent' : e.status === 422 ? 'phoneInvalid' : e.status === 429 ? 'tooMany' : 'notSent')
  } finally {
    sending.value = false
  }
}
</script>

<template>
  <s-page :heading="t('welcome')">
    <PageTop :text="t('welcomeSub')" />
    <s-section :heading="t('getStarted')">
      <s-text slot="supplemental">{{ t('done', { n: number(done) }) }}</s-text>
      <Step :n="1" :title="t('stepStore')" :text="t('stepStoreDone')" done />
      <s-divider />
      <Step :n="2" :title="t('stepNumber')" :text="t('stepNumberSub')" :done="setup.whatsapp">
        <s-button v-if="next === 'whatsapp'" variant="primary" :href="summary.links.whatsapp" target="_blank">{{ t('connect') }}</s-button>
      </Step>
      <s-divider />
      <Step :n="3" :title="t('stepMessage')" :text="t('stepMessageSub')" :done="setup.message">
        <s-button v-if="next === 'message'" variant="primary" href="/confirmation">{{ t('choose') }}</s-button>
      </Step>
      <s-divider />
      <Step :n="4" :title="t('stepTest')" :text="t('stepTestSub')" :done="setup.test" />
      <s-grid v-if="next === 'test'" gridTemplateColumns="1fr auto" gap="base" alignItems="start">
        <s-text-field :label="t('yourPhone')" autocomplete="tel" :details="t('phoneHelp')" :error="problem" :value="phone" @input="phone = ($event.currentTarget as HTMLInputElement).value" />
        <s-box paddingBlockStart="large"><s-button variant="primary" :loading="sending" :disabled="!phone.trim()" @click="sendTest">{{ t('send') }}</s-button></s-box>
      </s-grid>
    </s-section>
    <s-section slot="aside" :heading="t('customerSees')"><WhatsAppExample :shop="shop" /></s-section>
  </s-page>
</template>
