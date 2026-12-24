<script setup lang="ts">
import type { AuthThemeProps } from '@/types/guest'

defineProps<AuthThemeProps>()
</script>

<template>
    <div data-guest-root data-guest-themed data-guest-theme="steps" class="steps-auth">
        <main>
            <div class="form">
                <h1>{{ title }}</h1>
                <p class="lead">{{ description }}</p>
                <slot />
            </div>
        </main>
        <div class="art" aria-hidden="true">
            <svg viewBox="0 0 600 820" preserveAspectRatio="xMidYMid slice" fill="none" stroke="#fff" stroke-width="44">
                <circle cx="300" cy="420" r="90" stroke-opacity="0.95" />
                <circle cx="300" cy="420" r="180" stroke-opacity="0.55" />
                <circle cx="300" cy="420" r="270" stroke-opacity="0.3" />
                <circle cx="300" cy="420" r="360" stroke-opacity="0.16" />
            </svg>
        </div>
    </div>
</template>

<style scoped>
.steps-auth {
    --guest-control-height: 50px;
    --guest-control-border: 1px solid #9fb0d0;
    --guest-control-radius: 8px;
    --guest-button-height: 54px;
    --guest-button-radius: 8px;
    --guest-button: #1d4ed8;
    --guest-button-text: #ffffff;
    --primary: #1d4ed8;
    --primary-foreground: #ffffff;
    --ring: #1d4ed8;
    font-family: 'DM Sans', ui-sans-serif, system-ui, sans-serif;
    min-height: 100svh;
    display: flex;
    flex-direction: column;
    background: #ffffff;
    color: #12203f;
}

main {
    flex: 1 1 0;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 48px 20px;
}

.form {
    width: 100%;
    max-width: 400px;
}

h1 {
    font-size: clamp(28px, 4vw, 34px);
    font-weight: 700;
    letter-spacing: -0.02em;
    line-height: 1.2;
}

.lead {
    margin: 10px 0 30px;
    color: #4d5b78;
    font-size: 16px;
}

.art {
    position: relative;
    min-height: 160px;
    overflow: hidden;
    background: #1d4ed8;
}

.art svg {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
}

@media (min-width: 900px) {
    .steps-auth {
        flex-direction: row;
    }

    .art {
        flex: 1 1 0;
    }
}
</style>
