<script setup lang="ts">
import type { AuthThemeProps } from '@/types/guest'

defineProps<AuthThemeProps>()
</script>

<template>
    <div data-guest-root data-guest-themed data-guest-theme="banner" class="banner-auth">
        <header>
            <h1>{{ title }}</h1>
            <p>{{ description }}</p>
        </header>
        <main class="card"><slot /></main>
    </div>
</template>

<style scoped>
.banner-auth {
    --guest-control-height: 50px;
    --guest-control-border: 1px solid #bfa6b5;
    --guest-control-radius: 10px;
    --guest-button-height: 54px;
    --guest-button-radius: 10px;
    --guest-button: #6b1d52;
    --guest-button-text: #ffffff;
    --primary: #6b1d52;
    --primary-foreground: #ffffff;
    --ring: #6b1d52;
    font-family: 'Figtree', ui-sans-serif, system-ui, sans-serif;
    min-height: 100svh;
    padding-bottom: 64px;
    background: #fbf6f9;
    color: #2b1524;
}

header {
    padding: 88px 24px 160px;
    background: #6b1d52;
    color: #ffffff;
    text-align: center;
}

h1 {
    font-family: 'Bricolage Grotesque', 'Figtree', sans-serif;
    font-size: clamp(32px, 6vw, 46px);
    font-weight: 700;
    letter-spacing: -0.02em;
    line-height: 1.15;
}

header p {
    margin-top: 10px;
    color: #f0c9df;
    font-size: 17px;
}

.card {
    position: relative;
    width: calc(100% - 40px);
    max-width: 440px;
    margin: -110px auto 0;
    padding: 40px;
    border-radius: 20px;
    background: #ffffff;
    box-shadow: 0 16px 48px rgba(75, 18, 56, 0.14);
}

@media (max-width: 479px) {
    header {
        padding-top: 56px;
    }

    .card {
        padding: 28px 22px;
    }
}
</style>
