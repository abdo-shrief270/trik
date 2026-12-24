<script setup lang="ts">
import type { components } from '~/types/api'
import { OWN_APP_ERRORS, checkOwnApp, cleanOwnApp, emptyOwnApp, needsAccount, needsPin, ownAppFields, ownAppMode, ownAppOptional, tokenDaysLeft, type OwnAppField } from '../utils/ownMetaApp'
import { limitReached, numberName, type NumberLimit, type WaNumber } from '../utils/whatsappSetup'

/**
 * The seller's own Meta app for a number (feature `own_meta_app`), in one dialog: paste the details, Trik checks them
 * with Meta, then what is left before messages arrive. `target`: null closed, 'new' a number that isn't connected yet, or
 * a connected number's id. The verify token is kept in this component's memory only, and dropped when the dialog closes.
 */
const target = defineModel<string | null>({ required: true })
const props = defineProps<{ numbers: readonly WaNumber[]; limit?: NumberLimit | null }>()
/** `refresh`: read the numbers again (after a change, and while waiting for the first message). */
const emit = defineEmits<{ refresh: [] }>()
const { t, te, locale } = useI18n()
const toast = useToast()

type Setup = components['schemas']['WhatsAppNumberSetup']
const open = computed({ get: () => target.value !== null, set: (v) => { if (!v && !busy.value) target.value = null } })
const phase = ref<'form' | 'status'>('form')
const saved = ref<WaNumber | null>(null)
const verifyToken = ref<string | null>(null)
const busy = ref(false)
const formId = useId()
const form = reactive(emptyOwnApp())
const errors = reactive<Partial<Record<OwnAppField, string>>>({})
const problem = ref<{ code: string; missing?: string } | null>(null)
const askPin = ref(false)
const askAccount = ref(false)

const number = computed(() => {
  const id = saved.value?.id ?? (target.value === 'new' ? null : target.value)
  return id ? (props.numbers.find((n) => n.id === id) ?? saved.value) : null
})
const own = computed(() => number.value?.own_app ?? null)
// what the form is for, as it was when the dialog opened: saving must not turn "add" into "change" under the fields
const mode = ref(ownAppMode(null))
const fields = computed(() => ownAppFields(mode.value, number.value?.provider, askPin.value, askAccount.value))
const full = computed(() => mode.value === 'new' && limitReached(props.limit))

function start(to: 'form' | 'status') {
  Object.assign(form, emptyOwnApp())
  for (const k of Object.keys(errors)) errors[k as OwnAppField] = undefined
  problem.value = null
  askPin.value = askAccount.value = false
  mode.value = ownAppMode(number.value)
  phase.value = to
}
watch(target, () => {
  saved.value = null
  verifyToken.value = null
  start(own.value ? 'status' : 'form')
}, { immediate: true })

function show(e: unknown) {
  const p = e instanceof ApiError ? e.problem : null
  for (const f of fields.value) errors[f] = e instanceof ApiError && (e.field(f) ?? e.field(`credentials.${f}`)) ? t('whatsapp.ownApp.format') : undefined
  if (!p || (p.status === 422 && p.errors)) return void (p || toast.error(t('errors.generic')))
  if (!(p.code in OWN_APP_ERRORS)) return toast.error(t(problemMessageKey(p)))
  if (needsPin(p.code)) askPin.value = true
  if (needsAccount(p.code)) askAccount.value = true
  const missing = p.extra?.missing
  problem.value = { code: p.code, missing: Array.isArray(missing) ? missing.join(', ') : undefined }
  const about = OWN_APP_ERRORS[p.code]
  const field = about === 'external_id' && !fields.value.includes(about) && askAccount.value ? 'waba_id' : about
  if (field) errors[field] = t('whatsapp.ownApp.check')
  void nextTick(() => document.getElementById(formId)?.querySelector('[data-problem]')?.scrollIntoView?.({ block: 'nearest' })) // a phone's submit button is far below it
}

function done(data: Setup) {
  saved.value = data
  verifyToken.value = data.verify_token ?? null
  Object.assign(form, emptyOwnApp())
  phase.value = 'status'
  emit('refresh')
}

