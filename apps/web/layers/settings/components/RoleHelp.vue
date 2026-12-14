<script setup lang="ts">
import { permissionSummary, type RoleChoice } from '../utils/team'

/**
 * "What can this role do?": the role's permissions grouped by area, in plain words, from the grants GET
 * /workspace/roles returns (#83). A permission the app has no words for yet shows as its key.
 *
 *   <RoleHelp :role="choice" />
 */
const props = defineProps<{ role: Pick<RoleChoice, 'label' | 'permissions'> }>()
const { t, te, locale } = useI18n()

const summary = computed(() => permissionSummary(props.role.permissions))
const area = (id: string) => (te(`permAreas.${id}`) ? t(`permAreas.${id}`) : id)
/** One permission, or a whole area ("billing.*"), in words. */
const words = (key: string) => (key.endsWith('.*') ? area(key.slice(0, -2)) : te(`perms.${key}`) ? t(`perms.${key}`) : key)
</script>

<template>
  <UiHelp :title="t('team.can.title', { role: role.label })" :href="helpUrl('roles', locale)">
    <div class="max-h-64 overflow-y-auto">
      <template v-if="summary.everything">
        <p>{{ t('team.can.everything') }}</p>
        <template v-if="summary.except.length">
          <p class="mt-2 font-semibold text-ink">{{ t('team.can.except') }}</p>
          <ul class="list-disc ps-5"><li v-for="e in summary.except" :key="e">{{ words(e) }}</li></ul>
        </template>
      </template>
      <p v-else-if="!summary.areas.length">{{ t('team.can.nothing') }}</p>
      <dl v-else class="space-y-2">
        <div v-for="a in summary.areas" :key="a.area">
          <dt class="font-semibold text-ink">{{ area(a.area) }}</dt>
          <dd>{{ a.permissions.map(words).join(t('team.can.join')) }}</dd>
        </div>
      </dl>
    </div>
  </UiHelp>
</template>
