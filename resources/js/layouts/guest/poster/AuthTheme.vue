<script setup lang="ts">
import type { AuthThemeProps } from '@/types/guest'

defineProps<AuthThemeProps>()
</script>

<template>
    <div data-guest-root data-guest-themed data-guest-theme="poster" class="poster-auth">
        <div class="title">
            <h1>{{ title }}</h1>
        </div>
        <main>
            <p class="lead">{{ description }}</p>
            <slot />
        </main>
    </div>
</template>

<style scoped>
.poster-auth {
    --guest-control-height: 54px;
    --guest-control-border: 2px solid #111111;
    --guest-control-radius: 0;
    --guest-button-height: 60px;
    --guest-button-radius: 0;
    --guest-button: #111111;
    --guest-button-text: #ffffff;
    --primary: #111111;
    --primary-foreground: #ffffff;
    --ring: #111111;
    font-family: 'Archivo', ui-sans-serif, system-ui, sans-serif;
    min-height: 100svh;
    display: flex;
    flex-direction: column;
    background: #ffffff;
    color: #111111;
}

.title {
    display: flex;
    align-items: flex-end;
    padding: 40px 20px;
    background: #ffe047;
}

h1 {
    font-size: clamp(48px, 8.5vw, 120px);
    font-weight: 800;
    letter-spacing: -0.045em;
    line-height: 0.95;
    text-wrap: balance;
}

main {
    display: flex;
    flex-direction: column;
    justify-content: flex-end;
    padding: 32px 20px 40px;
}

.lead {
    margin-bottom: 28px;
    font-size: 18px;
    line-height: 1.5;
}

@media (min-width: 900px) {
    .poster-auth {
        flex-direction: row;
    }

    .title {
        flex: 1 1 55%;
        padding: 40px;
    }

    main {
        flex: 1 1 45%;
        padding: 40px;
    }
}
</style>
