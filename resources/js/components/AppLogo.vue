<script setup lang="ts">
import { withBase } from '@/lib/basePath';
</script>

<template>
    <div class="flex items-center">
        <img :src="withBase('/favicon.svg')" alt="PayHub" class="size-8 shrink-0" />
    </div>
</template>
