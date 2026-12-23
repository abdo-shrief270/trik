<script setup lang="ts">
/** The organisation's billing is part of the organisation's page now (S6): older links lead to its invoices. */
definePageMeta({ middleware: () => navigateTo('/settings/organisation#invoices', { replace: true }) })
</script>

<template><div /></template>
