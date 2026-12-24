<script setup lang="ts">
import type { AuthThemeProps } from '@/types/guest'

defineProps<AuthThemeProps>()
</script>

<template>
    <div data-guest-root data-guest-themed data-guest-theme="ledger" class="ledger-auth">
        <main class="sheet">
            <h1>{{ title }}</h1>
            <p class="lead">{{ description }}</p>
            <slot />
        </main>
    </div>
</template>

<style scoped>
.ledger-auth {
    --guest-control-height: 48px;
    --guest-control-border: 1px solid #a9b8b2;
    --guest-control-radius: 4px;
    --guest-button-height: 52px;
    --guest-button-radius: 4px;
    --guest-button: #0b5d4b;
    --guest-button-text: #ffffff;
    --primary: #0b5d4b;
    --primary-foreground: #ffffff;
    --ring: #0b5d4b;
    font-family: 'IBM Plex Sans', ui-sans-serif, system-ui, sans-serif;
    min-height: 100svh;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 40px 20px;
    background: #e4ebe8;
    color: #16241f;
}

.sheet {
    width: 100%;
    max-width: 440px;
    padding: 40px;
    border-top: 8px solid #0b5d4b;
    background: #ffffff;
    box-shadow:
        0 1px 2px rgba(22, 36, 31, 0.12),
        0 18px 40px rgba(22, 36, 31, 0.08);
}

h1 {
    margin-bottom: 6px;
    font-size: 26px;
    font-weight: 600;
    line-height: 1.25;
}

.lead {
    margin-bottom: 26px;
    color: #4c5e57;
    font-size: 15px;
}

@media (max-width: 479px) {
    .sheet {
        padding: 32px 24px;
    }
}
</style>
