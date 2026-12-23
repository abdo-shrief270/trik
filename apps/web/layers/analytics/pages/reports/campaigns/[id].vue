<script setup lang="ts">
// A campaign's results are a panel of the campaigns report (W25). Links to the page they used to have still work.
definePageMeta({ redirect: (to) => ({ path: '/reports/campaigns', query: { campaign: String(to.params.id) } }) })
</script>

<template><div /></template>
