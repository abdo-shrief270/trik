<script setup lang="ts">
import { computed } from 'vue'
import { shown } from '../../shared/i18n'
import { aboutRows, edge, kindLabel, kindTone, statusLabel, statusTone, updatesOf } from '../../shared/view'
import BackLink from '../components/BackLink.vue'
import LoadState from '../components/LoadState.vue'
import UpdateList from '../components/UpdateList.vue'
import { store, t } from '../state'

/** One incident or maintenance: every update, and what its own dates and fields say about it. */
const i = computed(() => store.incident)
const status = computed(() => (i.value ? statusLabel(i.value.status, store.lang) : ''))
const updates = computed(() => (i.value ? updatesOf(i.value, store.lang, store.now) : []))
const rows = computed(() => (i.value ? aboutRows(i.value, store.lang, store.now) : []))
</script>

<template>
  <main v-if="i" class="sp main" tabindex="-1">
    <BackLink />
    <div>
      <div class="chips inc-chips"><span :class="`chip ${kindTone(i)}`">{{ kindLabel(i, store.lang) }}</span><span v-if="status" :class="`chip ${statusTone(i.status)}`">{{ status }}</span></div>
      <h1 class="title">{{ shown(i.title[store.lang], store.lang) }}</h1>
    </div>
    <div class="inc-grid">
      <section :class="`card tl-card edge edge-${edge(i)}`" :aria-label="t('updates')">
        <UpdateList :updates="updates" />
        <p v-if="!updates.length" class="muted empty-tl">{{ t('noUpdates') }}</p>
      </section>
      <section class="card about" aria-labelledby="about-h">
        <h2 id="about-h" class="h2">{{ t(`about.${i.kind}`) }}</h2>
        <dl class="kv">
          <div v-for="r in rows" :key="r.key">
            <dt class="muted">{{ r.label }}</dt>
            <dd><span v-if="r.status" :class="`chip ${statusTone(r.status)}`">{{ r.value }}</span><template v-else>{{ r.value }}</template></dd>
          </div>
        </dl>
        <p class="small muted about-n">{{ t('cairoNote') }}</p>
      </section>
    </div>
  </main>
  <main v-else-if="store.loaded.incident === 'missing'" class="sp main" tabindex="-1">
    <BackLink />
    <h1 class="h1">{{ t('notFoundTitle') }}</h1>
    <p class="card empty muted">{{ t('incidentMissing') }}</p>
  </main>
  <LoadState v-else :failed="store.loaded.incident === 'failed'"><BackLink /></LoadState>
</template>