async function save() {
  if (busy.value) return
  problem.value = null
  const clean = cleanOwnApp(form, toWesternDigits)
  const wrong = checkOwnApp(clean, fields.value, mode.value)
  for (const f of fields.value) errors[f] = wrong[f] ? t(wrong[f] === 'required' ? 'forms.required' : 'whatsapp.ownApp.format') : undefined
  if (Object.keys(wrong).length) return
  if (mode.value === 'change' && !fields.value.some((f) => clean[f])) return void (phase.value = 'status')
  busy.value = true
  try {
    const { external_id, waba_id, ...credentials } = clean
    const { data } = mode.value === 'new'
      ? await call(useApi().POST('/whatsapp/numbers', { params: inWorkspace(), body: { provider: 'meta_cloud', external_id, waba_id, credentials: { ...credentials, pin: credentials.pin || null } } }))
      : await call(useApi().PUT('/whatsapp/numbers/{number}/own-app', { params: { ...inWorkspace(), path: { number: number.value!.id! } }, body: Object.fromEntries(Object.entries(clean).filter(([, v]) => v)) }))
    toast.success(t(mode.value === 'new' ? 'whatsapp.connected' : 'whatsapp.ownApp.saved'))
    done(data)
  } catch (e) {
    show(e)
  } finally {
    busy.value = false
  }
}

