<script setup lang="ts">
import { computed } from 'vue'
import { ago } from '../../shared/i18n'
import IncidentCard from '../components/IncidentCard.vue'
import UptimeBars from '../components/UptimeBars.vue'
import { href, store, t } from '../state'

const s = computed(() => store.summary)
const active = computed(() => (s.value?.incidents ?? []).filter((i) => !i.resolved_at && i.kind === 'incident'))
const maintenance = computed(() => (s.value?.incidents ?? []).filter((i) => !i.resolved_at && i.kind === 'maintenance'))
const past = computed(() => (s.value?.incidents ?? []).filter((i) => i.resolved_at))
</script>

<template>
  <main v-if="s">
    <section class="hero" :class="`hero-${s.overall}`" role="status">
      <h1>{{ t(`overall.${s.overall}`) }}</h1>
      <p v-if="s.stale" class="small">{{ t('stale', { when: s.checked_at ? ago(s.checked_at, store.lang) : '–' }) }}</p>
      <p v-else-if="s.checked_at" class="small">{{ t('checked', { when: ago(s.checked_at, store.lang) }) }}</p>
    </section>

    <section v-if="active.length" :aria-label="t('active')">
      <IncidentCard v-for="i in active" :key="i.id" :incident="i" />
    </section>
    <section v-if="maintenance.length" :aria-label="t('maintenanceTitle')">
      <h2 class="section-title">{{ t('maintenanceTitle') }}</h2>
      <IncidentCard v-for="i in maintenance" :key="i.id" :incident="i" />
    </section>

    <section class="card components">
      <div v-for="c in s.components" :key="c.key" class="component">
        <div class="component-head">
          <span>{{ t(`component.${c.key}`) }}</span>
          <span class="pill" :class="`pill-${c.state}`">{{ t(`state.${c.state}`) }}</span>
        </div>
        <UptimeBars v-if="store.history" :days="store.history.days" :counts="store.history.components[c.key].days" :total="store.history.components[c.key].uptime" :name="t(`component.${c.key}`)" />
      </div>
    </section>

    <section>
      <h2 class="section-title">{{ t('past') }}</h2>
      <IncidentCard v-for="i in past" :key="i.id" :incident="i" />
      <p v-if="!past.length" class="muted">{{ t('noIncidents') }}</p>
      <p><a :href="href('/history')">{{ t('history') }} →</a></p>
    </section>
  </main>
  <main v-else class="card"><p class="muted">…</p></main>
</template>
