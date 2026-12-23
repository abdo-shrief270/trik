<script setup lang="ts">
import type { SettingsColumn } from '../../utils/phoneTable'
import type MetaConnectModal from '../../components/MetaConnectModal.vue'
import { moveRule, RULE_LIMITS, type ChannelAccount, type CommentRule } from '../../utils/social'

/** S11: the connected Facebook Pages and Instagram accounts, and the rules that answer comments by themselves. */
const { t, locale } = useI18n()
const session = useSessionStore()
const { can } = usePermissions()
const { enabled } = useFeatures()
const confirm = useConfirm()
const when = useWhen()
const { busy, run } = useSettingsAction()
useHead({ title: () => `${t('settingsNav.social')} · ${t('brand.name')}` })
const mayManage = computed(() => can('channels.accounts.manage'))
const mayRules = computed(() => can('channels.comments.rules'))
const connect = useTemplateRef<InstanceType<typeof MetaConnectModal>>('connect')

const { data: all, status, error, refresh } = useAsyncData(() => `channel-accounts:${session.workspaceId}`, async () => (await call(useApi().GET('/channels/accounts', { params: inWorkspace() }))).data, { default: () => [] as ChannelAccount[], watch: [() => session.workspaceId] })
const accounts = computed(() => all.value.filter((a) => a.kind !== 'webchat'))
const { data: rules, status: rulesStatus, error: rulesError, refresh: refreshRules } = useAsyncData(() => `comment-rules:${session.workspaceId}:${can('channels.comments.view')}`, async () => (can('channels.comments.view') ? (await call(useApi().GET('/channels/comment-rules', { params: inWorkspace() }))).data : []), { default: () => [] as CommentRule[] })

const channel = (a: ChannelAccount) => (a.kind === 'instagram' ? 'Instagram' : 'Messenger')
const pageName = (a: ChannelAccount) => (a.kind === 'messenger' ? a.name : accounts.value.find((x) => x.kind === 'messenger' && x.external_id === a.page_id)?.name) ?? '—'
async function disconnect(a: ChannelAccount) {
  if (!(await confirm({ title: t('settingsUi.social.disconnectTitle', { name: a.name ?? '' }), body: t('settingsUi.social.disconnectBody'), confirmLabel: t('settingsUi.disconnect'), tone: 'danger' }))) return
  if (await run(a.id!, () => call(useApi().DELETE('/channels/accounts/{account}', { params: { ...inWorkspace(), path: { account: a.id! } } })), t('settingsUi.social.disconnected'))) await refresh()
}
const accountColumns = computed<SettingsColumn[]>(() => [
  { id: 'account', label: t('settingsUi.social.account'), primary: true },
  { id: 'channel', phone: 'chip', label: t('settingsUi.social.channel') },
  { id: 'page', label: t('settingsUi.social.facebookPage') },
  { id: 'status', phone: 'chip', label: t('settingsUi.status') },
  { id: 'since', label: t('settingsUi.social.since'), class: 'whitespace-nowrap' },
  ...(mayManage.value ? [{ id: 'actions', label: t('settingsUi.actions'), hideLabel: true, align: 'end' as const, class: 'w-px whitespace-nowrap' }] : []),
])