async function renew() {
  if (busy.value || !number.value?.id) return
  busy.value = true
  try {
    done((await call(useApi().POST('/whatsapp/numbers/{number}/own-app/callback', { params: { ...inWorkspace(), path: { number: number.value.id } } }))).data)
  } catch (e) {
    toast.error(t(e instanceof ApiError && e.code in OWN_APP_ERRORS ? `whatsapp.ownApp.errors.${e.code}.title` : e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
  } finally {
    busy.value = false
  }
}

// ---- the first message: said by the live channel, and asked for while the dialog waits
const receiving = computed(() => own.value?.state === 'receiving')
const waiting = computed(() => open.value && phase.value === 'status' && !!own.value && !receiving.value)
let timer: ReturnType<typeof setInterval> | undefined
watch(waiting, (on) => {
  clearInterval(timer)
  if (on && import.meta.client) timer = setInterval(() => document.visibilityState === 'visible' && emit('refresh'), 5000)
}, { immediate: true })
onBeforeUnmount(() => clearInterval(timer))
onRealtime((e) => (e.type === 'whatsapp.number_receiving' || e.type === 'resync') && open.value && emit('refresh'))

const confirmed = computed(() => own.value?.callback === 'automatic' || !!own.value?.callback_confirmed_at || receiving.value)
const daysLeft = computed(() => tokenDaysLeft(own.value?.token_expires_at))
const title = computed(() => (phase.value === 'status' && number.value ? t('whatsapp.ownApp.titleOf', { number: numberName(number.value) }) : t(`whatsapp.ownApp.titles.${mode.value}`)))
const hint = (f: OwnAppField) => (ownAppOptional(mode.value, f) ? t('whatsapp.ownApp.keep') : te(`whatsapp.ownApp.where.${f}`) ? t(`whatsapp.ownApp.where.${f}`) : undefined)
const SECRET: readonly OwnAppField[] = ['app_secret', 'access_token', 'pin']
</script>

<template>
  <UiModal v-model="open" :title="title" :dismissible="!busy">
    <form v-if="phase === 'form'" :id="formId" class="flex flex-col gap-4" novalidate data-own-app="form" @submit.prevent="save">
      <p class="text-body text-muted">
        {{ t(`whatsapp.ownApp.intro.${mode}`) }}
        <a :href="helpUrl('own-meta-app', locale)" target="_blank" rel="noopener" class="font-semibold text-indigo hover:underline">{{ t('whatsapp.ownApp.guide') }}<span class="sr-only">{{ t('ui.newTab') }}</span></a>
      </p>
      <UiAlert v-if="problem" tone="danger" live="assertive" :title="t(`whatsapp.ownApp.errors.${problem.code}.title`)" :data-problem="problem.code">
        {{ t(`whatsapp.ownApp.errors.${problem.code}.fix`, { missing: problem.missing ?? '' }) }}
      </UiAlert>
      <UiAlert v-if="full" tone="warning" :title="t('whatsapp.ownApp.full')">{{ t('whatsapp.list.limitFull') }}</UiAlert>
      <UiInput
        v-for="f in fields" :key="f" v-model="form[f]" :dir="SECRET.includes(f) ? undefined : 'ltr'" autocomplete="off" :data-field="f"
        :type="SECRET.includes(f) ? 'password' : 'text'" :inputmode="f === 'app_secret' || f === 'access_token' ? 'text' : 'numeric'"
        :label="t(`whatsapp.ownApp.fields.${f}`)" :hint="hint(f)" :error="errors[f]" :required="!ownAppOptional(mode, f)"
      />
      <p class="text-caption text-muted">{{ t('whatsapp.ownApp.promise') }}</p>
    </form>

    <div v-else-if="own" class="flex flex-col gap-4" data-own-app="status" :data-state="own.state">
      <ul class="flex flex-col gap-3">
        <li class="flex items-start gap-2.5"><UiIcon name="checkCircle" :size="16" class="mt-0.5 shrink-0 text-success" /><span><span class="block font-semibold">{{ t('whatsapp.ownApp.steps.details') }}</span><span class="block text-caption text-muted">{{ t('whatsapp.ownApp.appId') }} <bdi dir="ltr">{{ own.app_id }}</bdi></span></span></li>
        <li class="flex items-start gap-2.5">
          <UiIcon :name="confirmed ? 'checkCircle' : 'alert'" :size="16" class="mt-0.5 shrink-0" :class="confirmed ? 'text-success' : 'text-warning'" />
          <span class="min-w-0"><span class="block font-semibold">{{ t(confirmed ? 'whatsapp.ownApp.steps.address' : 'whatsapp.ownApp.steps.addressTodo') }}</span><span v-if="!confirmed" class="block text-caption text-muted">{{ t('whatsapp.ownApp.manual.why') }}</span></span>
        </li>
        <li class="flex items-start gap-2.5" role="status">
          <UiIcon v-if="receiving" name="checkCircle" :size="16" class="mt-0.5 shrink-0 text-success" /><UiSpinner v-else :size="16" class="mt-0.5 shrink-0 text-indigo" />
          <span><span class="block font-semibold" :class="receiving ? 'text-success' : ''" :data-webhook="receiving ? 'verified' : 'waiting'">{{ t(receiving ? 'whatsapp.ownApp.steps.receiving' : 'whatsapp.ownApp.steps.waiting') }}</span><span v-if="!receiving" class="block text-caption text-muted">{{ t('whatsapp.ownApp.steps.waitingHint') }}</span></span>
        </li>
      </ul>
      <section v-if="!receiving && (own.callback === 'manual' || verifyToken)" class="flex flex-col gap-3 border-t border-line pt-4">
        <h3 class="font-semibold">{{ t(own.callback === 'manual' ? 'whatsapp.ownApp.manual.title' : 'whatsapp.ownApp.manual.ifNothing') }}</h3>
        <ol class="list-decimal space-y-1 ps-5 text-body">
          <li v-for="n in 3" :key="n">{{ t(`whatsapp.ownApp.manual.${n}`) }}</li>
        </ol>
        <WaCopyField :label="t('whatsapp.ownApp.callbackUrl')" :value="own.callback_url" />
        <WaCopyField v-if="verifyToken" :label="t('whatsapp.ownApp.verifyToken')" :value="verifyToken" secret />
        <p class="text-caption text-muted">{{ t(verifyToken ? 'whatsapp.ownApp.manual.once' : 'whatsapp.ownApp.manual.hidden') }}</p>
      </section>
      <UiAlert v-if="daysLeft !== null" :tone="daysLeft < 14 ? 'warning' : 'info'" :title="t('whatsapp.ownApp.tokenEnds', { date: formatDate(own.token_expires_at!, locale) })">{{ t('whatsapp.ownApp.tokenEndsBody') }}</UiAlert>
    </div>

    <template #footer>
      <template v-if="phase === 'form'">
        <UiButton variant="ghost" :disabled="busy" @click="own ? start('status') : (target = null)">{{ t('ui.cancel') }}</UiButton>
        <UiButton type="submit" :form="formId" :loading="busy" :disabled="full">{{ t(mode === 'change' ? 'whatsapp.ownApp.save' : 'whatsapp.ownApp.connect') }}</UiButton>
      </template>
      <template v-else>
        <UiButton variant="ghost" :disabled="busy" data-own-app-change @click="start('form')">{{ t('whatsapp.ownApp.change') }}</UiButton>
        <UiButton v-if="!receiving && !verifyToken" variant="secondary" :loading="busy" data-own-app-renew @click="renew">{{ t('whatsapp.ownApp.renew') }}</UiButton>
        <UiButton @click="target = null">{{ t('whatsapp.done') }}</UiButton>
      </template>
    </template>
  </UiModal>
</template>
