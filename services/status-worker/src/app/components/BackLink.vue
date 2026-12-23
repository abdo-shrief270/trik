<script setup lang="ts">
import { href, t } from '../state'
import SvgIcon from './SvgIcon.vue'
</script>

<template>
  <p class="backrow"><a :href="href('/')" class="back"><SvgIcon name="back" :size="15" flip />{{ t('back') }}</a></p>
</template>
