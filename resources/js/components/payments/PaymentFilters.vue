<script setup lang="ts">
import { CalendarCheck, Search } from 'lucide-vue-next';
import { nextTick, ref } from 'vue';
import SearchableSelect from '@/components/SearchableSelect.vue';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';

export type PaymentFilterState = {
    brand_id: string;
    country: string;
    provider: string;
    relationship_manager_id: string;
    status: string;
    from: string;
    to: string;
    search: string;
    received: boolean;
};

// The filter fields of the payments list. One copy, used inline on tablet and
// desktop and inside the filters sheet on phones. It edits the reactive
// `filters` object it is given; the page watches that object and reloads.
const model = defineModel<PaymentFilterState>('filters', { required: true });

defineProps<{
    brands: { id: number; name: string }[];
    countries: { id: string; name: string }[];
    relationshipManagers: { id: number; name: string }[];
    canViewStripeAccount: boolean;
    /** On phones the search box sits outside the sheet, so it is left out here. */
    showSearch?: boolean;
}>();

const UNSET = '__all';

const toInput = ref<{ $el: HTMLInputElement } | null>(null);

// After From is picked, jump to To so the user finishes the range (the page waits for both dates).
function onFromChange(): void {
    const year = Number(model.value.from.slice(0, 4));

    // Ignore half typed years (0002, 0020, ...) so focus does not jump while typing.
    if (!model.value.from || year < 1900 || model.value.to) return;

    nextTick(() => {
        const el = toInput.value?.$el;
        el?.focus();

        try {
            el?.showPicker();
        } catch {
            // Not every browser lets a script open the picker; focus alone is fine.
        }
    });
}
const labelClass = 'text-[11px] font-semibold uppercase tracking-widest text-muted-foreground';
</script>

<template>
    <div v-if="showSearch" class="flex min-w-0 flex-col gap-1.5 md:col-span-2">
        <Label :class="labelClass">Search</Label>
        <div class="relative">
            <Search class="pointer-events-none absolute left-2.5 top-1/2 size-3.5 -translate-y-1/2 text-muted-foreground" />
            <Input
                v-model="model.search"
                type="search"
                placeholder="Name, email, reference or amount…"
                class="pl-8"
            />
        </div>
    </div>

    <div v-if="brands.length" class="flex min-w-0 flex-col gap-1.5">
        <Label :class="labelClass">Brand</Label>
        <SearchableSelect
            v-model="model.brand_id"
            :options="brands"
            :all-value="UNSET"
            all-label="All Brands"
            placeholder="All brands"
            search-placeholder="Search brands…"
        />
    </div>

    <div class="flex min-w-0 flex-col gap-1.5">
        <Label :class="labelClass">Country</Label>
        <SearchableSelect
            v-model="model.country"
            :options="countries"
            :all-value="UNSET"
            all-label="All Countries"
            placeholder="All countries"
            search-placeholder="Search countries…"
        />
    </div>

    <div v-if="canViewStripeAccount" class="flex min-w-0 flex-col gap-1.5">
        <Label :class="labelClass">Provider</Label>
        <Select v-model="model.provider">
            <SelectTrigger class="w-full">
                <SelectValue placeholder="All providers" />
            </SelectTrigger>
            <SelectContent>
                <SelectItem value="__all">All Providers</SelectItem>
                <SelectItem value="stripe">Stripe</SelectItem>
                <SelectItem value="revolut">Revolut</SelectItem>
                <SelectItem value="square">Square</SelectItem>
                <SelectItem value="viva">Viva</SelectItem>
                <SelectItem value="clover">Clover</SelectItem>
                <SelectItem value="mpgs">Bank Alfalah</SelectItem>
                <SelectItem value="authorizenet">Authorize.net</SelectItem>
                <SelectItem value="whop">Whop</SelectItem>
                <SelectItem value="kurv">Kurv</SelectItem>
                <SelectItem value="ziina">Ziina</SelectItem>
                <SelectItem value="nmi">NMI</SelectItem>
                <SelectItem value="worldpay">Worldpay</SelectItem>
                <SelectItem value="dodo">Dodo</SelectItem>
                <SelectItem value="paddle">Paddle</SelectItem>
            </SelectContent>
        </Select>
    </div>

    <div class="flex min-w-0 flex-col gap-1.5">
        <Label :class="labelClass">RM</Label>
        <SearchableSelect
            v-model="model.relationship_manager_id"
            :options="relationshipManagers"
            :all-value="UNSET"
            all-label="All RMs"
            placeholder="All RMs"
            search-placeholder="Search RMs…"
        />
    </div>

    <div class="flex min-w-0 flex-col gap-1.5">
        <Label :class="labelClass">Status</Label>
        <Select v-model="model.status">
            <SelectTrigger class="w-full">
                <SelectValue placeholder="All statuses" />
            </SelectTrigger>
            <SelectContent>
                <SelectItem value="__all">All Statuses</SelectItem>
                <SelectItem value="pending">Pending</SelectItem>
                <SelectItem value="completed">Completed</SelectItem>
                <SelectItem value="failed">Failed</SelectItem>
                <SelectItem value="cancelled">Cancelled</SelectItem>
            </SelectContent>
        </Select>
    </div>

    <div class="flex min-w-0 flex-col gap-1.5">
        <Label :class="labelClass">From</Label>
        <Input v-model="model.from" type="date" class="w-full" @change="onFromChange" />
    </div>

    <div class="flex min-w-0 flex-col gap-1.5">
        <Label :class="labelClass">To</Label>
        <Input ref="toInput" v-model="model.to" type="date" class="w-full" />
    </div>

    <label
        for="payments-received"
        class="flex h-9 min-w-0 cursor-pointer items-center gap-2.5 self-end rounded-md border px-3 transition-colors"
        :class="
            model.received
                ? 'border-primary/60 bg-primary/10'
                : 'border-dashed border-border bg-muted/40 hover:border-primary/40 hover:bg-muted'
        "
    >
        <Checkbox id="payments-received" v-model="model.received" class="size-4" />
        <CalendarCheck
            class="size-4 shrink-0 transition-colors"
            :class="model.received ? 'text-primary' : 'text-muted-foreground'"
        />
        <span class="flex min-w-0 items-center gap-x-3">
            <span class="truncate text-sm font-semibold">Received in this period</span>
            <span v-if="model.received && !model.from && !model.to" class="hidden truncate text-xs font-medium text-amber-600 xl:inline">
                Pick a date range for this to take effect.
            </span>
        </span>
    </label>
</template>