// ---- rules
const { item: rule, panel, dirty, open } = useDirtyPanel<CommentRule>()
const accountOf = (r: CommentRule) => { const a = accounts.value.find((x) => x.id === r.account_id); return a ? (a.username ? `@${a.username}` : a.name) : t('settingsUi.social.allAccounts') }
const ruleColumns = computed<SettingsColumn[]>(() => [
  { id: 'rule', label: t('settingsUi.social.rule'), primary: true },
  { id: 'account', label: t('settingsUi.social.applies') },
  { id: 'keywords', phone: 'foot', label: t('settingsUi.social.has') },
  { id: 'private', phoneLabel: true, label: t('settingsUi.social.privateHead') },
  { id: 'public', phoneLabel: true, label: t('settingsUi.social.public') },
  { id: 'on', phone: 'end', label: t('settingsUi.social.onHead') },
  ...(mayRules.value && rules.value.length > 1 ? [{ id: 'order', phone: 'foot' as const, label: t('settingsUi.social.order'), hideLabel: true, align: 'end' as const, class: 'w-px whitespace-nowrap' }] : []),
])
async function toggle(r: CommentRule, active: boolean) {
  await run(`on-${r.id}`, async () => {
    const res = await call(useApi().PATCH('/channels/comment-rules/{rule}', { params: { ...inWorkspace(), path: { rule: r.id! } }, body: { active } }))
    rules.value = rules.value.map((x) => (x.id === r.id ? res.data : x))
  }, t('settingsUi.saved'))
}
async function move(r: CommentRule, by: -1 | 1) {
  const { order, changed } = moveRule(rules.value, r.id!, by)
  if (!changed.length) return
  const before = rules.value
  rules.value = order
  if (!(await run('order', () => Promise.all(changed.map((c) => call(useApi().PATCH('/channels/comment-rules/{rule}', { params: { ...inWorkspace(), path: { rule: c.id } }, body: { position: c.position } }))))))) {
    rules.value = before
    await refreshRules()
  }
}
async function saved(r: CommentRule) {
  await open(r, true)
  await refreshRules()
}
async function deleted() {
  await open(undefined, true)
  await refreshRules()
}
</script>

