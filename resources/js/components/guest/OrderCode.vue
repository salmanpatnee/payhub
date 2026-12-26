<script setup lang="ts">
/** The order code box of the result pages: the one thing the client needs to note. */
defineProps<{
    code: string
    /** Small text under the code. */
    hint?: string
}>()
</script>

<template>
    <div class="ref-hero" role="group" aria-label="Your order code">
        <span class="ref-hero-label">Your Order Code</span>
        <span class="ref-hero-number" :class="{ spaced: hint }">{{ code }}</span>
        <span v-if="hint" class="ref-hero-hint">{{ hint }}</span>
    </div>
</template>

<style scoped>
.ref-hero {
    width: 100%;
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 5px;
    border: 2px dashed #94a3b8;
    border-radius: 10px;
    padding: 22px 24px 20px;
    margin-bottom: 1.25rem;
    background:
        radial-gradient(circle, #d1d5db 1px, transparent 1px) 0 0 / 20px 20px,
        linear-gradient(160deg, #f8fafc 0%, #eef2f7 100%);
    box-shadow: inset 0 1px 4px rgba(0, 0, 0, 0.04);
    animation: riseIn 0.48s ease-out 0.44s both;
}

.ref-hero-label {
    font-size: 9.5px;
    font-weight: 700;
    letter-spacing: 0.2em;
    text-transform: uppercase;
    color: #64748b;
}

.ref-hero-number {
    font-family: 'SFMono-Regular', 'Consolas', 'Liberation Mono', monospace;
    /* Shrinks on a phone: 2.5rem was wider than the card for codes like STSB-001208. */
    font-size: clamp(1.5rem, 8.5vw, 2.5rem);
    font-weight: 800;
    letter-spacing: 0.08em;
    color: #0f172a;
    line-height: 1;
    text-shadow: 0 1px 2px rgba(0, 0, 0, 0.08);
}

.ref-hero-number {
    max-width: 100%;
    overflow-wrap: anywhere;
}

.ref-hero-number.spaced {
    letter-spacing: 0.1em;
}

.ref-hero-hint {
    font-size: 10px;
    color: #94a3b8;
    letter-spacing: 0.03em;
    margin-top: 3px;
}

@keyframes riseIn {
    from { opacity: 0; transform: translateY(13px); }
    to   { opacity: 1; transform: translateY(0); }
}
</style>
