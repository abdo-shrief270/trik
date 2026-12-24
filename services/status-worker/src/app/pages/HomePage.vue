<script setup lang="ts">
import { computed } from 'vue'
import { ago } from '../../shared/i18n'
import { isStale, split } from '../../shared/view'
import IncidentCard from '../components/IncidentCard.vue'
import LoadState from '../components/LoadState.vue'
import SvgIcon from '../components/SvgIcon.vue'
import UptimeBars from '../components/UptimeBars.vue'
import { href, load, store, t } from '../state'

const LEGEND = ['operational', 'degraded', 'outage', 'maintenance', 'none'] as const
const TONE = { operational: 'ok', degraded: 'warn', outage: 'bad', maintenance: 'info' } as const

const s = computed(() => store.summary)
const lists = computed(() => split(s.value?.incidents ?? []))
const checked = computed(() => {
  const v = s.value
  if (!v) return ''
  if (!v.checked_at) return t('staleNever')
  return t(isStale(v, store.now) ? 'stale' : 'checked', { when: ago(v.checked_at, store.lang, store.now) })
})
</script>

<template>
  <main v-if="s" class="sp main" tabindex="-1">
    <section :class="`banner tone-${s.overall}`" role="status">
      <span class="banner-ic"><SvgIcon :name="s.overall" :size="30" /></span>
      <div class="banner-tx">
        <h1>{{ t(`overall.${s.overall}`) }}</h1>
        <p class="small" aria-live="off">{{ checked }}</p>
      </div>
    </section>
    <p v-if="store.failed" class="notice small" role="alert">{{ t('refreshFailed') }} <button type="button" class="linkbtn" @click="load()">{{ t('retry') }}</button></p>

    <section v-if="lists.open.length" class="stack" aria-labelledby="now-h">
      <div class="sec-h"><h2 id="now-h" class="h2">{{ t('active') }}</h2></div>
      <IncidentCard v-for="i in lists.open" :key="i.id" :incident="i" />
    </section>

    <section class="stack" aria-labelledby="sys-h">
      <div class="sec-h">
        <h2 id="sys-h" class="h2">{{ t('systems') }}</h2>
        <ul class="legend small muted" :aria-label="t('legend')">
          <li v-for="k in LEGEND" :key="k"><i :class="`sw b-${k}`" aria-hidden="true" />{{ t(`state.${k}`) }}</li>
        </ul>
      </div>
      <ul class="card sys">
        <li v-for="c in s.components" :key="c.key" class="sys-r">
          <div class="sys-h"><span class="sys-n">{{ t(`component.${c.key}`) }}</span><span :class="`chip ${TONE[c.state]}`">{{ t(`state.${c.state}`) }}</span></div>
          <UptimeBars v-if="store.history?.components[c.key]" :days="store.history.days" :counts="store.history.components[c.key].days" :total="store.history.components[c.key].uptime" :name="t(`component.${c.key}`)" />
        </li>
      </ul>
    </section>

    <section class="stack" aria-labelledby="past-h">
      <div class="sec-h">
        <h2 id="past-h" class="h2">{{ t('past') }}</h2>
        <a :href="href('/history')" class="more">{{ t('history') }}<SvgIcon name="next" :size="14" flip /></a>
      </div>
      <IncidentCard v-for="i in lists.past" :key="i.id" :incident="i" />
      <p v-if="!lists.past.length" class="card empty muted">{{ t('noRecent') }}</p>
    </section>
  </main>
  <LoadState v-else :failed="store.loaded.summary !== 'loading'" />
</template>
