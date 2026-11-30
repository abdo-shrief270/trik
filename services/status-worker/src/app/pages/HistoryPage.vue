<script setup lang="ts">
import { computed } from 'vue'
import IncidentCard from '../components/IncidentCard.vue'
import { href, store, t } from '../state'

/** Every incident and maintenance the page has kept, grouped by month (Cairo). */
const months = computed(() => {
  const groups = new Map<string, typeof store.incidents>()
  for (const i of store.incidents ?? []) {
    const m = new Intl.DateTimeFormat(store.lang === 'ar' ? 'ar-EG' : 'en-GB', { timeZone: 'Africa/Cairo', month: 'long', year: 'numeric' }).format(new Date(i.started_at))
    groups.set(m, [...(groups.get(m) ?? []), i])
  }
  return [...groups.entries()]
})
</script>

<template>
  <main>
    <p><a :href="href('/')">{{ t('back') }}</a></p>
    <h1 class="section-title">{{ t('history') }}</h1>
    <section v-for="[month, list] in months" :key="month">
      <h2 class="section-title small">{{ month }}</h2>
      <IncidentCard v-for="i in list ?? []" :key="i.id" :incident="i" />
    </section>
    <p v-if="store.incidents && !store.incidents.length" class="card muted">{{ t('noIncidents') }}</p>
  </main>
</template>
