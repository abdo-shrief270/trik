<script setup lang="ts">
import { campaignError } from '../utils/campaigns'
import type { TemplateSupport } from '../../inbox/utils/templates'

/** The message of a new campaign: its name, the number, an approved template and the template's values. */
const { t, locale } = useI18n()
const d = useCampaignDraftContext()
const { draft, numbers, numbersState, templatesState, choices, chosen, support, attempted, loadError } = d
const search = ref('')
const shown = computed(() => { const q = search.value.trim().toLowerCase(); return q ? choices.value.filter((c) => (c.template.name ?? '').toLowerCase().includes(q) || (c.support.ok && c.support.body.toLowerCase().includes(q))) : choices.value })
const numberOptions = computed(() => numbers.value.map((n) => ({ value: n.id ?? '', label: `${n.label || n.verified_name || ''} ${formatPhone(n.display_phone_number ?? '')}`.trim() })))
const why = (s: TemplateSupport) => (s.ok ? '' : t(`inbox.templates.unsupported.${s.reason}`))
const failed = computed(() => (loadError.value ? campaignError(loadError.value.problem) : null))
</script>

<template>
  <CampaignSection id="template" :n="1" :title="t('campaigns.wizard.step.template')" :note="t('campaigns.compose.notes.message')" :done="!d.problems.value.length">
    <div class="grid gap-3 md:grid-cols-2">
      <UiInput v-model="draft.name" :label="t('campaigns.wizard.name')" :hint="t('campaigns.wizard.nameHint')" :error="d.fieldError('name')" :maxlength="120" dir="auto" autocomplete="off" required />
      <UiSelect
        v-model="draft.numberId" :label="t('campaigns.wizard.number')" :options="numberOptions" :placeholder="t('campaigns.wizard.numberPick')" :error="d.fieldError('number')"
        :disabled="numbersState !== 'ready' || !numbers.length" required
      />
    </div>
    <UiAlert v-if="numbersState === 'ready' && !numbers.length" tone="warning" class="mt-3" :title="t('campaigns.wizard.noNumber.title')">
      {{ t('campaigns.wizard.noNumber.body') }}
      <template #action><UiButton to="/settings/whatsapp" variant="secondary" size="sm">{{ t('campaigns.wizard.noNumber.action') }}</UiButton></template>
    </UiAlert>
    <UiErrorState v-if="numbersState === 'error'" compact class="mt-3" :message="t(problemMessageKey(loadError!.problem))" @retry="d.loadNumbers" />

    <template v-if="draft.numberId">
      <div class="mt-4 mb-1.5 flex flex-wrap items-center gap-2">
        <h3 id="campaign-template" class="font-medium">{{ t('campaigns.col.template') }}</h3>
        <div v-if="templatesState === 'ready' && choices.length" class="ms-auto flex items-center gap-2 max-md:w-full">
          <UiSearchField v-model="search" :label="t('campaigns.compose.searchTemplates')" :placeholder="t('campaigns.compose.searchTemplates')" class="w-full md:w-56" />
          <UiButton variant="secondary" size="sm" @click="d.loadTemplates"><UiIcon name="refresh" :size="14" />{{ t('campaigns.wizard.template.refresh') }}</UiButton>
        </div>
      </div>
      <UiSkeletonRows v-if="templatesState === 'loading' || templatesState === 'idle'" shape="list" :rows="3" />
      <UiAlert v-else-if="templatesState === 'forbidden'" tone="warning">{{ t('campaigns.wizard.template.forbidden') }}</UiAlert>
      <UiErrorState v-else-if="templatesState === 'error'" compact :message="t(failed!.key, failed!.params ?? {})" @retry="d.loadTemplates" />
      <UiEmptyState v-else-if="!choices.length" compact :title="t('campaigns.wizard.template.none')" :body="t('campaigns.wizard.template.noneBody')" :learn-more-href="helpUrl('message-templates', locale)">
        <UiButton :to="{ path: '/settings/whatsapp', query: { tab: 'templates' } }" variant="secondary" size="sm">{{ t('campaigns.empty.templates') }}</UiButton>
      </UiEmptyState>
      <template v-else>
        <p v-if="d.fieldError('template')" class="mb-2 text-caption font-medium text-danger" role="alert">{{ d.fieldError('template') }}</p>
        <div class="relative max-h-80 overflow-y-auto rounded-card border border-line" role="radiogroup" aria-labelledby="campaign-template" data-templates>
          <label
            v-for="c in shown" :key="`${c.template.name}:${c.template.language}`"
            class="flex items-start gap-3 border-b border-line-soft px-3 py-2.5 last:border-b-0" :class="chosen === c ? 'bg-surface-selected' : c.support.ok ? 'cursor-pointer hover:bg-surface-hover' : 'cursor-not-allowed bg-surface-page'"
          >
            <input type="radio" name="campaign-template" class="mt-1 size-4 shrink-0 accent-[var(--trik-color-indigo)]" :checked="chosen === c" :disabled="!c.support.ok" @change="d.choose(c)">
            <span class="min-w-0 flex-1">
              <span class="block truncate"><strong class="font-semibold" :class="c.support.ok ? '' : 'text-muted'" dir="ltr">{{ c.template.name }}</strong> <span class="text-caption text-muted">· <span dir="ltr">{{ (c.template.language ?? '').replace('_', '-') }}</span></span></span>
              <span class="line-clamp-2 text-caption text-muted" dir="auto">{{ c.support.ok ? c.support.body : why(c.support) }}</span>
            </span>
            <UiChip :tone="c.support.ok ? 'mute' : 'warn'">{{ c.support.ok ? t(`campaigns.category.${c.category}`) : t('inbox.templates.notSupported') }}</UiChip>
          </label>
          <p v-if="!shown.length" class="px-3 py-3 text-muted">{{ t('campaigns.compose.noTemplateFound') }}</p>
        </div>
        <p class="mt-1.5 text-caption text-muted">{{ t('campaigns.wizard.template.pickSub') }} <NuxtLink :to="{ path: '/settings/whatsapp', query: { tab: 'templates' } }" class="text-indigo hover:underline">{{ t('campaigns.empty.templates') }}</NuxtLink></p>
      </template>
    </template>

    <template v-if="support?.count">
      <div class="mt-4 grid gap-3 md:grid-cols-2">
        <UiInput
          v-for="i in support.count" :key="i" v-model="draft.values[i - 1]" :label="t('inbox.templates.value', { v: `{{${i}}}` })" dir="auto" required autocomplete="off"
          :error="attempted && !(draft.values[i - 1] ?? '').trim() ? t('campaigns.wizard.problem.values') : undefined"
        />
      </div>
      <p class="mt-1.5 text-caption text-muted">{{ t('campaigns.wizard.message.sub') }}</p>
    </template>
  </CampaignSection>
</template>
