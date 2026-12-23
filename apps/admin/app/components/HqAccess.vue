<script setup lang="ts">
/** "Your access": the role, and every permission in plain words with its key. */
const { t, te, locale } = useI18n()
const session = useAdminSession()
const { access } = useHqAccount()
const groups = computed(() => permissionGroups(session.staff.value?.permissions))
const count = computed(() => session.staff.value?.permissions?.length ?? 0)
const label = (line: { slug: string; key: string }) => (line.key && te(`shell.permissions.${line.key}`) ? t(`shell.permissions.${line.key}`) : line.slug)
const area = (a: string) => (te(`shell.areas.${a}`) ? t(`shell.areas.${a}`) : a)
</script>

<template>
  <UiSheet v-model="access" :title="t('overview.yourAccess')">
    <p class="text-muted">{{ t(`states.overview.accessSub.${pluralForm(count, locale)}`, { role: session.staff.value?.role ? t(`roles.${session.staff.value.role}`) : '–', n: formatNumber(count, locale) }) }}</p>
    <p class="mt-1 text-caption text-muted">{{ t('states.overview.accessHint') }}</p>
    <p v-if="!groups.length" class="mt-4 text-muted">{{ t('states.overview.noPermissions') }}</p>
    <section v-for="g in groups" :key="g.area" class="mt-4">
      <h3 class="text-caption font-semibold text-muted">{{ area(g.area) }}</h3>
      <ul class="mt-1.5 flex flex-col gap-1.5">
        <li v-for="line in g.lines" :key="line.slug" class="flex items-start gap-2">
          <UiIcon name="check" :size="14" class="mt-1 shrink-0 text-success" />
          <span class="min-w-0">{{ label(line) }}<span class="block"><HqCode :value="line.slug" /></span></span>
        </li>
      </ul>
    </section>
  </UiSheet>
</template>
