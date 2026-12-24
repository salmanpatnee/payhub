<script setup lang="ts">
import { Ban, XCircle } from 'lucide-vue-next'

/**
 * Icon, title and short text of a result page (spec 0023). It goes in PaymentLayout's `headline` slot, so a
 * theme may place it on a dark or colored background: colors and sizes come from the `--guest-*` variables a
 * theme sets, with the classic look as the fallback. The green tick is only for a paid payment.
 */
withDefaults(
    defineProps<{
        mark: 'paid' | 'failed' | 'inactive'
        title: string
        description?: string
        confetti?: boolean
        /** The slightly smaller icon and tighter text of the Payment Failed page. */
        compact?: boolean
    }>(),
    { description: undefined, confetti: false, compact: false },
)

// 16 confetti particles, static positions computed once
const particles = Array.from({ length: 16 }, (_, i) => ({
    id: i,
    style: [
        `--angle: ${Math.round((i / 16) * 360)}deg`,
        `--dist: ${48 + (i % 4) * 14}px`,
        `--delay: ${(i * 0.05).toFixed(3)}s`,
        `--color: ${['#4ade80', '#86efac', '#fbbf24', '#a78bfa', '#60a5fa', '#f472b6', '#34d399', '#fb923c'][i % 8]}`,
        `--size: ${4 + (i % 4) * 2}px`,
    ].join('; '),
}))
</script>

<template>
    <div class="result-headline" :class="{ compact }">
        <div class="seal-wrap">
            <!-- Confetti burst, from the middle of the checkmark -->
            <div v-if="confetti" class="confetti-stage" aria-hidden="true">
                <span v-for="p in particles" :key="p.id" class="particle" :style="p.style"></span>
            </div>
            <svg v-if="mark === 'paid'" class="check-svg" viewBox="0 0 80 80" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
                <circle class="ring" cx="40" cy="40" r="33" stroke-width="2.5" />
                <path class="tick" d="M24 41 L35 52 L57 29" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" />
            </svg>
            <div v-else class="icon-circle" :class="mark === 'failed' ? 'bg-red-50' : 'bg-slate-100'">
                <XCircle v-if="mark === 'failed'" class="size-9 text-red-500" aria-hidden="true" />
                <Ban v-else class="size-9 text-slate-400" aria-hidden="true" />
            </div>
        </div>

        <div class="heading-block">
            <h1 class="heading-text">{{ title }}</h1>
            <p v-if="description" class="sub-text">{{ description }}</p>
        </div>
    </div>
</template>

<style scoped>
.result-headline {
    position: relative;
    display: flex;
    flex-direction: column;
    align-items: var(--guest-headline-align, center);
    text-align: var(--guest-headline-text-align, center);
    padding-top: 0.25rem;
    scroll-margin-top: 0.5rem;
}

/* ─── Confetti ───────────────────────────────────────── */
.confetti-stage {
    position: absolute;
    top: 50%;
    left: 50%;
    width: 0;
    height: 0;
    pointer-events: none;
    z-index: 0;
}

.particle {
    position: absolute;
    top: 0;
    left: 0;
    width: var(--size);
    height: var(--size);
    background: var(--color);
    border-radius: 50%;
    opacity: 0;
    transform-origin: 0 0;
    animation: burst 1.1s cubic-bezier(0.15, 0.8, 0.4, 1) var(--delay) forwards;
}

/* Every third particle is a tiny square instead of a circle */
.particle:nth-child(3n) {
    border-radius: 2px;
}

@keyframes burst {
    0%   { opacity: 1;   transform: rotate(var(--angle)) translateX(0)              scale(1);   }
    70%  { opacity: 0.7; transform: rotate(var(--angle)) translateX(var(--dist))    scale(0.9); }
    100% { opacity: 0;   transform: rotate(var(--angle)) translateX(calc(var(--dist) * 1.3)) scale(0.2); }
}

/* ─── Seal ───────────────────────────────────────────── */
.seal-wrap {
    position: relative;
    z-index: 1;
    margin-bottom: 1.75rem;
    border-radius: 9999px;
    background: var(--guest-seal-background, transparent);
    animation: sealIn 0.55s cubic-bezier(0.22, 1, 0.36, 1) 0.1s both;
}

.icon-circle {
    width: 80px;
    height: 80px;
    border-radius: 9999px;
    display: flex;
    align-items: center;
    justify-content: center;
}

.compact .icon-circle {
    width: 72px;
    height: 72px;
}

.compact .seal-wrap {
    margin-bottom: 1rem;
}

.check-svg {
    width: 80px;
    height: 80px;
    overflow: visible;
    filter: drop-shadow(0 0 18px rgba(74, 222, 128, 0.4));
}

/* Circle draws from 12 o'clock */
.ring {
    stroke: #4ade80;
    fill: rgba(74, 222, 128, 0.06);
    stroke-dasharray: 207.3;
    stroke-dashoffset: 207.3;
    transform-origin: 40px 40px;
    transform: rotate(-90deg);
    animation: drawRing 0.65s ease-out 0.2s forwards;
}

/* Tick draws in after ring completes */
.tick {
    stroke: #16a34a;
    fill: none;
    stroke-dasharray: 50;
    stroke-dashoffset: 50;
    animation: drawTick 0.38s ease-out 0.72s forwards;
}

@keyframes sealIn {
    from { opacity: 0; transform: scale(0.55); }
    to   { opacity: 1; transform: scale(1); }
}
@keyframes drawRing {
    to { stroke-dashoffset: 0; }
}
@keyframes drawTick {
    to { stroke-dashoffset: 0; }
}

/* ─── Heading ────────────────────────────────────────── */
.heading-block {
    margin-bottom: var(--guest-headline-gap, 1.625rem);
    max-width: 100%;
    animation: riseIn 0.48s ease-out 0.38s both;
}

.heading-text {
    font-family: var(--guest-heading-font, inherit);
    font-size: var(--guest-heading-size, 1.6rem);
    font-weight: var(--guest-heading-weight, 700);
    letter-spacing: var(--guest-heading-tracking, -0.03em);
    color: var(--guest-heading, #0f172a);
    line-height: var(--guest-heading-leading, 1.15);
    margin-bottom: var(--guest-title-gap, 0.45rem);
    overflow-wrap: break-word;
}

.compact .heading-text {
    font-size: var(--guest-heading-size, 1.5rem);
}

.sub-text {
    font-size: var(--guest-subtext-size, 0.875rem);
    color: var(--guest-subtext, #64748b);
    line-height: 1.6;
    max-width: var(--guest-subtext-width, 32ch);
    margin: 0 auto;
    margin-inline: var(--guest-subtext-margin, auto);
}

.compact .sub-text {
    max-width: var(--guest-subtext-width, none);
}

@keyframes riseIn {
    from { opacity: 0; transform: translateY(13px); }
    to   { opacity: 1; transform: translateY(0); }
}
</style>
