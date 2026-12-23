<script setup lang="ts">
import { load, t } from '../state'

/** While a page's data is on its way: quiet grey blocks. When it couldn't be read: what happened, and a way to retry. */
defineProps<{ failed: boolean }>()
</script>

<template>
  <main class="sp main" tabindex="-1">
    <slot />
    <div v-if="failed" class="card fail" role="alert">
      <p>{{ t('loadFailed') }}</p>
      <button type="button" class="btn" @click="load()">{{ t('retry') }}</button>
    </div>
    <div v-else class="skeleton" role="status">
      <span class="sr">{{ t('loading') }}</span>
      <div class="sk sk-banner" /><div class="sk sk-line" /><div class="sk sk-card" />
    </div>
  </main>
</template>
