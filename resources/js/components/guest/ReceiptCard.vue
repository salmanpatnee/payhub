<script setup lang="ts">
import type { Component } from 'vue'

export type ReceiptRow = {
    label: string
    value: string | null | undefined
    icon?: Component
    /** Email addresses keep their case and may break anywhere. */
    email?: boolean
}

/**
 * The receipt of a paid payment. The proof screenshot relies on the class names receipt-card, receipt-row
 * and receipt-email (see lib/paymentProof.ts). Rows without a value are left out.
 */
defineProps<{ rows: ReceiptRow[]; statusIcon?: Component }>()
</script>

<template>
    <dl class="receipt-card">
        <div class="receipt-row">
            <dt><component :is="statusIcon" v-if="statusIcon" class="receipt-icon" aria-hidden="true" />Status</dt>
            <dd>
                <span class="paid-badge">
                    <span class="paid-dot"></span>
                    Paid
                </span>
            </dd>
        </div>
        <template v-for="row in rows" :key="row.label">
            <div v-if="row.value" class="receipt-row">
                <dt><component :is="row.icon" v-if="row.icon" class="receipt-icon" aria-hidden="true" />{{ row.label }}</dt>
                <dd :class="{ 'receipt-email': row.email }">{{ row.value }}</dd>
            </div>
        </template>
    </dl>
</template>

<style scoped>
.receipt-card {
    width: 100%;
    background: #ffffff;
    border: 1px solid hsl(0, 0%, 92.8%);
    border-radius: 6px;
    overflow: hidden;
    margin: 0 0 1.5rem;
    animation: riseIn 0.48s ease-out 0.52s both;
}

.receipt-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 13px 20px;
    gap: 12px;
    border-bottom: 1px solid #f1f5f9;
}
.receipt-row:last-child {
    border-bottom: none;
}

.receipt-row dt {
    font-size: 13px;
    color: #374151;
    font-weight: 500;
    flex-shrink: 0;
    margin: 0;
}

.receipt-row dt {
    display: flex;
    align-items: center;
    gap: 6px;
}

.receipt-icon {
    width: 14px;
    height: 14px;
    color: #64748b;
    flex-shrink: 0;
}

.receipt-row dd {
    font-size: 13px;
    font-weight: 500;
    color: #1e293b;
    text-align: right;
    text-transform: capitalize;
    margin: 0;
    max-width: 60%;
}

.receipt-row dd.receipt-email {
    text-transform: none;
    word-break: break-all;
}

/* ─── Paid badge ─────────────────────────────────────── */
.paid-badge {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    font-size: 11px;
    font-weight: 700;
    letter-spacing: 0.05em;
    text-transform: uppercase;
    color: #15803d;
    background: #f0fdf4;
    border: 1px solid #bbf7d0;
    padding: 3px 10px 3px 8px;
    border-radius: 999px;
}

.paid-dot {
    width: 5px;
    height: 5px;
    border-radius: 50%;
    background: #4ade80;
    flex-shrink: 0;
    animation: pulseDot 2.4s ease-in-out 1.3s infinite;
}

@keyframes pulseDot {
    0%, 100% { opacity: 1;   transform: scale(1);   }
    50%       { opacity: 0.5; transform: scale(0.75); }
}

@keyframes riseIn {
    from { opacity: 0; transform: translateY(13px); }
    to   { opacity: 1; transform: translateY(0); }
}
</style>
