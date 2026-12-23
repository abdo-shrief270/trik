<script setup lang="ts">
import { channelDelivered, channelsOn, eventsShown, NOTIFICATION_CHANNELS, type ChannelChoice, type NotificationEvent, type NotificationPreferences } from '../utils/notificationPrefs'

/**
 * S1's "Notifications": a grid of events and channels from `md`, a list on a phone where each event opens a sheet.
 * A channel the API does not deliver yet (email, the phone app) is marked "Soon" and cannot be ticked.
 */
const props = defineProps<{ prefs: NotificationPreferences }>()
const draft = defineModel<Record<string, ChannelChoice>>({ required: true })
const { t } = useI18n()
const { can } = usePermissions()
const { enabled } = useFeatures()
const events = computed(() => eventsShown(props.prefs))
const channels = computed(() => NOTIFICATION_CHANNELS.filter((c) => props.prefs.channels.includes(c)))
const delivered = (c: (typeof NOTIFICATION_CHANNELS)[number]) => channelDelivered(props.prefs, c)
const reports = computed(() => can('analytics.reports.view') && enabled('reports'))

// the phone: one event at a time, on a copy, so Cancel really cancels
const editing = ref<NotificationEvent | null>(null)
const copy = ref<ChannelChoice | null>(null)
const sheet = computed({ get: () => editing.value !== null, set: (v) => { if (!v) editing.value = null } })
function edit(event: NotificationEvent) {
  copy.value = { ...draft.value[event]! }
  editing.value = event
}
function done() {
  if (editing.value && copy.value) draft.value = { ...draft.value, [editing.value]: copy.value }
  editing.value = null
}
const set = (event: string, channel: string, on: boolean) => { draft.value = { ...draft.value, [event]: { ...draft.value[event]!, [channel]: on } } }
const line = (event: string) => channelsOn(draft.value[event], delivered).map((c) => t(`settingsUi.profile.channels.${c}`)).join(' · ') || t('settingsUi.profile.noChannel')
</script>

<template>
  <SettingsCard :title="t('settingsUi.profile.notifications')" :description="t('settingsUi.profile.notificationsSub')">
    <table class="w-full max-md:hidden">
      <thead class="bg-surface-page text-caption text-muted">
        <tr class="border-b border-line">
          <th scope="col" class="px-4 py-2 text-start font-medium">{{ t('settingsUi.profile.tellMe') }}</th>
          <th v-for="c in channels" :key="c" scope="col" class="px-2 py-2 text-center font-medium">
            <span class="inline-flex items-center gap-1.5">{{ t(`settingsUi.profile.channels.${c}`) }}<UiFeatureMark v-if="!delivered(c)" state="soon" /></span>
          </th>
        </tr>
      </thead>
      <tbody class="divide-y divide-line-soft">
        <tr v-for="e in events" :key="e">
          <th scope="row" class="px-4 py-2.5 text-start font-normal">
            <span class="block font-medium">{{ t(`settingsUi.profile.events.${e}.title`) }}</span>
            <span class="block text-caption text-muted">{{ t(`settingsUi.profile.events.${e}.hint`) }}</span>
          </th>
          <td v-for="c in channels" :key="c" class="px-2 text-center">
            <UiCheckbox
              class="inline-flex" hide-label :disabled="!delivered(c)" :model-value="delivered(c) && !!draft[e]?.[c]"
              :label="`${t(`settingsUi.profile.events.${e}.title`)}: ${t(`settingsUi.profile.channels.${c}`)}`" @update:model-value="set(e, c, $event)"
            />
          </td>
        </tr>
      </tbody>
    </table>
    <ul class="divide-y divide-line-soft md:hidden">
      <li v-for="e in events" :key="e">
        <button type="button" class="flex w-full items-center gap-3 px-4 py-3 text-start hover:bg-surface-hover" aria-haspopup="dialog" @click="edit(e)">
          <span class="min-w-0 flex-1">
            <span class="block font-medium">{{ t(`settingsUi.profile.events.${e}.title`) }}</span>
            <span class="block text-caption text-muted">{{ t(`settingsUi.profile.events.${e}.hint`) }}</span>
            <span class="block text-caption">{{ line(e) }}</span>
          </span>
          <UiIcon name="chevronRight" :size="16" class="shrink-0 text-muted" />
        </button>
      </li>
    </ul>
    <template v-if="reports" #footer>
      {{ t('settingsUi.profile.dailySummary') }} <NuxtLink to="/settings/report-emails" class="text-indigo hover:underline">{{ t('settingsNav.reportEmails') }}</NuxtLink>
    </template>
  </SettingsCard>

  <UiSheet v-model="sheet" :title="editing ? t(`settingsUi.profile.events.${editing}.title`) : ''">
    <div v-if="editing && copy" class="flex flex-col gap-4">
      <p class="text-caption text-muted">{{ t(`settingsUi.profile.events.${editing}.hint`) }}</p>
      <UiCheckbox
        v-for="c in channels" :key="c" :model-value="delivered(c) && copy[c]" :disabled="!delivered(c)" :label="t(`settingsUi.profile.channels.${c}`)"
        :description="t(delivered(c) ? `settingsUi.profile.channelHint.${c}` : 'settingsUi.profile.channelSoon')" @update:model-value="copy[c] = $event"
      />
    </div>
    <template #footer>
      <UiButton variant="secondary" @click="editing = null">{{ t('ui.cancel') }}</UiButton>
      <UiButton @click="done">{{ t('settingsUi.done') }}</UiButton>
    </template>
  </UiSheet>
</template>
