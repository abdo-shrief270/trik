<script setup lang="ts">
import { RULE_LIMITS, ruleBody, ruleErrors, ruleForm, type ChannelAccount, type CommentRule } from '../utils/social'

/** S11's end panel: a comment rule: when a comment matches, and what Trik answers with. */
const props = defineProps<{ rule: CommentRule | null; accounts: ChannelAccount[]; mayEdit: boolean }>()
const emit = defineEmits<{ close: []; saved: [CommentRule]; deleted: [string]; dirty: [boolean] }>()
const { t, locale } = useI18n()
const confirm = useConfirm()
const when = useWhen()
const { busy, run } = useSettingsAction()
const form = reactive(ruleForm(props.rule))
const original = ref(JSON.stringify(form))
const dirty = computed(() => JSON.stringify(form) !== original.value)
watch(dirty, (v) => emit('dirty', v))
const tried = ref(false)
const errors = computed(() => (tried.value ? ruleErrors(form) : {}))
const accountOptions = computed(() => [{ value: '', label: t('settingsUi.social.everyAccount') }, ...props.accounts.filter((a) => a.kind !== 'webchat' && (a.status === 'active' || a.id === form.account)).map((a) => ({ value: a.id!, label: `${a.username ? `@${a.username}` : a.name} · ${a.kind === 'instagram' ? 'Instagram' : 'Messenger'}` }))])

async function save() {
  tried.value = true
  if (Object.keys(ruleErrors(form)).length) {
    await nextTick()
    return void focusFirstInvalid()
  }
  await run('save', async () => {
    const all = ruleBody(form)
    const body = props.rule ? onlyChanges(ruleBody(ruleForm(props.rule)), all) : all // the row's switch may have been used since: only what was changed here
    const res = props.rule?.id
      ? await call(useApi().PATCH('/channels/comment-rules/{rule}', { params: { ...inWorkspace(), path: { rule: props.rule.id } }, body }))
      : await call(useApi().POST('/channels/comment-rules', { params: inWorkspace(), body: all }))
    original.value = JSON.stringify(form)
    emit('dirty', false)
    emit('saved', res.data)
  }, t('settingsUi.social.ruleSaved'), (e) => (e instanceof ApiError && e.code === 'comment-rule-limit' ? t('settingsUi.social.ruleLimit', { n: formatNumber(RULE_LIMITS.rules, locale.value) }) : e instanceof ApiError && e.status === 422 ? t('settingsUi.social.ruleInvalid') : undefined))
}
async function remove() {
  const id = props.rule?.id
  if (!id || !(await confirm({ title: t('settingsUi.social.deleteRule', { name: props.rule?.name ?? '' }), body: t('settingsUi.social.deleteRuleBody'), confirmLabel: t('settingsUi.delete'), tone: 'danger' }))) return
  if (await run('delete', () => call(useApi().DELETE('/channels/comment-rules/{rule}', { params: { ...inWorkspace(), path: { rule: id } } })), t('settingsUi.social.ruleDeleted'))) emit('deleted', id)
}
</script>

<template>
  <UiEndPanel :title="rule?.name ?? t('settingsUi.social.newRule')" :subtitle="rule?.updated_at ? t('settingsUi.changedOn', { date: when(rule.updated_at) }) : t('settingsUi.social.rule')" @close="emit('close')">
    <fieldset class="contents" :disabled="!mayEdit">
      <SettingsCard :title="t('settingsUi.social.when')" :level="3" padded>
        <div class="flex flex-col gap-3">
          <UiInput v-model="form.name" dir="auto" :label="t('settingsUi.social.ruleName')" :maxlength="RULE_LIMITS.name" :error="errors.name ? t(`forms.${errors.name}`) : undefined" />
          <UiSelect v-model="form.account" :label="t('settingsUi.social.account')" :options="accountOptions" />
          <SettingsWords v-model="form.keywords" :label="t('settingsUi.social.keywords')" :hint="t('settingsUi.social.keywordsHint')" :max="RULE_LIMITS.keywords" :max-length="RULE_LIMITS.keyword" :disabled="!mayEdit" />
          <SettingsWords v-model="form.posts" dir="ltr" :label="t('settingsUi.social.posts')" :hint="t('settingsUi.social.postsHint')" :max="RULE_LIMITS.posts" :max-length="100" :pattern="/^[0-9_]{1,100}$/" :disabled="!mayEdit" />
        </div>
      </SettingsCard>
      <SettingsCard :title="t('settingsUi.social.then')" :level="3" padded>
        <div class="flex flex-col gap-3">
          <UiTextarea v-model="form.privateReply" dir="auto" :rows="3" :maxlength="RULE_LIMITS.privateReply" :label="t('settingsUi.social.private')" :hint="t('settingsUi.social.privateHint')" :error="errors.reply ? t('settingsUi.social.replyNeeded') : undefined" />
          <div>
            <p class="mb-1.5 text-caption font-medium">{{ t('settingsUi.social.public') }}</p>
            <div v-for="(_, i) in form.publicReplies" :key="i" class="mb-2 flex items-start gap-1">
              <UiInput v-model="form.publicReplies[i]!" class="min-w-0 flex-1" dir="auto" :maxlength="RULE_LIMITS.publicReply" :label="t('settingsUi.social.variant', { n: formatNumber(i + 1, locale) })" hide-label />
              <UiButton v-if="mayEdit" icon="x" variant="ghost" :label="t('settingsUi.social.removeVariant', { n: formatNumber(i + 1, locale) })" @click="form.publicReplies.splice(i, 1)" />
            </div>
            <UiButton v-if="mayEdit && form.publicReplies.length < RULE_LIMITS.publicReplies" size="sm" variant="secondary" @click="form.publicReplies.push('')"><UiIcon name="plus" :size="14" />{{ t('settingsUi.social.addVariant') }}</UiButton>
            <p class="mt-1.5 text-caption text-muted">{{ t('settingsUi.social.publicHint') }}</p>
          </div>
          <UiSwitch v-model="form.active" :label="t('settingsUi.social.on')" :disabled="!mayEdit" />
        </div>
      </SettingsCard>
    </fieldset>
    <template v-if="mayEdit" #footer>
      <UiButton size="sm" :disabled="!dirty && !!rule" :loading="busy === 'save'" @click="save">{{ t('settingsUi.social.saveRule') }}</UiButton>
      <UiButton size="sm" variant="secondary" @click="emit('close')">{{ t('ui.cancel') }}</UiButton>
      <UiButton v-if="rule" class="ms-auto" size="sm" variant="danger-quiet" :loading="busy === 'delete'" @click="remove">{{ t('settingsUi.delete') }}</UiButton>
    </template>
  </UiEndPanel>
</template>
