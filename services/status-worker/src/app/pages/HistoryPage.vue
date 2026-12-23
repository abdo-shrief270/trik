<script setup lang="ts">
import { computed, ref } from 'vue'
import { cairoTime, shown } from '../../shared/i18n'
import type { Incident } from '../../shared/status'
import { affectsLine, byMonth, componentNames, counts, edge, type Filter, kindLabel, kindTone, spanLabel, statusLabel, statusTone } from '../../shared/view'
import BackLink from '../components/BackLink.vue'
import LoadState from '../components/LoadState.vue'
import { href, store, t } from '../state'

/**
 * Every incident and maintenance the page has kept, by Cairo month: a table on a wide screen, stacked rows on a
 * phone (CSS shows one of the two). The filter works on what is already loaded.
 */
const FILTERS: Filter[] = ['all', 'incident', 'maintenance']
const filter = ref<Filter>('all')
const all = computed(() => store.incidents ?? [])
const totals = computed(() => counts(all.value))
const months = computed(() => byMonth(all.value, store.lang, filter.value))

/** One row's words, the same for the table and the phone's rows. */
function row(i: Incident) {
  const lang = store.lang
  return {
    id: i.id,
    to: href(`/incidents/${i.id}`),
    title: shown(i.title[lang], lang),
    body: i.updates[0] ? shown(i.updates[0].body[lang], lang) : '',
    day: cairoTime(i.started_at, lang, { month: 'short' }),
    dayLong: cairoTime(i.started_at, lang),
    at: i.started_at,
    affected: componentNames(i.components, lang, true),
    affects: affectsLine(i, lang),
    lasted: spanLabel(i, lang, store.now),
    status: statusLabel(i.status, lang),
    statusTone: statusTone(i.status),
    kind: kindLabel(i, lang),
    kindLine: kindLabel(i, lang, true),
    kindTone: kindTone(i),
    edge: edge(i),
  }
}
const groups = computed(() => months.value.map((m) => ({ ...m, rows: m.list.map(row) })))
</script>

<template>
  <main v-if="store.incidents" class="sp main" tabindex="-1">
    <BackLink />
    <div class="hist-h">
      <h1 class="h1">{{ t('history') }}</h1>
      <div class="filters" role="group" :aria-label="t('filter.label')">
        <button v-for="f in FILTERS" :key="f" type="button" :class="filter === f ? 'fchip on' : 'fchip'" :aria-pressed="filter === f" @click="filter = f">{{ t(`filter.${f}`) }}<span class="n">{{ totals[f] }}</span></button>
      </div>
      <p class="muted intro">{{ t('historyIntro') }}</p>
    </div>

    <section v-for="m in groups" :key="m.key" class="card month" :aria-labelledby="`m-${m.key}`">
      <div class="month-h"><h2 :id="`m-${m.key}`" class="h2">{{ m.title }}</h2><span class="small muted">{{ m.tally }}</span></div>
      <div class="wide">
        <table class="t">
          <thead>
            <tr><th scope="col" class="c-day">{{ t('col.day') }}</th><th scope="col">{{ t('col.what') }}</th><th scope="col" class="c-aff">{{ t('col.affected') }}</th><th scope="col" class="c-len">{{ t('col.lasted') }}</th><th scope="col" class="c-st">{{ t('col.state') }}</th></tr>
          </thead>
          <tbody>
            <tr v-for="r in m.rows" :key="r.id">
              <td class="nowrap"><time :datetime="r.at">{{ r.day }}</time></td>
              <th scope="row"><a :href="r.to" class="row-t">{{ r.title }}</a><span v-if="r.body" class="small muted row-b">{{ r.body }}</span></th>
              <td>{{ r.affected }}</td>
              <td>{{ r.lasted }}</td>
              <td><span v-if="r.status" :class="`chip ${r.statusTone}`">{{ r.status }}</span><span :class="`small kind-line tx-${r.kindTone}`">{{ r.kindLine }}</span></td>
            </tr>
          </tbody>
        </table>
      </div>
      <ul class="narrow rows">
        <li v-for="r in m.rows" :key="r.id">
          <a :href="r.to" :class="`row edge edge-${r.edge}`">
            <span class="row-h"><time class="small muted" :datetime="r.at">{{ r.dayLong }}</time><span :class="`chip ${r.kindTone}`">{{ r.kind }}</span><span v-if="r.status" :class="`chip ${r.statusTone}`">{{ r.status }}</span></span>
            <strong class="row-t">{{ r.title }}</strong>
            <span v-if="r.body" class="small muted row-b">{{ r.body }}</span>
            <span v-if="r.affects || r.lasted" class="small row-f"><span>{{ r.affects }}</span><span class="nowrap">{{ r.lasted }}</span></span>
          </a>
        </li>
      </ul>
    </section>
    <p v-if="!groups.length" class="card empty muted">{{ t(all.length ? 'noneOfKind' : 'noIncidents') }}</p>
  </main>
  <LoadState v-else :failed="store.loaded.incidents !== 'loading'"><BackLink /></LoadState>
</template>
