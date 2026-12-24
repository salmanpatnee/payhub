<script setup lang="ts">
import { Check, X } from 'lucide-vue-next'

/** One step of the path: a round marker, a line to the next step, a title and optional content. */
defineProps<{
    number: number
    state: 'current' | 'done' | 'failed' | 'next'
    title: string
    last?: boolean
}>()
</script>

<template>
    <section class="step" :class="[state, { last }]">
        <span class="marker">
            <Check v-if="state === 'done'" class="size-5" :stroke-width="3" role="img" aria-label="Done" />
            <X v-else-if="state === 'failed'" class="size-5" :stroke-width="3" role="img" aria-label="Failed" />
            <template v-else>{{ number }}</template>
        </span>
        <h2 class="title">{{ title }}</h2>
        <div v-if="$slots.default" class="body"><slot /></div>
    </section>
</template>

<style scoped>
.step {
    position: relative;
    display: grid;
    grid-template-columns: 36px minmax(0, 1fr);
    gap: 0 20px;
    padding-bottom: 32px;
}

.last {
    padding-bottom: 0;
}

.marker {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 36px;
    height: 36px;
    border-radius: 18px;
    background: var(--steps-brand);
    color: var(--steps-text);
    font-size: 16px;
    font-weight: 700;
}

.failed .marker {
    background: #b91c1c;
    color: #ffffff;
}

.next .marker {
    border: 2px solid #a8b1bd;
    background: #ffffff;
    color: #4f5968;
}

.title {
    align-self: center;
    font-size: 20px;
    font-weight: 700;
    line-height: 1.3;
}

.done .title,
.next .title {
    font-size: 18px;
    font-weight: 600;
}

.next .title {
    color: #4f5968;
}

/* On a phone the content takes the full width, so card forms are not squeezed beside the marker. */
.body {
    grid-column: 1 / -1;
    min-width: 0;
    margin-top: 16px;
}

@media (min-width: 640px) {
    .step:not(.last)::before {
        content: '';
        position: absolute;
        top: 44px;
        bottom: 8px;
        left: 17px;
        width: 2px;
        background: #dadfe6;
    }

    .body {
        grid-column: 2;
    }
}
</style>
