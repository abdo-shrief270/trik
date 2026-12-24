<script setup lang="ts">
import { useInboxPeople } from '../../composables/useInboxPeople'
import {
  accountChannel, channelsView, commentErrorKey, filtersFromQuery, filtersToQuery, loadProblem, narrowed, postsOf, ruleBody, ruleServerErrors, shortPostId, staleAfter, waitMinutes,
  type ChannelComment, type CommentFilters, type CommentRule, type CommentStatus, type ReplyMode, type RuleForm,
} from '../../utils/comments'
import { leaveByGoingBack } from '../../utils/inbox'

/**
 * The comments inbox (W16, W16-M): comments on Facebook and Instagram posts, one open with its answers and the reply
 * box, the comment's facts and the rules in the end panel. Behind the `instagram` or `messenger` feature and
 * `channels.comments.view`. The filters and the open comment live in the address.
 */
const { t, te, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const toast = useToast()
const confirm = useConfirm()
const session = useSessionStore()
const { can, loaded: permsLoaded } = usePermissions()
const { view: featureView, optIn, pending } = useFeatures()
const { nameOf } = useInboxPeople()
const md = useBreakpoint('md')
const desk = useMediaQuery(FRAME_QUERY.desk)
const now = useMinuteClock()
useHead({ title: () => `${t('comments.title')} · ${t('brand.name')}` })

const shows = computed(() => channelsView([featureView('instagram'), featureView('messenger')]))
const ready = computed(() => permsLoaded.value && !pending.value)
const allowed = computed(() => ready.value && shows.value === 'on' && can('channels.comments.view') && !session.suspended)
const mayReply = computed(() => can('channels.comments.reply'))
const mayRules = computed(() => can('channels.comments.rules'))

const filters = computed(() => filtersFromQuery(route.query))
const selected = computed(() => (typeof route.query.c === 'string' ? route.query.c : null))
const setFilters = (patch: Partial<CommentFilters>) => void router.replace({ query: { ...filtersToQuery({ ...filters.value, ...patch }), ...(md.value && selected.value ? { c: selected.value } : {}) } })
const status = computed({ get: () => filters.value.status as string, set: (v) => setFilters({ status: v as CommentStatus }) })

const list = useCommentList(filters, { enabled: () => allowed.value, keep: () => selected.value })
const open = useComment(computed(() => (allowed.value ? selected.value : null)), (id) => list.items.value.find((c) => c.id === id), (c) => list.patchLocal(c))
const rules = useCommentRules(() => allowed.value)
const { accounts, byId: accountById } = useCommentAccounts(() => allowed.value && can('channels.accounts.view'))
const comment = computed(() => open.comment.value)
const rule = computed(() => rules.rules.value.find((r) => r.id === comment.value?.rule_id) ?? null)
const ruleNames = computed(() => Object.fromEntries(rules.rules.value.map((r) => [r.id ?? '', r.name ?? ''])))
const account = computed(() => {
  const a = accountById(comment.value?.account_id)
  return a?.username ? `@${a.username}` : a?.name ?? null
})
const author = computed(() => comment.value?.author?.name?.trim() || t('comments.unknownAuthor'))
const channelOf = (c: ChannelComment) => (c.channel === 'instagram' ? 'instagram' : 'facebook')

// ---- filters: a channel or one page, and a post seen in the loaded comments (the API lists no posts)
const sources = computed(() => [
  ...(['instagram', 'facebook'] as const).filter((c) => optIn(c === 'facebook' ? 'messenger' : 'instagram')).map((c) => ({ key: `ch:${c}`, label: t(`comments.channel.${c}`), patch: { channel: c, account: null } })),
  ...accounts.value.map((a) => ({ key: `acc:${a.id}`, label: `${a.name ?? a.username ?? ''} · ${t(`comments.channel.${accountChannel(a.kind) ?? 'facebook'}`)}`, patch: { channel: null, account: a.id ?? null } })),
])
const source = computed(() => sources.value.find((s) => (filters.value.account ? s.key === `acc:${filters.value.account}` : s.key === `ch:${filters.value.channel}`)) ?? null)
const posts = computed(() => postsOf(list.items.value, filters.value.post))
const postLabel = computed(() => {
  if (!filters.value.post) return null
  const title = posts.value.find((p) => p.id === filters.value.post)?.caption
  if (!title) return `${t('comments.filters.post')} ${shortPostId(filters.value.post)}`
  return [...title].length > 24 ? `${[...title].slice(0, 23).join('')}…` : title
})
const clearFilters = () => setFilters({ channel: null, account: null, post: null })

// ---- layout: the end panel is a column from 1200 px, a drawer or a sheet below it
const aside = ref(false)
const sideOpen = ref(false)
function close() {
  const to = { query: { ...route.query, c: undefined } }
  if (leaveByGoingBack(window.history.state?.back, router.resolve(to).fullPath)) router.back()
  else void router.replace(to)
}
watch(selected, (id) => {
  notice.value = null
  if (!md.value) void nextTick(() => document.querySelector<HTMLElement>(id ? '[data-comment-back]' : '[data-comments-title]')?.focus())
})

// ---- answering and status
const notice = ref<{ tone: 'warning' | 'danger'; text: string } | null>(null)
function explain(e: unknown): string {
  if (!(e instanceof ApiError)) return t('errors.generic')
  if (e.code === 'reply-rate-limited' && e.problem.retryAfter) return t('comments.errors.waitMinutes', { n: formatNumber(waitMinutes(e.problem.retryAfter) ?? 1, locale.value) })
  const key = commentErrorKey(e.code)
  return t(key && te(key) ? key : problemMessageKey(e.problem))
}
async function send(mode: ReplyMode, text: string): Promise<boolean> {
  notice.value = null
  const at = selected.value
  try {
    if (!(await open.reply(mode, text))) return false
    toast.success(t(mode === 'public' ? 'comments.sentPublic' : 'comments.sentPrivate'))
    void list.refresh()
    return true
  } catch (e) {
    // the notice belongs to the comment it is about: with another one open it is a toast
    if (selected.value !== at) {
      toast.error(explain(e))
      return false
    }
    notice.value = { tone: e instanceof ApiError && e.status < 500 && e.status !== 0 ? 'warning' : 'danger', text: explain(e) }
    if (e instanceof ApiError && staleAfter(e.code)) void open.load(true)
    return false
  }
}
const working = ref<'status' | 'hide' | null>(null)
async function act(kind: 'status' | 'hide', fn: () => Promise<void>, done: string) {
  if (working.value) return
  working.value = kind
  try {
    await fn()
    toast.success(t(done))
    void list.refresh()
  } catch (e) {
    toast.error(explain(e))
  } finally {
    working.value = null
  }
}
const toggleDone = () => (comment.value?.status === 'done' ? act('status', () => open.setStatus('open'), 'comments.reopenedToast') : act('status', () => open.setStatus('done'), 'comments.doneToast'))
const toggleHidden = () => act('hide', () => open.hide(!comment.value?.hidden), comment.value?.hidden ? 'comments.shownToast' : 'comments.hiddenToast')

// ---- rules
const editing = ref(false)
const edited = ref<CommentRule | null>(null)
const busyRule = ref<string | null>(null)
function editRule(r: CommentRule | null) {
  edited.value = r
  editing.value = true
}
async function saveRule(form: RuleForm) {
  try {
    // without the list of accounts the rule's own account stays as it is
    const body = ruleBody(form, !accounts.value.length)
    if (edited.value?.id) await rules.update(edited.value.id, body)
    else await rules.create(body)
    toast.success(t('comments.rules.saved'))
    return null
  } catch (e) {
    return { fields: e instanceof ApiError ? ruleServerErrors(e.problem.errors) : undefined, message: explain(e) }
  }
}
async function ruleAct(r: CommentRule, fn: (id: string) => Promise<void>, done?: string) {
  if (!r.id || busyRule.value) return
  busyRule.value = r.id
  try {
    await fn(r.id)
    if (done) toast.success(t(done))
  } catch (e) {
    toast.error(explain(e))
  } finally {
    busyRule.value = null
  }
}
async function removeRule(r: CommentRule) {
  if (await confirm({ title: t('comments.rules.deleteTitle', { name: r.name ?? '' }), body: t('comments.rules.deleteBody'), confirmLabel: t('comments.rules.deleteYes'), tone: 'danger' })) await ruleAct(r, rules.remove, 'comments.rules.deleted')
}

// ---- states
const problem = computed(() => (ready.value && !can('channels.comments.view') ? 'permission' : session.suspended ? 'suspended' : loadProblem(list.error.value?.problem, typeof navigator === 'undefined' || navigator.onLine)))
const waiting = useDelayedLoading(() => !ready.value || list.loading.value)
const tabs = computed(() => (['open', 'done', 'all'] as const).map((value) => ({ value, label: t(`comments.status.${value}`) })))

// J / K and Enter work the queue here too; E finishes the open comment, R goes to the reply box
const composer = ref<{ focus: () => boolean } | null>(null)
function move(delta: 1 | -1) {
  const links = [...document.querySelectorAll<HTMLElement>('[data-comment]')]
  let at = links.indexOf(document.activeElement as HTMLElement)
  if (at === -1) at = links.findIndex((l) => l.dataset.comment === selected.value)
  const to = links[moveIndex(at, links.length, delta)]
  if (!to) return false
  to.focus()
  to.scrollIntoView({ block: 'nearest' })
}
useShortcuts({ j: () => move(1), k: () => move(-1), r: () => composer.value?.focus() ?? false, e: () => (comment.value && mayReply.value && comment.value.status !== 'done' ? void toggleDone() : false) })
</script>

<template>
  <UiFrame v-model:side-open="sideOpen" v-model:aside-open="aside" flush :side-label="t('inbox.side.label')" :aside-label="t('comments.details')">
    <template #side><InboxSidePanel page="comments" /></template>

    <UiSkeletonRows v-if="!ready" v-show="waiting" class="w-full p-4" shape="list" :rows="7" />
    <UiProblemState v-else-if="shows !== 'on'" :kind="shows === 'locked' ? 'locked' : shows === 'coming_soon' ? 'soon' : 'feature-off'" centered class="m-auto" :title="t('comments.problem.off.title')" :body="t('comments.problem.off.body')" />
    <UiProblemState v-else-if="problem === 'permission'" kind="permission" centered class="m-auto" :title="t('comments.problem.permission.title')" :body="t('comments.problem.permission.body')" />
    <UiProblemState v-else-if="problem === 'suspended' || problem === 'offline'" :kind="problem" centered class="m-auto" />
    <UiProblemState v-else-if="problem === 'feature-off'" kind="feature-off" centered class="m-auto" :title="t('comments.problem.off.title')" :body="t('comments.problem.off.body')" />
    <div v-else class="flex min-h-0 flex-1">
      <!-- the queue -->
      <section v-show="md || !selected" class="relative flex min-h-0 w-full shrink-0 flex-col md:w-[300px] md:border-e md:border-line desk:w-80" :aria-label="t('comments.list.label')">
        <header class="shrink-0 space-y-2 border-b border-line px-3.5 py-2.5">
          <div class="flex min-h-9 flex-wrap items-center gap-2">
            <UiButton v-if="!desk" icon="sidebar" variant="ghost" size="sm" aria-haspopup="dialog" :label="t('inbox.side.open')" @click="sideOpen = true" />
            <component :is="md || !selected ? 'h1' : 'h2'" tabindex="-1" data-comments-title class="font-semibold outline-none max-md:text-h1 max-md:font-bold md:text-title">{{ t('comments.title') }}</component>
            <span v-if="list.total.value !== null" class="text-caption text-muted tabular-nums" data-comments-open>{{ t('comments.openCount', { n: formatNumber(list.total.value, locale) }) }}</span>
            <UiSegmented v-model="status" class="ms-auto max-md:w-full" :block="!md" :size="md ? 'sm' : undefined" :label="t('comments.status.label')" :options="tabs" />
          </div>
          <div class="flex flex-wrap gap-1.5">
            <UiMenu v-if="sources.length > 1" :label="t('comments.filters.channel')" width="w-64">
              <template #trigger="{ toggle, attrs }"><UiFilterChip :label="source ? source.label : t('comments.filters.allChannels')" :active="!!source" v-bind="attrs" @click="toggle" @clear="setFilters({ channel: null, account: null })" /></template>
              <template #default="{ close: shut }">
                <UiMenuItem :checked="!source" @click="setFilters({ channel: null, account: null }); shut()">{{ t('comments.filters.allChannels') }}</UiMenuItem>
                <UiMenuItem v-for="s in sources" :key="s.key" :checked="source?.key === s.key" @click="setFilters(s.patch); shut()"><bdi>{{ s.label }}</bdi></UiMenuItem>
              </template>
            </UiMenu>
            <UiMenu v-if="posts.length" :label="t('comments.filters.post')" width="w-56">
              <template #trigger="{ toggle, attrs }"><UiFilterChip :label="postLabel ?? t('comments.filters.anyPost')" :active="!!filters.post" v-bind="attrs" @click="toggle" @clear="setFilters({ post: null })" /></template>
              <template #default="{ close: shut }">
                <div class="max-h-64 overflow-y-auto">
                  <UiMenuItem :checked="!filters.post" @click="setFilters({ post: null }); shut()">{{ t('comments.filters.anyPost') }}</UiMenuItem>
                  <UiMenuItem v-for="p in posts" :key="p.id" :checked="filters.post === p.id" @click="setFilters({ post: p.id }); shut()">
                    <span v-if="p.caption" class="line-clamp-2" dir="auto">{{ p.caption }}</span><bdi v-else dir="ltr">{{ shortPostId(p.id) }}</bdi>
                    <template v-if="p.open && filters.post !== p.id" #end><span class="text-caption text-muted tabular-nums">{{ formatNumber(p.open, locale) }}</span></template>
                  </UiMenuItem>
                </div>
              </template>
            </UiMenu>
          </div>
        </header>
        <div class="relative min-h-0 flex-1 overflow-y-auto" :aria-busy="list.loading.value || undefined">
          <UiSkeletonRows v-if="list.loading.value" v-show="waiting" shape="list" :rows="7" />
          <UiErrorState v-else-if="list.error.value" compact :message="explain(list.error.value)" :request-id="list.error.value.problem.requestId" @retry="list.reload()" />
          <UiEmptyState v-else-if="!list.items.value.length && narrowed(filters)" compact variant="filtered" :title="t('comments.empty.filtered.title')" :body="t('comments.empty.filtered.body')"><UiButton size="sm" variant="secondary" @click="clearFilters">{{ t('comments.filters.clear') }}</UiButton></UiEmptyState>
          <UiEmptyState v-else-if="!list.items.value.length" :variant="filters.status === 'open' ? 'done' : 'default'" icon="chat" :title="t(`comments.empty.${filters.status}.title`)" :body="t(`comments.empty.${filters.status}.body`)" />
          <CommentList v-else :comments="list.items.value" :selected="selected" :rule-names="ruleNames" :has-more="list.hasMore.value" :loading-more="list.loadingMore.value" :more-failed="list.moreFailed.value" @more="list.loadMore()" />
          <!-- a phone: the rules sit under the queue -->
          <div v-if="!md" class="border-t border-line bg-surface-page p-3"><CommentRules :rules="rules.rules.value" :loading="rules.loading.value" :failed="!!rules.error.value" :can-manage="mayRules" :matched="null" :accounts="accounts" :busy="busyRule" @create="editRule(null)" @edit="editRule" @toggle="(r, on) => ruleAct(r, (id) => rules.update(id, { active: on }))" @move="(r, d) => ruleAct(r, (id) => rules.move(id, d))" @remove="removeRule" @retry="rules.load()" /></div>
        </div>
      </section>

      <!-- one comment -->
      <section v-if="selected" class="flex min-w-0 flex-1 flex-col" :aria-label="t('comments.facts.title')">
        <header class="flex min-h-topbar shrink-0 items-center gap-2 border-b border-line px-2.5 py-2 md:px-3.5">
          <UiButton class="md:hidden" data-comment-back icon="arrowStart" variant="ghost" :label="t('comments.back')" @click="close" />
          <template v-if="comment">
            <UiAvatar :id="comment.author?.id ?? comment.id" :name="author" size="md" class="max-md:hidden" />
            <div class="min-w-0 flex-1">
              <component :is="md ? 'h2' : 'h1'" class="truncate font-semibold"><bdi>{{ author }}</bdi></component>
              <p class="truncate text-caption text-muted">{{ t('comments.commentOn', { channel: t(`comments.channel.${channelOf(comment)}`) }) }}<template v-if="comment.post_id && !comment.post"> · {{ t('comments.onPost') }} <bdi dir="ltr">{{ shortPostId(comment.post_id) }}</bdi></template></p>
            </div>
            <template v-if="mayReply">
              <UiButton size="sm" variant="secondary" :icon="comment.hidden ? 'eye' : 'eyeOff'" :label="t(comment.hidden ? 'comments.show' : 'comments.hide')" :loading="working === 'hide'" :disabled="!!working" data-comment-hide @click="toggleHidden" />
              <UiButton size="sm" variant="secondary" :loading="working === 'status'" :disabled="!!working" data-comment-done @click="toggleDone"><UiIcon :name="comment.status === 'done' ? 'undo' : 'check'" :size="14" />{{ t(comment.status === 'done' ? 'comments.reopen' : 'comments.markDone') }}</UiButton>
            </template>
            <UiButton v-if="!desk" size="sm" variant="ghost" icon="sidebarEnd" aria-haspopup="dialog" :label="t('comments.details')" @click="aside = true" />
          </template>
        </header>
        <UiErrorState v-if="open.error.value && !comment" :message="explain(open.error.value)" :request-id="open.error.value.problem.requestId" @retry="open.load()" />
        <UiSkeletonRows v-else-if="!comment" class="px-3.5 py-4" shape="chat" :rows="3" />
        <template v-else>
          <CommentPostBar v-if="comment.post" :post="comment.post" />
          <div class="relative min-h-0 flex-1 overflow-y-auto"><CommentThread :comment="comment" :rule="rule" :name-of="nameOf" /></div>
          <CommentComposer v-if="mayReply" ref="composer" :comment="comment" :rule="rule" :account="account" :now="now" :sending="open.sending.value" :notice="notice" :send="send" />
          <p v-else class="shrink-0 border-t border-line bg-surface-page px-3.5 py-3 text-caption text-muted">{{ t('comments.composer.readOnly') }}</p>
        </template>
      </section>
      <section v-else class="flex flex-1 items-center justify-center max-md:hidden"><UiEmptyState icon="chat" centered :title="t('comments.pick.title')" :body="t('comments.pick.body')" /></section>

      <CommentRuleSheet v-model="editing" :rule="edited" :accounts="accounts" :post="comment?.post_id ?? null" :save="saveRule" />
    </div>

    <template v-if="allowed && (md || comment)" #aside>
      <UiEndPanel :title="comment ? author : t('comments.title')" :subtitle="comment ? t('comments.commentOn', { channel: t(`comments.channel.${channelOf(comment)}`) }) : undefined" :closable="false">
        <CommentFacts v-if="comment" :comment="comment" :rule="rule" :now="now" />
        <CommentRules :rules="rules.rules.value" :loading="rules.loading.value" :failed="!!rules.error.value" :can-manage="mayRules" :matched="comment?.rule_id ?? null" :accounts="accounts" :busy="busyRule" @create="editRule(null)" @edit="editRule" @toggle="(r, on) => ruleAct(r, (id) => rules.update(id, { active: on }))" @move="(r, d) => ruleAct(r, (id) => rules.move(id, d))" @remove="removeRule" @retry="rules.load()" />
      </UiEndPanel>
    </template>
  </UiFrame>
</template>
