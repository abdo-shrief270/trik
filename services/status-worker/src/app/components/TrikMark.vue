<script setup lang="ts">
import { MARK } from '../../shared/icons'
</script>

<template>
  <svg aria-hidden="true" class="mark" width="26" height="26" viewBox="0 0 32 32"><rect width="32" height="32" rx="9" :fill="MARK.fill" /><g :transform="MARK.transform" fill="none" stroke-width="7" stroke-linecap="round" stroke-linejoin="round"><path v-for="k in MARK.ticks" :key="k.d" :d="k.d" :stroke="k.stroke" /></g></svg>
</template>
