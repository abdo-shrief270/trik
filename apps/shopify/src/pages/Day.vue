<script setup lang="ts">
import type { Summary } from '../api'
import { day, t } from '../i18n'
import Connection from '../parts/Connection.vue'
import NeedsCall from '../parts/NeedsCall.vue'
import Numbers from '../parts/Numbers.vue'
import PageTop from '../parts/PageTop.vue'

/** SH4: the day at a glance. The work itself opens in Trik. */
defineProps<{ summary: Summary }>()
defineEmits<{ changed: [] }>()
</script>

<template>
  <s-page heading="Trik">
    <s-button slot="primary-action" variant="primary" :href="summary.app_url" target="_blank">{{ t('openTrik') }}</s-button>
    <PageTop :text="t('today', { day: day(summary.date) })" />
    <Numbers :summary="summary" />
    <NeedsCall :summary="summary" />
    <div slot="aside"><Connection :summary="summary" @changed="$emit('changed')" /></div>
  </s-page>
</template>