<template>
  <SettingsFrame v-model:aside-open="panel" :subtitle="t('settingsUi.social.sub')" wide panel :feature="['instagram', 'messenger']" permission="channels.accounts.view" :aside-label="t('settingsUi.social.rule')">
    <template v-if="mayManage" #actions><UiButton variant="secondary" data-connect-page @click="connect?.start()"><UiIcon name="plus" :size="16" />{{ t('settingsUi.social.connect') }}</UiButton></template>

    <SettingsCard :title="t('settingsUi.social.accounts')" :description="t('settingsUi.social.accountsSub')">
      <SettingsTable :caption="t('settingsUi.social.accounts')" :columns="accountColumns" :rows="accounts" :stack-below="700" :loading="status === 'pending' && !accounts.length" :skeleton-rows="2" :error="!!error">
        <template #cell-account="{ row }"><span class="block font-medium"><bdi>{{ row.name }}</bdi></span><span class="block text-caption font-normal text-muted" :dir="row.username ? 'ltr' : undefined">{{ row.username ? `@${row.username}` : t('settingsUi.social.pageWord') }}</span></template>
        <template #cell-channel="{ row }"><UiChip :tone="row.kind === 'instagram' ? 'info' : 'mute'">{{ channel(row) }}</UiChip></template>
        <template #cell-page="{ row }"><bdi>{{ pageName(row) }}</bdi></template>
        <template #cell-status="{ row }"><UiChip :tone="row.status === 'active' ? 'ok' : 'mute'">{{ t(`settingsUi.social.state.${row.status}`) }}</UiChip></template>
        <template #cell-since="{ row }">{{ row.status === 'active' ? when(row.connected_at) || '—' : t('settingsUi.social.ended', { date: when(row.disconnected_at) }) }}</template>
        <template #cell-actions="{ row }">
          <UiButton v-if="row.status === 'active'" icon="x" size="sm" variant="ghost" :label="`${t('settingsUi.disconnect')}: ${row.name}`" :loading="busy === row.id" @click="disconnect(row)" />
          <UiButton v-else size="sm" variant="secondary" @click="connect?.start()">{{ t('settingsUi.social.again') }}</UiButton>
        </template>
        <template #empty><UiEmptyState compact icon="users" :title="t('settingsUi.social.none')" :body="t('settingsUi.social.noneBody')"><UiButton v-if="mayManage" size="sm" @click="connect?.start()">{{ t('settingsUi.social.connect') }}</UiButton></UiEmptyState></template>
        <template #error><UiErrorState compact :message="t('errors.generic')" @retry="refresh()" /></template>
      </SettingsTable>
    </SettingsCard>

    <SettingsCard v-if="can('channels.comments.view')" :title="t('settingsUi.social.replies')" :description="t('settingsUi.social.repliesSub')">
      <template v-if="mayRules && rules.length < RULE_LIMITS.rules" #actions><UiButton size="sm" variant="secondary" data-new-rule @click="open(null)"><UiIcon name="plus" :size="14" />{{ t('settingsUi.social.newRule') }}</UiButton></template>
      <SettingsTable :caption="t('settingsUi.social.replies')" :columns="ruleColumns" :rows="rules" :stack-below="760" clickable :current="rule?.id" :loading="rulesStatus === 'pending' && !rules.length" :skeleton-rows="2" :error="!!rulesError" @row-click="open($event)">
        <template #cell-rule="{ row }"><button type="button" class="relative block text-start font-medium hit-44 hover:text-indigo" data-rule @click="open(row)"><bdi>{{ row.name }}</bdi></button><span class="block text-caption font-normal text-muted">{{ row.post_ids?.length ? t('settingsUi.social.nPosts', { n: formatNumber(row.post_ids.length, locale) }, row.post_ids.length) : t('settingsUi.social.everyPost') }}</span></template>
        <template #cell-account="{ row }"><bdi>{{ accountOf(row) }}</bdi></template>
        <template #cell-keywords="{ row }">
          <span v-if="row.keywords?.length" class="inline-flex flex-wrap gap-1"><UiChip v-for="k in row.keywords.slice(0, 3)" :key="k"><bdi>{{ k }}</bdi></UiChip><span v-if="row.keywords.length > 3" class="text-caption text-muted" dir="ltr">+{{ formatNumber(row.keywords.length - 3, locale) }}</span></span>
          <span v-else class="text-muted">{{ t('settingsUi.social.anyComment') }}</span>
        </template>
        <template #cell-private="{ row }"><UiChip v-if="row.private_reply" tone="ok">{{ t('settingsUi.social.sends') }}</UiChip><span v-else class="text-muted">{{ t('settingsUi.none') }}</span></template>
        <template #cell-public="{ row }"><span v-if="row.public_replies?.length">{{ t('settingsUi.social.variants', { n: formatNumber(row.public_replies.length, locale) }, row.public_replies.length) }}</span><span v-else class="text-muted">{{ t('settingsUi.none') }}</span></template>
        <template #cell-on="{ row }"><UiSwitch :model-value="!!row.active" :label="t('settingsUi.social.onOne', { name: row.name ?? '' })" hide-label :disabled="!mayRules" :loading="busy === `on-${row.id}`" @update:model-value="toggle(row, $event)" /></template>
        <template #cell-order="{ row, index }">
          <span class="inline-flex">
            <UiButton icon="chevronUp" size="sm" variant="ghost" :disabled="index === 0 || busy === 'order'" :label="t('settingsUi.social.up', { name: row.name ?? '' })" @click="move(row, -1)" />
            <UiButton icon="chevronDown" size="sm" variant="ghost" :disabled="index === rules.length - 1 || busy === 'order'" :label="t('settingsUi.social.down', { name: row.name ?? '' })" @click="move(row, 1)" />
          </span>
        </template>
        <template #empty><UiEmptyState compact :title="t('settingsUi.social.noRules')" :body="t('settingsUi.social.noRulesBody')" /></template>
        <template #error><UiErrorState compact :message="t('errors.generic')" @retry="refreshRules()" /></template>
      </SettingsTable>
      <template v-if="rules.length" #footer>{{ t('settingsUi.social.rulesFoot', { n: formatNumber(rules.length, locale), max: formatNumber(RULE_LIMITS.rules, locale) }) }}</template>
    </SettingsCard>

    <MetaConnectModal ref="connect" :instagram="enabled('instagram')" :messenger="enabled('messenger')" @connected="refresh()" />
    <template v-if="rule !== undefined" #aside>
      <CommentRulePanel :key="rule?.id ?? 'new'" :rule="rule" :accounts="accounts" :may-edit="mayRules" @close="open(undefined)" @saved="saved" @deleted="deleted" @dirty="dirty = $event" />
    </template>
  </SettingsFrame>
</template>
