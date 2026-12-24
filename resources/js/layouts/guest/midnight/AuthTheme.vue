<script setup lang="ts">
import { computed } from 'vue'
import type { AuthThemeProps } from '@/types/guest'

const props = defineProps<AuthThemeProps>()

// The last two words take the accent color, as in "Log in to your account".
const heading = computed(() => {
    const words = (props.title ?? '').split(' ')
    const cut = words.length > 3 ? words.length - 2 : words.length

    return { start: words.slice(0, cut).join(' '), end: words.slice(cut).join(' ') }
})
</script>

<template>
    <div data-guest-root data-guest-themed data-guest-theme="midnight" class="midnight-auth">
        <div class="intro">
            <h1>
                {{ heading.start }} <span class="accent">{{ heading.end }}</span>
            </h1>
            <p>{{ description }}</p>
        </div>
        <main class="card"><slot /></main>
    </div>
</template>

<style scoped>
.midnight-auth {
    --guest-control-height: 50px;
    --guest-control-border: 1px solid #a7b1c5;
    --guest-control-radius: 12px;
    --guest-button-height: 54px;
    --guest-button-radius: 27px;
    --guest-button: #6ee7c8;
    --guest-button-text: #0d1424;
    --primary: #6ee7c8;
    --primary-foreground: #0d1424;
    --ring: #0b6b55;
    font-family: 'Sora', ui-sans-serif, system-ui, sans-serif;
    min-height: 100svh;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    align-content: center;
    justify-content: center;
    gap: 40px 96px;
    padding: 48px 20px;
    background: #0d1424;
    color: #ffffff;
}

.intro {
    flex: 0 1 460px;
    min-width: 0;
}

h1 {
    font-size: clamp(34px, 5vw, 52px);
    font-weight: 600;
    letter-spacing: -0.02em;
    line-height: 1.12;
}

.accent {
    color: #6ee7c8;
}

.intro p {
    margin-top: 20px;
    color: #aebbd3;
    font-size: 17px;
    line-height: 1.6;
}

.card {
    flex: 0 1 420px;
    min-width: 0;
    padding: 36px;
    border-radius: 28px;
    background: #ffffff;
    color: #111a2c;
}

@media (max-width: 959px) {
    .intro,
    .card {
        flex: 0 1 460px;
    }
}

@media (max-width: 479px) {
    .intro,
    .card {
        flex-basis: 100%;
    }

    .card {
        padding: 28px 22px;
    }
}
</style>
