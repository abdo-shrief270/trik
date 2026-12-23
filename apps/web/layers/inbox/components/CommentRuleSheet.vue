<script setup lang="ts">
import { RULE_LIMITS, accountChannel, emptyRuleForm, ruleToForm, validateRule, type ChannelAccount, type CommentRule, type RuleErrors, type RuleField, type RuleForm } from '../utils/comments'

/**
 * "New rule" / "Edit rule": a dialog from `md`, a bottom sheet on a phone. A rule has a name, the words that trigger
 * it (none: every comment), the posts it listens on (none: every post), and what it sends: a private message, up to
 * five public replies (one is picked per comment), or both.
 *
 * `save` sends the form and resolves to null when it is saved, or to what was refused: errors per field and/or one
 * message. `accounts` is empty for someone who cannot list them: the rule's account then stays as it is.
 */
const props = defineProps<{
  rule: CommentRule | null
  accounts: ChannelAccount[]
  /** The open comment's post, offered as "add this post". */
  post: string | null
  save: (form: RuleForm) => Promise<{ fields?: RuleErrors; message?: string } | null>
}>()
const open = defineModel<boolean>({ default: false })
const { t, locale } = useI18n()

const form = ref<RuleForm>(emptyRuleForm())
const errors = ref<RuleErrors>({})
const message = ref<string | null>(null)
const saving = ref(false)
const root = ref<HTMLElement | null>(null)
watch(open, (on) => {
  if (!on) return
  form.value = props.rule ? ruleToForm(props.rule) : emptyRuleForm()
  errors.value = {}
  message.value = null
})

const accountOptions = computed(() => [
  { value: '', label: t('comments.rule.allAccounts') },
  ...props.accounts.map((a) => ({ value: a.id ?? '', label: `${a.name ?? a.username ?? ''} · ${t(`comments.channel.${accountChannel(a.kind) ?? 'facebook'}`)}` })),
])
const n = (x: number) => formatNumber(x, locale.value)
const LIMIT: Record<RuleField, { tooLong?: number; tooMany?: number }> = {
  name: { tooLong: RULE_LIMITS.name }, keywords: { tooLong: RULE_LIMITS.keyword, tooMany: RULE_LIMITS.keywords }, posts: { tooMany: RULE_LIMITS.posts },
  privateReply: { tooLong: RULE_LIMITS.reply }, publicReplies: { tooLong: RULE_LIMITS.reply, tooMany: RULE_LIMITS.replies },
}
function errorOf(field: RuleField): string | undefined {
  const kind = errors.value[field]
  if (!kind) return undefined
  const max = kind === 'tooLong' ? LIMIT[field].tooLong : kind === 'tooMany' ? LIMIT[field].tooMany : undefined
  return t(`comments.rule.errors.${kind === 'invalid' && field === 'posts' ? 'postIds' : kind}`, { max: max === undefined ? '' : n(max) })
}
const hasPost = computed(() => !!props.post && form.value.posts.split(/[,،;؛\n]/).some((p) => p.trim() === props.post))
function addPost() {
  if (!props.post || hasPost.value) return
  form.value.posts = [form.value.posts.trim(), props.post].filter(Boolean).join('\n')
}

async function submit() {
  if (saving.value) return
  message.value = null
  errors.value = validateRule(form.value)
  if (Object.keys(errors.value).length) {
    message.value = t('comments.rule.fix')
    await nextTick()
    focusFirstInvalid(root.value ?? undefined)
    return
  }
  saving.value = true
  try {
    const refused = await props.save(form.value)
    if (!refused) {
      open.value = false
      return
    }
    errors.value = refused.fields ?? {}
    message.value = refused.message ?? t('comments.rule.fix')
    await nextTick()
    focusFirstInvalid(root.value ?? undefined)
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <UiSheet v-model="open" desktop="modal" :title="t(rule ? 'comments.rule.editTitle' : 'comments.rule.newTitle')" :dismissible="!saving">
    <form id="comment-rule-form" ref="root" class="flex flex-col gap-3.5" novalidate @submit.prevent="submit">
      <UiAlert v-if="message" tone="danger" live="assertive">{{ message }}</UiAlert>
      <UiInput v-model="form.name" :label="t('comments.rule.name')" :placeholder="t('comments.rule.namePlaceholder')" :maxlength="RULE_LIMITS.name" :error="errorOf('name')" required />
      <UiSelect v-if="accounts.length" v-model="form.account" :label="t('comments.rule.account')" :options="accountOptions" />
      <UiInput v-model="form.keywords" dir="auto" :label="t('comments.rule.keywords')" :placeholder="t('comments.rule.keywordsPlaceholder')" :hint="t('comments.rule.keywordsHint')" :error="errorOf('keywords')" />
      <div>
        <UiTextarea v-model="form.posts" dir="ltr" :rows="2" :label="t('comments.rule.posts')" :hint="t('comments.rule.postsHint')" :error="errorOf('posts')" />
        <UiButton v-if="post && !hasPost" class="mt-1.5" size="sm" variant="secondary" @click="addPost"><UiIcon name="plus" :size="14" />{{ t('comments.rule.addPost') }}</UiButton>
      </div>
      <UiTextarea v-model="form.privateReply" dir="auto" :rows="3" :maxlength="RULE_LIMITS.reply" :label="t('comments.rule.private')" :hint="t('comments.rule.privateHint')" :error="errorOf('privateReply')" />
      <fieldset class="flex flex-col gap-2">
        <legend class="mb-1 text-body font-medium">{{ t('comments.rule.public') }}</legend>
        <p class="text-caption text-muted">{{ t('comments.rule.publicHint') }}</p>
        <div v-for="(_, i) in form.publicReplies" :key="i" class="flex items-start gap-1.5">
          <UiTextarea v-model="form.publicReplies[i]" class="min-w-0 flex-1" dir="auto" :rows="2" hide-label :maxlength="RULE_LIMITS.reply" :label="t('comments.rule.publicN', { n: n(i + 1) })" :error="i === 0 ? errorOf('publicReplies') : undefined" />
          <UiButton v-if="form.publicReplies.length > 1" icon="trash" :label="t('comments.rule.removeReply', { n: n(i + 1) })" variant="ghost" size="sm" @click="form.publicReplies.splice(i, 1)" />
        </div>
        <UiButton v-if="form.publicReplies.length < RULE_LIMITS.replies" class="self-start" size="sm" variant="secondary" @click="form.publicReplies.push('')"><UiIcon name="plus" :size="14" />{{ t('comments.rule.addReply') }}</UiButton>
      </fieldset>
      <UiCheckbox v-model="form.active" :label="t('comments.rule.active')" :description="t('comments.rule.activeHint')" />
    </form>
    <template #footer>
      <UiButton variant="secondary" :disabled="saving" @click="open = false">{{ t('ui.cancel') }}</UiButton>
      <UiButton type="submit" form="comment-rule-form" :loading="saving" data-save-rule>{{ t(rule ? 'comments.rule.save' : 'comments.rule.create') }}</UiButton>
    </template>
  </UiSheet>
</template>
