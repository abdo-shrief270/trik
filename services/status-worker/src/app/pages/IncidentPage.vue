<script setup lang="ts">
import IncidentCard from '../components/IncidentCard.vue'
import { href, store, t } from '../state'
</script>

<template>
  <main>
    <p><a :href="href('/')">{{ t('back') }}</a></p>
    <IncidentCard v-if="store.incident" :incident="store.incident" full />
    <p v-else class="card muted">{{ store.failed ? t('notFound') : '…' }}</p>
  </main>
</template>
