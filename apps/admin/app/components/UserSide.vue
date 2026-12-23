<script setup lang="ts">
/** Beside an account (under it on a phone): what staff may do, the last security changes, the id, and staff's notes. */
defineProps<{ user: AdminUser; actions: UserAction[]; changes: SecurityChange[]; auditLink: (action: string | null) => ReturnType<typeof securityAuditLink> }>()
const emit = defineEmits<{ act: [action: UserAction] }>()
const { t } = useI18n()
const session = useAdminSession()
const { when } = useWhen()
</script>

<template>
  <HqCard v-if="actions.length" :title="t('users.actions')"><UserActions :actions="actions" @act="(a) => emit('act', a)" /></HqCard>
  <HqCard v-else-if="user.id === session.staff.value?.id" :title="t('users.actions')"><p class="text-muted">{{ t('actions.ownAccount') }}</p></HqCard>
  <HqCard :title="t('users.sec.title')">
    <HqFacts>
      <HqFact v-for="c in changes" :key="c.key" :label="t(`users.sec.${c.key}`)">
        <span v-if="!c.at" class="font-normal text-muted">{{ t('users.sec.none') }}</span>
        <NuxtLink v-else-if="auditLink(c.action)" :to="auditLink(c.action)!" class="text-indigo hover:underline" :aria-label="t('users.sec.openAudit', { what: t(`users.sec.${c.key}`), when: when(c.at) })">{{ when(c.at) }}</NuxtLink>
        <template v-else>{{ when(c.at) }}</template>
      </HqFact>
    </HqFacts>
  </HqCard>
  <HqCard :title="t('users.id')"><HqCode :value="user.id" /></HqCard>
  <NotesPanel subject-type="user" :subject-id="user.id" />
</template>
