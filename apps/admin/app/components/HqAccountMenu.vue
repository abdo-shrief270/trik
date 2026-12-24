<script setup lang="ts">
/** The staff member's menu: who is signed in, what they may do, the language, the theme, signing out. The rail's avatar opens it on a computer, the top bar's on a phone. */
const props = defineProps<{ phone?: boolean }>()
const { t } = useI18n()
const session = useAdminSession()
const { access, signOut, other, switchLanguage } = useHqAccount()
const name = computed(() => session.staff.value?.name ?? '')
</script>

<template>
  <UiMenu :label="t('shell.account')" :placement="props.phone ? 'end' : 'side-up'" width="w-72 max-w-[85vw]">
    <template #trigger="{ toggle, attrs }">
      <button type="button" class="relative grid size-10 place-items-center rounded-pill hit-44" :aria-label="t('shell.accountOf', { name })" data-test="hq-account" v-bind="attrs" @click="toggle">
        <UiAvatar :id="session.staff.value?.id" :name="name || '–'" size="sm" />
      </button>
    </template>
    <template #default="{ close }">
      <div class="px-2.5 pt-1 pb-2">
        <p class="truncate font-semibold">{{ name }}</p>
        <p class="truncate text-caption text-muted">{{ session.staff.value?.role ? t('shell.staffRole', { role: t(`roles.${session.staff.value.role}`) }) : '' }}</p>
      </div>
      <UiMenuDivider />
      <UiMenuItem icon="shield" @click="close(); access = true">{{ t('overview.yourAccess') }}</UiMenuItem>
      <UiMenuItem icon="globe" @click="close(); switchLanguage()"><span :lang="other.code">{{ other.name }}</span></UiMenuItem>
      <div class="flex items-center justify-between gap-3 px-2.5 py-1.5">
        <span class="text-ink">{{ t('ui.theme.label') }}</span>
        <UiThemePicker compact menu />
      </div>
      <UiMenuDivider />
      <UiMenuItem icon="logout" @click="close(); signOut()">{{ t('shell.signOut') }}</UiMenuItem>
    </template>
  </UiMenu>
</template>
